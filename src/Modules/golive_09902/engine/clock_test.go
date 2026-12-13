package main

import (
	"bytes"
	"math"
	"testing"
	"time"
)

// tsGen builds a synthetic live stream: PAT/PMT, video on PID 256 (with PCR),
// AAC audio on PID 257, arriving in real time on a fake clock.
type tsGen struct {
	cc        map[int]byte
	vStep     int64   // video PTS ticks per frame as stamped by the source
	fps       float64 // frames that really arrive per second
	aStep     int64   // audio PTS ticks per PES as stamped
	aRate     float64 // audio PES per second arriving
	aOffset   int64   // audio PTS minus video PTS at the same moment, ticks
	gop       int
	burst     float64 // >0: packets are delivered in bursts of this many seconds
	freezeOn  float64 // >0: every 10 s the video PTS stop advancing for this many seconds
	bframes   bool
	stallAt   float64 // >0: nothing arrives for stallFor s (4 by default) from here, then it all arrives at once
	stallFor  float64
	vPTS      int64
	aPTS      int64
	frames    int
	frozenFor float64
}

func (g *tsGen) header(pid int, pusiFlag bool, af []byte, pl []byte) []byte {
	p := make([]byte, pktSize)
	for i := range p {
		p[i] = 0xFF
	}
	p[0] = 0x47
	p[1] = byte(pid>>8) & 0x1F
	if pusiFlag {
		p[1] |= 0x40
	}
	p[2] = byte(pid)
	afc := byte(0x1)
	off := 4
	if af != nil {
		afc |= 0x2
		p[4] = byte(len(af))
		copy(p[5:], af)
		off = 5 + len(af)
	}
	p[3] = afc<<4 | g.cc[pid]&0x0F
	g.cc[pid]++
	copy(p[off:], pl)
	return p
}

func ts5(prefix byte, v int64) []byte {
	b := make([]byte, 5)
	b[0] = prefix << 4
	writeTS(b, v)
	return b
}

func (g *tsGen) psi() [][]byte {
	pat := []byte{0x00, 0x00, 0xB0, 0x0D, 0x00, 0x01, 0xC1, 0x00, 0x00, 0x00, 0x01, 0xF0, 0x00, 0, 0, 0, 0}
	pmt := []byte{0x00, 0x02, 0xB0, 0x17, 0x00, 0x01, 0xC1, 0x00, 0x00, 0xE1, 0x00, 0xF0, 0x00,
		0x1B, 0xE1, 0x00, 0xF0, 0x00,
		0x0F, 0xE1, 0x01, 0xF0, 0x00, 0, 0, 0, 0}
	return [][]byte{g.header(0, true, nil, pat), g.header(0x1000, true, nil, pmt)}
}

func pcrAF(base int64, rai bool) []byte {
	af := make([]byte, 7)
	af[0] = 0x10
	if rai {
		af[0] |= 0x40
	}
	q := make([]byte, pktSize)
	copy(q[6:], make([]byte, 6))
	writePCR(q, base&clockMask, 0)
	copy(af[1:], q[6:12])
	return af
}

func (g *tsGen) video() []byte {
	key := g.frames%g.gop == 0
	dts := g.vPTS
	pts := dts
	if g.bframes && !key {
		pts = dts + 2*g.vStep
	}
	nal := byte(0x41)
	if key {
		nal = 0x65
	}
	pl := append([]byte{0, 0, 1, 0xE0, 0, 0, 0x80, 0xC0, 0x0A}, ts5(3, pts)...)
	pl = append(pl, ts5(1, dts)...)
	pl = append(pl, 0, 0, 0, 1, nal)
	g.frames++
	return g.header(256, true, pcrAF(dts-int64(0.7*clockTick), key), pl)
}

func (g *tsGen) audio() []byte {
	pl := append([]byte{0, 0, 1, 0xC0, 0, 0, 0x80, 0x80, 0x05}, ts5(2, g.aPTS+g.aOffset)...)
	return g.header(257, true, nil, pl)
}

// feed runs the stream through f for secs seconds of real time.
func (g *tsGen) feed(t *testing.T, f *clockFix, secs float64, each func(in, out []byte, splice bool, w float64)) {
	g.cc = map[int]byte{}
	if g.gop == 0 {
		g.gop = 25
	}
	g.vPTS, g.aPTS = 900000, 900000
	start := time.Unix(1_800_000_000, 0)
	var now time.Time
	f.now = func() time.Time { return now }
	vNext, aNext, psiNext := 0.0, 0.0, 0.0
	for w := 0.0; w < secs; w += 0.001 {
		at := w
		if g.burst > 0 {
			at = math.Floor(w/g.burst) * g.burst // everything of a burst arrives at its start
		}
		if sf := math.Max(g.stallFor, 4); g.stallAt > 0 && w >= g.stallAt && w < g.stallAt+sf {
			at = g.stallAt + sf
		}
		now = start.Add(time.Duration(at * float64(time.Second)))
		var pkts [][]byte
		if w >= psiNext {
			pkts = append(pkts, g.psi()...)
			psiNext += 0.5
		}
		if w >= vNext {
			pkts = append(pkts, g.video())
			vNext += 1 / g.fps
			frozen := g.freezeOn > 0 && math.Mod(w, 10) < g.freezeOn
			if !frozen {
				g.vPTS += g.vStep
			}
		}
		if w >= aNext {
			pkts = append(pkts, g.audio())
			aNext += 1 / g.aRate
			g.aPTS += g.aStep
		}
		for _, p := range pkts {
			in := append([]byte(nil), p...)
			out, splice := f.process(p)
			each(in, out, splice, w)
		}
	}
}

func quietFix(mode string) *clockFix {
	return newClockFix(mode, func(string, ...any) {})
}

func TestAWrongVideoSpeedAndAFarAudioAreRepaired(t *testing.T) {
	// like channel 569: 50 frames a second stamped 40 ms apart, audio 179 s behind
	g := &tsGen{vStep: 3600, fps: 50, aStep: 1920, aRate: 46.875, aOffset: -179 * clockTick}
	var logs []string
	f := newClockFix("auto", func(format string, a ...any) { logs = append(logs, format) })
	splices := 0
	var lastV, lastA int64 = -1, -1
	var vSteps []int64
	var lastVW, lastAW float64
	g.feed(t, f, 120, func(in, out []byte, splice bool, w float64) {
		if splice {
			splices++
		}
		if !f.active || !pusi(out) {
			return
		}
		pts, dts, ok := clockTimes(payload(out))
		if !ok {
			return
		}
		switch pid(out) {
		case 256:
			if lastV >= 0 {
				vSteps = append(vSteps, ptsDelta(lastV, dts))
			}
			lastV, lastVW = dts, w
		case 257:
			lastA, lastAW = pts, w
		}
	})
	if !f.active || splices != 1 {
		t.Fatalf("repair active=%v splices=%d, want on once", f.active, splices)
	}
	if f.video.k != 0.5 {
		t.Fatalf("video factor %v, want 0.5 (25 → 50 fps)", f.video.k)
	}
	for _, d := range vSteps[len(vSteps)-50:] {
		if d != 1800 {
			t.Fatalf("output frames %d ticks apart, want 1800 (50 fps)", d)
		}
	}
	// audio and video at the same moment are within half a second of each other
	off := float64(ptsDelta(lastV, lastA))/clockTick - (lastAW - lastVW)
	if math.Abs(off) > 0.5 {
		t.Fatalf("audio %.2f s from video after the repair", off)
	}
	if len(logs) == 0 {
		t.Fatal("no log line for the repair")
	}
}

func TestAStallDoesNotStopTheRepairOfAWrongSource(t *testing.T) {
	g := &tsGen{vStep: 3600, fps: 50, aStep: 1920, aRate: 46.875, aOffset: -179 * clockTick, stallAt: 50}
	f := quietFix("auto")
	g.feed(t, f, 110, func([]byte, []byte, bool, float64) {})
	if !f.active || f.video.k != 0.5 {
		t.Fatalf("active=%v factor=%v, want on at 0.5 despite one stall", f.active, f.video.k)
	}
}

func TestALongStallInTheWindowDoesNotPanic(t *testing.T) {
	// 12 s without a packet: the newest sample is older than the last 10 s when
	// the stream resumes (index out of range in 0.6.0 / fanout 0.15.5-mt1)
	for _, mode := range []string{"auto", "always"} {
		for _, at := range []float64{30, 50, 70, 90} {
			g := &tsGen{vStep: 3600, fps: 50, aStep: 1920, aRate: 46.875, aOffset: -179 * clockTick, stallAt: at, stallFor: 12}
			g.feed(t, quietFix(mode), 130, func([]byte, []byte, bool, float64) {})
		}
	}
}

func TestASourceSentFasterThanRealTimeIsNotRepaired(t *testing.T) {
	// right timestamps (25 fps) arriving 200 frames a second: a burst, not a wrong clock
	g := &tsGen{vStep: 3600, fps: 200, aStep: 1920, aRate: 375}
	var logs []string
	f := newClockFix("auto", func(format string, a ...any) { logs = append(logs, format) })
	g.feed(t, f, 100, func([]byte, []byte, bool, float64) {})
	if f.active || f.pending {
		t.Fatal("a fast sender's timestamps were rewritten")
	}
	if len(logs) != 1 {
		t.Fatalf("logged %d times, want once", len(logs))
	}
}

func TestA4537LikeClockIsRepaired(t *testing.T) {
	// 25 frames a second really, each stamped 333 ms after the last (8.33x)
	g := &tsGen{vStep: 30000, fps: 25, aStep: 16000, aRate: 46.875}
	f := quietFix("auto")
	g.feed(t, f, 100, func([]byte, []byte, bool, float64) {})
	if !f.active || math.Abs(f.video.k-0.12) > 0.005 {
		t.Fatalf("active=%v factor=%v, want on at about 0.12", f.active, f.video.k)
	}
}

func TestACleanSourceIsNeverTouched(t *testing.T) {
	for name, g := range map[string]*tsGen{
		"steady":        {vStep: 3600, fps: 25, aStep: 1920, aRate: 46.875, aOffset: -27000, bframes: true},
		"bursts of 2 s": {vStep: 3600, fps: 25, aStep: 1920, aRate: 46.875, aOffset: -27000, burst: 2},
		"freezing":      {vStep: 3600, fps: 25, aStep: 1920, aRate: 46.875, freezeOn: 3},
		"one stall":     {vStep: 3600, fps: 25, aStep: 1920, aRate: 46.875, aOffset: -27000, stallAt: 40},
	} {
		f := quietFix("auto")
		changed := 0
		g.feed(t, f, 150, func(in, out []byte, splice bool, w float64) {
			if !bytes.Equal(in, out) || splice {
				changed++
			}
		})
		if f.active || f.pending || changed > 0 {
			t.Errorf("%s: active=%v pending=%v, %d packets changed", name, f.active, f.pending, changed)
		}
	}
}

func TestOnlyAFarAudioMovesOnlyTheAudio(t *testing.T) {
	g := &tsGen{vStep: 3600, fps: 25, aStep: 1920, aRate: 46.875, aOffset: -207 * clockTick}
	f := quietFix("auto")
	videoChanged := 0
	var lastV, lastA int64
	var lastVW, lastAW float64
	g.feed(t, f, 120, func(in, out []byte, splice bool, w float64) {
		if pid(out) == 256 && pusi(out) {
			a, b, _ := clockTimes(payload(in))
			c, d, _ := clockTimes(payload(out))
			if a != c || b != d {
				videoChanged++
			}
			lastV, lastVW = d, w
		}
		if pid(out) == 257 && pusi(out) {
			lastA, _, _ = clockTimes(payload(out))
			lastAW = w
		}
	})
	if !f.active || f.video.k != 1 {
		t.Fatalf("active=%v video factor %v, want on with the video as it is", f.active, f.video.k)
	}
	if videoChanged > 0 {
		t.Fatalf("%d video timestamps changed, want none", videoChanged)
	}
	if off := float64(ptsDelta(lastV, lastA))/clockTick - (lastAW - lastVW); math.Abs(off) > 0.5 {
		t.Fatalf("audio %.2f s from video after the repair", off)
	}
}

func TestOffLeavesEverythingAndResetMeasuresAgain(t *testing.T) {
	g := &tsGen{vStep: 3600, fps: 50, aStep: 1920, aRate: 46.875}
	f := quietFix("off")
	g.feed(t, f, 90, func(in, out []byte, splice bool, w float64) {
		if !bytes.Equal(in, out) {
			t.Fatal("off: a packet changed")
		}
	})
	f = quietFix("auto")
	g.feed(t, f, 100, func([]byte, []byte, bool, float64) {})
	if !f.active {
		t.Fatal("auto: not on")
	}
	f.reset()
	if f.active || f.pending || f.video.have {
		t.Fatal("reset kept state")
	}
}

func TestAlwaysRepairsSoonerAndSmallerErrors(t *testing.T) {
	g := &tsGen{vStep: 3600, fps: 25, aStep: 1920, aRate: 46.875, aOffset: -int64(1.5 * clockTick)}
	f := quietFix("always")
	var on float64 = -1
	g.feed(t, f, 60, func(in, out []byte, splice bool, w float64) {
		if splice && on < 0 {
			on = w
		}
	})
	if on < 0 || on > 45 {
		t.Fatalf("always: repair at %.0f s, want within 45 s", on)
	}
	g2 := &tsGen{vStep: 3600, fps: 25, aStep: 1920, aRate: 46.875, aOffset: -int64(1.5 * clockTick)}
	f2 := quietFix("auto")
	g2.feed(t, f2, 120, func([]byte, []byte, bool, float64) {})
	if f2.active {
		t.Fatal("auto: a 1.5 s offset must stay the source's own")
	}
}

func TestScaleSnapsToStandardRatios(t *testing.T) {
	for _, c := range []struct{ rate, want float64 }{{2.0, 0.5}, {1.98, 0.5}, {0.5, 2}, {1.2, 25.0 / 30}, {1.05, 1}, {0.96, 1}} {
		if got := scaleFor(c.rate, clockRateLimit); math.Abs(got-c.want) > 1e-9 {
			t.Errorf("scaleFor(%v) = %v, want %v", c.rate, got, c.want)
		}
	}
}

func TestPCRRoundTrip(t *testing.T) {
	p := make([]byte, pktSize)
	writePCR(p, 0x1_2345_6789&clockMask, 123)
	b, e := readPCR(p)
	if b != 0x1_2345_6789&clockMask || e != 123 {
		t.Fatalf("PCR %x/%d", b, e)
	}
}
