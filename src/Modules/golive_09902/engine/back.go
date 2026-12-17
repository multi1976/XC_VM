package main

// Back to the first source (0.8). After a switch the channel stays on the
// source it went to; the panel, which knows the viewers and what Source Health
// says of the first source, asks golive to go back when nobody watches (no one
// sees the switch). The request is a file next to the status file holding the
// label to go back to ("source 1"); golive looks for it every few seconds,
// reads it once and deletes it. Only a source of the failover list can be
// asked for: the request names a label, never a URL.

import (
	"errors"
	"io"
	"net/http"
	"os"
	"strings"
	"sync/atomic"
	"time"
)

// backPoll: how often the request file is looked for.
var backPoll = 5 * time.Second

// backRequest ends a session: the panel asked for another source of the list.
type backRequest struct{ label string }

func (b backRequest) Error() string { return "back to " + b.label + " asked by the panel" }

// backWatch polls the request file; pending() gives the label asked for, once.
type backWatch struct {
	path  string
	label atomic.Pointer[string]
	stop  chan struct{}
}

func newBackWatch(path string, every time.Duration) *backWatch {
	if path == "" {
		return nil
	}
	b := &backWatch{path: path, stop: make(chan struct{})}
	go func() {
		t := time.NewTicker(every)
		defer t.Stop()
		for {
			select {
			case <-b.stop:
				return
			case <-t.C:
				b.poll()
			}
		}
	}()
	return b
}

func (b *backWatch) poll() {
	raw, err := os.ReadFile(b.path)
	if err != nil {
		return
	}
	_ = os.Remove(b.path)
	if l := strings.TrimSpace(string(raw)); l != "" && len(l) <= 32 {
		b.label.Store(&l)
	}
}

func (b *backWatch) pending() string {
	if b == nil {
		return ""
	}
	if l := b.label.Swap(nil); l != nil {
		return *l
	}
	return ""
}

func (b *backWatch) close() {
	if b != nil {
		close(b.stop)
	}
}

// switchTo connects to the source of the list labelled `to` (the panel's
// choice, not a failure): the switch does not count towards flapping and the
// source left is not marked failed. The current source is already closed.
func (f *failover) switchTo(client *http.Client, opts fetchOpts, wait time.Duration, to, why string) (io.ReadCloser, error) {
	if !f.active() {
		return nil, errors.New("switching is off")
	}
	f.reload()
	for _, c := range f.backTargets() {
		if c.Label != to {
			continue
		}
		if c.URL == f.current.URL {
			return nil, errors.New("already on " + to)
		}
		body, _, err := connect(client, c.URL, opts, wait)
		if err != nil {
			f.failed[c.URL] = f.now()
			return nil, err
		}
		delete(f.failed, c.URL)
		from := f.current.Label
		f.current = candidate{URL: c.URL, Label: label(c)}
		f.count++
		f.last = &switchRecord{At: f.now().Unix(), From: from, To: f.current.Label, Why: why}
		logf("switched from %s to %s (%s)", from, f.current.Label, why)
		f.writeStatus()
		return body, nil
	}
	return nil, errors.New(to + " is not in the failover list")
}

// backTargets: the sources a back request may name: the list and the source
// golive started with (0.8.2: a channel that started on source 1 and left it
// could not go back to it, since the list holds only the other sources).
func (f *failover) backTargets() []candidate {
	out := make([]candidate, 0, len(f.list)+1)
	seen := map[string]bool{}
	for _, c := range append([]candidate{f.start}, f.list...) {
		if c.URL == "" || c.Label == "" || seen[c.Label] {
			continue
		}
		seen[c.Label] = true
		out = append(out, c)
	}
	return out
}

// backFailed: a back request that did not work; the panel waits before asking again.
func (f *failover) backFailed(to string, err error) {
	if f == nil {
		return
	}
	f.st.backFailed(to, shortReason(err))
}
