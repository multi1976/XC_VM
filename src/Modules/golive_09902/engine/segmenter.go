package main

import (
	"time"
)

// segmenter turns aligned TS packets into HLS segments cut on video keyframes.
type segmenter struct {
	ts      tsState
	segTime float64
	out     func(data []byte, dur float64) error
	now     func() time.Time
	logf    func(format string, a ...any)

	buf       []byte
	started   bool  // a segment is open (it began on a keyframe)
	startPTS  int64 // PTS of the open segment's first frame, -1 unknown
	lastPTS   int64
	startWall time.Time
	audioOnly bool
	forced    int // cuts made without a keyframe

	// totals for progress
	outDur   float64
	outBytes int64
}

func newSegmenter(segTime float64, out func([]byte, float64) error) *segmenter {
	return &segmenter{segTime: segTime, out: out, now: time.Now, logf: func(string, ...any) {}, startPTS: -1, lastPTS: -1}
}

// push takes one 188-byte packet.
func (s *segmenter) push(p []byte) error {
	if s.ts.observe(p) {
		return nil // PAT/PMT are repeated at the head of every segment instead
	}
	if s.ts.pmt == nil {
		return nil
	}
	if s.ts.videoPID == 0 && !s.audioOnly {
		if len(s.ts.audioPIDs) == 0 {
			return nil
		}
		s.audioOnly = true
		s.logf("no video track in the source: segments are cut on audio")
	}
	id := pid(p)
	clockPID := s.ts.videoPID
	if s.audioOnly {
		clockPID = s.ts.audioPIDs[0]
	}
	if id == clockPID && pusi(p) {
		pts := pesPTS(payload(p))
		key := s.audioOnly || isKeyframe(p, s.ts.videoType)
		if err := s.frame(pts, key); err != nil {
			return err
		}
	}
	if s.started {
		s.buf = append(s.buf, p...)
	}
	return nil
}

// frame is called at the start of every PES of the clock PID, before its packet is added.
func (s *segmenter) frame(pts int64, key bool) error {
	if pts >= 0 && s.lastPTS >= 0 {
		if d := ptsDelta(s.lastPTS, pts); d < -90000*5 || d > 90000*30 {
			// timestamp jump (source restarted or spliced): measure this segment by the clock
			s.startPTS = -1
		}
	}
	if pts >= 0 {
		s.lastPTS = pts
	}
	if !s.started {
		if !key {
			return nil // wait for the first keyframe
		}
		s.open(pts)
		return nil
	}
	dur := s.duration(pts)
	maxDur := s.segTime*3 + 2
	if (key && dur >= s.segTime) || dur >= maxDur {
		if !key {
			s.forced++
			if s.forced == 1 || s.forced%100 == 0 {
				s.logf("no keyframe for %.0f s: segment cut without one (%d so far)", dur, s.forced)
			}
		}
		if err := s.cut(dur); err != nil {
			return err
		}
		s.open(pts)
	}
	return nil
}

func (s *segmenter) duration(pts int64) float64 {
	if pts >= 0 && s.startPTS >= 0 {
		if d := ptsDelta(s.startPTS, pts); d >= 0 {
			return float64(d) / 90000
		}
	}
	return s.now().Sub(s.startWall).Seconds()
}

func (s *segmenter) open(pts int64) {
	s.started = true
	s.startPTS = pts
	s.startWall = s.now()
	s.buf = s.buf[:0]
	s.buf = append(s.buf, s.ts.pat...)
	s.buf = append(s.buf, s.ts.pmt...)
}

func (s *segmenter) cut(dur float64) error {
	if dur <= 0 {
		dur = 0.04
	}
	data := append([]byte(nil), s.buf...)
	s.outDur += dur
	s.outBytes += int64(len(data))
	return s.out(data, dur)
}
