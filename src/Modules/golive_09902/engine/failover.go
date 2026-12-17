package main

// Failover inside the process: when the source is lost and a short reconnect
// does not bring it back, golive goes on with the next source of the channel
// instead of exiting. The HLS numbering goes on and the playlist marks a
// discontinuity, exactly as after a reconnect, so players stay on the channel.
//
// Which sources, in which order, is decided outside (the driver writes them
// from Source Health: best score first, same profile first, dead ones left
// out); golive only walks the list. It never holds two connections: the lost
// source is closed before the next is tried.

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"time"
)

// candidate is one source golive may switch to. The URL carries credentials:
// it is never logged nor written to the status file; the label is.
type candidate struct {
	URL   string `json:"url"`
	Label string `json:"label"`
}

type failoverConfig struct {
	File        string      `json:"file"`         // JSON {"sources": [...]}, re-read before every switch
	Sources     []candidate `json:"sources"`      // used when there is no file, or it cannot be read
	Label       string      `json:"label"`        // the label of the source golive starts with
	SwitchAfter int         `json:"switch_after"` // seconds a lost source is reconnected before switching (10)
	RetryAfter  int         `json:"retry_after"`  // seconds a source that failed is not tried again (600)
	MaxSwitches int         `json:"max_switches"` // switches within flap_window before golive stops switching (3)
	FlapWindow  int         `json:"flap_window"`  // seconds (900)
	Status      string      `json:"status"`       // status file: current source and last switch
}

type failover struct {
	cfg      failoverConfig
	list     []candidate
	failed   map[string]time.Time
	switches []time.Time
	off      bool
	current  candidate
	start    candidate // the source golive started with: never in the list, but the way back can lead to it
	count    int
	now      func() time.Time
	last     *switchRecord
	st       *engineStatus
}

type switchRecord struct {
	At   int64  `json:"at"`
	From string `json:"from"`
	To   string `json:"to"`
	Why  string `json:"why"`
}

// newFailover is nil when the config names no other source to go to.
func newFailover(c *failoverConfig, source string) *failover {
	if c == nil || (c.File == "" && len(c.Sources) == 0) {
		return nil
	}
	cfg := *c
	if cfg.SwitchAfter <= 0 {
		cfg.SwitchAfter = 10
	}
	if cfg.RetryAfter <= 0 {
		cfg.RetryAfter = 600
	}
	if cfg.MaxSwitches <= 0 {
		cfg.MaxSwitches = 3
	}
	if cfg.FlapWindow <= 0 {
		cfg.FlapWindow = 900
	}
	f := &failover{cfg: cfg, list: cfg.Sources, failed: map[string]time.Time{}, now: time.Now}
	f.reload()
	f.current = candidate{URL: source, Label: cfg.Label}
	for _, c := range f.list {
		if c.URL == source && c.Label != "" {
			f.current.Label = c.Label
		}
	}
	if f.current.Label == "" {
		f.current.Label = "the panel's source"
	}
	f.start = f.current
	f.st = newEngineStatus(cfg.Status, f.current.Label)
	f.writeStatus()
	return f
}

func (f *failover) active() bool { return f != nil && !f.off }

// canSwitch reports whether next() has a source to try: another one in the
// list that has not failed lately, and switching not stopped for flapping.
func (f *failover) canSwitch() bool {
	if !f.active() {
		return false
	}
	now := f.now()
	recent := 0
	for _, t := range f.switches {
		if now.Sub(t) < time.Duration(f.cfg.FlapWindow)*time.Second {
			recent++
		}
	}
	if recent >= f.cfg.MaxSwitches {
		return false
	}
	f.reload()
	for _, c := range f.list {
		if c.URL == "" || c.URL == f.current.URL {
			continue
		}
		if at, ok := f.failed[c.URL]; ok && now.Sub(at) < time.Duration(f.cfg.RetryAfter)*time.Second {
			continue
		}
		return true
	}
	return false
}

func (f *failover) switchAfter() time.Duration { return time.Duration(f.cfg.SwitchAfter) * time.Second }

// reload re-reads the list from the file; a file that cannot be read keeps the list as it was.
func (f *failover) reload() {
	if f.cfg.File == "" {
		return
	}
	raw, err := os.ReadFile(f.cfg.File)
	if err != nil {
		return
	}
	var doc struct {
		Sources []candidate `json:"sources"`
	}
	if json.Unmarshal(raw, &doc) == nil {
		f.list = doc.Sources
	}
}

// next leaves the lost source and connects to the first source of the list
// that is not it and has not failed lately, until the deadline. It returns the
// open body, or an error when no source answered (golive then exits as before).
func (f *failover) next(client *http.Client, opts fetchOpts, wait time.Duration, deadline time.Time, why error) (io.ReadCloser, error) {
	now := f.now()
	f.failed[f.current.URL] = now
	// More than max_switches in flap_window: something is wrong with every source.
	// Stop switching and leave the channel to the panel, as before failover.
	recent := f.switches[:0]
	for _, t := range f.switches {
		if now.Sub(t) < time.Duration(f.cfg.FlapWindow)*time.Second {
			recent = append(recent, t)
		}
	}
	f.switches = recent
	if len(f.switches) >= f.cfg.MaxSwitches {
		f.off = true
		logf("flapping: %d source switches within %s; no more switching, the panel takes over", len(f.switches), time.Duration(f.cfg.FlapWindow)*time.Second)
		return nil, errors.New("too many source switches")
	}
	f.reload()
	tried := 0
	var last error
	for _, c := range f.list {
		if c.URL == "" || c.URL == f.current.URL {
			continue
		}
		if at, ok := f.failed[c.URL]; ok && now.Sub(at) < time.Duration(f.cfg.RetryAfter)*time.Second {
			continue
		}
		left := time.Until(deadline)
		if left <= time.Second {
			break
		}
		tried++
		body, _, err := connect(client, c.URL, opts, min(wait, left))
		if err != nil {
			f.failed[c.URL] = f.now()
			last = err
			logf("switch to %s failed: %v", label(c), err)
			continue
		}
		from := f.current.Label
		f.current = candidate{URL: c.URL, Label: label(c)}
		f.count++
		f.switches = append(f.switches, f.now())
		f.last = &switchRecord{At: f.now().Unix(), From: from, To: f.current.Label, Why: shortReason(why)}
		logf("switched from %s to %s (%s)", from, f.current.Label, shortReason(why))
		f.writeStatus()
		var l looping
		if errors.As(why, &l) {
			f.st.loopEnd(f.current.Label)
		}
		return body, nil
	}
	if tried == 0 {
		return nil, errors.New("no other source to switch to")
	}
	return nil, fmt.Errorf("no other source answered (%d tried): %w", tried, last)
}

func label(c candidate) string {
	if c.Label != "" {
		return c.Label
	}
	return "another source"
}

// shortReason: what made golive leave a source, without anything from its URL.
func shortReason(err error) string {
	if err == nil {
		return "lost"
	}
	var h httpStatus
	if errors.As(err, &h) {
		return fmt.Sprintf("HTTP %d", h.code)
	}
	var n notTS
	if errors.As(err, &n) {
		return "not MPEG-TS"
	}
	var l looping
	if errors.As(err, &l) {
		return l.msg
	}
	return redactErr(err)
}

// writeStatus leaves the current source and the last switch where the driver reads them.
func (f *failover) writeStatus() {
	if f == nil {
		return
	}
	labels := []string{}
	for _, c := range f.backTargets() {
		labels = append(labels, c.Label)
	}
	f.st.setBackTo(labels)
	f.st.setSource(f.current.Label, f.count, !f.off, f.last)
}

// status: the status file the failover writes, for the loop watch to add to.
func (f *failover) status() *engineStatus {
	if f == nil {
		return nil
	}
	return f.st
}

// hardFailure: an answer that says the source will not come back by
// reconnecting (the account or the channel is gone, or the provider answers
// with a page instead of video): switch at once instead of reconnecting.
func hardFailure(err error) bool {
	var h httpStatus
	if errors.As(err, &h) {
		switch h.code {
		case 401, 403, 404, 410:
			return true
		case 407: // the provider holds the line after closing it (~20 s): another source plays sooner
			return true
		}
	}
	var n notTS
	var l looping
	return errors.As(err, &n) || errors.As(err, &l)
}
