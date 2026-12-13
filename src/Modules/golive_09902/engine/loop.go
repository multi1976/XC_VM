package main

// Loop detection. A provider that replays the same few seconds over and over
// sends the same keyframes, byte for byte, every cycle; a live encoder never
// produces the same keyframe twice. loopWatch hashes the first bytes of every
// keyframe and calls the source looping when, over the last minute, more than
// half of the keyframes repeat an earlier one (at least loopMinRepeats). A
// source that keeps sending one still picture (an "off air" card) repeats its
// keyframes too and is caught the same way. Nothing is decoded.
//
// With failover golive then leaves the source like one that answers 404, and
// the switch says why; with no other source the channel goes on and the log
// says so, once, and again when the loop ends.

import (
	"crypto/md5"
	"fmt"
	"hash"
	"time"
)

const (
	loopHashBytes  = 4096 // bytes of each keyframe that are hashed
	loopWindow     = 60.0 // seconds looked at
	loopSkip       = 15.0 // seconds at the start of a connection not looked at (the provider's prebuffer)
	loopMinRepeats = 5
	loopEvery      = 5.0 // seconds between decisions
)

type loopKey [md5.Size]byte

type loopSample struct {
	w      float64
	repeat bool
}

type loopWatch struct {
	now     func() time.Time
	start   time.Time
	ts      tsState
	h       hash.Hash
	hashed  int
	seen    map[loopKey]float64 // keyframe → when it was last seen
	samples []loopSample
	next    float64
	looping bool
}

func newLoopWatch() *loopWatch {
	return &loopWatch{now: time.Now, seen: map[loopKey]float64{}, next: loopSkip}
}

// reset forgets everything: a new connection, perhaps another source.
func (l *loopWatch) reset() {
	*l = loopWatch{now: l.now, seen: map[loopKey]float64{}, next: loopSkip}
}

// process looks at one packet. It returns a description when the source has
// just been found looping ("21 of 31 keyframes repeat in 60 s"), and ended=true
// once when a loop reported before has stopped.
func (l *loopWatch) process(p []byte) (looping string, ended bool) {
	defer func() {
		if r := recover(); r != nil { // a bug here must never stop the channel
			logf("loop detection stopped after an internal error: %v", r)
			l.now = nil
			looping, ended = "", false
		}
	}()
	if l.now == nil || len(p) != pktSize {
		return "", false
	}
	if l.start.IsZero() {
		l.start = l.now()
	}
	if l.ts.observe(p) || l.ts.videoPID == 0 || pid(p) != l.ts.videoPID {
		return "", false
	}
	pl := payload(p)
	if pusi(p) {
		w := l.now().Sub(l.start).Seconds()
		l.finish(w)
		l.h, l.hashed = nil, 0
		if isKeyframe(p, l.ts.videoType) && len(pl) >= 9 && pl[0] == 0 && pl[1] == 0 && pl[2] == 1 {
			if off := 9 + int(pl[8]); off < len(pl) {
				l.h = md5.New()
				l.add(pl[off:])
			}
		}
		if w >= l.next {
			l.next = w + loopEvery
			return l.decide(w)
		}
		return "", false
	}
	if l.h != nil && l.hashed < loopHashBytes {
		l.add(pl)
	}
	return "", false
}

func (l *loopWatch) add(b []byte) {
	if n := loopHashBytes - l.hashed; len(b) > n {
		b = b[:n]
	}
	l.h.Write(b)
	l.hashed += len(b)
}

// finish records the keyframe being hashed, if any.
func (l *loopWatch) finish(w float64) {
	if l.h == nil || l.hashed < 188 {
		return
	}
	var k loopKey
	copy(k[:], l.h.Sum(nil))
	last, seen := l.seen[k]
	l.seen[k] = w
	if w < loopSkip {
		return
	}
	l.samples = append(l.samples, loopSample{w: w, repeat: seen && w-last <= loopWindow})
}

// decide looks at the last minute.
func (l *loopWatch) decide(w float64) (string, bool) {
	cut := 0
	for cut < len(l.samples) && l.samples[cut].w < w-loopWindow {
		cut++
	}
	l.samples = append(l.samples[:0], l.samples[cut:]...)
	for k, at := range l.seen {
		if at < w-loopWindow {
			delete(l.seen, k)
		}
	}
	total, repeats := len(l.samples), 0
	for _, s := range l.samples {
		if s.repeat {
			repeats++
		}
	}
	switch {
	case !l.looping && repeats >= loopMinRepeats && repeats*2 > total:
		l.looping = true
		return fmt.Sprintf("source looping: %d of %d keyframes repeat in %.0f s", repeats, total, loopWindow), false
	case l.looping && repeats*4 < total:
		l.looping = false
		return "", true
	}
	return "", false
}

// looping is the error a session ends with when its source loops and another
// source can take over: a hard failure, switched at once.
type looping struct{ msg string }

func (e looping) Error() string { return e.msg }
