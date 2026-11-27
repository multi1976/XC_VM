// xcvm-golive: XC_VM source-driver engine. Reads one live MPEG-TS source over
// HTTP(S) and writes the disk HLS (and, when asked, the fanout ingest) XC_VM
// expects from a producer, in ffmpeg's place, without decoding anything.
//
// Producer contract: docs/en/development/source-drivers.md. Any exit means the
// producer ended (core restarts it or fails over); exit codes 3 and 4 are
// reserved by core and never used here.
package main

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"os"
	"strings"
	"time"
)

const version = "0.2.0"

type fetchOpts struct {
	UserAgent string `json:"user_agent"`
	Proxy     string `json:"proxy"`
	Cookie    string `json:"cookie"`
	Headers   string `json:"headers"` // CRLF-separated "Name: value" lines, as XC_VM stores them
}

type config struct {
	Source      string    `json:"source"` // kept out of argv: provider URLs carry credentials
	Fetch       fetchOpts `json:"fetch"`
	ReadTimeout int       `json:"read_timeout"` // seconds without a byte before giving up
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
	cfg := config{ReadTimeout: 15}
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
	seg := newSegmenter(float64(max(1, hlsTime)), func(data []byte, dur float64) error {
		if err := w.write(data, dur); err != nil {
			return fmt.Errorf("write HLS: %w", err)
		}
		return nil
	})
	seg.logf = logf
	seg.initTime = float64(initTime)
	seg.initCount = max(1, listSize)

	client, err := httpClient(cfg.Fetch)
	if err != nil {
		return err
	}
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, source, nil)
	if err != nil {
		return fmt.Errorf("source URL: %w", err)
	}
	applyHeaders(req, cfg.Fetch)
	resp, err := client.Do(req)
	if err != nil {
		return fmt.Errorf("source: %s", redactErr(err))
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("source answered HTTP %d", resp.StatusCode)
	}
	if ct := resp.Header.Get("Content-Type"); strings.Contains(ct, "mpegurl") {
		return fmt.Errorf("source is an HLS playlist (%s): this version reads MPEG-TS only", ct)
	}
	logf("v%s connected (%s), segments of %d s, the first %d of %d s", version, resp.Header.Get("Content-Type"), hlsTime, seg.initCount, initTime)

	// read watchdog: no byte for read_timeout seconds ends the run
	stall := time.Duration(cfg.ReadTimeout) * time.Second
	watch := time.AfterFunc(stall, cancel)
	defer watch.Stop()

	r := bufio.NewReaderSize(resp.Body, 256<<10)
	pkt := make([]byte, pktSize)
	synced := false
	for n := 0; ; n++ {
		if !synced {
			if err := resync(r); err != nil {
				return readErr(err, ctx, stall)
			}
			synced = true
		}
		if _, err := io.ReadFull(r, pkt); err != nil {
			return readErr(err, ctx, stall)
		}
		if n%64 == 0 {
			watch.Reset(stall)
		}
		if pkt[0] != 0x47 {
			synced = false
			continue
		}
		if ing != nil {
			ing.write(pkt)
		}
		if err := seg.push(pkt); err != nil {
			return err
		}
		prog.add(pktSize, seg.frames, seg.mediaUs)
	}
}

func readErr(err error, ctx context.Context, stall time.Duration) error {
	if ctx.Err() != nil {
		return fmt.Errorf("no data from the source for %s", stall)
	}
	if errors.Is(err, io.EOF) || errors.Is(err, io.ErrUnexpectedEOF) {
		return errors.New("the source closed the connection")
	}
	return fmt.Errorf("source read: %s", redactErr(err))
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
