package main

import (
	"fmt"
	"math"
	"os"
	"path/filepath"
	"strings"
)

// hlsWriter writes the disk HLS XC_VM reads: <id>_N.ts from 0 on every launch,
// atomic segment and playlist writes, delete_threshold extra segments kept.
type hlsWriter struct {
	dir, playlist, pattern string
	listSize, keep         int
	seq                    int64 // next segment number
	discSeq                int64 // discontinuities that left the playlist
	segs                   []segInfo
}

type segInfo struct {
	n    int64
	dur  float64
	disc bool // preceded by #EXT-X-DISCONTINUITY
}

func (w *hlsWriter) name(n int64) string { return fmt.Sprintf(w.pattern, n) }

// write stores one finished segment and republishes the playlist.
func (w *hlsWriter) write(data []byte, dur float64, disc bool) error {
	n := w.seq
	if err := atomicWrite(filepath.Join(w.dir, w.name(n)), data); err != nil {
		return err
	}
	w.seq++
	w.segs = append(w.segs, segInfo{n, dur, disc})
	w.trimDisc()
	listed := w.listed()
	if err := atomicWrite(filepath.Join(w.dir, w.playlist), []byte(w.render(listed))); err != nil {
		return err
	}
	// segments that left the playlist more than `keep` segments ago
	drop := len(w.segs) - len(listed) - w.keep
	for i := 0; i < drop; i++ {
		_ = os.Remove(filepath.Join(w.dir, w.name(w.segs[i].n)))
	}
	if drop > 0 {
		w.segs = append([]segInfo(nil), w.segs[drop:]...)
	}
	return nil
}

// trimDisc counts the discontinuities that scrolled out of the playlist, for
// #EXT-X-DISCONTINUITY-SEQUENCE (players need it to keep timelines apart).
func (w *hlsWriter) trimDisc() {
	l := w.listed()
	first := l[0].n
	for i := range w.segs {
		if w.segs[i].n >= first {
			break
		}
		if w.segs[i].disc {
			w.discSeq++
			w.segs[i].disc = false // counted once
		}
	}
}

func (w *hlsWriter) listed() []segInfo {
	if w.listSize <= 0 || len(w.segs) <= w.listSize {
		return w.segs
	}
	return w.segs[len(w.segs)-w.listSize:]
}

func (w *hlsWriter) render(l []segInfo) string {
	target := 1.0
	for _, s := range l {
		target = math.Max(target, s.dur)
	}
	var b strings.Builder
	b.WriteString("#EXTM3U\n#EXT-X-VERSION:3\n")
	fmt.Fprintf(&b, "#EXT-X-TARGETDURATION:%d\n", int(math.Ceil(target)))
	fmt.Fprintf(&b, "#EXT-X-MEDIA-SEQUENCE:%d\n", l[0].n)
	if w.discSeq > 0 {
		fmt.Fprintf(&b, "#EXT-X-DISCONTINUITY-SEQUENCE:%d\n", w.discSeq)
	}
	for _, s := range l {
		if s.disc {
			b.WriteString("#EXT-X-DISCONTINUITY\n")
		}
		fmt.Fprintf(&b, "#EXTINF:%.6f,\n%s\n", s.dur, w.name(s.n))
	}
	return b.String()
}

func atomicWrite(path string, data []byte) error {
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, data, 0644); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}
