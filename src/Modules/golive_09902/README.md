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

## What the engine does (0.2.0)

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
- Exits (exit 1) when the source closes, answers non-200, sends HLS, or sends
  nothing for 15 s; core then restarts or fails over.

Not yet: HLS sources, failover inside the engine, an offline slate.

## Build

```bash
cd engine && go test ./... && CGO_ENABLED=0 go build -trimpath -ldflags='-s -w -buildid=' -o ../bin/xcvm-golive .
```

The committed binary is built that way (static, linux/amd64) and is
reproducible from this source with the same Go version.
