package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func TestTheStatusKeepsTheLoopOfASource(t *testing.T) {
	path := filepath.Join(t.TempDir(), "9.status.json")
	clock := time.Unix(1000, 0)
	s := newEngineStatus(path, "source 1")
	s.now = func() time.Time { return clock }

	s.loopStart("8 of 9 keyframes repeat in 60 s")
	clock = clock.Add(30 * time.Second)
	s.loopStart("9 of 9 keyframes repeat in 60 s") // found again after a reconnect: the same loop
	if l := s.doc.Loop; l == nil || l.Since != 1000 || l.Source != "source 1" || l.Ended != 0 || !strings.HasPrefix(l.Msg, "9 of 9") {
		t.Fatalf("%+v", s.doc.Loop)
	}
	clock = clock.Add(30 * time.Second)
	s.loopEnd("source 3") // golive left it
	s.setSource("source 3", 1, true, &switchRecord{At: 1060, From: "source 1", To: "source 3", Why: "source looping"})
	if l := s.doc.Loop; l.Ended != 1060 || l.SwitchedTo != "source 3" {
		t.Fatalf("%+v", l)
	}
	s.loopEnd("") // already over: unchanged
	if s.doc.Loop.SwitchedTo != "source 3" {
		t.Fatal("a closed loop was changed")
	}
	clock = clock.Add(time.Hour)
	s.loopStart("6 of 7 keyframes repeat in 60 s") // a new loop, on the new source
	if l := s.doc.Loop; l.Since != 4660 || l.Source != "source 3" || l.Ended != 0 {
		t.Fatalf("%+v", l)
	}
	raw, _ := os.ReadFile(path)
	if !strings.Contains(string(raw), `"loop":{"since":4660,"source":"source 3"`) {
		t.Fatalf("file: %s", raw)
	}
}

func TestTheStatusOfAChannelWithoutFailover(t *testing.T) {
	var s *engineStatus // no status file: every call is a no-op
	s.loopStart("x")
	s.loopEnd("")
	s.setSource("a", 0, false, nil)
	if newEngineStatus("", "source 1") != nil {
		t.Fatal("no path, no status")
	}

	ts := sampleTS(t)
	a, _ := provider(t, serve(ts), status(404))
	dir := t.TempDir()
	st := filepath.Join(dir, "9.status.json")
	cfg := writeConfig(t, dir, map[string]any{"source": a.URL + "/u/p/1", "reconnect_sec": 0, "status": st, "label": "source 2"})
	_ = runInit("", cfg, dir+"/9_.m3u8", dir+"/9_%d.ts", 4, 0, 6, 3, "", "")
	raw, err := os.ReadFile(st)
	if err != nil || !strings.Contains(string(raw), `"source":"source 2"`) || strings.Contains(string(raw), "127.0.0.1") {
		t.Fatalf("%s %v", raw, err)
	}
}
