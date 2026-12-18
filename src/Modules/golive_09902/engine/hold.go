package main

// Hold the picture (0.8). When the source stops sending (a drop, a reconnect,
// a switch to another source: tens of seconds), players that get nothing give
// up and close the channel. golive keeps them on it: from holdAfter (8 s;
// longer for a source that sends in bursts) without data it sends the last keyframe again once a second, with
// timestamps that go on in real time, and silent AAC frames when the sound is
// AAC (other audio: picture only). PAT and PMT are repeated, the continuity
// counters go on, the PCR follows. When the source is back, the HLS segment is
// cut there and marked as a discontinuity, as after any reconnect.
//
// Nothing is decoded or encoded: the keyframe is the source's own bytes (the
// whole access unit, with its SPS/PPS), only the PES header is new.

import (
	"fmt"
	"sync"
	"time"
)

const (
	// No data for this long: the picture is held. Shorter gaps are left to the
	// player's buffer: a source that delivers in bursts (2 s of data, 3 s of
	// nothing) loses no frame, it is only late, and holding its picture would
	// put its own frames behind the held ones (0.8.1).
	holdAfter = 8 * time.Second
	// A hold over within holdShort was such a gap: the next hold waits twice
	// as long, up to holdMaxAfter, back to holdAfter after holdCalm without one.
	holdShort    = 10 * time.Second
	holdMaxAfter = 30 * time.Second
	holdCalm     = 10 * time.Minute
	holdMaxPES   = 4 << 20 // a keyframe bigger than this is not kept
	holdPCRLead  = 45000   // the PCR runs this far (90 kHz) behind the frame it carries
)

// silentAAC: one AAC-LC frame of silence (1024 samples), raw, by channel configuration.
var silentAAC = map[int][]byte{
	1: {0x00, 0xc8, 0x00, 0x80, 0x23, 0x80},
	2: {0x21, 0x00, 0x49, 0x90, 0x02, 0x19, 0x00, 0x23, 0x80},
}

var adtsRates = []int{96000, 88200, 64000, 48000, 44100, 32000, 24000, 22050, 16000, 12000, 11025, 8000, 7350}

type holdFrame struct {
	ts     tsState
	cc     map[int]byte
	pcrPID int

	key      []byte // ES of the last complete keyframe access unit
	build    []byte
	building bool
	videoPTS int64
	lastPCR  int64 // 90 kHz base, -1 unknown

	audioPID  int
	adts      []byte // the source's ADTS header (7 bytes), AAC-LC with a silent frame we know
	audioPTS  int64
	audioRate int

	filling bool
	start   time.Time
	sent    int // seconds sent since start
	vBase   int64
	aBase   int64
}

func newHoldFrame() *holdFrame {
	return &holdFrame{cc: map[int]byte{}, videoPTS: -1, lastPCR: -1, audioPTS: -1}
}

// observe follows the real packets on their way out.
func (h *holdFrame) observe(p []byte) {
	id := pid(p)
	if p[3]&0x10 != 0 {
		h.cc[id] = p[3] & 0x0F
	}
	if h.ts.observe(p) {
		if id == h.ts.pmtPID && h.ts.pmt != nil {
			h.pmtExtras()
		}
		return
	}
	if id == h.pcrPID && p[3]&0x20 != 0 && p[4] >= 7 && p[5]&0x10 != 0 {
		h.lastPCR = int64(p[6])<<25 | int64(p[7])<<17 | int64(p[8])<<9 | int64(p[9])<<1 | int64(p[10]>>7)
	}
	switch id {
	case h.ts.videoPID:
		if id == 0 {
			return
		}
		pl := payload(p)
		if pusi(p) {
			if h.building && len(h.build) > 0 {
				h.key = append(h.key[:0], h.build...)
			}
			h.building = false
			h.build = h.build[:0]
			if pts := pesPTS(pl); pts >= 0 {
				h.videoPTS = pts
			}
			if isKeyframe(p, h.ts.videoType) && len(pl) >= 9 && 9+int(pl[8]) <= len(pl) {
				h.building = true
				h.build = append(h.build, pl[9+int(pl[8]):]...)
			}
			return
		}
		if h.building {
			if len(h.build)+len(pl) > holdMaxPES {
				h.building = false
				return
			}
			h.build = append(h.build, pl...)
		}
	case h.audioPID:
		if id == 0 || !pusi(p) {
			return
		}
		pl := payload(p)
		if pts := pesPTS(pl); pts >= 0 {
			h.audioPTS = pts
		}
		if len(pl) < 9 || 9+int(pl[8])+7 > len(pl) {
			return
		}
		es := pl[9+int(pl[8]):]
		if es[0] != 0xFF || es[1]&0xF0 != 0xF0 {
			return
		}
		profile := es[2] >> 6
		rate := int(es[2]>>2) & 0x0F
		chans := int(es[2]&0x01)<<2 | int(es[3]>>6)
		if profile != 1 || rate >= len(adtsRates) || silentAAC[chans] == nil { // AAC-LC only
			h.adts = nil
			return
		}
		h.adts = append(h.adts[:0], es[:7]...)
		h.adts[1] |= 0x01 // no CRC
		h.audioRate = adtsRates[rate]
	}
}

// pmtExtras reads what tsState does not keep: the PCR PID and the first AAC track.
func (h *holdFrame) pmtExtras() {
	s := section(h.ts.pmt)
	if len(s) < 16 {
		return
	}
	h.pcrPID = int(s[8]&0x1F)<<8 | int(s[9])
	infoLen := int(s[10]&0x0F)<<8 | int(s[11])
	h.audioPID = 0
	for i := 12 + infoLen; i+5 <= len(s)-4; {
		st := s[i]
		ep := int(s[i+1]&0x1F)<<8 | int(s[i+2])
		if st == 0x0F && h.audioPID == 0 {
			h.audioPID = ep
		}
		i += 5 + (int(s[i+3]&0x0F)<<8 | int(s[i+4]))
	}
}

// ready: a keyframe and the tables to send it with.
func (h *holdFrame) ready() bool {
	return len(h.key) > 0 && h.ts.pat != nil && h.ts.pmt != nil && h.videoPTS >= 0 && h.ts.videoPID != 0
}

// fill returns the packets due by now (one held frame per second since the
// hold began, the first at once), nil when nothing is due.
func (h *holdFrame) fill(now time.Time) []byte {
	if !h.ready() {
		return nil
	}
	if !h.filling {
		h.filling, h.start, h.sent = true, now, 0
		h.vBase = h.videoPTS
		h.aBase = h.audioPTS
	}
	var out []byte
	for due := int(now.Sub(h.start)/time.Second) + 1; h.sent < due; {
		h.sent++
		out = append(out, h.second(h.sent)...)
	}
	return out
}

// second: the PAT, the PMT, the held picture and a second of silence, n seconds after the last real frame.
func (h *holdFrame) second(n int) []byte {
	var out []byte
	out = append(out, h.table(h.ts.pat)...)
	out = append(out, h.table(h.ts.pmt)...)
	pts := (h.vBase + int64(n)*90000) & (1<<33 - 1)
	pcr := (pts - holdPCRLead) & (1<<33 - 1)
	vpes := pesHeader(0xE0, pts, 0)
	vpes = append(vpes, h.key...)
	if h.pcrPID != h.ts.videoPID && h.pcrPID != 0 {
		out = append(out, h.pcrOnly(pcr)...)
		out = append(out, h.packetize(h.ts.videoPID, vpes, -1)...)
	} else {
		out = append(out, h.packetize(h.ts.videoPID, vpes, pcr)...)
	}
	if h.adts != nil && h.audioPID != 0 && h.aBase >= 0 {
		chans := int(h.adts[2]&0x01)<<2 | int(h.adts[3]>>6)
		raw := silentAAC[chans]
		frames := (h.audioRate + 1023) / 1024
		start := (h.aBase + int64(n-1)*90000 + 1) & (1<<33 - 1)
		apes := pesHeader(0xC0, start, 0)
		for i := 0; i < frames; i++ {
			fl := 7 + len(raw)
			hd := append([]byte(nil), h.adts...)
			hd[3] = hd[3]&0xFC | byte(fl>>11)
			hd[4] = byte(fl >> 3)
			hd[5] = byte(fl&0x07)<<5 | 0x1F
			hd[6] = 0xFC
			apes = append(apes, hd...)
			apes = append(apes, raw...)
		}
		setPESLength(apes)
		out = append(out, h.packetize(h.audioPID, apes, -1)...)
	}
	return out
}

// stop: the source sends again; the next hold starts from its new frames.
func (h *holdFrame) stop() { h.filling = false }

func (h *holdFrame) nextCC(id int) byte {
	c := (h.cc[id] + 1) & 0x0F
	h.cc[id] = c
	return c
}

// table: the stored PAT or PMT packet with the next continuity counter.
func (h *holdFrame) table(p []byte) []byte {
	q := append([]byte(nil), p...)
	q[3] = q[3]&0xF0 | h.nextCC(pid(p))
	return q
}

// pcrOnly: an adaptation-field-only packet carrying a PCR (the counter does not move).
func (h *holdFrame) pcrOnly(pcr int64) []byte {
	p := make([]byte, pktSize)
	p[0], p[1], p[2] = 0x47, byte(h.pcrPID>>8)&0x1F, byte(h.pcrPID)
	p[3] = 0x20 | h.cc[h.pcrPID]
	p[4] = 183
	p[5] = 0x10
	putPCR(p[6:12], pcr)
	for i := 12; i < pktSize; i++ {
		p[i] = 0xFF
	}
	return p
}

// packetize cuts a PES into packets; the first carries the PCR when pcr >= 0.
func (h *holdFrame) packetize(id int, pes []byte, pcr int64) []byte {
	var out []byte
	first := true
	for len(pes) > 0 || first {
		p := make([]byte, pktSize)
		p[0], p[1], p[2] = 0x47, byte(id>>8)&0x1F, byte(id)
		if first {
			p[1] |= 0x40
		}
		af := 0 // adaptation field bytes, length byte included
		if first && pcr >= 0 {
			af = 8
		}
		room := pktSize - 4 - af
		if len(pes) < room { // stuff the last packet
			af = pktSize - 4 - len(pes)
			room = len(pes)
		}
		if af > 0 {
			p[3] = 0x30 | h.nextCC(id)
			p[4] = byte(af - 1)
			if af > 1 {
				p[5] = 0x00
				if first && pcr >= 0 {
					p[5] = 0x10
					putPCR(p[6:12], pcr)
				}
				fill := 6
				if first && pcr >= 0 {
					fill = 12
				}
				for i := fill; i < 4+af; i++ {
					p[i] = 0xFF
				}
			}
		} else {
			p[3] = 0x10 | h.nextCC(id)
		}
		copy(p[4+af:], pes[:room])
		pes = pes[room:]
		out = append(out, p...)
		first = false
	}
	return out
}

func putPCR(b []byte, base int64) {
	b[0] = byte(base >> 25)
	b[1] = byte(base >> 17)
	b[2] = byte(base >> 9)
	b[3] = byte(base >> 1)
	b[4] = byte(base&1)<<7 | 0x7E
	b[5] = 0
}

// pesHeader: a PES header with a PTS only (DTS = PTS), length 0 (set it with setPESLength for audio).
func pesHeader(streamID byte, pts int64, _ int) []byte {
	b := []byte{0, 0, 1, streamID, 0, 0, 0x80, 0x80, 5, 0, 0, 0, 0, 0}
	b[9] = 0x21 | byte(pts>>29)&0x0E
	b[10] = byte(pts >> 22)
	b[11] = byte(pts>>14) | 0x01
	b[12] = byte(pts >> 7)
	b[13] = byte(pts<<1) | 0x01
	return b
}

func setPESLength(pes []byte) {
	if n := len(pes) - 6; n <= 0xFFFF {
		pes[4], pes[5] = byte(n>>8), byte(n)
	}
}

// output: every packet of the channel goes out here, the source's and the held
// picture's, one at a time (the hold runs on its own ticker).
type output struct {
	mu   sync.Mutex
	seg  *segmenter
	ing  *ingestWriter
	prog *progress
	hold *holdFrame
	last time.Time
	held int // seconds held in this hold, for the log
	stop chan struct{}
	now  func() time.Time

	after     time.Duration // the gap that starts a hold now (holdAfter, longer after short holds)
	holdStart time.Time
	holdEnd   time.Time
	shortAt   time.Time // the end of the last short hold (0.8.3: "in bursts" only when one comes again)
	switched  bool      // 0.8.4: the next data is from another source than the one held for
}

func newOutput(seg *segmenter, ing *ingestWriter, prog *progress, hold bool) *output {
	o := &output{seg: seg, ing: ing, prog: prog, now: time.Now, stop: make(chan struct{}), after: holdAfter}
	if hold {
		o.hold = newHoldFrame()
		go o.holdLoop(250 * time.Millisecond)
	}
	return o
}

// holdOver: the line logged when the source is back, and the wait before the
// next hold. A short hold makes the next one wait twice as long; only a short
// hold that comes again within holdCalm of the last one says "it sends in
// bursts" (0.8.3): Source Health counts that line, and one short gap in hours
// is not a source that sends in bursts.
func (o *output) holdOver(now time.Time) string {
	line := fmt.Sprintf("source back after %d s of held picture", o.held)
	if now.Sub(o.holdStart) >= holdShort {
		return line
	}
	again := !o.shortAt.IsZero() && now.Sub(o.shortAt) <= holdCalm
	o.shortAt = now
	if o.after >= holdMaxAfter {
		return line
	}
	o.after = min(o.after*2, holdMaxAfter)
	if again {
		return line + "; it sends in bursts: the next hold waits " + o.after.String()
	}
	return line + "; the next hold waits " + o.after.String()
}

// write sends a source packet out.
func (o *output) write(p []byte) error {
	o.mu.Lock()
	defer o.mu.Unlock()
	if o.hold != nil {
		if o.hold.filling {
			o.hold.stop()
			o.seg.discontinuity() // the held frames end the segment; the source starts the next one
			now := o.now()
			if o.switched {
				// The hold ended because golive moved to another source: it says
				// nothing about the new one (Source Health would count it there).
				logf("picture back after %d s of held picture, on the new source", o.held)
			} else {
				logf("%s", o.holdOver(now))
			}
			o.holdEnd = now
			o.held = 0
		}
		o.hold.observe(p)
	}
	o.switched = false
	o.last = o.now()
	if o.ing != nil {
		o.ing.write(p)
	}
	if err := o.seg.push(p); err != nil {
		return err
	}
	o.prog.add(pktSize, o.seg.frames, o.seg.mediaUs)
	return nil
}

// newSource: golive moved to another source (failover or the way back). The
// new source starts with the normal wait before a hold and no short hold
// behind it (0.8.4: a hold ended by the switch was counted as the new
// source's second short hold, "it sends in bursts").
func (o *output) newSource() {
	o.mu.Lock()
	o.switched = true
	o.after = holdAfter
	o.shortAt = time.Time{}
	o.mu.Unlock()
}

func (o *output) discontinuity() {
	o.mu.Lock()
	o.seg.discontinuity()
	o.mu.Unlock()
}

func (o *output) splice() {
	o.mu.Lock()
	o.seg.splice()
	o.mu.Unlock()
}

func (o *output) close() {
	if o.hold != nil {
		close(o.stop)
	}
}

func (o *output) holdLoop(every time.Duration) {
	t := time.NewTicker(every)
	defer t.Stop()
	for {
		select {
		case <-o.stop:
			return
		case <-t.C:
			o.holdTick()
		}
	}
}

func (o *output) holdTick() {
	o.mu.Lock()
	defer o.mu.Unlock()
	now := o.now()
	if o.after > holdAfter && !o.holdEnd.IsZero() && now.Sub(o.holdEnd) > holdCalm {
		o.after = holdAfter // calm again
	}
	if o.last.IsZero() || now.Sub(o.last) < o.after {
		return
	}
	was := o.hold.filling
	pk := o.hold.fill(now)
	if len(pk) == 0 {
		return
	}
	if !was {
		o.holdStart = now
		logf("no data from the source for %s: holding the last picture", o.after)
	}
	o.held = o.hold.sent
	for i := 0; i+pktSize <= len(pk); i += pktSize {
		p := pk[i : i+pktSize]
		if o.ing != nil {
			o.ing.write(p)
		}
		_ = o.seg.push(p) // a disk error shows on the source's next packet
	}
}
