package main

// Playout (0.4): a live channel from prepared MPEG-TS files, without ffmpeg.
//
// Each item is a file prepared once (video copied, audio AAC 48 kHz stereo,
// starting on a keyframe). The engine plays the items in order, in a loop:
//
//   - the position follows the clock: (now - epoch) mod the list's length, so
//     the channel looks as if it had always been on air, after a restart too;
//   - every PTS, DTS and PCR is moved onto one continuous timeline: an item
//     starts where the previous one really ended (the end of its longest
//     stream), so no DTS goes back and nothing adds up from loop to loop;
//   - continuity counters run on across items;
//   - segments are cut on keyframes as in live mode, and the first segment of
//     each item is marked #EXT-X-DISCONTINUITY (its size or frame rate may change);
//   - packets are released by the clock, at most lead_sec ahead of it.

import (
	"bufio"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"sort"
	"time"
)

const (
	tick       = 90000     // MPEG-TS clock, per second
	ptsMod     = 1 << 33   // 33-bit PTS/DTS/PCR base
	headBytes  = 2 << 20   // read to find an item's first timestamp
	tailBytes  = 4 << 20   // read to find where an item ends
	seekBytes  = 128 << 10 // read at each step of a seek
	startTicks = 10 * tick // the timeline starts here: room for the B-frame lead before the first PTS
)

type playItem struct {
	Path  string `json:"path"`
	Title string `json:"title,omitempty"`
}

type playoutConfig struct {
	Items   []playItem `json:"items"`
	Epoch   int64      `json:"epoch"`    // unix seconds when the channel's clock started; 0 = now
	LeadSec float64    `json:"lead_sec"` // how far segments may run ahead of the clock (default 4)
	Cache   string     `json:"cache"`    // file of item measurements, reused while size and mtime match
	Now     string     `json:"now"`      // status file: the item on air and when it started
}

// itemMeta is what the timeline needs from one file, in 90 kHz ticks.
type itemMeta struct {
	Size  int64 `json:"size"`
	Mtime int64 `json:"mtime"`
	Base  int64 `json:"base"`  // earliest DTS (PTS when a PES has no DTS)
	Len   int64 `json:"len"`   // from Base to the end of the longest stream
	VType byte  `json:"vtype"` // video stream_type from the PMT (0 = none seen: taken as H.264)
}

// pesTimes returns the PTS and DTS of a PES starting in this payload (DTS = PTS when absent).
func pesTimes(pl []byte) (pts, dts int64, ok bool) {
	if len(pl) < 14 || pl[0] != 0 || pl[1] != 0 || pl[2] != 1 || pl[7]&0x80 == 0 {
		return 0, 0, false
	}
	pts = readTS(pl[9:14])
	dts = pts
	if pl[7]&0x40 != 0 && len(pl) >= 19 {
		dts = readTS(pl[14:19])
	}
	return pts, dts, true
}

func readTS(b []byte) int64 {
	return int64(b[0]>>1&0x07)<<30 | int64(b[1])<<22 | int64(b[2]>>1)<<15 | int64(b[3])<<7 | int64(b[4]>>1)
}

// writeTS keeps the 4-bit prefix of the first byte and the marker bits.
func writeTS(b []byte, v int64) {
	v &= ptsMod - 1
	b[0] = b[0]&0xF0 | byte(v>>29)&0x0E | 1
	b[1] = byte(v >> 22)
	b[2] = byte(v>>14)&0xFE | 1
	b[3] = byte(v >> 7)
	b[4] = byte(v<<1) | 1
}

// hasPCR reports whether the adaptation field carries a PCR.
func hasPCR(p []byte) bool {
	afc := (p[3] >> 4) & 0x3
	return afc&0x2 != 0 && p[4] >= 7 && p[5]&0x10 != 0
}

// scanPackets calls fn for every 188-byte packet of buf, finding the sync first.
func scanPackets(buf []byte, fn func(p []byte)) {
	start := -1
	for k := 0; k < pktSize && k+2*pktSize < len(buf); k++ {
		if buf[k] == 0x47 && buf[k+pktSize] == 0x47 && buf[k+2*pktSize] == 0x47 {
			start = k
			break
		}
	}
	if start < 0 {
		return
	}
	for i := start; i+pktSize <= len(buf); i += pktSize {
		if buf[i] != 0x47 {
			continue
		}
		fn(buf[i : i+pktSize])
	}
}

func readAt(f *os.File, off, n int64) ([]byte, error) {
	buf := make([]byte, n)
	k, err := f.ReadAt(buf, off)
	if err != nil && !errors.Is(err, io.EOF) {
		return nil, err
	}
	return buf[:k], nil
}

// measure finds an item's first timestamp and where its longest stream ends,
// from the head and the tail of the file only.
func measure(path string) (itemMeta, error) {
	f, err := os.Open(path)
	if err != nil {
		return itemMeta{}, err
	}
	defer f.Close()
	st, err := f.Stat()
	if err != nil {
		return itemMeta{}, err
	}
	m := itemMeta{Size: st.Size(), Mtime: st.ModTime().Unix()}
	head, err := readAt(f, 0, min(m.Size, headBytes))
	if err != nil {
		return m, err
	}
	base, seen := int64(0), false
	var psi tsState
	scanPackets(head, func(p []byte) {
		if psi.observe(p) {
			if m.VType == 0 {
				m.VType = psi.videoType
			}
			return
		}
		if !pusi(p) || pid(p) == 0 {
			return
		}
		if _, dts, ok := pesTimes(payload(p)); ok {
			if !seen || ptsDelta(base, dts) < 0 {
				base, seen = dts, true
			}
		}
	})
	if !seen {
		return m, errors.New("no timestamps at the head of the file")
	}
	tailOff := max(0, m.Size-tailBytes)
	tail, err := readAt(f, tailOff, m.Size-tailOff)
	if err != nil {
		return m, err
	}
	// per PID: the highest PTS and the frame step (smallest gap between PTS values)
	type stream struct{ pts []int64 }
	streams := map[int]*stream{}
	scanPackets(tail, func(p []byte) {
		if !pusi(p) || pid(p) == 0 {
			return
		}
		if pts, _, ok := pesTimes(payload(p)); ok {
			s := streams[pid(p)]
			if s == nil {
				s = &stream{}
				streams[pid(p)] = s
			}
			s.pts = append(s.pts, ptsDelta(base, pts))
		}
	})
	end := int64(0)
	for _, s := range streams {
		sort.Slice(s.pts, func(i, j int) bool { return s.pts[i] < s.pts[j] })
		step := int64(0)
		for i := 1; i < len(s.pts); i++ {
			if d := s.pts[i] - s.pts[i-1]; d > 0 && (step == 0 || d < step) {
				step = d
			}
		}
		if e := s.pts[len(s.pts)-1] + step; e > end {
			end = e
		}
	}
	if end <= 0 {
		return m, errors.New("no timestamps at the end of the file")
	}
	m.Base, m.Len = base, end
	return m, nil
}

// rewriter moves one item's timestamps onto the channel's timeline and keeps
// the continuity counters running across items.
type rewriter struct {
	base, at int64 // the item's own first timestamp, and where it starts on the timeline
	cc       map[int]byte
}

// move returns t (the item's clock) on the timeline, unwrapped.
func (r *rewriter) move(t int64) int64 { return r.at + ptsDelta(r.base, t) }

// apply rewrites p in place; it returns the PES's DTS on the timeline, or -1.
func (r *rewriter) apply(p []byte) int64 {
	id := pid(p)
	if id == 0x1FFF {
		return -1
	}
	if hasPCR(p) {
		b := p[6:12]
		pcr := int64(b[0])<<25 | int64(b[1])<<17 | int64(b[2])<<9 | int64(b[3])<<1 | int64(b[4]>>7)
		v := r.move(pcr) & (ptsMod - 1)
		b[0], b[1], b[2], b[3] = byte(v>>25), byte(v>>17), byte(v>>9), byte(v>>1)
		b[4] = b[4]&0x7F | byte(v&1)<<7
	}
	// continuity: +1 for every packet with a payload, as the counter requires
	afc := (p[3] >> 4) & 0x3
	cc, seen := r.cc[id]
	switch {
	case !seen:
		cc = p[3] & 0x0F
	case afc&0x1 != 0:
		cc = (cc + 1) & 0x0F
	}
	r.cc[id] = cc
	p[3] = p[3]&0xF0 | cc

	out := int64(-1)
	if pusi(p) && id != 0 {
		pl := payload(p)
		if pts, dts, ok := pesTimes(pl); ok {
			writeTS(pl[9:14], r.move(pts))
			if pl[7]&0x40 != 0 && len(pl) >= 19 {
				writeTS(pl[14:19], r.move(dts))
			}
			out = r.move(dts)
		}
	}
	return out
}

// seekOffset is the packet-aligned byte offset from which item time `want`
// (ticks after the item's base) is reached: the last read point at or before
// it, so the segmenter's first keyframe after it starts the channel.
func seekOffset(f *os.File, m itemMeta, want int64) (int64, error) {
	if want < 5*tick {
		return 0, nil
	}
	first := func(off int64) (int64, bool, error) {
		buf, err := readAt(f, off, seekBytes)
		if err != nil {
			return 0, false, err
		}
		t, seen := int64(0), false
		scanPackets(buf, func(p []byte) {
			if seen || !pusi(p) || pid(p) == 0 {
				return
			}
			if _, dts, ok := pesTimes(payload(p)); ok {
				t, seen = ptsDelta(m.Base, dts), true
			}
		})
		return t, seen, nil
	}
	lo, hi := int64(0), m.Size/pktSize
	for hi-lo > 1 {
		mid := (lo + hi) / 2
		t, ok, err := first(mid * pktSize)
		if err != nil {
			return 0, err
		}
		if ok && t <= want {
			lo = mid
		} else {
			hi = mid
		}
	}
	// Back to the keyframe at or before that point: with a long GOP (x264's
	// default is 250 frames) the next keyframe may only come with the next item.
	key, err := keyframeBefore(f, lo*pktSize, m.VType)
	if err != nil {
		return 0, err
	}
	return key, nil
}

const keyBackLimit = 64 // chunks of seekBytes searched back for a keyframe (8 MB)

// keyframeBefore is the offset of the last video keyframe packet at or before
// off; when none is found within keyBackLimit chunks, off itself.
func keyframeBefore(f *os.File, off int64, vtype byte) (int64, error) {
	if vtype == 0 {
		vtype = stH264
	}
	end := off + pktSize
	for k := 0; k < keyBackLimit && end > 0; k++ {
		start := max(0, end-seekBytes) / pktSize * pktSize
		buf, err := readAt(f, start, end-start)
		if err != nil {
			return 0, err
		}
		found := int64(-1)
		for i := 0; i+pktSize <= len(buf); i += pktSize {
			p := buf[i : i+pktSize]
			if p[0] != 0x47 || !pusi(p) {
				continue
			}
			pl := payload(p)
			if len(pl) < 4 || pl[0] != 0 || pl[1] != 0 || pl[2] != 1 || pl[3]&0xF0 != 0xE0 {
				continue // not a video PES
			}
			if isKeyframe(p, vtype) {
				found = start + int64(i)
			}
		}
		if found >= 0 {
			return found, nil
		}
		end = start
	}
	return off, nil
}

// player holds what runs across items.
type player struct {
	cfg   playoutConfig
	metas []itemMeta
	ok    []bool
	seg   *segmenter
	prog  *progress
	ing   *ingestWriter
	rw    rewriter
	at    int64 // where the next item starts on the timeline
	lead  float64

	now   func() time.Time
	sleep func(time.Duration)
	t0    int64 // first DTS released, on the timeline
	wall0 time.Time
	clock bool // t0 / wall0 are set
	first bool // no item played yet: no discontinuity before it
	stop  func() bool
}

func runPlayout(cfgPath, playlist, segment string, hlsTime, initTime, listSize, keep int, progressPath, ingestPath string) error {
	if playlist == "" || segment == "" {
		return errors.New("--playlist and --segment are required")
	}
	raw, err := os.ReadFile(cfgPath)
	if err != nil {
		return fmt.Errorf("playout config: %w", err)
	}
	var cfg playoutConfig
	if err := json.Unmarshal(raw, &cfg); err != nil {
		return fmt.Errorf("playout config: %w", err)
	}
	dir, plName := splitPath(playlist)
	segDir, segPattern := splitPath(segment)
	if segDir != dir {
		return errors.New("--playlist and --segment must be in the same directory")
	}
	w := &hlsWriter{dir: dir, playlist: plName, pattern: segPattern, listSize: listSize, keep: keep}
	seg := newSegmenter(float64(max(1, hlsTime)), func(data []byte, dur float64, disc bool) error {
		if err := w.write(data, dur, disc); err != nil {
			return fmt.Errorf("write HLS: %w", err)
		}
		return nil
	})
	seg.logf = logf
	seg.initTime = float64(initTime)
	seg.initCount = max(1, listSize)
	var ing *ingestWriter
	if ingestPath != "" {
		ing = newIngest(ingestPath)
		defer ing.close()
	}
	p := newPlayer(cfg, seg, newProgress(progressPath), ing)
	return p.run()
}

func newPlayer(cfg playoutConfig, seg *segmenter, prog *progress, ing *ingestWriter) *player {
	lead := cfg.LeadSec
	if lead <= 0 {
		lead = 4
	}
	return &player{cfg: cfg, seg: seg, prog: prog, ing: ing, lead: lead, at: startTicks, first: true,
		now: time.Now, sleep: time.Sleep, stop: func() bool { return false }, rw: rewriter{cc: map[int]byte{}}}
}

// load measures every item, reusing the cache while a file's size and mtime match.
func (p *player) load() (int64, error) {
	cache := map[string]itemMeta{}
	if p.cfg.Cache != "" {
		if raw, err := os.ReadFile(p.cfg.Cache); err == nil {
			_ = json.Unmarshal(raw, &cache)
		}
	}
	changed := false
	p.metas = make([]itemMeta, len(p.cfg.Items))
	p.ok = make([]bool, len(p.cfg.Items))
	total, good := int64(0), 0
	for i, it := range p.cfg.Items {
		st, err := os.Stat(it.Path)
		if err != nil {
			logf("item %d skipped: %v", i+1, err)
			continue
		}
		m, hit := cache[it.Path]
		if !hit || m.Size != st.Size() || m.Mtime != st.ModTime().Unix() {
			if m, err = measure(it.Path); err != nil {
				logf("item %d skipped (%s): %v", i+1, it.Path, err)
				continue
			}
			cache[it.Path] = m
			changed = true
		}
		p.metas[i], p.ok[i] = m, true
		total += m.Len
		good++
	}
	if good == 0 {
		return 0, errors.New("no playable item in the list")
	}
	if changed && p.cfg.Cache != "" {
		if raw, err := json.Marshal(cache); err == nil {
			_ = atomicWrite(p.cfg.Cache, raw)
		}
	}
	return total, nil
}

// position returns the item on air and the time into it, by the clock.
func (p *player) position(total int64) (int, int64) {
	epoch := p.cfg.Epoch
	if epoch <= 0 {
		return p.next(-1), 0
	}
	el := p.now().Sub(time.Unix(epoch, 0))
	pos := int64(el.Seconds()*tick) % total
	if pos < 0 {
		pos += total
	}
	for i, m := range p.metas {
		if !p.ok[i] {
			continue
		}
		if pos < m.Len {
			return i, pos
		}
		pos -= m.Len
	}
	return p.next(-1), 0
}

// next playable item after i, in a loop.
func (p *player) next(i int) int {
	for k := 1; k <= len(p.metas); k++ {
		j := (i + k) % len(p.metas)
		if p.ok[j] {
			return j
		}
	}
	return -1
}

func (p *player) run() error {
	total, err := p.load()
	if err != nil {
		return err
	}
	i, off := p.position(total)
	logf("v%s playout: %d items, %.0f s in a loop; starting item %d at %.0f s", version, len(p.metas), float64(total)/tick, i+1, float64(off)/tick)
	failures := 0
	for !p.stop() {
		if err := p.play(i, off); err != nil {
			var we writeErr
			if errors.As(err, &we) {
				return we.error // the disk, not the item
			}
			logf("item %d (%s): %v", i+1, p.cfg.Items[i].Path, err)
			p.ok[i] = false
			if failures++; failures >= len(p.metas) {
				return errors.New("no item could be played")
			}
		} else {
			failures = 0
		}
		off = 0
		if i = p.next(i); i < 0 {
			return errors.New("no playable item in the list")
		}
	}
	return nil
}

type writeErr struct{ error }

func (e writeErr) Unwrap() error { return e.error }

// play sends item i from `off` ticks into it, then moves the timeline to its end.
func (p *player) play(i int, off int64) error {
	m := p.metas[i]
	f, err := os.Open(p.cfg.Items[i].Path)
	if err != nil {
		return err
	}
	defer f.Close()
	from, err := seekOffset(f, m, off)
	if err != nil {
		return err
	}
	if _, err := f.Seek(from, io.SeekStart); err != nil {
		return err
	}
	if !p.first {
		p.seg.discontinuity() // the open segment is published; the next starts on this item's keyframe
	}
	p.first = false
	p.rw.base = m.Base
	// started mid-item: the timeline starts at the item's beginning, so its
	// timestamps keep their distance to the item's real end
	p.rw.at = p.at
	p.status(i, off)

	if from > 0 {
		// started mid-file: the PAT and PMT from the head go first, so the
		// segmenter knows the streams before the keyframe arrives
		if err := p.headPSI(f); err != nil {
			return err
		}
		if _, err := f.Seek(from, io.SeekStart); err != nil {
			return err
		}
	}
	r := bufio.NewReaderSize(f, 256<<10)
	pkt := make([]byte, pktSize)
	if err := resync(r); err != nil {
		return fmt.Errorf("no MPEG-TS in the file: %w", err)
	}
	for n := 0; ; n++ {
		if _, err := io.ReadFull(r, pkt); err != nil {
			if errors.Is(err, io.EOF) || errors.Is(err, io.ErrUnexpectedEOF) {
				break
			}
			return err
		}
		if pkt[0] != 0x47 {
			if err := resync(r); err != nil {
				break
			}
			continue
		}
		if t := p.rw.apply(pkt); t >= 0 {
			p.pace(t)
		}
		if p.ing != nil {
			p.ing.write(pkt)
		}
		if err := p.seg.push(pkt); err != nil {
			return writeErr{err}
		}
		p.prog.add(pktSize, p.seg.frames, p.seg.mediaUs)
		if n%4096 == 0 && p.stop() {
			return nil
		}
	}
	p.at += m.Len
	return nil
}

// headPSI sends the first PAT and PMT of the file.
func (p *player) headPSI(f *os.File) error {
	head, err := readAt(f, 0, min(int64(headBytes), 1<<20))
	if err != nil {
		return err
	}
	var psi tsState
	var out [][]byte
	scanPackets(head, func(pk []byte) {
		if len(out) == 2 {
			return
		}
		id := pid(pk)
		if psi.observe(pk) && ((id == 0 && len(out) == 0) || (id != 0 && id == psi.pmtPID && len(out) == 1 && psi.pmt != nil)) {
			out = append(out, append([]byte(nil), pk...))
		}
	})
	for _, pk := range out {
		p.rw.apply(pk)
		if p.ing != nil {
			p.ing.write(pk)
		}
		if err := p.seg.push(pk); err != nil {
			return writeErr{err}
		}
	}
	return nil
}

// pace holds a PES until the clock reaches it, less the lead.
func (p *player) pace(t int64) {
	if !p.clock {
		p.t0, p.wall0, p.clock = t, p.now(), true
		return
	}
	due := time.Duration((float64(t-p.t0)/tick - p.lead) * float64(time.Second))
	if wait := due - p.now().Sub(p.wall0); wait > 0 {
		p.sleep(wait)
	}
}

// status writes what is on air, for the channel's EPG and the panel.
func (p *player) status(i int, off int64) {
	if p.cfg.Now == "" {
		return
	}
	it := p.cfg.Items[i]
	started := p.now().Add(-time.Duration(float64(off) / tick * float64(time.Second)))
	raw, _ := json.Marshal(map[string]any{
		"index": i, "path": it.Path, "title": it.Title,
		"started": started.Unix(), "length": float64(p.metas[i].Len) / tick,
	})
	_ = atomicWrite(p.cfg.Now, raw)
}
