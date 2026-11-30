# golive — Go Live Engine (source driver)

Runs copy-only live channels through a small Go engine (`bin/xcvm-golive`)
instead of ffmpeg, through XC_VM's source-driver extension point
(`docs/en/development/source-drivers.md`). No core file is changed.

## Use

Write a source with the `golive` scheme in place of `http` (`golives` for `https`):

```text
http://prov.example:8080/live/u/p/123.ts   →  golive://prov.example:8080/live/u/p/123.ts
```

Sources are per source, so a stream can keep a plain `http://` backup: core
fails over from the engine to ffmpeg and back by itself.

Core keeps a channel on ffmpeg (and logs `source #N skipped: …`) when it uses
transcoding, a logo, a custom ffmpeg command, a track map, RTMP output, an
external push or a delay. The stream list shows the producer as **module**.

## What the engine does (0.3.1)

- One HTTP(S) GET of an MPEG-TS source, with the stream's user agent, proxy,
  cookie and headers. The source URL and those options are passed in a 0600
  file under `tmp/golive/`, never in argv (provider URLs carry the account).
- Disk HLS as the producer contract asks: `<id>_N.ts` from 0, cut on video
  keyframes (H.264, HEVC, MPEG-2; audio-only sources cut on audio), PAT/PMT at
  the head of every segment, atomic writes, `delete_threshold` kept.
- Fast start like core's ffmpeg (`-hls_init_time`): the first `hls_list_size`
  segments are cut at the first keyframe after 2 s, then segments of
  `seg_time`. An on-demand channel's first segment is ready in about 2 s, or
  at once when the provider sends an initial burst.
- Progress blocks: `fps` (video frames counted, nothing decoded), `bitrate`,
  `total_size`, `out_time_us` and the real `speed` (media time / wall time).
- Log lines carry the date and time.
- The fanout ingest socket when core passes one.
- Reconnects like ffmpeg's `-reconnect`: once data has flowed, a source that
  closes, errors or sends nothing for 15 s is retried (0.5, 1, 2, 2 … s) for up
  to 40 s, inside core's 60 s stall budget. Segment numbering goes on and the
  playlist marks `#EXT-X-DISCONTINUITY`, so clients stay connected. Only then
  does the engine exit; a source that fails on the first connection exits at
  once so core can fail over. Without this, three quick failed starts reached
  `stop_failures` (default 3) and core left the channel down.
- A connection counts only once its first bytes are MPEG-TS: a provider that
  refuses with HTTP 200 and an HTML page (connection limit, expired line) is a
  failure, retried like a drop, and its message is logged.
- Segments are timed by the clock when the source's timestamps stop
  advancing (seen during a provider's maintenance): before 0.3.1 such a
  source was buffered without a cut until core's stall check restarted the
  channel. One segment never holds more than 32 MB.
- `available()` tries twice, a second apart, so a provider refusing for a
  moment right after a drop is not a failed start.

Not yet: HLS sources, failover inside the engine, an offline slate, paced
fanout ingest.

## Update an installed module

```bash
cd /root/golive-src && git pull && bash src/Modules/golive_09902/update.sh
```

Then restart the golive channels from the panel. Do not run `console.php
status` for an update.

## Build

```bash
cd engine && go test ./... && CGO_ENABLED=0 go build -trimpath -ldflags='-s -w -buildid=' -o ../bin/xcvm-golive .
```

The committed binary is built that way (static, linux/amd64) and is
reproducible from this source with the same Go version.
