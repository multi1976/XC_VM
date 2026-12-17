package main

import (
	"encoding/json"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

// trickle sends the TS at about real time (a live source), 64 packets at a time.
func trickle(ts []byte) func(w http.ResponseWriter) {
	return func(w http.ResponseWriter) {
		w.Header().Set("Content-Type", "video/mp2t")
		for i := 0; i < len(ts); i += 64 * pktSize {
			if _, err := w.Write(ts[i:min(len(ts), i+64*pktSize)]); err != nil {
				return
			}
			w.(http.Flusher).Flush()
			time.Sleep(60 * time.Millisecond)
		}
	}
}

func TestThePanelSendsTheChannelBackToTheFirstSource(t *testing.T) {
	old := backPoll
	backPoll = 200 * time.Millisecond
	t.Cleanup(func() { backPoll = old })
	ts := sampleTS(t)
	a, aCalls := provider(t, status(http.StatusNotFound), trickle(ts), status(http.StatusNotFound))
	b, _ := provider(t, trickle(ts), status(http.StatusNotFound))
	dir := t.TempDir()
	st := filepath.Join(dir, "9.status.json")
	back := filepath.Join(dir, "9.back")
	cfg := writeConfig(t, dir, map[string]any{"source": a.URL + "/u/p/1", "reconnect_sec": 4, "status": st, "back": back,
		"failover": map[string]any{"sources": []candidate{{URL: a.URL + "/u/p/1", Label: "source 1"}, {URL: b.URL + "/u/p/2", Label: "source 2"}}, "label": "source 1", "switch_after": 2, "status": st}})

	done := make(chan error, 1)
	go func() { done <- runInit("", cfg, dir+"/9_.m3u8", dir+"/9_%d.ts", 4, 0, 20, 3, "", "") }()
	waitStatus := func(want string) statusDoc {
		t.Helper()
		for end := time.Now().Add(20 * time.Second); time.Now().Before(end); time.Sleep(100 * time.Millisecond) {
			if raw, err := os.ReadFile(st); err == nil {
				var d statusDoc
				if json.Unmarshal(raw, &d) == nil && d.Source == want {
					return d
				}
			}
		}
		t.Fatalf("never on %s", want)
		return statusDoc{}
	}
	waitStatus("source 2") // source 1 answered 404 at the start
	_ = os.WriteFile(back, []byte("source 1\n"), 0644)
	s := waitStatus("source 1")
	if s.Last == nil || s.Last.From != "source 2" || !strings.Contains(s.Last.Why, "back to source 1") || s.Switches != 2 {
		t.Fatalf("%+v %+v", s, s.Last)
	}
	if _, err := os.Stat(back); !os.IsNotExist(err) {
		t.Fatal("the request is read once and removed")
	}
	if aCalls.Load() < 2 {
		t.Fatalf("source 1 called %d times", aCalls.Load())
	}
	select {
	case <-done:
	case <-time.After(60 * time.Second):
		t.Fatal("the run did not end")
	}
	pl, _ := os.ReadFile(dir + "/9_.m3u8")
	checkContinuous(t, pl, 1) // the way back
}

func TestABackRequestForASourceNotInTheListIsIgnored(t *testing.T) {
	f := newFailover(&failoverConfig{Sources: []candidate{{URL: "http://x/1", Label: "source 1"}}}, "http://x/1")
	if _, err := f.switchTo(http.DefaultClient, fetchOpts{}, time.Second, "source 9", "test"); err == nil || !strings.Contains(err.Error(), "not in the failover list") {
		t.Fatal(err)
	}
	if _, err := f.switchTo(http.DefaultClient, fetchOpts{}, time.Second, "source 1", "test"); err == nil || !strings.Contains(err.Error(), "already on") {
		t.Fatal(err)
	}
	var bw *backWatch
	if bw.pending() != "" {
		t.Fatal("no watch, no request")
	}
}

// 0.8.2: the panel's list for a channel holds only the OTHER sources; a channel
// that started on source 1 and left it must still be able to go back to it.
func TestAChannelThatStartedOnSourceOneGoesBackToIt(t *testing.T) {
	old := backPoll
	backPoll = 200 * time.Millisecond
	t.Cleanup(func() { backPoll = old })
	ts := sampleTS(t)
	a, aCalls := provider(t, trickle(ts), status(http.StatusNotFound), trickle(ts), status(http.StatusNotFound))
	b, _ := provider(t, trickle(ts), status(http.StatusNotFound))
	dir := t.TempDir()
	st := filepath.Join(dir, "9.status.json")
	back := filepath.Join(dir, "9.back")
	cfg := writeConfig(t, dir, map[string]any{"source": a.URL + "/u/p/1", "reconnect_sec": 4, "status": st, "back": back,
		"failover": map[string]any{"sources": []candidate{{URL: b.URL + "/u/p/2", Label: "source 2"}}, "label": "source 1", "switch_after": 2, "status": st}})

	done := make(chan error, 1)
	go func() { done <- runInit("", cfg, dir+"/9_.m3u8", dir+"/9_%d.ts", 4, 0, 20, 3, "", "") }()
	var on2 statusDoc
	for end := time.Now().Add(30 * time.Second); time.Now().Before(end) && on2.Source != "source 2"; time.Sleep(100 * time.Millisecond) {
		if raw, err := os.ReadFile(st); err == nil {
			_ = json.Unmarshal(raw, &on2)
		}
	}
	if on2.Source != "source 2" {
		t.Fatal("never left source 1")
	}
	if strings.Join(on2.BackTo, ",") != "source 1,source 2" {
		t.Fatalf("back_to %v", on2.BackTo)
	}
	_ = os.WriteFile(back, []byte("source 1\n"), 0644)
	var s statusDoc
	for end := time.Now().Add(20 * time.Second); time.Now().Before(end) && s.Source != "source 1"; time.Sleep(100 * time.Millisecond) {
		if raw, err := os.ReadFile(st); err == nil {
			_ = json.Unmarshal(raw, &s)
		}
	}
	if s.Source != "source 1" || s.Last == nil || !strings.Contains(s.Last.Why, "back to source 1") {
		t.Fatalf("%+v %+v", s, s.Last)
	}
	if aCalls.Load() < 3 {
		t.Fatalf("source 1 called %d times", aCalls.Load())
	}
	select {
	case <-done:
	case <-time.After(60 * time.Second):
		t.Fatal("the run did not end")
	}
}

func TestAFailedBackRequestIsWrittenToTheStatus(t *testing.T) {
	dir := t.TempDir()
	st := filepath.Join(dir, "s.json")
	f := newFailover(&failoverConfig{Sources: []candidate{{URL: "http://x/2", Label: "source 2"}}, Label: "source 1", Status: st}, "http://x/1")
	f.now = func() time.Time { return time.Unix(1000, 0) }
	f.st.now = f.now
	_, err := f.switchTo(http.DefaultClient, fetchOpts{}, time.Second, "source 9", "test")
	f.backFailed("source 9", err)
	d := readStatus(t, st)
	if d.BackFailed == nil || d.BackFailed.To != "source 9" || d.BackFailed.At != 1000 || strings.Contains(d.BackFailed.Why, "http") {
		t.Fatalf("%+v", d.BackFailed)
	}
	if strings.Join(d.BackTo, ",") != "source 1,source 2" {
		t.Fatalf("%v", d.BackTo)
	}
}
