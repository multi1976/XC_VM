package main

import (
	"encoding/json"
	"os"
	"os/exec"
	"path/filepath"
	"testing"
	"time"
)

// playItemTS writes a prepared item: H.264 (B-frames) + AAC 48 kHz stereo, starting at 0.
func playItemTS(t *testing.T, dir, name, size, rate string, secs, audioSecs int) string {
	return playItemGOP(t, dir, name, size, rate, secs, audioSecs, "48")
}

func playItemGOP(t *testing.T, dir, name, size, rate string, secs, audioSecs int, gop string) string {
	t.Helper()
	if _, err := exec.LookPath("ffmpeg"); err != nil {
		t.Skip("ffmpeg not installed")
	}
	out := filepath.Join(dir, name)
	args := []string{"-v", "error", "-y",
		"-f", "lavfi", "-i", "testsrc=size=" + size + ":rate=" + rate + ":duration=" + itoa(secs),
		"-f", "lavfi", "-i", "sine=frequency=440:sample_rate=48000:duration=" + itoa(audioSecs),
		"-c:v", "libx264", "-preset", "veryfast", "-bf", "2", "-g", gop, "-sc_threshold", "0", "-pix_fmt", "yuv420p",
		"-c:a", "aac", "-ac", "2", "-ar", "48000",
		"-avoid_negative_ts", "make_zero", "-muxdelay", "0", "-muxpreload", "0", "-f", "mpegts", out}
	if b, err := exec.Command("ffmpeg", args...).CombinedOutput(); err != nil {
		t.Fatalf("ffmpeg: %v %s", err, b)
	}
	return out
}

func itoa(n int) string { return string(rune('0'+n/10%10)) + string(rune('0'+n%10)) }

type fakeClock struct{ t time.Time }

func (c *fakeClock) now() time.Time        { return c.t }
func (c *fakeClock) sleep(d time.Duration) { c.t = c.t.Add(d) }

type playCapture struct {
	data  []byte
	discs int
	segs  int
}

func newTestPlayer(cfg playoutConfig, c *playCapture, clk *fakeClock) *player {
	seg := newSegmenter(4, func(d []byte, _ float64, disc bool) error {
		c.data = append(c.data, d...)
		c.segs++
		if disc {
			c.discs++
		}
		return nil
	})
	seg.now = clk.now
	p := newPlayer(cfg, seg, newProgress(""), nil)
	p.now, p.sleep = clk.now, clk.sleep
	return p
}

// dtsByPID lists the DTS of every PES, per PID, in stream order.
func dtsByPID(ts []byte) map[int][]int64 {
	out := map[int][]int64{}
	scanPackets(ts, func(p []byte) {
		if !pusi(p) || pid(p) == 0 {
			return
		}
		if _, dts, ok := pesTimes(payload(p)); ok {
			out[pid(p)] = append(out[pid(p)], dts)
		}
	})
	return out
}

func TestPlayoutTimelineRunsOnAcrossItemsAndLoops(t *testing.T) {
	dir := t.TempDir()
	items := []playItem{
		{Path: playItemTS(t, dir, "a.ts", "320x180", "25", 8, 8)},
		{Path: playItemTS(t, dir, "b.ts", "384x160", "24000/1001", 8, 6)}, // audio ends 2 s early
		{Path: playItemTS(t, dir, "c.ts", "256x192", "24", 8, 8)},
	}
	clk := &fakeClock{t: time.Unix(1_800_000_000, 0)}
	c := &playCapture{}
	p := newTestPlayer(playoutConfig{Items: items}, c, clk)
	total, err := p.load()
	if err != nil {
		t.Fatal(err)
	}
	p.stop = func() bool { return p.at >= startTicks+2*total } // two loops
	if err := p.run(); err != nil {
		t.Fatal(err)
	}
	// a discontinuity before every item but the first: 6 items played, 5 marks
	// (the last item's first segment may still be open when the run stops)
	if c.discs < 4 {
		t.Fatalf("discontinuities = %d, want at least 4", c.discs)
	}
	for id, d := range dtsByPID(c.data) {
		for i := 1; i < len(d); i++ {
			step := ptsDelta(d[i-1], d[i])
			if step <= 0 {
				t.Fatalf("pid %d: DTS goes back at %d: %d -> %d", id, i, d[i-1], d[i])
			}
			// the only long gap: the 2 s of item b without audio (+ one frame)
			if step > 2*tick+tick/2 {
				t.Fatalf("pid %d: gap of %.2f s at %d", id, float64(step)/tick, i)
			}
		}
	}
	// the clock was followed: ~48 s of media, less the 4 s lead
	if el := clk.t.Sub(time.Unix(1_800_000_000, 0)).Seconds(); el < 40 || el > 50 {
		t.Fatalf("paced over %.1f s of clock, want about 44", el)
	}
	// what was written decodes without errors
	if _, err := exec.LookPath("ffmpeg"); err == nil {
		f := filepath.Join(dir, "out.ts")
		if err := os.WriteFile(f, c.data, 0644); err != nil {
			t.Fatal(err)
		}
		out, _ := exec.Command("ffmpeg", "-v", "error", "-i", f, "-f", "null", "-").CombinedOutput()
		if len(out) > 0 {
			t.Fatalf("decode errors: %s", out)
		}
	}
}

func TestPlayoutPositionFollowsTheClock(t *testing.T) {
	p := &player{
		cfg:   playoutConfig{Items: make([]playItem, 3), Epoch: 1_000_000},
		metas: []itemMeta{{Len: 100 * tick}, {Len: 50 * tick}, {Len: 30 * tick}},
		ok:    []bool{true, true, true},
	}
	at := func(sec int64) (int, float64) {
		p.now = func() time.Time { return time.Unix(1_000_000+sec, 0) }
		i, off := p.position(180 * tick)
		return i, float64(off) / tick
	}
	for _, c := range []struct {
		sec  int64
		item int
		off  float64
	}{{0, 0, 0}, {99, 0, 99}, {100, 1, 0}, {170, 2, 20}, {180, 0, 0}, {180*3 + 120, 1, 20}} {
		if i, off := at(c.sec); i != c.item || off != c.off {
			t.Fatalf("at %d s: item %d at %.0f s, want item %d at %.0f s", c.sec, i, off, c.item, c.off)
		}
	}
	// a skipped item is left out of the loop
	p.ok[1] = false
	if i, off := at(110); i != 2 || off != 10 {
		t.Fatalf("with item 2 skipped, at 110 s: item %d at %.0f s, want item 3 at 10 s", i+1, off)
	}
}

func TestPlayoutSeekLandsBeforeTheOffset(t *testing.T) {
	dir := t.TempDir()
	path := playItemTS(t, dir, "a.ts", "320x180", "25", 20, 20)
	m, err := measure(path)
	if err != nil {
		t.Fatal(err)
	}
	if got := float64(m.Len) / tick; got < 19.9 || got > 20.2 {
		t.Fatalf("length %.3f s, want about 20", got)
	}
	f, _ := os.Open(path)
	defer f.Close()
	off, err := seekOffset(f, m, 12*tick)
	if err != nil {
		t.Fatal(err)
	}
	buf, _ := readAt(f, off, seekBytes)
	var first int64 = -1
	scanPackets(buf, func(p []byte) {
		if first >= 0 || !pusi(p) || pid(p) == 0 {
			return
		}
		if _, dts, ok := pesTimes(payload(p)); ok {
			first = ptsDelta(m.Base, dts)
		}
	})
	if s := float64(first) / tick; s > 12 || s < 9 {
		t.Fatalf("seek to 12 s starts at %.2f s", s)
	}
	if off%pktSize != 0 {
		t.Fatalf("offset %d is not packet aligned", off)
	}
}

func TestPlayoutSkipsAMissingItemAndUsesTheCache(t *testing.T) {
	dir := t.TempDir()
	cache := filepath.Join(dir, "cache.json")
	items := []playItem{{Path: filepath.Join(dir, "gone.ts")}, {Path: playItemTS(t, dir, "a.ts", "320x180", "25", 4, 4)}}
	p := newPlayer(playoutConfig{Items: items, Cache: cache}, nil, nil, nil)
	if _, err := p.load(); err != nil {
		t.Fatal(err)
	}
	if p.ok[0] || !p.ok[1] {
		t.Fatalf("ok = %v, want [false true]", p.ok)
	}
	raw, err := os.ReadFile(cache)
	if err != nil {
		t.Fatal(err)
	}
	var c map[string]itemMeta
	if err := json.Unmarshal(raw, &c); err != nil || c[items[1].Path].Len == 0 {
		t.Fatalf("cache = %s", raw)
	}
	none := newPlayer(playoutConfig{Items: items[:1]}, nil, nil, nil)
	if _, err := none.load(); err == nil {
		t.Fatal("a list with nothing playable must fail")
	}
}

func TestTimestampAndPCRRewrite(t *testing.T) {
	b := []byte{0x31, 0, 1, 0, 1} // PTS prefix 0011
	for _, v := range []int64{0, 1, 90000, ptsMod - 1, 1<<32 + 12345} {
		writeTS(b, v)
		if got := readTS(b); got != v&(ptsMod-1) {
			t.Fatalf("roundtrip %d -> %d", v, got)
		}
		if b[0]&0xF0 != 0x30 || b[0]&1 != 1 || b[2]&1 != 1 || b[4]&1 != 1 {
			t.Fatalf("prefix or marker bits lost: % x", b)
		}
	}
	// a packet with a PCR of 1000 and the item at base 1000 placed at 5000 on the timeline
	p := make([]byte, pktSize)
	p[0], p[1], p[2], p[3] = 0x47, 0x01, 0x00, 0x20|0x07 // adaptation field only, CC 7
	p[4], p[5] = 7, 0x10
	pcr := int64(1000)
	p[6], p[7], p[8], p[9], p[10] = byte(pcr>>25), byte(pcr>>17), byte(pcr>>9), byte(pcr>>1), byte(pcr&1)<<7|0x7E
	r := rewriter{base: 1000, at: 5000, cc: map[int]byte{0x100: 3}}
	r.apply(p)
	got := int64(p[6])<<25 | int64(p[7])<<17 | int64(p[8])<<9 | int64(p[9])<<1 | int64(p[10]>>7)
	if got != 5000 || p[10]&0x7E != 0x7E {
		t.Fatalf("PCR %d (ext bits % x), want 5000", got, p[10])
	}
	if p[3]&0x0F != 3 {
		t.Fatalf("a packet without payload keeps the counter: got %d, want 3", p[3]&0x0F)
	}
}

func TestPlayoutSeekGoesBackToTheKeyframe(t *testing.T) {
	// one keyframe every 10 s: a start at 14 s must begin on the keyframe at 10 s,
	// not wait for the next one (which with a long GOP may be in the next item)
	dir := t.TempDir()
	path := playItemGOP(t, dir, "long.ts", "320x180", "25", 20, 20, "250")
	m, err := measure(path)
	if err != nil {
		t.Fatal(err)
	}
	if m.VType != stH264 {
		t.Fatalf("video type %#x, want H.264", m.VType)
	}
	f, _ := os.Open(path)
	defer f.Close()
	off, err := seekOffset(f, m, 14*tick)
	if err != nil {
		t.Fatal(err)
	}
	buf, _ := readAt(f, off, pktSize)
	if !pusi(buf) || !isKeyframe(buf, stH264) {
		t.Fatal("the seek does not land on a keyframe packet")
	}
	_, dts, _ := pesTimes(payload(buf))
	if s := float64(ptsDelta(m.Base, dts)) / tick; s < 9.8 || s > 10.2 {
		t.Fatalf("keyframe at %.2f s, want 10", s)
	}
}
