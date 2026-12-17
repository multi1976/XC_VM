package main

import (
	"bytes"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

// provider answers each request with the next of its answers, then keeps the last.
func provider(t *testing.T, answers ...func(w http.ResponseWriter)) (*httptest.Server, *atomic.Int32) {
	var calls atomic.Int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		n := int(calls.Add(1))
		answers[min(n, len(answers))-1](w)
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

func serve(ts []byte) func(w http.ResponseWriter) {
	return func(w http.ResponseWriter) {
		w.Header().Set("Content-Type", "video/mp2t")
		_, _ = w.Write(ts)
	}
}

func status(code int) func(w http.ResponseWriter) {
	return func(w http.ResponseWriter) { w.WriteHeader(code) }
}

func refusalPage(w http.ResponseWriter) {
	w.Header().Set("Content-Type", "text/html; charset=UTF-8")
	_, _ = w.Write([]byte("<html><body>Max connections reached</body></html>"))
}

type statusDoc struct {
	Source     string        `json:"source"`
	Switches   int           `json:"switches"`
	Switching  bool          `json:"switching"`
	Last       *switchRecord `json:"last"`
	BackTo     []string      `json:"back_to"`
	BackFailed *backRecord   `json:"back_failed"`
}

func readStatus(t *testing.T, path string) statusDoc {
	t.Helper()
	var d statusDoc
	b, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(b, &d); err != nil {
		t.Fatal(err)
	}
	return d
}

func writeConfig(t *testing.T, dir string, cfg map[string]any) string {
	t.Helper()
	b, _ := json.Marshal(cfg)
	p := filepath.Join(dir, "c.json")
	if err := os.WriteFile(p, b, 0600); err != nil {
		t.Fatal(err)
	}
	return p
}

// checkContinuous: the segment numbers go on without a gap, and there are want discontinuities.
func checkContinuous(t *testing.T, pl []byte, want int) {
	t.Helper()
	if got := bytes.Count(pl, []byte("#EXT-X-DISCONTINUITY\n")); got != want {
		t.Fatalf("want %d discontinuities, got %d:\n%s", want, got, pl)
	}
	names := regexp.MustCompile(`(?m)^9_(\d+)\.ts$`).FindAllSubmatch(pl, -1)
	for i := 1; i < len(names); i++ {
		a, _ := strconv.Atoi(string(names[i-1][1]))
		b, _ := strconv.Atoi(string(names[i][1]))
		if b != a+1 {
			t.Fatalf("numbering must go on across the switch:\n%s", pl)
		}
	}
}

// The source is lost and comes back with 404 (account or channel gone): golive
// switches to the next source at once, numbering and playlist go on, and the
// status file says where it is and why, without any URL.
func TestFailoverSwitchesToTheNextSourceAndTheChannelGoesOn(t *testing.T) {
	ts := sampleTS(t)
	half := len(ts) / 2 / pktSize * pktSize
	a, aCalls := provider(t, serve(ts[:half]), status(http.StatusNotFound))
	b, bCalls := provider(t, serve(ts), status(http.StatusNotFound))
	dir := t.TempDir()
	list := filepath.Join(dir, "9.sources.json")
	src, _ := json.Marshal(map[string]any{"sources": []candidate{{URL: a.URL + "/u/p/1", Label: "source 1"}, {URL: b.URL + "/u/p/1", Label: "source 2"}}})
	_ = os.WriteFile(list, src, 0644)
	st := filepath.Join(dir, "9.status.json")
	cfg := writeConfig(t, dir, map[string]any{"source": a.URL + "/u/p/1", "reconnect_sec": 6,
		"failover": map[string]any{"file": list, "switch_after": 4, "status": st}})

	start := time.Now()
	err := runInit("", cfg, dir+"/9_.m3u8", dir+"/9_%d.ts", 4, 0, 20, 3, "", "")
	if err == nil || !strings.Contains(err.Error(), "source gone") {
		t.Fatalf("want an exit once the second source is gone too, got %v", err)
	}
	if bCalls.Load() < 1 || aCalls.Load() < 2 {
		t.Fatalf("calls: first %d, second %d", aCalls.Load(), bCalls.Load())
	}
	pl, _ := os.ReadFile(dir + "/9_.m3u8")
	checkContinuous(t, pl, 1)
	if n := len(regexp.MustCompile(`(?m)^9_\d+\.ts$`).FindAll(pl, -1)); n < 6 {
		t.Fatalf("the second source's 20 s are missing:\n%s", pl)
	}
	s := readStatus(t, st)
	if s.Source != "source 2" || s.Switches != 1 || s.Last == nil || s.Last.From != "source 1" || s.Last.Why != "HTTP 404" {
		t.Fatalf("status: %+v %+v", s, s.Last)
	}
	raw, _ := os.ReadFile(st)
	if strings.Contains(string(raw), "127.0.0.1") || strings.Contains(string(raw), "/u/p/") {
		t.Fatalf("the status file names a URL: %s", raw)
	}
	// 404 is final: no reconnect window wasted on the first source (it is ~4 s of switch_after)
	if el := time.Since(start); el > 20*time.Second {
		t.Fatalf("took %s", el)
	}
}

// A provider's refusal page is not a source: switch at once, as for a 404.
func TestFailoverLeavesASourceThatAnswersWithAPage(t *testing.T) {
	ts := sampleTS(t)
	half := len(ts) / 2 / pktSize * pktSize
	a, _ := provider(t, serve(ts[:half]), refusalPage)
	b, _ := provider(t, serve(ts), status(http.StatusServiceUnavailable))
	dir := t.TempDir()
	st := filepath.Join(dir, "9.status.json")
	cfg := writeConfig(t, dir, map[string]any{"source": a.URL + "/l.ts", "reconnect_sec": 5,
		"failover": map[string]any{"sources": []candidate{{URL: a.URL + "/l.ts", Label: "A"}, {URL: b.URL + "/l.ts", Label: "B"}}, "switch_after": 30, "status": st}})

	start := time.Now()
	_ = runInit("", cfg, dir+"/9_.m3u8", dir+"/9_%d.ts", 4, 0, 20, 3, "", "")
	s := readStatus(t, st)
	if s.Source != "B" || s.Last == nil || s.Last.Why != "not MPEG-TS" {
		t.Fatalf("status: %+v %+v", s, s.Last)
	}
	if el := time.Since(start); el > 20*time.Second { // switch_after is 30 s: the page did not wait for it
		t.Fatalf("took %s", el)
	}
}

// The panel's source does not answer at all: golive starts on the next one.
func TestFailoverStartsOnTheNextSourceWhenTheFirstIsDown(t *testing.T) {
	ts := sampleTS(t)
	a, _ := provider(t, status(http.StatusForbidden))
	b, _ := provider(t, serve(ts), status(http.StatusNotFound))
	dir := t.TempDir()
	st := filepath.Join(dir, "9.status.json")
	cfg := writeConfig(t, dir, map[string]any{"source": a.URL + "/l.ts", "reconnect_sec": 3,
		"failover": map[string]any{"sources": []candidate{{URL: a.URL + "/l.ts", Label: "A"}, {URL: b.URL + "/l.ts", Label: "B"}}, "status": st}})

	_ = runInit("", cfg, dir+"/9_.m3u8", dir+"/9_%d.ts", 4, 0, 20, 3, "", "")
	pl, _ := os.ReadFile(dir + "/9_.m3u8")
	if n := len(regexp.MustCompile(`(?m)^9_\d+\.ts$`).FindAll(pl, -1)); n < 4 {
		t.Fatalf("B was not played:\n%s", pl)
	}
	if s := readStatus(t, st); s.Source != "B" || s.Last.Why != "HTTP 403" {
		t.Fatalf("status: %+v", s)
	}
}

// Every source fails one after the other: after max_switches golive stops
// switching (something is wrong with all of them) and leaves it to the panel.
func TestFailoverStopsSwitchingWhenEverySourceFails(t *testing.T) {
	ts := sampleTS(t)
	short := ts[:len(ts)/4/pktSize*pktSize]
	var cands []candidate
	for i := 0; i < 4; i++ {
		s, _ := provider(t, serve(short), status(http.StatusNotFound))
		cands = append(cands, candidate{URL: s.URL + "/l.ts", Label: "S" + strconv.Itoa(i+1)})
	}
	dir := t.TempDir()
	st := filepath.Join(dir, "9.status.json")
	cfg := writeConfig(t, dir, map[string]any{"source": cands[0].URL, "reconnect_sec": 3,
		"failover": map[string]any{"sources": cands, "max_switches": 2, "status": st}})

	err := runInit("", cfg, dir+"/9_.m3u8", dir+"/9_%d.ts", 2, 0, 30, 3, "", "")
	if err == nil {
		t.Fatal("want an exit")
	}
	s := readStatus(t, st)
	if s.Switches != 2 || s.Source != "S3" {
		t.Fatalf("want two switches, then none: %+v", s)
	}
	pl, _ := os.ReadFile(dir + "/9_.m3u8")
	checkContinuous(t, pl, 2)
}

// Without failover in the config nothing changes: the same source is reconnected
// for the whole window, then golive exits (TestReconnectAfterDrop covers the rest).
func TestNoFailoverWithoutOtherSources(t *testing.T) {
	if newFailover(nil, "http://x") != nil || newFailover(&failoverConfig{}, "http://x") != nil {
		t.Fatal("no list, no failover")
	}
	f := newFailover(&failoverConfig{Sources: []candidate{{URL: "http://x", Label: "first"}}}, "http://x")
	if f == nil || f.current.Label != "first" || f.switchAfter() != 10*time.Second {
		t.Fatalf("%+v", f)
	}
	if !hardFailure(retryable{httpStatus{410}}) || hardFailure(retryable{httpStatus{503}}) || !hardFailure(retryable{notTS{"page"}}) {
		t.Fatal("hard failures: 401/403/404/407/410 and pages only")
	}
	if !hardFailure(retryable{httpStatus{407}}) {
		t.Fatal("407 (the provider holds the line after closing it) switches at once")
	}
}
