package main

import (
	"errors"
	"testing"
	"time"
)

// loopFeed sends secs seconds of a 25 fps video, a keyframe every second; the
// content of keyframe i is content(i) (its bytes, spread over a few packets).
func loopFeed(l *loopWatch, secs float64, content func(i int) byte) (found []string, endedAt float64) {
	start := time.Unix(1_800_000_000, 0)
	var now time.Time
	l.now = func() time.Time { return now }
	g := &tsGen{cc: map[int]byte{}, vStep: 3600, gop: 25}
	g.vPTS = 900000
	endedAt = -1
	frame := 0
	for w := 0.0; w < secs; w += 0.04 {
		now = start.Add(time.Duration(w * float64(time.Second)))
		var pkts [][]byte
		if frame%12 == 0 {
			pkts = append(pkts, g.psi()...)
		}
		v := g.video()
		g.vPTS += g.vStep
		pkts = append(pkts, v)
		if frame%25 == 0 { // keyframe: its picture in the next packets
			b := content(frame / 25)
			for k := 0; k < 4; k++ {
				pl := make([]byte, 184)
				for j := range pl {
					pl[j] = b ^ byte(j*k)
				}
				pkts = append(pkts, g.header(256, false, nil, pl))
			}
		}
		frame++
		for _, p := range pkts {
			if msg, ended := l.process(p); msg != "" {
				found = append(found, msg)
			} else if ended && endedAt < 0 {
				endedAt = w
			}
		}
	}
	return found, endedAt
}

func TestALoopingSourceIsFound(t *testing.T) {
	// 7 different keyframes, over and over: 3210's provider
	found, _ := loopFeed(newLoopWatch(), 90, func(i int) byte { return byte(i % 7) })
	if len(found) != 1 {
		t.Fatalf("found %v, want one report", found)
	}
}

func TestALiveSourceAndAShortRepeatAreNotALoop(t *testing.T) {
	if found, _ := loopFeed(newLoopWatch(), 120, func(i int) byte { return byte(i) }); len(found) != 0 {
		t.Fatalf("live source: %v", found)
	}
	// a replay of a few seconds once (a goal shown again) is not a loop
	if found, _ := loopFeed(newLoopWatch(), 120, func(i int) byte {
		if i >= 40 && i < 44 {
			return byte(i - 10)
		}
		return byte(i)
	}); len(found) != 0 {
		t.Fatalf("one replay: %v", found)
	}
}

func TestAStillPictureIsFoundAndTheEndOfALoopToo(t *testing.T) {
	found, ended := loopFeed(newLoopWatch(), 200, func(i int) byte {
		if i < 100 {
			return 0x5a // the same picture for 100 s
		}
		return byte(i) // then live again
	})
	if len(found) != 1 || ended < 100 {
		t.Fatalf("found %v, ended at %.0f s, want one report and an end after 100 s", found, ended)
	}
}

func TestTheFirstSecondsAreNotJudged(t *testing.T) {
	// the provider's prebuffer repeats itself in the first seconds
	if found, _ := loopFeed(newLoopWatch(), 12, func(i int) byte { return 1 }); len(found) != 0 {
		t.Fatalf("%v", found)
	}
}

func TestALoopIsAHardFailureWithItsReason(t *testing.T) {
	err := retryable{looping{"source looping: 21 of 31 keyframes repeat in 60 s"}}
	if !hardFailure(err) || !isRetryable(err) {
		t.Fatal("a loop must end the session and switch at once")
	}
	if got := shortReason(err); got != "source looping: 21 of 31 keyframes repeat in 60 s" {
		t.Fatalf("reason %q", got)
	}
	if hardFailure(errors.New("the source closed the connection")) {
		t.Fatal("a closed connection is not a hard failure")
	}
}

func TestCanSwitchOnlyWithAnotherSourceThatHasNotFailed(t *testing.T) {
	var none *failover
	if none.canSwitch() {
		t.Fatal("no failover: no switch")
	}
	f := newFailover(&failoverConfig{Sources: []candidate{{URL: "http://a/1", Label: "source 1"}, {URL: "http://b/2", Label: "source 2"}}}, "http://a/1")
	if !f.canSwitch() {
		t.Fatal("source 2 is there")
	}
	f.failed["http://b/2"] = time.Now()
	if f.canSwitch() {
		t.Fatal("source 2 failed a moment ago")
	}
}
