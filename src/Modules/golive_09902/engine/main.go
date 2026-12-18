// xcvm-golive: XC_VM source-driver engine. Reads one live MPEG-TS source over
// HTTP(S) and writes the disk HLS (and, when asked, the fanout ingest) XC_VM
// expects from a producer, in ffmpeg's place, without decoding anything.
//
// Producer contract: docs/en/development/source-drivers.md. Any exit means the
// producer ended (core restarts it or fails over); exit codes 3 and 4 are
// reserved by core and never used here. A source lost after data has flowed is
// reconnected for reconnect_sec (40 s) first, inside core's 60 s stall budget.
package main

import (
	"bufio"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"os"
	"regexp"
	"strings"
	"sync/atomic"
	"time"
)

const version = "0.8.4"

type fetchOpts struct {
	UserAgent string `json:"user_agent"`
	Proxy     string `json:"proxy"`
	Cookie    string `json:"cookie"`
	Headers   string `json:"headers"` // CRLF-separated "Name: value" lines, as XC_VM stores them
}

type config struct {
	Source       string    `json:"source"` // kept out of argv: provider URLs carry credentials
	Fetch        fetchOpts `json:"fetch"`
	ReadTimeout  int       `json:"read_timeout"`  // seconds without a byte before the connection counts as lost
	ReconnectSec int       `json:"reconnect_sec"` // how long a lost source is retried; 0 = exit at once
	// the channel's other sources, in the order to try them (failover.go); none: as before
	Failover *failoverConfig `json:"failover"`
	// clock repair (clock.go): auto (default), off, always
	ClockRepair string `json:"clock_repair"`
	// the status file (status.go) and the label of the source golive starts with
	Status string `json:"status"`
	Label  string `json:"label"`
	// the file the panel writes to send the channel back to a source of the list (back.go)
	Back string `json:"back"`
	// no held picture while the source is away (hold.go)
	NoHold bool `json:"no_hold"`
}

func logf(format string, a ...any) {
	fmt.Fprintf(os.Stderr, time.Now().Format("2006/01/02 15:04:05")+" [golive] "+format+"\n", a...)
}

func main() {
	var (
		source   = flag.String("source", "", "source URL (http or https)")
		cfgPath  = flag.String("config", "", "JSON file with fetch options")
		playlist = flag.String("playlist", "", "playlist path: <dir>/<id>_.m3u8")
		segment  = flag.String("segment", "", "segment path pattern: <dir>/<id>_%d.ts")
		hlsTime  = flag.Int("hls-time", 10, "target segment duration, seconds")
		initTime = flag.Int("hls-init-time", -1, "duration of the first hls-list-size segments (default: min(2, hls-time))")
		listSize = flag.Int("hls-list-size", 6, "segments listed in the playlist")
		keep     = flag.Int("hls-delete-threshold", 3, "extra segments kept on disk")
		progress = flag.String("progress", "", "progress file (appended)")
		ingest   = flag.String("ingest", "", "fanout ingest unix socket")
		playout  = flag.String("playout", "", "playout config (JSON): play prepared TS files as a live channel")
		showVer  = flag.Bool("version", false, "print the version")
	)
	flag.Parse()
	if *showVer {
		fmt.Println(version)
		return
	}
	if *initTime < 0 {
		*initTime = min(2, *hlsTime)
	}
	if *playout != "" {
		if err := runPlayout(*playout, *playlist, *segment, *hlsTime, *initTime, *listSize, *keep, *progress, *ingest); err != nil {
			logf("%v", err)
			os.Exit(1)
		}
		return
	}
	if err := runInit(*source, *cfgPath, *playlist, *segment, *hlsTime, *initTime, *listSize, *keep, *progress, *ingest); err != nil {
		logf("%v", err)
		os.Exit(1)
	}
}

// run is runInit with no fast first segments (kept for the tests).
func run(source, cfgPath, playlist, segment string, hlsTime, listSize, keep int, progressPath, ingestPath string) error {
	return runInit(source, cfgPath, playlist, segment, hlsTime, 0, listSize, keep, progressPath, ingestPath)
}

func runInit(source, cfgPath, playlist, segment string, hlsTime, initTime, listSize, keep int, progressPath, ingestPath string) error {
	if playlist == "" || segment == "" {
		return errors.New("--playlist and --segment are required")
	}
	if strings.Count(segment, "%d") != 1 {
		return errors.New("--segment must contain one %d")
	}
	cfg := config{ReadTimeout: 15, ReconnectSec: 40}
	if cfgPath != "" {
		raw, err := os.ReadFile(cfgPath)
		if err != nil {
			return fmt.Errorf("config: %w", err)
		}
		if err := json.Unmarshal(raw, &cfg); err != nil {
			return fmt.Errorf("config: %w", err)
		}
		if cfg.ReadTimeout <= 0 {
			cfg.ReadTimeout = 15
		}
	}
	if source == "" {
		source = cfg.Source
	}
	if source == "" {
		return errors.New("no source: give --source or \"source\" in --config")
	}
	dir, plName := splitPath(playlist)
	segDir, segPattern := splitPath(segment)
	if segDir != dir {
		return errors.New("--playlist and --segment must be in the same directory")
	}
	w := &hlsWriter{dir: dir, playlist: plName, pattern: segPattern, listSize: listSize, keep: keep}

	var ing *ingestWriter
	if ingestPath != "" {
		ing = newIngest(ingestPath)
		defer ing.close()
	}
	prog := newProgress(progressPath)
	seg := newSegmenter(float64(max(1, hlsTime)), func(data []byte, dur float64, disc bool) error {
		if err := w.write(data, dur, disc); err != nil {
			return fmt.Errorf("write HLS: %w", err)
		}
		return nil
	})
	seg.logf = logf
	fix := newClockFix(cfg.ClockRepair, logf)
	lw := newLoopWatch()
	seg.initTime = float64(initTime)
	seg.initCount = max(1, listSize)

	client, err := httpClient(cfg.Fetch)
	if err != nil {
		return err
	}
	window := time.Duration(cfg.ReconnectSec) * time.Second
	stall := time.Duration(cfg.ReadTimeout) * time.Second

	// The first connection fails fast, so core can fail over to the next source
	// (or, with failover, golive tries the channel's other sources itself).
	// Once data has flowed, a drop is retried here like ffmpeg's -reconnect: the
	// numbering goes on and the playlist marks a discontinuity, so clients stay.
	fo := newFailover(cfg.Failover, source)
	st := fo.status()
	if st == nil {
		st = newEngineStatus(cfg.Status, cfg.Label)
		st.write()
	}
	switchWait := min(stall, 8*time.Second) // a source switched to answers fast, or it is skipped
	body, ctype, err := connect(client, source, cfg.Fetch, stall)
	if err != nil {
		if !fo.active() || window <= 0 {
			return err
		}
		logf("source did not answer: %v; trying the channel's other sources", err)
		if body, err = fo.next(client, cfg.Fetch, switchWait, time.Now().Add(window), err); err != nil {
			return err
		}
		source, ctype = fo.current.URL, "switched"
	}
	logf("v%s connected (%s), segments of %d s, the first %d of %d s", version, ctype, hlsTime, seg.initCount, initTime)
	out := newOutput(seg, ing, prog, !cfg.NoHold)
	defer out.close()
	var bw *backWatch
	if fo.active() {
		bw = newBackWatch(cfg.Back, backPoll)
		defer bw.close()
	}
	for {
		lastData, err := session(body, stall, out, fix, lw, st, fo.canSwitch, bw.pending)
		var back backRequest
		if errors.As(err, &back) {
			out.discontinuity()
			fix.reset()
			lw.reset()
			b, berr := fo.switchTo(client, cfg.Fetch, switchWait, back.label, "back to "+back.label+", nobody watching")
			if berr == nil {
				body, source = b, fo.current.URL
				out.newSource()
				continue
			}
			logf("back to %s failed: %v; staying on %s", back.label, berr, fo.current.Label)
			fo.backFailed(back.label, berr)
			if body, _, err = connect(client, source, cfg.Fetch, stall); err == nil {
				continue
			}
			lastData = time.Now()
		}
		if !isRetryable(err) || window <= 0 {
			return err
		}
		out.discontinuity()
		fix.reset()
		lw.reset()
		deadline := lastData.Add(window)
		// With failover the lost source gets switch_after seconds, not the whole window.
		retryUntil := deadline
		if fo.active() {
			retryUntil = lastData.Add(min(fo.switchAfter(), window))
			logf("source lost: %v; reconnecting for up to %s, then the next source", err, fo.switchAfter())
		} else {
			logf("source lost: %v; reconnecting for up to %s", err, window)
		}
		backoff := 500 * time.Millisecond
		attempts := 0
		tryOthers := fo.active()
		for {
			if tryOthers && (time.Now().Add(backoff).After(retryUntil) || hardFailure(err)) {
				var nerr error
				if body, nerr = fo.next(client, cfg.Fetch, switchWait, deadline, err); nerr == nil {
					source = fo.current.URL
					out.newSource()
					break
				}
				// No other source (or flapping): the source we have gets the rest of the window.
				logf("%v; reconnecting %s until the window ends", nerr, fo.current.Label)
				tryOthers = false
				retryUntil = deadline
			}
			if time.Now().Add(backoff).After(retryUntil) {
				return fmt.Errorf("source gone for %s (%d reconnect attempts): %w", window, attempts, err)
			}
			time.Sleep(backoff)
			attempts++
			if body, _, err = connect(client, source, cfg.Fetch, stall); err == nil {
				logf("reconnected after %.1f s (attempt %d)", time.Since(lastData).Seconds(), attempts)
				break
			}
			if attempts == 1 {
				logf("reconnect failed: %v; retrying", err)
			}
			backoff = min(backoff*2, 2*time.Second) // back within ~2 s of the provider, gently
		}
	}
}

// httpStatus is a source's answer other than 200.
type httpStatus struct{ code int }

func (e httpStatus) Error() string { return fmt.Sprintf("source answered HTTP %d", e.code) }

// notTS is an answer of 200 that is not MPEG-TS (a provider's refusal page).
type notTS struct{ msg string }

func (e notTS) Error() string { return e.msg }

// retryable marks source-side failures a reconnect may cure.
type retryable struct{ error }

func (e retryable) Unwrap() error { return e.error }

func isRetryable(err error) bool {
	var r retryable
	return errors.As(err, &r)
}

// connect opens the source and accepts it only once its first bytes are
// MPEG-TS: providers answer some refusals (connection limit, expired line)
// with HTTP 200 and an HTML page. An HLS answer is fatal, the rest retryable.
func connect(client *http.Client, source string, f fetchOpts, wait time.Duration) (io.ReadCloser, string, error) {
	req, err := http.NewRequest(http.MethodGet, source, nil)
	if err != nil {
		return nil, "", fmt.Errorf("source URL: %w", err)
	}
	applyHeaders(req, f)
	resp, err := client.Do(req)
	if err != nil {
		return nil, "", retryable{fmt.Errorf("source: %s", redactErr(err))}
	}
	ct := resp.Header.Get("Content-Type")
	if resp.StatusCode != http.StatusOK {
		resp.Body.Close()
		return nil, "", retryable{httpStatus{resp.StatusCode}}
	}
	if strings.Contains(ct, "mpegurl") {
		resp.Body.Close()
		return nil, "", fmt.Errorf("source is an HLS playlist (%s): this version reads MPEG-TS only", ct)
	}
	br := bufio.NewReaderSize(resp.Body, 256<<10)
	timer := time.AfterFunc(wait, func() { resp.Body.Close() })
	head, perr := br.Peek(pktSize * 3)
	timer.Stop()
	if !looksTS(head) {
		resp.Body.Close()
		if len(head) == 0 && perr != nil {
			return nil, "", retryable{fmt.Errorf("source answered HTTP 200 (%s) but sent nothing in %s", ct, wait)}
		}
		return nil, "", retryable{notTS{fmt.Sprintf("source answered HTTP 200 (%s) but no MPEG-TS: %q", ct, snippet(head))}}
	}
	return readCloser{br, resp.Body}, ct, nil
}

type readCloser struct {
	io.Reader
	io.Closer
}

// looksTS: three sync bytes 188 apart within the first packet.
func looksTS(b []byte) bool {
	for i := 0; i < pktSize && i+2*pktSize < len(b); i++ {
		if b[i] == 0x47 && b[i+pktSize] == 0x47 && b[i+2*pktSize] == 0x47 {
			return true
		}
	}
	return false
}

// snippet is the readable start of a non-TS answer (the provider's message), tags removed.
func snippet(b []byte) string {
	t := regexp.MustCompile(`(?s)<[^>]*>`).ReplaceAllString(string(b), " ")
	t = strings.Join(strings.Fields(strings.Map(func(r rune) rune {
		if r < 0x20 || r == 0x7f || r == 0xfffd {
			return ' '
		}
		return r
	}, t)), " ")
	if len(t) > 120 {
		t = t[:120] + "…"
	}
	return t
}

// session reads one connection until it fails; it returns when data last arrived.
func session(body io.ReadCloser, stall time.Duration, o *output, fix *clockFix, lw *loopWatch, st *engineStatus, canSwitch func() bool, back func() string) (time.Time, error) {
	defer body.Close()
	lastData := time.Now()
	var stalled atomic.Bool
	// read watchdog: no byte for read_timeout seconds ends the connection
	watch := time.AfterFunc(stall, func() { stalled.Store(true); body.Close() })
	defer watch.Stop()
	fail := func(err error) (time.Time, error) {
		if stalled.Load() {
			return lastData, retryable{fmt.Errorf("no data from the source for %s", stall)}
		}
		if errors.Is(err, io.EOF) || errors.Is(err, io.ErrUnexpectedEOF) {
			return lastData, retryable{errors.New("the source closed the connection")}
		}
		return lastData, retryable{fmt.Errorf("source read: %s", redactErr(err))}
	}
	r := bufio.NewReaderSize(body, 256<<10)
	pkt := make([]byte, pktSize)
	synced := false
	for n := 0; ; n++ {
		if !synced {
			if err := resync(r); err != nil {
				return fail(err)
			}
			synced = true
		}
		if _, err := io.ReadFull(r, pkt); err != nil {
			return fail(err)
		}
		if n%64 == 0 {
			watch.Reset(stall)
			lastData = time.Now()
			if back != nil {
				if l := back(); l != "" {
					return lastData, backRequest{l}
				}
			}
		}
		if pkt[0] != 0x47 {
			synced = false
			continue
		}
		if lw != nil {
			if msg, ended := lw.process(pkt); msg != "" {
				st.loopStart(msg)
				if canSwitch != nil && canSwitch() {
					return lastData, retryable{looping{msg}}
				}
				logf("%s; no other source to switch to, staying on it", msg)
			} else if ended {
				st.loopEnd("")
				logf("source no longer looping")
			}
		}
		out := pkt
		if fix != nil {
			var splice bool
			if out, splice = fix.process(pkt); splice {
				o.splice()
			}
		}
		if err := o.write(out); err != nil {
			return lastData, err // a disk write error is not the source's
		}
	}
}

// resync drops bytes until three packet sync bytes line up.
func resync(r *bufio.Reader) error {
	for {
		b, err := r.Peek(pktSize*2 + 1)
		if err != nil {
			return err
		}
		if b[0] == 0x47 && b[pktSize] == 0x47 && b[pktSize*2] == 0x47 {
			return nil
		}
		if _, err := r.Discard(1); err != nil {
			return err
		}
	}
}

func splitPath(p string) (string, string) {
	i := strings.LastIndex(p, "/")
	if i < 0 {
		return ".", p
	}
	return p[:i], p[i+1:]
}

func httpClient(f fetchOpts) (*http.Client, error) {
	tr := http.DefaultTransport.(*http.Transport).Clone()
	tr.ResponseHeaderTimeout = 15 * time.Second
	if f.Proxy != "" {
		pu, err := url.Parse(f.Proxy)
		if err != nil || pu.Host == "" {
			return nil, errors.New("the stream's proxy setting is not a valid URL")
		}
		tr.Proxy = http.ProxyURL(pu)
	}
	tr.DialContext = (&net.Dialer{Timeout: 10 * time.Second, KeepAlive: 30 * time.Second}).DialContext
	return &http.Client{Transport: tr}, nil // no overall timeout: the body is endless
}

func applyHeaders(req *http.Request, f fetchOpts) {
	req.Header.Set("User-Agent", "VLC/3.0.20 LibVLC/3.0.20")
	for _, line := range strings.Split(strings.ReplaceAll(f.Headers, "\r", ""), "\n") {
		if k, v, ok := strings.Cut(line, ":"); ok && strings.TrimSpace(k) != "" {
			req.Header.Set(strings.TrimSpace(k), strings.TrimSpace(v))
		}
	}
	if f.UserAgent != "" {
		req.Header.Set("User-Agent", f.UserAgent)
	}
	if f.Cookie != "" {
		req.Header.Set("Cookie", f.Cookie)
	}
}

// redactErr keeps the source's credentials (often in the URL path) out of the stream log.
func redactErr(err error) string {
	var ue *url.Error
	if errors.As(err, &ue) {
		return ue.Op + ": " + ue.Err.Error()
	}
	return err.Error()
}
