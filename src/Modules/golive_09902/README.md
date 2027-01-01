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

## What the engine does (live)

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

## Created channels: playout (0.4)

A created channel whose Transcoding Profile is **Playout - No Re-encode
(golive)** plays without ffmpeg and without re-encoding video:

- `console.php created` prepares every film once: video copied, audio copied
  when it is AAC 48 kHz stereo and otherwise made so, timestamps from 0
  (`XcVm\Domain\Stream\PlayoutPrep`). With the switch on, it also makes an
  8 s "Up next" card before each film: the next film's poster (or a frame of
  it) blurred behind its title, year and length and the three films after it,
  with a short generated chime.
- Core starts the channel on `playout://<id>/<epoch>`; this driver hands the
  engine the prepared list (`<id>_.info`) and the epoch.
- The engine plays the list in a loop from where the clock says the channel is
  (`(now - epoch) mod length`), moves every PTS/DTS/PCR onto one continuous
  timeline (each film starts where the previous one really ended), keeps the
  continuity counters running and marks `#EXT-X-DISCONTINUITY` before each film,
  so films of any size and frame rate follow each other.
- The channel's EPG counts each card as part of the film after it.

Only on MAIN: on a load balancer the same
prepared films play through ffmpeg's concat.

## Switching to another source inside the process (0.5)

When the channel has other sources Source Health (0.10.0 or later) lets
through, golive no longer exits when its source is lost: it reconnects the
source for 10 s, then goes on with the next source, and the HLS numbering and
the playlist go on with a discontinuity, as after a reconnect. Players stay on
the channel. A 401, 403, 404, 410 or a page instead of video switches at once.

- **Which sources** (`GoliveFailover`, from `source_health_scores`): never one
  Source Health keeps out (dead, down, loop, a score under its threshold);
  the same format first (video codec, size, audio codec), then the same codecs
  in another size; another codec is left to the panel's restart. The better
  score first; scores within 10 points, and sources not scored yet, keep the
  panel's order. An account the provider says is full is skipped (one
  connection on the lost source's own account is golive's own: it closes that
  source before it opens the next).
- **Never two connections**: the lost source is closed before the next is tried.
- **Not back and forth**: a source that failed is not tried again for 10
  minutes; after 3 switches in 15 minutes golive stops switching and leaves
  the channel to the panel, as before (`flapping` in the stream's log).
- **Nothing changes** without Source Health, without a score row for the
  stream, or when the starting source's format is not known yet.
- **Reported**: the engine writes `TMP_PATH golive/<id>.status.json` (the
  source it plays and its last switch, labels only, never a URL);
  `cron:golive_status` (every minute) writes each switch once to the stream
  log as *Source Switch (in process)* and sets the panel's current source.

No return to the first source yet: the channel comes back to it at its next
restart (the daily Auto-Restart, for example).

## Clock repair (0.6)

Some providers send video whose timestamps run at the wrong speed (50 frames
a second stamped 40 ms apart: players show it in slow motion) and audio whose
timestamps are minutes away from the video's (players drop the sound or never
sync). It happens with ffmpeg and with golive alike, in every player, because
both pass the provider's timestamps through. golive 0.6 measures every clock
(video, each audio track, PCR) against the time the packets actually arrive,
and repairs a clock that is plainly wrong (`engine/clock.go`):

- **When.** A clock that runs more than 10 % faster or slower than real time on
  a steady rate for 60 s (the rate is the median of 5-second pieces, and 75 %
  of them must agree: one stall or burst does not count, a source that keeps
  freezing is not steady and is left to the segmenter's clock), or audio more
  than 2 s from the video for 30 s. The first 15 s of a connection (the
  provider's prebuffer burst) are not measured.
- **How.** Each wrong clock is scaled to real time, the factor snapped to a
  ratio of standard rates (25 → 50 fps is ×0.5); audio and PCR start at the
  video's time. An audio offset under 1 s (the source's own lip sync) is kept.
  Only the PTS/DTS/PCR bytes change: same packets, nothing re-encoded.
- **Where.** In the HLS segments and in the stream to the fanout (MPEG-TS),
  alike. It starts on a video keyframe: the HLS segment is cut there with a
  discontinuity and the PCR carries the discontinuity flag, so players resync
  once. It lasts until the connection ends; a reconnect or a source switch
  measures again.
- **Log.** One line when it starts, with what was measured, e.g.
  `clock repair on (video 2.00x real time): video ×0.5; audio 257 ×0.5, -0.36 s
  from the video`. `GOLIVE_CLOCK_DEBUG=1` in the engine's environment logs the
  measurement every 5 s.
- **Per channel:** `console.php golive:clock <stream id> auto|off|always`
  (table `golive_options`; no row = auto). Off never touches the timestamps;
  always repairs after 20 s and from 2 % / 1 s. `golive:clock` alone lists the
  channels not on auto. It applies at the channel's next start. Playout
  channels are not affected (they make their own timestamps).
- **Burst guard (0.7).** A source that sends faster than real time (more
  than 65 frames a second over the window: a catch-up burst, not a wrong
  clock) is left as it is, logged once: `source sends faster than real time
  (90 frames/s): not a clock error, left as it is`.

## Looping sources and on-demand start (0.7)

- **Loop detection** (`engine/loop.go`). Some providers, when their own input
  dies, replay the last minutes or a still picture with fresh timestamps:
  the channel looks alive and nothing restarts it. golive hashes the start of
  every video keyframe and, after the first 15 s of a connection, decides
  every 5 s over the last 60 s: at least 5 repeated keyframes, and more than
  half of them repeats, is a loop. A live channel (every keyframe new) or a
  single replayed clip is not.
- **What it does.** If the channel has another source that is not failed or
  flapping, golive switches to it (the 0.5 failover) and logs
  `switch to source N: source looping: 31 of 31 keyframes repeat in 60 s`.
  With no other source (or all of them looping), it only logs
  `source looping: ...; no other source to switch to, staying on it`, and
  `source no longer looping` when new pictures come back. Nothing is cut off.
- **On-demand start.** For an on-demand channel the panel no longer opens a
  test connection to the source before starting golive (the engine checks it
  on its own first connection and fails over at once if it is not MPEG-TS):
  one connection to the provider instead of two, about a second sooner.
  Always-on channels keep the check. And when the fanout serves the channel,
  `live.php` hands the viewer over as soon as the fanout has data, without
  waiting for the first `_0.ts` segment file.

## Loops in Overview, 407 (0.7.1)

- **Loops are kept.** The engine writes the loop it found to its status file
  (`tmp/golive/<id>.status.json`, field `loop`: since, source, msg,
  switched_to, ended), also on a channel with no other source. Every minute
  `cron:golive_status` copies it to the table `golive_loops` (a row per loop,
  open while `ended` is 0; kept 7 days) and logs it on the stream once:
  `SOURCE_LOOP` (`source 1: 7 of 7 keyframes repeat in 60 s; no other source,
  stayed on it` or `…; switched to source 3`) and `SOURCE_LOOP_END`
  (`source 1: new pictures again` / `source 1: left for source 3`). A loop
  still open when the engine stops reporting it (the channel stopped) ends
  when it was last seen. Overview reads `GoliveLoops::recent()`: open loops
  first, then those that ended in the last 24 h.
- **HTTP 407.** Some providers close the connection after a few minutes and
  then answer 407 for ~20 s. With another source in the list golive now
  switches at once, as for 401/403/404/410, instead of reconnecting for
  `switch_after` seconds; with none it keeps reconnecting as before.

## Back to source 1, held picture (0.8)

- **Back to source 1 when nobody watches.** After a switch the channel stays on
  the source it went to. Every minute `cron:golive_status` looks at the
  channels golive moved: when the channel is on another source than its first,
  the last switch was 10 minutes ago or more, Source Health finds source 1 fine
  (`source_health_scores`: not excluded, audit `ok`), source 1 is in the
  engine's failover list and **nobody watches** (no viewer on this server, no
  server restreaming it from here; viewers not known = no), it writes
  `tmp/golive/<id>.back` ("source 1"). The engine reads it within 5 s, closes
  the source it plays and connects to source 1 (one connection at a time, as
  always): `switched from source 2 to source 1 (back to source 1, nobody
  watching)`, logged on the stream like any switch. If source 1 does not
  answer, the engine goes straight back to the source it had. A channel watched
  all day stays on its backup until its next restart (06:00), which starts on
  source 1 anyway; an on-demand channel always starts on source 1.
  Since 0.8.2 the engine writes in its status file the sources it can go back
  to (`back_to`: the source it started with and its failover list; before, a
  channel that started on source 1 could never go back to it) and a way back
  that failed (`back_failed`); the cron reads `back_to` and does not ask again
  for 10 minutes after a failure (before: once a minute, with a line each time).
- **Held picture.** When the source sends nothing for 8 s (a drop, a reconnect,
  407, a switch), players get the last keyframe again once a second, with
  timestamps going on in real time, PAT/PMT and PCR, and AAC-LC silence when
  the sound is AAC (mono or stereo; other sound: picture only), in HLS and in
  the stream to the fanout. Players stay on the channel instead of giving up.
  When the source is back the segment is cut and marked as a discontinuity,
  like after any reconnect: `no data from the source for 8s: holding the last
  picture` ... `source back after 6 s of held picture`. Shorter gaps are the
  player buffer's (0.8.1): a source that sends in bursts (2 s of data, 3 s of
  nothing) loses no frame, it is only late, and holding its picture put its own
  frames behind the held ones every few seconds. A hold over within 10 s doubles
  the wait for the next one (up to 30 s; `the next hold waits 16s` in the log),
  back to 8 s after 10 calm minutes. Only a short hold that comes again within
  10 minutes of the last one says `it sends in bursts` (0.8.3): Source Health
  counts that line, and one short gap in hours is not a bursty source.
  When golive moves to another source (failover or the way back), the new
  source starts with the 8 s wait and no short hold behind it, and the hold
  that the switch ended logs `picture back after N s of held picture, on the
  new source` (0.8.4): it says nothing about the new source. Nothing is decoded or
  encoded (the keyframe is the source's own access unit). `"no_hold": true` in
  the engine config turns it off.

## Update an installed module

```bash
cd /root/golive-src && git pull && bash src/Modules/golive_09902/update.sh
```

Then restart the golive channels from the panel. Do not run `console.php
status` for an update.

## On a load balancer (0.9)

The module's `environment` is `any` and its source drivers are allowed on load
balancers, so installing or updating it on MAIN also sends it to every load
balancer, and a channel with a golive source can be assigned straight to one: the
engine runs there and reads the provider from there. MAIN carries no video.

A load balancer in cluster mode 2 cannot read MAIN's database, so there:

- the channel, its options and its source numbers come from the node's own copy;
- reconnecting, the held picture and the clock repair (always `auto`) work as on MAIN;
- golive does not switch sources by itself: Source Health's scores are on MAIN.
  When the source stays away for 40 s the engine ends and the panel starts the
  next source, as before 0.5;
- a loop is written to the stream's errors, not to the stream log or Overview;
- created channels keep playing through ffmpeg's concat;
- `cron:golive_status` removes the files of channels that left the node a day ago.

## Build

```bash
cd engine && go test ./... && CGO_ENABLED=0 go build -trimpath -ldflags='-s -w -buildid=' -o ../bin/xcvm-golive .
```

The committed binary is built that way (static, linux/amd64) and is
reproducible from this source with the same Go version.
