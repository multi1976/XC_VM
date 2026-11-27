package main

// MPEG-TS parsing: just enough to find the video PID, its keyframes and PTS.

const pktSize = 188

const (
	stH264  = 0x1B
	stHEVC  = 0x24
	stMPEG2 = 0x02
)

// tsState follows PAT/PMT and keeps the latest copies to repeat at the head of every segment.
type tsState struct {
	pmtPID    int
	videoPID  int
	videoType byte
	audioPIDs []int
	pat       []byte // last PAT packet
	pmt       []byte // last PMT packet (single-packet PMTs only, which is all live TS uses)
}

func pid(p []byte) int { return int(p[1]&0x1F)<<8 | int(p[2]) }

func pusi(p []byte) bool { return p[1]&0x40 != 0 }

// payload returns the packet's payload, or nil.
func payload(p []byte) []byte {
	afc := (p[3] >> 4) & 0x3
	if afc&0x1 == 0 {
		return nil
	}
	off := 4
	if afc&0x2 != 0 {
		off += 1 + int(p[4])
	}
	if off >= pktSize {
		return nil
	}
	return p[off:]
}

// randomAccess reports the adaptation field's random_access_indicator.
func randomAccess(p []byte) bool {
	afc := (p[3] >> 4) & 0x3
	return afc&0x2 != 0 && p[4] > 0 && p[5]&0x40 != 0
}

// section returns a PSI section from a payload_unit_start packet.
func section(p []byte) []byte {
	pl := payload(p)
	if len(pl) < 1 || !pusi(p) {
		return nil
	}
	ptr := int(pl[0])
	if 1+ptr+3 > len(pl) {
		return nil
	}
	s := pl[1+ptr:]
	n := int(s[1]&0x0F)<<8 | int(s[2])
	if 3+n > len(s) {
		return nil
	}
	return s[:3+n]
}

// observe updates the PAT/PMT view; returns true when p is a PSI packet.
func (t *tsState) observe(p []byte) bool {
	id := pid(p)
	if id == 0 {
		if s := section(p); s != nil && s[0] == 0x00 && len(s) >= 12 {
			// first program with a non-zero number
			for i := 8; i+4 <= len(s)-4; i += 4 {
				prog := int(s[i])<<8 | int(s[i+1])
				if prog != 0 {
					t.pmtPID = int(s[i+2]&0x1F)<<8 | int(s[i+3])
					break
				}
			}
			t.pat = append(t.pat[:0], p...)
		}
		return true
	}
	if t.pmtPID != 0 && id == t.pmtPID {
		if s := section(p); s != nil && s[0] == 0x02 && len(s) >= 16 {
			t.parsePMT(s)
			t.pmt = append(t.pmt[:0], p...)
		}
		return true
	}
	return false
}

func (t *tsState) parsePMT(s []byte) {
	infoLen := int(s[10]&0x0F)<<8 | int(s[11])
	i := 12 + infoLen
	end := len(s) - 4 // CRC
	vpid, vtype := 0, byte(0)
	var audio []int
	for i+5 <= end {
		st := s[i]
		ep := int(s[i+1]&0x1F)<<8 | int(s[i+2])
		esLen := int(s[i+3]&0x0F)<<8 | int(s[i+4])
		switch st {
		case stH264, stHEVC, stMPEG2:
			if vpid == 0 {
				vpid, vtype = ep, st
			}
		case 0x0F, 0x11, 0x03, 0x04, 0x81, 0x87:
			audio = append(audio, ep)
		}
		i += 5 + esLen
	}
	t.videoPID, t.videoType, t.audioPIDs = vpid, vtype, audio
}

// pesPTS returns the PTS of a PES that starts in this payload, or -1.
func pesPTS(pl []byte) int64 {
	if len(pl) < 14 || pl[0] != 0 || pl[1] != 0 || pl[2] != 1 {
		return -1
	}
	if pl[7]&0x80 == 0 {
		return -1
	}
	b := pl[9:14]
	return int64(b[0]>>1&0x07)<<30 | int64(b[1])<<22 | int64(b[2]>>1)<<15 | int64(b[3])<<7 | int64(b[4]>>1)
}

// isKeyframe looks for an IDR / IRAP / sequence header in the start of a video PES.
// The adaptation field's random_access_indicator is trusted first.
func isKeyframe(p []byte, vtype byte) bool {
	if randomAccess(p) {
		return true
	}
	pl := payload(p)
	if len(pl) < 9 || pl[0] != 0 || pl[1] != 0 || pl[2] != 1 {
		return false
	}
	es := pl[9+int(pl[8]):]
	for i := 0; i+3 < len(es); i++ {
		if es[i] != 0 || es[i+1] != 0 || es[i+2] != 1 {
			continue
		}
		h := es[i+3]
		switch vtype {
		case stH264:
			switch h & 0x1F {
			case 5, 7: // IDR slice, SPS
				return true
			case 1: // non-IDR slice: the frame is not a keyframe
				return false
			}
		case stHEVC:
			t := (h >> 1) & 0x3F
			if t >= 16 && t <= 23 || t == 32 || t == 33 { // IRAP, VPS, SPS
				return true
			}
			if t < 16 {
				return false
			}
		case stMPEG2:
			if h == 0xB3 { // sequence header
				return true
			}
			if h == 0x00 { // picture start without a sequence header first
				return false
			}
		}
	}
	return false
}

// ptsDelta is b-a in 90 kHz ticks across the 33-bit wrap.
func ptsDelta(a, b int64) int64 {
	d := (b - a) & (1<<33 - 1)
	if d > 1<<32 {
		d -= 1 << 33
	}
	return d
}
