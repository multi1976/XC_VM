package main

// The status file (TMP_PATH golive/<id>.status.json): what the engine tells the
// panel about its source. The panel's cron reads it every minute: a switch goes
// to the stream log and the panel's current source follows it (0.5), a loop
// goes to the stream log and to Overview (0.7.1). Labels only ("source 2"),
// never a URL: the URLs carry the provider's account.

import (
	"encoding/json"
	"os"
	"path/filepath"
	"time"
)

// loopRecord: the last loop found on a source. Open while Ended is 0.
type loopRecord struct {
	Since      int64  `json:"since"`
	Source     string `json:"source"`
	Msg        string `json:"msg"`
	SwitchedTo string `json:"switched_to,omitempty"` // golive left the source for this one
	Ended      int64  `json:"ended,omitempty"`
}

type statusDocument struct {
	Source    string        `json:"source"`
	Switches  int           `json:"switches"`
	Switching bool          `json:"switching"`
	Updated   int64         `json:"updated"`
	Last      *switchRecord `json:"last,omitempty"`
	Loop      *loopRecord   `json:"loop,omitempty"`
	// 0.8.2: the labels a back request may name, and the last one that failed
	BackTo     []string    `json:"back_to,omitempty"`
	BackFailed *backRecord `json:"back_failed,omitempty"`
}

type backRecord struct {
	At  int64  `json:"at"`
	To  string `json:"to"`
	Why string `json:"why"`
}

type engineStatus struct {
	path string
	now  func() time.Time
	doc  statusDocument
}

// newEngineStatus is nil when there is no file to write: every method is a no-op then.
func newEngineStatus(path, source string) *engineStatus {
	if path == "" {
		return nil
	}
	if source == "" {
		source = "the panel's source"
	}
	s := &engineStatus{path: path, now: time.Now}
	s.doc.Source = source
	return s
}

func (s *engineStatus) source() string {
	if s == nil {
		return ""
	}
	return s.doc.Source
}

// setSource: the failover's state (current source, switches, last switch).
func (s *engineStatus) setSource(label string, switches int, switching bool, last *switchRecord) {
	if s == nil {
		return
	}
	s.doc.Source, s.doc.Switches, s.doc.Switching, s.doc.Last = label, switches, switching, last
	s.write()
}

// setBackTo: the labels the engine can go back to (written with the next write).
func (s *engineStatus) setBackTo(labels []string) {
	if s == nil {
		return
	}
	s.doc.BackTo = labels
}

// backFailed: the panel asked for a source and the engine could not go there.
func (s *engineStatus) backFailed(to, why string) {
	if s == nil {
		return
	}
	s.doc.BackFailed = &backRecord{At: s.now().Unix(), To: to, Why: why}
	s.write()
}

// loopStart: the current source was found looping. Found again on the same
// source (after a reconnect) it is the same loop: its start is kept.
func (s *engineStatus) loopStart(msg string) {
	if s == nil {
		return
	}
	if l := s.doc.Loop; l != nil && l.Ended == 0 && l.Source == s.doc.Source {
		l.Msg = msg
	} else {
		s.doc.Loop = &loopRecord{Since: s.now().Unix(), Source: s.doc.Source, Msg: msg}
	}
	s.write()
}

// loopEnd: the looping source sends new pictures again, or golive left it for `to`.
func (s *engineStatus) loopEnd(to string) {
	if s == nil || s.doc.Loop == nil || s.doc.Loop.Ended != 0 {
		return
	}
	s.doc.Loop.Ended = s.now().Unix()
	s.doc.Loop.SwitchedTo = to
	s.write()
}

func (s *engineStatus) write() {
	if s == nil {
		return
	}
	s.doc.Updated = s.now().Unix()
	b, _ := json.Marshal(s.doc)
	tmp := filepath.Join(filepath.Dir(s.path), "."+filepath.Base(s.path)+".tmp")
	if os.WriteFile(tmp, b, 0644) == nil {
		_ = os.Rename(tmp, s.path)
	}
}
