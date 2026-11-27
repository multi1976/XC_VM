package main

import (
	"fmt"
	"net"
	"os"
	"sync"
	"time"
)

// progress appends ffmpeg-style blocks (no fps: nothing is decoded).
type progress struct {
	path  string
	total int64
	win   int64
	last  time.Time
	n     int
}

func newProgress(path string) *progress { return &progress{path: path, last: time.Now()} }

func (p *progress) add(bytes int, outDur float64) {
	p.total += int64(bytes)
	p.win += int64(bytes)
	p.n++
	if p.path == "" || p.n%256 != 0 { // check the clock every ~48 KB only
		return
	}
	el := time.Since(p.last)
	if el < 2*time.Second {
		return
	}
	kbps := float64(p.win) * 8 / 1000 / el.Seconds()
	block := fmt.Sprintf("bitrate=%.1fkbits/s\ntotal_size=%d\nout_time_us=%d\nspeed=1x\nprogress=continue\n",
		kbps, p.total, int64(outDur*1e6))
	// O_APPEND: core truncates the file between reads
	if f, err := os.OpenFile(p.path, os.O_WRONLY|os.O_APPEND|os.O_CREATE, 0644); err == nil {
		_, _ = f.WriteString(block)
		_ = f.Close()
	}
	p.win = 0
	p.last = time.Now()
}

// ingestWriter feeds the fanout ingest socket without ever blocking the HLS
// path: packets are queued, dropped while the socket is down, and the
// connection is retried every second.
type ingestWriter struct {
	path string
	ch   chan []byte
	once sync.Once
	done chan struct{}
}

func newIngest(path string) *ingestWriter {
	w := &ingestWriter{path: path, ch: make(chan []byte, 4096), done: make(chan struct{})}
	go w.loop()
	return w
}

func (w *ingestWriter) write(p []byte) {
	select {
	case w.ch <- append([]byte(nil), p...):
	default: // socket slow or down: drop, never stall the source read
	}
}

func (w *ingestWriter) close() { w.once.Do(func() { close(w.done) }) }

func (w *ingestWriter) loop() {
	var c net.Conn
	var next time.Time
	warned := false
	batch := make([]byte, 0, pktSize*64)
	for {
		select {
		case <-w.done:
			if c != nil {
				c.Close()
			}
			return
		case p := <-w.ch:
			if c == nil && time.Now().After(next) {
				var err error
				c, err = net.DialTimeout("unix", w.path, time.Second)
				if err != nil {
					c = nil
					next = time.Now().Add(time.Second)
					if !warned {
						logf("ingest %s unavailable, retrying: %v", w.path, err)
						warned = true
					}
				} else {
					warned = false
				}
			}
			if c == nil {
				continue
			}
			batch = append(batch[:0], p...)
			for len(batch) < cap(batch) && len(w.ch) > 0 {
				batch = append(batch, <-w.ch...)
			}
			_ = c.SetWriteDeadline(time.Now().Add(2 * time.Second))
			if _, err := c.Write(batch); err != nil {
				c.Close()
				c = nil
				next = time.Now().Add(time.Second)
			}
		}
	}
}
