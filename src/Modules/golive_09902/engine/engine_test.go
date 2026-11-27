package main

import (
	"bytes"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"testing"
	"time"
)

// sampleTS makes a 20 s H.264/AAC MPEG-TS with a keyframe every 2 s (ffmpeg needed).
func sampleTS(t *testing.T, extra ...string) []byte {
	t.Helper()
	if _, err := exec.LookPath("ffmpeg"); err != nil {
		t.Skip("ffmpeg not installed")
	}
	out := filepath.Join(t.TempDir(), "in.ts")
	args := []string{"-v", "error", "-f", "lavfi", "-i", "testsrc=size=320x180:rate=25", "-f", "lavfi", "-i", "sine=frequency=440",
		"-t", "20", "-c:v", "libx264", "-preset", "ultrafast", "-g", "50", "-keyint_min", "50", "-sc_threshold", "0",
		"-c:a", "aac", "-b:a", "64k"}
	args = append(args, extra...)
	args = append(args, "-f", "mpegts", out)
	if b, err := exec.Command("ffmpeg", args...).CombinedOutput(); err != nil {
		t.Fatalf("ffmpeg: %v %s", err, b)
	}
	b, err := os.ReadFile(out)
	if err != nil {
		t.Fatal(err)
	}
	return b
}

type capture struct {
	segs [][]byte
	durs []float64
}

func segment(t *testing.T, ts []byte, segTime float64) *capture {
	c := &capture{}
	s := newSegmenter(segTime, func(d []byte, dur float64) error {
		c.segs = append(c.segs, d)
		c.durs = append(c.durs, dur)
		return nil
	})
	for i := 0; i+pktSize <= len(ts); i += pktSize {
		if err := s.push(ts[i : i+pktSize]); err != nil {
			t.Fatal(err)
		}
	}
	return c
}

func TestSegmentsStartWithPSIAndKeyframe(t *testing.T) {
	ts := sampleTS(t)
	c := segment(t, ts, 4)
	if len(c.segs) < 4 {
		t.Fatalf("want at least 4 segments of 4 s from 20 s, got %d", len(c.segs))
	}
	for i, seg := range c.segs {
		if len(seg)%pktSize != 0 {
			t.Fatalf("segment %d not packet aligned", i)
		}
		if pid(seg[0:]) != 0 {
			t.Fatalf("segment %d does not start with the PAT", i)
		}
		var st tsState
		st.observe(seg[0:pktSize])
		if pid(seg[pktSize:]) != st.pmtPID {
			t.Fatalf("segment %d: second packet is not the PMT", i)
		}
		st.observe(seg[pktSize : 2*pktSize])
		// first video PES of the segment is a keyframe
		for o := 2 * pktSize; o < len(seg); o += pktSize {
			p := seg[o : o+pktSize]
			if pid(p) == st.videoPID && pusi(p) {
				if !isKeyframe(p, st.videoType) {
					t.Fatalf("segment %d: first video frame is not a keyframe", i)
				}
				break
			}
		}
	}
	for i, d := range c.durs {
		if d < 3.9 || d > 4.1 {
			t.Errorf("segment %d lasts %.3f s, want 4 (keyframes every 2 s)", i, d)
		}
	}
}

func TestSegmentWaitsForKeyframeLongerThanTarget(t *testing.T) {
	ts := sampleTS(t) // keyframes every 2 s
	c := segment(t, ts, 3)
	for i, d := range c.durs {
		if d < 3.9 || d > 4.1 {
			t.Errorf("segment %d lasts %.3f s, want 4 (next keyframe after 3 s)", i, d)
		}
	}
}

func TestAudioOnlySourceIsSegmented(t *testing.T) {
	if _, err := exec.LookPath("ffmpeg"); err != nil {
		t.Skip("ffmpeg not installed")
	}
	out := filepath.Join(t.TempDir(), "a.ts")
	if b, err := exec.Command("ffmpeg", "-v", "error", "-f", "lavfi", "-i", "sine=frequency=440", "-t", "20", "-c:a", "aac", "-f", "mpegts", out).CombinedOutput(); err != nil {
		t.Fatalf("ffmpeg: %v %s", err, b)
	}
	ts, _ := os.ReadFile(out)
	clock := time.Unix(0, 0)
	c := &capture{}
	s := newSegmenter(4, func(d []byte, dur float64) error {
		c.segs = append(c.segs, d)
		c.durs = append(c.durs, dur)
		return nil
	})
	s.now = func() time.Time { clock = clock.Add(time.Millisecond); return clock }
	for i := 0; i+pktSize <= len(ts); i += pktSize {
		_ = s.push(ts[i : i+pktSize])
	}
	if len(c.segs) < 3 {
		t.Fatalf("audio-only: got %d segments", len(c.segs))
	}
}

func TestPTSWrap(t *testing.T) {
	if d := ptsDelta(1<<33-90000, 90000); d != 180000 {
		t.Fatalf("wrap: got %d", d)
	}
	if d := ptsDelta(90000, 0); d != -90000 {
		t.Fatalf("backwards: got %d", d)
	}
}

func TestPlaylistAndRetention(t *testing.T) {
	dir := t.TempDir()
	w := &hlsWriter{dir: dir, playlist: "7_.m3u8", pattern: "7_%d.ts", listSize: 3, keep: 2}
	for i := 0; i < 8; i++ {
		if err := w.write([]byte{0x47}, 4.0); err != nil {
			t.Fatal(err)
		}
	}
	pl, _ := os.ReadFile(filepath.Join(dir, "7_.m3u8"))
	want := "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:4\n#EXT-X-MEDIA-SEQUENCE:5\n" +
		"#EXTINF:4.000000,\n7_5.ts\n#EXTINF:4.000000,\n7_6.ts\n#EXTINF:4.000000,\n7_7.ts\n"
	if string(pl) != want {
		t.Fatalf("playlist:\n%s", pl)
	}
	files, _ := filepath.Glob(filepath.Join(dir, "7_*.ts"))
	if len(files) != 5 { // 3 listed + 2 kept
		t.Fatalf("want 5 segments on disk, got %v", files)
	}
	if left, _ := filepath.Glob(filepath.Join(dir, "*.tmp")); len(left) != 0 {
		t.Fatalf("temp files left: %v", left)
	}
}

// End to end: the engine reads a TS over HTTP and produces disk HLS, then exits when the source closes.
func TestRunFromHTTP(t *testing.T) {
	ts := sampleTS(t)
	var gotUA, gotCookie, gotX string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotUA, gotCookie, gotX = r.UserAgent(), r.Header.Get("Cookie"), r.Header.Get("X-Token")
		w.Header().Set("Content-Type", "video/mp2t")
		_, _ = w.Write(ts)
	}))
	defer srv.Close()
	dir := t.TempDir()
	cfg := filepath.Join(dir, "cfg.json")
	_ = os.WriteFile(cfg, []byte(`{"fetch":{"user_agent":"UA-1","cookie":"a=b","headers":"X-Token: t1\r\nAccept: */*\r\n"}}`), 0600)
	prog := filepath.Join(dir, "9_.progress")
	err := run(srv.URL+"/live/u/p/9.ts", cfg, dir+"/9_.m3u8", dir+"/9_%d.ts", 4, 6, 3, prog, "")
	if err == nil || !strings.Contains(err.Error(), "closed the connection") {
		t.Fatalf("want an exit on source close, got %v", err)
	}
	if gotUA != "UA-1" || gotCookie != "a=b" || gotX != "t1" {
		t.Fatalf("fetch options not sent: ua=%q cookie=%q x=%q", gotUA, gotCookie, gotX)
	}
	pl, err := os.ReadFile(dir + "/9_.m3u8")
	if err != nil {
		t.Fatal(err)
	}
	if !bytes.Contains(pl, []byte("#EXT-X-MEDIA-SEQUENCE:0")) || !bytes.Contains(pl, []byte("9_0.ts")) {
		t.Fatalf("numbering must start at 0:\n%s", pl)
	}
	// every listed segment exists and ffprobe reads it
	for _, m := range regexp.MustCompile(`(?m)^9_\d+\.ts$`).FindAllString(string(pl), -1) {
		f := filepath.Join(dir, m)
		if _, err := os.Stat(f); err != nil {
			t.Fatalf("listed segment missing: %s", m)
		}
		if _, err := exec.LookPath("ffprobe"); err == nil {
			out, err := exec.Command("ffprobe", "-v", "error", "-show_entries", "stream=codec_name", "-of", "csv=p=0", f).Output()
			if err != nil || !strings.Contains(string(out), "h264") || !strings.Contains(string(out), "aac") {
				t.Fatalf("ffprobe %s: %v %s", m, err, out)
			}
		}
	}
}

func TestRejectsHLSAndHTTPErrors(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if strings.HasSuffix(r.URL.Path, ".m3u8") {
			w.Header().Set("Content-Type", "application/vnd.apple.mpegurl")
			_, _ = w.Write([]byte("#EXTM3U\n"))
			return
		}
		w.WriteHeader(http.StatusForbidden)
	}))
	defer srv.Close()
	dir := t.TempDir()
	if err := run(srv.URL+"/x.m3u8", "", dir+"/1_.m3u8", dir+"/1_%d.ts", 4, 6, 3, "", ""); err == nil || !strings.Contains(err.Error(), "HLS playlist") {
		t.Fatalf("HLS source: %v", err)
	}
	if err := run(srv.URL+"/x.ts", "", dir+"/1_.m3u8", dir+"/1_%d.ts", 4, 6, 3, "", ""); err == nil || !strings.Contains(err.Error(), "HTTP 403") {
		t.Fatalf("403 source: %v", err)
	}
}

func TestStallEndsTheRun(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "video/mp2t")
		w.(http.Flusher).Flush()
		<-r.Context().Done()
	}))
	defer srv.Close()
	dir := t.TempDir()
	cfg := filepath.Join(dir, "c.json")
	_ = os.WriteFile(cfg, []byte(`{"read_timeout":1}`), 0600)
	start := time.Now()
	err := run(srv.URL+"/x.ts", cfg, dir+"/1_.m3u8", dir+"/1_%d.ts", 4, 6, 3, "", "")
	if err == nil || !strings.Contains(err.Error(), "no data") || time.Since(start) > 5*time.Second {
		t.Fatalf("stall: %v after %s", err, time.Since(start))
	}
}

func TestFirstSegmentsAreShortLikeHLSInitTime(t *testing.T) {
	ts := sampleTS(t) // keyframes every 2 s, 20 s
	c := &capture{}
	s := newSegmenter(6, func(d []byte, dur float64) error {
		c.segs = append(c.segs, d)
		c.durs = append(c.durs, dur)
		return nil
	})
	s.initTime, s.initCount = 2, 3
	for i := 0; i+pktSize <= len(ts); i += pktSize {
		if err := s.push(ts[i : i+pktSize]); err != nil {
			t.Fatal(err)
		}
	}
	if len(c.durs) < 4 {
		t.Fatalf("got %d segments", len(c.durs))
	}
	for i, d := range c.durs {
		want := 6.0
		if i < 3 {
			want = 2.0
		}
		if d < want-0.1 || d > want+0.1 {
			t.Errorf("segment %d lasts %.2f s, want %.0f", i, d, want)
		}
	}
}

func TestProgressReportsFpsAndRealSpeed(t *testing.T) {
	ts := sampleTS(t, "-bf", "2") // B-frames: PTS out of order
	s := newSegmenter(4, func([]byte, float64) error { return nil })
	for i := 0; i+pktSize <= len(ts); i += pktSize {
		_ = s.push(ts[i : i+pktSize])
	}
	if s.frames < 495 || s.frames > 500 { // 20 s at 25 fps
		t.Fatalf("frames = %d, want ~500", s.frames)
	}
	if sec := float64(s.mediaUs) / 1e6; sec < 19.7 || sec > 20.1 {
		t.Fatalf("media time = %.2f s, want ~20 (B-frames must not inflate it)", sec)
	}
	dir := t.TempDir()
	p := newProgress(filepath.Join(dir, "p"))
	p.last = time.Now().Add(-2 * time.Second)
	for i := 0; i < 256; i++ {
		p.add(pktSize, 50*int64(i+1)/256, 2_000_000*int64(i+1)/256)
	}
	b, _ := os.ReadFile(filepath.Join(dir, "p"))
	if !regexp.MustCompile(`(?m)^fps=2[45]\.\d+$`).Match(b) || !regexp.MustCompile(`(?m)^speed=(0\.9\d*|1(\.0\d*)?)x$`).Match(b) {
		t.Fatalf("progress block:\n%s", b)
	}
}

func TestSourceFromConfig(t *testing.T) {
	ts := sampleTS(t)
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "video/mp2t")
		_, _ = w.Write(ts)
	}))
	defer srv.Close()
	dir := t.TempDir()
	cfg := filepath.Join(dir, "c.json")
	_ = os.WriteFile(cfg, []byte(`{"source":"`+srv.URL+`/live.ts"}`), 0600)
	err := runInit("", cfg, dir+"/3_.m3u8", dir+"/3_%d.ts", 6, 2, 6, 3, "", "")
	if err == nil || !strings.Contains(err.Error(), "closed the connection") {
		t.Fatalf("want the source read from the config file, got %v", err)
	}
	pl, _ := os.ReadFile(dir + "/3_.m3u8")
	if !bytes.Contains(pl, []byte("#EXTINF:2.000000,\n3_1.ts")) {
		t.Fatalf("first segment should be 2 s:\n%s", pl)
	}
	if err := runInit("", "", dir+"/3_.m3u8", dir+"/3_%d.ts", 6, 2, 6, 3, "", ""); err == nil || !strings.Contains(err.Error(), "no source") {
		t.Fatalf("missing source: %v", err)
	}
}
