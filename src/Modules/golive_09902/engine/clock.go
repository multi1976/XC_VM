package main

// Clock repair. Some providers send video whose timestamps run at the wrong
// speed (50 frames a second stamped 40 ms apart, so players show it in slow
// motion) and audio whose timestamps are minutes away from the video's, so
// players drop the sound or never sync. golive passes the provider's packets
// through, timestamps included, so both reach every player.
//
// clockFix measures every clock (video, each audio track, PCR) against the
// time packets actually arrive, and when a clock is plainly wrong it rewrites
// the timestamps in place: same packets, same bytes, only PTS/DTS/PCR change.
//
//   - A clock runs wrong when, over a 60 s window, it advances more than 10 %
//     faster or slower than real time, on a steady line (a provider that
//     freezes and catches up has no steady line and is left alone: the
//     segmenter already times its segments by the clock).
//   - Audio is off when it is more than 2 s away from the video for 30 s.
//   - The repair scales each wrong clock to real time (the factor snapped to a
//     ratio of standard rates, e.g. 25 → 50 fps = 0.5) and starts audio and PCR
//     at the video's time. An audio offset under 1 s, the source's own lip sync,
//     is kept.
//   - It starts on a video keyframe, where the HLS segment is cut with a
//     discontinuity and the PCR carries the discontinuity flag, so players
//     resync once. It lasts until the connection ends: a reconnect or a switch
//     to another source measures again.
//
// A clean source is never touched: nothing changes until a clock crosses the
// limits on a steady line for the whole window.

import (
	"fmt"
	"math"
	"os"
	"sort"
	"strings"
	"time"
)

const (
	clockTick       = 90000 // PTS/DTS ticks per second
	clockMask       = 1<<33 - 1
	clockSkip       = 15.0 // seconds at the start of a connection not measured: the provider's prebuffer arrives in a burst
	clockWindow     = 60.0 // seconds of steady line a wrong speed needs (auto)
	clockAudioHold  = 30.0 // seconds an audio offset must last (auto)
	clockAlwaysWin  = 20.0 // window in "always" mode
	clockRateLimit  = 0.10 // a clock more than 10 % off real time is wrong
	clockAlwaysRate = 0.02 // in "always" mode, 2 %
	clockOffLimit   = 2.0  // seconds of audio-video offset that are wrong
	clockKeepOff    = 1.0  // an offset up to this is the source's lip sync and is kept
	clockPiece      = 5.0  // seconds per piece the rate is measured on
	clockPCRLead    = 0.7  // seconds the PCR runs behind the video when the source's own lead is unusable
	clockEvery      = 5.0  // seconds between decisions
	clockMaxFPS     = 65.0 // more frames than this per real second: sent too fast, not stamped wrong
)

var clockDebug = os.Getenv("GOLIVE_CLOCK_DEBUG") != ""

type clockSample struct {
	w float64 // seconds since the connection started
	t int64   // unwrapped ticks
	n int64   // frames (PES starts) seen on the track so far
}

// clockTrack follows one clock: its unwrapped timeline, recent samples, and,
// once the repair is on, the mapping out = outA + (t - srcA) * k.
type clockTrack struct {
	name    string
	have    bool
	raw     int64 // last raw value (33-bit)
	ext     int64 // the same, unwrapped
	count   int64 // PES starts seen
	samples []clockSample
	lastW   float64
	k       float64
	srcA    int64
	outA    int64
	mapped  bool
}

// unwrap returns raw on the track's continuous timeline and, when update, moves the track there.
// A jump of more than 5 s restarts the samples: the source spliced.
func (c *clockTrack) unwrap(raw int64, update bool) int64 {
	if !c.have {
		if update {
			c.have, c.raw, c.ext = true, raw, raw
		}
		return raw
	}
	e := c.ext + ptsDelta(c.raw, raw)
	if update {
		if d := e - c.ext; d > 5*clockTick || d < -5*clockTick {
			c.samples = c.samples[:0]
			if c.mapped {
				// keep the output going from where it was
				c.outA = c.out(c.ext)
				c.srcA = e
			}
		}
		c.raw, c.ext = raw, e
	}
	return e
}

func (c *clockTrack) sample(w float64, t int64) {
	if len(c.samples) > 0 && w-c.lastW < 0.2 {
		return
	}
	c.samples = append(c.samples, clockSample{w, t, c.count})
	c.lastW = w
	// keep 90 s
	cut := 0
	for cut < len(c.samples) && c.samples[cut].w < w-90 {
		cut++
	}
	if cut > 0 {
		c.samples = append(c.samples[:0], c.samples[cut:]...)
	}
}

// fit measures the clock over the samples since from, robustly: the rate
// (clock seconds per real second) is the median of the rates of 5-second
// pieces, and the clock is steady when at least 75 % of the pieces agree with
// it within 5 %. A stall or a burst spoils a piece or two, not the measure; a
// source that freezes again and again has no agreeing rate and is not steady.
// at is the clock's value at w on that rate, from its last 10 seconds of samples.
func (c *clockTrack) fit(from, w float64) (rate float64, at int64, steady bool, span float64, ok bool) {
	var pts []clockSample
	for _, s := range c.samples {
		if s.w >= from {
			pts = append(pts, s)
		}
	}
	if len(pts) < 10 || pts[len(pts)-1].w-pts[0].w < 1 {
		return 0, 0, false, 0, false
	}
	span = pts[len(pts)-1].w - pts[0].w
	var rates []float64
	i := 0
	for j := range pts {
		if pts[j].w-pts[i].w >= clockPiece {
			rates = append(rates, float64(pts[j].t-pts[i].t)/clockTick/(pts[j].w-pts[i].w))
			i = j
		}
	}
	if len(rates) == 0 {
		rates = append(rates, float64(pts[len(pts)-1].t-pts[0].t)/clockTick/span)
	}
	sorted := append([]float64(nil), rates...)
	sort.Float64s(sorted)
	rate = sorted[len(sorted)/2]
	agree := 0
	for _, r := range rates {
		if rate > 0 && math.Abs(r-rate)/rate <= 0.05 {
			agree++
		}
	}
	steady = rate > 0 && float64(agree) >= 0.75*float64(len(rates))
	// the last 10 s of samples, not of the clock: after a stall the newest sample
	// may be older than that, and an empty list here was an index out of range
	var icpts []float64
	lastW := pts[len(pts)-1].w
	for _, s := range pts {
		if s.w >= lastW-10 {
			icpts = append(icpts, float64(s.t-pts[0].t)/clockTick-rate*s.w)
		}
	}
	sort.Float64s(icpts)
	icpt := icpts[len(icpts)/2]
	return rate, pts[0].t + int64(math.Round((icpt+rate*w)*clockTick)), steady, span, true
}

// perSecond is how many PES (frames, for video) arrived per real second since from.
func (c *clockTrack) perSecond(from float64) float64 {
	var first *clockSample
	for i := range c.samples {
		if c.samples[i].w >= from {
			first = &c.samples[i]
			break
		}
	}
	if first == nil {
		return 0
	}
	last := c.samples[len(c.samples)-1]
	if last.w-first.w < 1 {
		return 0
	}
	return float64(last.n-first.n) / (last.w - first.w)
}

func (c *clockTrack) out(t int64) int64 {
	return c.outA + int64(math.Round(float64(t-c.srcA)*c.k))
}

type clockFix struct {
	mode  string // auto, off, always
	now   func() time.Time
	logf  func(format string, a ...any)
	start time.Time
	ts    tsState

	video  clockTrack
	pcr    clockTrack
	pcrPID int
	audio  map[int]*clockTrack

	nextCheck   float64
	offSince    float64 // since when the audio has been off, -1 not
	pending     bool    // decided: starts at the next video keyframe
	active      bool
	flagPCR     bool // the next PCR carries the discontinuity flag
	burstLogged bool
	why         string
}

func newClockFix(mode string, logf func(string, ...any)) *clockFix {
	mode = strings.ToLower(strings.TrimSpace(mode))
	if mode != "off" && mode != "always" {
		mode = "auto"
	}
	return &clockFix{mode: mode, now: time.Now, logf: logf, offSince: -1}
}

// reset forgets everything: a new connection, perhaps another source.
func (f *clockFix) reset() {
	if f.active {
		f.logf("clock repair off: new connection, measuring again")
	}
	*f = clockFix{mode: f.mode, now: f.now, logf: f.logf, offSince: -1}
}

// process takes one packet and returns it, rewritten when the repair is on;
// splice is true on the keyframe where the repair starts (cut the segment there).
func (f *clockFix) process(p []byte) (out []byte, splice bool) {
	defer func() {
		if r := recover(); r != nil { // a bug here must never stop the channel
			f.logf("clock repair stopped after an internal error: %v", r)
			f.mode, f.active, f.pending = "off", false, false
			out, splice = p, false
		}
	}()

	if f.mode == "off" {
		return p, false
	}
	if f.start.IsZero() {
		f.start = f.now()
		f.nextCheck = clockSkip
	}
	if f.ts.observe(p) {
		if f.ts.pmt != nil && f.audio == nil {
			f.audio = map[int]*clockTrack{}
			for _, a := range f.ts.audioPIDs {
				f.audio[a] = &clockTrack{name: fmt.Sprintf("audio %d", a)}
			}
		}
		return p, false
	}
	if f.ts.pmt == nil {
		return p, false
	}
	w := f.now().Sub(f.start).Seconds()
	id := pid(p)
	withPCR := len(p) == pktSize && hasPCR(p)
	if withPCR && (f.pcrPID == 0 || f.pcrPID == id) {
		f.pcrPID = id
		base, _ := readPCR(p)
		e := f.pcr.unwrap(base, true)
		f.pcr.sample(w, e)
	}
	var tr *clockTrack
	if id == f.ts.videoPID && f.ts.videoPID != 0 {
		tr = &f.video
	} else if a, ok := f.audio[id]; ok {
		tr = a
	}
	keyStart := false
	if tr != nil && pusi(p) {
		if pts, dts, ok := clockTimes(payload(p)); ok {
			ref := pts
			if dts >= 0 && tr == &f.video {
				ref = dts
			}
			e := tr.unwrap(ref, true)
			tr.count++
			tr.sample(w, e)
			keyStart = tr == &f.video && isKeyframe(p, f.ts.videoType)
		}
	}
	if !f.active && !f.pending && w >= f.nextCheck {
		f.nextCheck = w + clockEvery
		f.decide(w)
	}
	if f.pending && keyStart {
		f.activate(w)
		splice = true
	}
	if !f.active {
		return p, splice
	}
	return f.rewrite(p, id, withPCR), splice
}

// decide looks at the windows and, when a clock is wrong, prepares the repair.
func (f *clockFix) decide(w float64) {
	win, rateLim := clockWindow, clockRateLimit
	if f.mode == "always" {
		win, rateLim = clockAlwaysWin, clockAlwaysRate
	}
	from := math.Max(clockSkip, w-win)
	vr, vAt, vsteady, vspan, vok := f.video.fit(from, w)
	if clockDebug {
		f.logf("clock debug w=%.0f video rate=%.3f steady=%v span=%.0f ok=%v samples=%d", w, vr, vsteady, vspan, vok, len(f.video.samples))
	}
	if !vok || vspan < win-2 {
		return
	}
	if !vsteady {
		return // no steady rate: a freezing source, not a wrong speed
	}
	var reasons []string
	videoWrong := math.Abs(vr-1) > rateLim
	// A source whose frames arrive far faster than any real frame rate is sent
	// faster than real time (a burst, a file without pacing), not stamped wrong:
	// its timestamps are right and are left alone, audio speed included.
	burst := false
	if fps := f.video.perSecond(from); fps > clockMaxFPS {
		burst = true
		videoWrong = false
		if !f.burstLogged {
			f.burstLogged = true
			f.logf("source sends faster than real time (%.0f frames/s): not a clock error, left as it is", fps)
		}
	}
	if videoWrong {
		reasons = append(reasons, fmt.Sprintf("video %.2fx real time", vr))
	}
	audioWrong := false
	for _, a := range f.audio {
		ar, aAt, asteady, aspan, aok := a.fit(from, w)
		if clockDebug {
			f.logf("clock debug %s rate=%.3f steady=%v span=%.0f ok=%v samples=%d off=%.1f", a.name, ar, asteady, aspan, aok, len(a.samples), float64(aAt-vAt)/clockTick)
		}
		if !aok || aspan < win-2 || !asteady {
			continue
		}
		if math.Abs(ar-1) > rateLim && !burst {
			audioWrong = true
			reasons = append(reasons, fmt.Sprintf("%s %.2fx real time", a.name, ar))
		}
		off := float64(aAt-vAt) / clockTick
		if math.Abs(off) > clockOffLimit || (f.mode == "always" && math.Abs(off) > clockKeepOff) {
			if f.offSince < 0 {
				f.offSince = w
			}
			hold := clockAudioHold
			if f.mode == "always" {
				hold = 0
			}
			if w-f.offSince >= hold {
				audioWrong = true
				reasons = append(reasons, fmt.Sprintf("%s %.1f s %s the video", a.name, math.Abs(off), map[bool]string{true: "behind", false: "ahead of"}[off < 0]))
			}
		} else {
			f.offSince = -1
		}
	}
	if !videoWrong && !audioWrong {
		return
	}
	f.pending = true
	f.why = strings.Join(reasons, ", ")
}

// activate sets the mappings on the keyframe at w: the video goes on from its
// own value, audio and PCR start at the video's time.
func (f *clockFix) activate(w float64) {
	f.pending, f.active, f.flagPCR = false, true, true
	rateLim := clockRateLimit
	if f.mode == "always" {
		rateLim = clockAlwaysRate
	}
	from := math.Max(clockSkip, w-clockWindow)
	vr, vAt, _, _, _ := f.video.fit(from, w)
	f.video.k = scaleFor(vr, rateLim)
	f.video.srcA, f.video.outA, f.video.mapped = f.video.ext, f.video.raw, true
	videoNow := f.video.out(vAt) // the video's output time at w, on the line
	parts := []string{fmt.Sprintf("video ×%s", fmtK(f.video.k))}
	for _, a := range f.audio {
		ar, aAt, _, _, ok := a.fit(from, w)
		if !ok {
			continue // not measured (a track that started late): left as it is
		}
		a.k = scaleFor(ar, rateLim)
		keep := float64(aAt-vAt) / clockTick
		if math.Abs(keep) > clockKeepOff {
			keep = 0
		}
		a.srcA, a.outA, a.mapped = aAt, videoNow+int64(keep*clockTick), true
		parts = append(parts, fmt.Sprintf("%s ×%s, %+.2f s from the video", a.name, fmtK(a.k), keep))
	}
	if pr, pAt, _, _, ok := f.pcr.fit(from, w); ok {
		f.pcr.k = scaleFor(pr, rateLim)
		lead := float64(vAt-pAt) / clockTick
		if lead < 0 || lead > 2 {
			lead = clockPCRLead
		}
		f.pcr.srcA, f.pcr.outA, f.pcr.mapped = pAt, videoNow-int64(lead*clockTick), true
	} else {
		f.pcr.k, f.pcr.srcA, f.pcr.outA, f.pcr.mapped = f.video.k, f.pcr.ext, videoNow-int64(clockPCRLead*clockTick), true
	}
	f.logf("clock repair on (%s): %s", f.why, strings.Join(parts, "; "))
}

// rewrite returns a copy of p with its PTS/DTS and PCR mapped.
func (f *clockFix) rewrite(p []byte, id int, withPCR bool) []byte {
	var tr *clockTrack
	if id == f.ts.videoPID {
		tr = &f.video
	} else if a, ok := f.audio[id]; ok {
		tr = a
	}
	if tr == nil && !(withPCR && id == f.pcrPID) {
		return p
	}
	q := append([]byte(nil), p...)
	if withPCR && id == f.pcrPID && f.pcr.mapped {
		base, ext := readPCR(q)
		e := f.pcr.unwrap(base, false)
		t27 := float64(f.pcr.outA)*300 + (float64(e-f.pcr.srcA)*300+float64(ext))*f.pcr.k
		o := int64(math.Round(t27))
		writePCR(q, (o/300)&clockMask, o%300)
		if f.flagPCR {
			q[5] |= 0x80 // discontinuity_indicator
			f.flagPCR = false
		}
	}
	if tr != nil && tr.mapped && pusi(q) {
		pl := payload(q)
		if pts, dts, ok := clockTimes(pl); ok {
			writeTS(pl[9:14], tr.out(tr.unwrap(pts, false))&clockMask)
			if dts >= 0 {
				writeTS(pl[14:19], tr.out(tr.unwrap(dts, false))&clockMask)
			}
		}
	}
	return q
}

// scaleFor is the factor that brings a clock running at rate to real time,
// snapped to a ratio of standard rates; 1 when within the limit.
func scaleFor(rate, limit float64) float64 {
	if rate <= 0 || math.Abs(rate-1) <= limit {
		return 1
	}
	want := 1 / rate
	// whole-number rates first (25 → 50 is 0.5, not 24/47.95), then the NTSC ones
	for _, set := range [][]float64{clockRatios(false), clockRatios(true)} {
		best, bestD := want, 1.0
		for _, c := range set {
			if d := math.Abs(c-want) / want; d < bestD {
				best, bestD = c, d
			}
		}
		if bestD <= 0.03 {
			return best
		}
	}
	return math.Round(want*10000) / 10000
}

// clockRatios are the ratios between standard frame rates (and audio sample rates).
func clockRatios(ntsc bool) []float64 {
	rates := []float64{24, 25, 30, 48, 50, 60}
	out := []float64{44100.0 / 48000, 48000.0 / 44100, 32000.0 / 48000, 48000.0 / 32000}
	if ntsc {
		rates = append(rates, 24000.0/1001, 30000.0/1001, 60000.0/1001)
		out = out[:0]
	}
	for _, a := range rates {
		for _, b := range rates {
			out = append(out, a/b)
		}
	}
	return out
}

func fmtK(k float64) string {
	if k == 1 {
		return "1"
	}
	return fmt.Sprintf("%.4g", k)
}

// clockTimes returns the PTS and DTS (-1 when absent) of a PES starting in pl.
// The whole header up to them must be in this packet.
func clockTimes(pl []byte) (pts, dts int64, ok bool) {
	if len(pl) < 14 || pl[0] != 0 || pl[1] != 0 || pl[2] != 1 {
		return -1, -1, false
	}
	switch pl[3] {
	case 0xBC, 0xBE, 0xBF, 0xF0, 0xF1, 0xF2, 0xF8, 0xFF: // streams without the optional header
		return -1, -1, false
	}
	flags := pl[7] >> 6
	if flags&0x2 == 0 {
		return -1, -1, false
	}
	pts = readTS(pl[9:14])
	dts = -1
	if flags == 0x3 {
		if len(pl) < 19 {
			return -1, -1, false
		}
		dts = readTS(pl[14:19])
	}
	return pts, dts, true
}

// readPCR returns the PCR base (90 kHz) and extension (27 MHz remainder) of a packet that has one.
func readPCR(p []byte) (base, ext int64) {
	b := p[6:12]
	base = int64(b[0])<<25 | int64(b[1])<<17 | int64(b[2])<<9 | int64(b[3])<<1 | int64(b[4]>>7)
	ext = int64(b[4]&0x01)<<8 | int64(b[5])
	return base, ext
}

func writePCR(p []byte, base, ext int64) {
	b := p[6:12]
	b[0] = byte(base >> 25)
	b[1] = byte(base >> 17)
	b[2] = byte(base >> 9)
	b[3] = byte(base >> 1)
	b[4] = byte(base<<7)&0x80 | 0x7E | byte(ext>>8)&0x01
	b[5] = byte(ext)
}
