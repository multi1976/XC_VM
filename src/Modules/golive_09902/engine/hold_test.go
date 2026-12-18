package main

import (
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

// While the source is away the players get the last picture and silence, and
// what they get decodes: the held segment is a picture a second with AAC silence.
func TestThePictureIsHeldWhileTheSourceIsAway(t *testing.T) {
	ts := sampleTS(t)
	half := len(ts) / 2 / pktSize * pktSize
	var calls atomic.Int32
	var backAt atomic.Int64
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		n := calls.Add(1)
		switch {
		case n == 1:
			w.Header().Set("Content-Type", "video/mp2t")
			_, _ = w.Write(ts[:half])
			backAt.Store(time.Now().Add(13 * time.Second).UnixNano())
		case time.Now().UnixNano() < backAt.Load():
			w.WriteHeader(407) // the provider holds the line
		case n < 100 && backAt.Load() > 0:
			backAt.Store(-1)
			w.Header().Set("Content-Type", "video/mp2t")
			_, _ = w.Write(ts)
		default:
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	defer srv.Close()
	dir := t.TempDir()
	cfg := filepath.Join(dir, "c.json")
	_ = os.WriteFile(cfg, []byte(`{"source":"`+srv.URL+`/l.ts","reconnect_sec":20}`), 0600)
	_ = runInit("", cfg, dir+"/8_.m3u8", dir+"/8_%d.ts", 4, 0, 30, 3, "", "")

	pl, _ := os.ReadFile(dir + "/8_.m3u8")
	m := regexp.MustCompile(`#EXT-X-DISCONTINUITY\n#EXTINF:([0-9.]+),\n(8_\d+\.ts)`).FindSubmatch(pl) // the first after the drop: held
	if m == nil {
		t.Fatalf("no held segment after the drop:\n%s", pl)
	}
	held := filepath.Join(dir, string(m[2]))
	if _, err := exec.LookPath("ffprobe"); err != nil {
		t.Skip("ffprobe not installed")
	}
	out, err := exec.Command("ffmpeg", "-v", "error", "-i", held, "-af", "volumedetect", "-f", "null", "-").CombinedOutput()
	if err != nil || strings.TrimSpace(string(out)) != "" {
		t.Fatalf("the held segment does not decode cleanly: %v\n%s", err, out)
	}
	info, _ := exec.Command("ffprobe", "-v", "error", "-count_frames", "-show_entries", "stream=codec_type,nb_read_frames", "-of", "csv=p=0", held).Output()
	t.Logf("held %s s: %s", m[1], info)
	if !strings.Contains(string(info), "video,") || !strings.Contains(string(info), "audio,") {
		t.Fatalf("want picture and sound in the held segment: %s", info)
	}
	vol, _ := exec.Command("ffmpeg", "-i", held, "-af", "volumedetect", "-vn", "-f", "null", "-").CombinedOutput()
	if mv := regexp.MustCompile(`max_volume: (-?[0-9.]+|-inf) dB`).FindSubmatch(vol); mv == nil || !(string(mv[1]) == "-inf" || strings.HasPrefix(string(mv[1]), "-9")) {
		t.Fatalf("the held sound is not silence: %s", mv)
	}
}

func TestNoHeldPictureBeforeAKeyframe(t *testing.T) {
	h := newHoldFrame()
	if h.fill(time.Now()) != nil {
		t.Fatal("nothing seen, nothing to hold")
	}
}

// A source that sends in bursts (data, then a few seconds of nothing) is left
// to the player's buffer: after a short hold the next one waits longer, and
// the wait comes back down once the source is calm.
func TestASourceSendingInBurstsIsNotHeldEveryFewSeconds(t *testing.T) {
	seg := newSegmenter(4, func([]byte, float64, bool) error { return nil })
	clock := time.Unix(1000, 0)
	o := &output{seg: seg, prog: newProgress(""), now: func() time.Time { return clock }, stop: make(chan struct{}), after: holdAfter, hold: newHoldFrame()}
	ts := sampleTS(t)
	feed := func() {
		for i := 0; i+pktSize <= len(ts); i += pktSize {
			if err := o.write(ts[i : i+pktSize]); err != nil {
				t.Fatal(err)
			}
		}
	}
	feed()
	clock = clock.Add(3 * time.Second)
	o.holdTick()
	if o.hold.filling {
		t.Fatal("a 3 s gap is the player's buffer's, not a hold")
	}
	clock = clock.Add(6 * time.Second) // 9 s: held
	o.holdTick()
	if !o.hold.filling {
		t.Fatal("9 s without data: the picture is held")
	}
	clock = clock.Add(2 * time.Second)
	feed() // back after a short hold: a burst
	if o.after != 2*holdAfter {
		t.Fatalf("after a short hold the next waits twice as long, got %s", o.after)
	}
	clock = clock.Add(10 * time.Second)
	o.holdTick()
	if o.hold.filling {
		t.Fatal("10 s is under the longer wait")
	}
	o.after = holdMaxAfter
	o.holdEnd = clock
	clock = clock.Add(holdCalm + time.Minute)
	o.last = clock
	o.holdTick()
	if o.after != holdAfter {
		t.Fatalf("calm again: back to %s, got %s", holdAfter, o.after)
	}
}

// 0.8.3: one short hold is not "a source that sends in bursts": Source Health
// counts that line (three of them keep a source out), so it is written only
// when a short hold comes again within holdCalm of the last one.
func TestOnlyARepeatedShortHoldSaysTheSourceSendsInBursts(t *testing.T) {
	clock := time.Unix(1000, 0)
	o := &output{after: holdAfter}
	short := func() string {
		o.holdStart = clock
		o.held = 2
		clock = clock.Add(3 * time.Second)
		return o.holdOver(clock)
	}
	if l := short(); strings.Contains(l, "bursts") || !strings.Contains(l, "the next hold waits 16s") {
		t.Fatalf("first short hold: %q", l)
	}
	clock = clock.Add(5 * time.Minute)
	if l := short(); !strings.Contains(l, "it sends in bursts: the next hold waits 30s") {
		t.Fatalf("again within 10 min: %q", l)
	}
	// hours later, back at the normal wait: a lone short hold again
	o.after = holdAfter
	clock = clock.Add(3 * time.Hour)
	if l := short(); strings.Contains(l, "bursts") {
		t.Fatalf("a lone short hold hours later: %q", l)
	}
	// a long hold says nothing about bursts and keeps the wait
	o.holdStart = clock
	o.held = 40
	clock = clock.Add(45 * time.Second)
	if l := o.holdOver(clock); l != "source back after 40 s of held picture" || o.after != 2*holdAfter {
		t.Fatalf("long hold: %q, after %s", l, o.after)
	}
}

// 0.8.4: a hold that ends because golive moved to another source is not that
// source's short hold: no "bursts", no longer wait, and the new source starts
// with the normal wait and no short hold behind it (921, 18.12 16:00).
func TestAHoldEndedByASwitchSaysNothingAboutTheNewSource(t *testing.T) {
	seg := newSegmenter(4, func([]byte, float64, bool) error { return nil })
	clock := time.Unix(1000, 0)
	o := &output{seg: seg, prog: newProgress(""), now: func() time.Time { return clock }, stop: make(chan struct{}), after: holdAfter, hold: newHoldFrame()}
	ts := sampleTS(t)
	feed := func() {
		for i := 0; i+pktSize <= len(ts); i += pktSize {
			if err := o.write(ts[i : i+pktSize]); err != nil {
				t.Fatal(err)
			}
		}
	}
	feed()
	// a first short hold on the old source
	clock = clock.Add(9 * time.Second)
	o.holdTick()
	clock = clock.Add(2 * time.Second)
	feed()
	if o.after != 2*holdAfter || o.shortAt.IsZero() {
		t.Fatalf("first short hold: after %s, shortAt %v", o.after, o.shortAt)
	}
	// the old source goes: held, then golive switches and the new one answers
	clock = clock.Add(17 * time.Second)
	o.holdTick()
	if !o.hold.filling {
		t.Fatal("17 s without data: held")
	}
	o.newSource()
	clock = clock.Add(time.Second)
	feed()
	if o.after != holdAfter || !o.shortAt.IsZero() || o.switched {
		t.Fatalf("new source: after %s, shortAt %v, switched %v", o.after, o.shortAt, o.switched)
	}
	// a later short hold on the new source is its first, not "bursts"
	clock = clock.Add(9 * time.Second)
	o.holdTick()
	clock = clock.Add(2 * time.Second)
	o.holdStart = clock.Add(-2 * time.Second)
	o.held = 2
	if l := o.holdOver(clock); strings.Contains(l, "bursts") {
		t.Fatalf("first short hold on the new source: %q", l)
	}
}
