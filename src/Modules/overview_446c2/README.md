# Overview

A one-screen admin dashboard, under **Dashboard → Overview** (`/overview`).
Read-only: no tables of its own, and nothing it shows is changed by opening it.

## What it shows

| Card | Source | Refresh |
|---|---|---|
| Online connections, Live streams, Down streams, Network output/input | core `api?action=stats` | 5 s |
| Servers (connections, users, streams, requests/s, traffic, CPU, memory, IO wait, disk, uptime) | core `api?action=stats` | 5 s |
| Tile lines, traffic chart, peak of the hour | core `api?action=graph_stats` (servers_stats) | 60 s |
| Needs attention: System | the core's Service Status checks (`DashboardController::statusChecks`), read at most every 50 s | 60 s |
| Needs attention: Panel | channels down, provider accounts at 90 % of their connections or more (Stream Providers, and with Source Health 0.10+ the accounts of the channels' sources: full now, near now, or full at some moment of the last 24 h), channels restarted 6+ times in 24 h, sources golive found looping (golive 0.7.1+, `GoliveLoops::recent()`: one notice per channel, red while it still loops with no other source, yellow when golive switched away or the loop ended within 24 h), lines expiring today | 60 s |
| Channel sources, last 24 h | `streams_logs` (needs *Save restart logs*): per channel which source failed, how often and why (golive's switches), how often the channel went off air, and what to do. Read at most every 50 s | 60 s |
| Active lines, Lines next 30 days, trial lines | `lines` (enabled, not expired) | 60 s |
| Channel health, most restarts | `streams_servers`, `streams_logs` (needs *Save restart logs*) | 60 s |
| Connections by country | now: open connections (`lines_live` or Redis); 7 days: `lines_activity` (needs *Save closed connections*), read at most every 5 min | 60 s |
| Live events | core `api?action=stream_events&latest=1` | 15 s |
| Library: most watched channels now | open connections (`lines_live` or Redis) | 10 min |
| Library: channels, movies and series by hours watched in 7 days | `lines_activity` (needs *Save closed connections*); episodes count for their series; cached 10 min | 10 min |
| Library: trending on TMDb this week, *In library* / *Missing* | TMDb `trending/movie/week` and `trending/tv/week` with the panel's TMDb key and language, read by the server at most every 6 h (30 min after a failure, keeping the last good lists); matched to the library by TMDb id on every answer | 10 min |

Polling stops while the browser tab is hidden.

**Restart down streams** runs the core's Quick Tools action (`restart_down_streams`) and is shown only to an
account with the Quick Tools permission. *Source audit* appears when the source-health module is installed.

The page uses the panel's own card and badge classes, so it follows the light and the dark theme, and works
on a phone.

**Channel sources** advises from how long each source played, not only from how often it failed: a backup is
called better (*Put source 2 first*) when source 1 would have failed at least twice in the time the backup played;
before that it says *Try source 2 first* and how long it played. The log names a source by its place in the list, so
a channel whose list changed counts from when Overview first saw the new one. A first source that failed under
3 times asks for nothing.

Hours watched count only the part of each connection inside the 7 days. TMDb is reached only from the server
(HTTPS, 8 s timeout, no redirects); the admin's browser never talks to TMDb, and the trending lists carry no
posters. A v4 read token in the TMDb key setting is sent as a Bearer header, a v3 key as `api_key`.

## Not yet

- Channels by engine (golive / xc_fanout / ffmpeg).
- A reseller version.
- Translations: the strings are English, like the other local modules.
