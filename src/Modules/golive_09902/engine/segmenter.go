package main

import (
	"time"
)

// segmenter turns aligned TS packets into HLS segments cut on video keyframes.
type segmenter struct {
	ts      tsState
	segTime float64
	// like ffmpeg's -hls_init_time: the first initCount segments are cut at the
	// first keyframe after initTime, so an on-demand start fills the playlist fast
	initTime  float64
	initCount int
	cuts      int
	out       func(data []byte, dur float64, disc bool) error
	now       func() time.Time
	logf      func(format string, a ...any)

	buf       []byte
	started   bool  // a segment is open (it began on a keyframe)
	startPTS  int64 // PTS of the open segment's first frame, -1 unknown
	lastPTS   int64
	startWall time.Time
	audioOnly bool
	forced    int  // cuts made without a keyframe
	disc      bool // the next segment follows a lost source
	frozen    bool // timestamps stopped advancing

	// totals for progress
	outDur   float64
	outBytes int64
	frames   int64 // clock-PID frames seen (video frames, or audio frames when audio-only)
	mediaUs  int64 // media time advanced, from PTS steps
	maxPTS   int64
}

func newSegmenter(segTime float64, out func([]byte, float64, bool) error) *segmenter {
	return &segmenter{segTime: segTime, out: out, now: time.Now, logf: func(string, ...any) {}, startPTS: -1, lastPTS: -1, maxPTS: -1}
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
		if len(s.buf) >= maxSegBytes { // last line of defence: never hold more than this
			s.logf("segment reached %d MB without a cut: published", maxSegBytes>>20)
			if err := s.cut(s.now().Sub(s.startWall).Seconds()); err != nil {
				return err
			}
			s.started = false // reopen at the next keyframe
		}
	}
	return nil
}

// maxSegBytes bounds one segment in memory (~40 s at 6 Mb/s).
const maxSegBytes = 32 << 20

// frame is called at the start of every PES of the clock PID, before its packet is added.
func (s *segmenter) frame(pts int64, key bool) error {
	if pts >= 0 && s.lastPTS >= 0 {
		if d := ptsDelta(s.lastPTS, pts); d < -90000*5 || d > 90000*30 {
			// timestamp jump (source restarted or spliced): measure this segment by the clock
			s.startPTS = -1
		}
	}
	if pts >= 0 {
		// media time follows the highest PTS so far (B-frames arrive out of order);
		// a jump of more than 5 s either way restarts the count without adding it
		if s.maxPTS < 0 {
			s.maxPTS = pts
		} else if d := ptsDelta(s.maxPTS, pts); d > 0 && d < 90000*5 {
			s.mediaUs += d * 100 / 9
			s.maxPTS = pts
		} else if d >= 90000*5 || d < -90000*5 {
			s.maxPTS = pts
		}
		s.lastPTS = pts
	}
	if !s.audioOnly {
		s.frames++
	}
	if !s.started {
		if !key {
			return nil // wait for the first keyframe
		}
		s.open(pts)
		return nil
	}
	dur := s.duration(pts)
	target := s.segTime
	if s.cuts < s.initCount && s.initTime > 0 && s.initTime < target {
		target = s.initTime
	}
	maxDur := s.segTime*3 + 2
	if (key && dur >= target) || dur >= maxDur {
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
	wall := s.now().Sub(s.startWall).Seconds()
	if pts >= 0 && s.startPTS >= 0 {
		if d := ptsDelta(s.startPTS, pts); d >= 0 {
			media := float64(d) / 90000
			// Timestamps a whole segment behind the clock are not advancing (a
			// provider sending frozen PTS): time the segment by the clock, or it
			// would never be cut. A burst (media ahead of the clock) is fine.
			if wall-media > s.segTime {
				if !s.frozen {
					s.frozen = true
					s.logf("source timestamps not advancing: segments timed by the clock")
				}
				return wall
			}
			if s.frozen {
				s.frozen = false
				s.logf("source timestamps advancing again")
			}
			return media
		}
	}
	return wall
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
	s.cuts++
	disc := s.disc
	s.disc = false
	return s.out(data, dur, disc)
}

// discontinuity is called when the source was lost: the open segment is
// published with what it has, the stream state is forgotten (a reconnect may
// bring other PIDs and timestamps), and the next segment, which again starts
// with PAT/PMT and a keyframe, is marked as a discontinuity.
func (s *segmenter) discontinuity() {
	if s.started && len(s.buf) > len(s.ts.pat)+len(s.ts.pmt) {
		dur := s.duration(s.lastPTS)
		_ = s.cut(dur) // a write error shows again on the next segment
	} else if s.started {
		s.cuts++ // nothing to publish
	}
	s.ts = tsState{}
	s.started, s.audioOnly = false, false
	s.startPTS, s.lastPTS, s.maxPTS = -1, -1, -1
	s.buf = s.buf[:0]
	s.disc = true
}
