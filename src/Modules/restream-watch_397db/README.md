# Restream Watch

Keeps restreamer lines to their own servers. A restreamer line with 100
connections that its partner shares out (10 connections from the partner's
servers, 45 from other people) is invisible to the panel today, because every
check skips restreamer lines. Restream Watch fixes that with the line's own
**allowed IPs**, which the core already enforces.

Admin only (Lines → Restream Watch). Resellers do not see it.

## How it works

1. **Turning protection on.** For a restreamer line the page offers the
   addresses it used in the last 7 days (`lines_activity`), and those
   connected now. Those connected an hour or more, or connected now, are
   chosen. The line's allowed IPs become the addresses it already had plus the
   chosen ones. The core then refuses every other address (`IP_BAN`).
2. **New addresses.** Every minute `cron:restream_watch` reads the new
   `IP_BAN` refusals of protected lines from `lines_logs`. Every refusal is
   one attempt. A new address is then:

   | The new address | What happens | Notification |
   | --- | --- | --- |
   | Keeps trying from a restream tool (3 refusals over at least 3 minutes) and is the only new one in the hour | Added to the line's allowed IPs | "New address added" |
   | Is the second (or later) new address within an hour | Stays refused; the known servers carry on | Red: "New addresses blocked" |
   | Comes from a player, an app or a browser (not a restream tool) | Stays refused until the administrator lets it in | "Player refused" |
   | Stops trying for an hour | Stays refused | "Tried and gave up" |

   The delay is deliberate. A restreamer's panel retries by itself and gets
   through. Someone who tests a stolen line in a player sees it fail a couple
   of times, usually gives up, and keeps it as a dead line, while the
   administrator gets the address, its ISP and the program, and can change
   the line's password before it is used.
3. **The first hours.** For 24 hours after protection is turned on, the rule
   for two new addresses does not apply, so a server the 7-day list missed is
   learned by itself, one by one, each with a notification.
4. **Unused addresses.** Once an hour the allowed addresses' last connection is
   updated from `lines_activity` and `lines_live`. A learned address unused for
   30 days is taken off. The administrator's own addresses never are.
5. **The line's list is the truth.** An address someone put in the line's
   allowed IPs by hand is kept as the administrator's. An address someone took
   off by hand stays off: it is refused and not learned again.
6. **Turning protection off** puts back only the administrator's own
   addresses: those the line had, and those added by hand since. With none,
   the line is open to every address again. Uninstalling the module turns
   protection off on every line first.

Every value (attempts, minutes, the hour, the first hours, the 30 days, the
list of restream tools) is under **Settings** on the page.

## The other lines (0.2): notifications only

Lines that are not restreamer lines are never refused or changed by the
module; it only tells the administrator (Notifications tab, and Overview).
Every minute the open connections are noted per line and address
(`restream_watch_seen`, kept a day; with or without Redis, and without
*Save closed connections*). From them:

| What | When | Notification |
| --- | --- | --- |
| Restream tool | A normal line used by a restream tool (the same list of user agents: ffmpeg, panels...) | Yellow "Restream tool", once per line and address a week |
| Resale | Within `resale_window_minutes` (60), more addresses than the line's connections plus `resale_extra_ips` (2), or `resale_countries` (2) countries or more | Yellow "Resale", once per line a day |
| Hidden restreamer | The line is watched from an address that runs an Xtream-style panel | Red "Hidden restreamer", once per line and address a week |

To find hidden restreamers each address seen is asked once a day, a few per
minute (`probe_per_run`, 10), on a few ports (`probe_ports`: 80, 8080, 25461,
8000, 8880, 2082, 2095) for `/player_api.php` without an account: XC_VM, XUI
and Xtream UI answer it with their `user_info` / `server_info` JSON even
then. 2 s to connect, 4 s at most, all at once. Private addresses and the
panel's own servers are never asked. The answers are kept in
`restream_watch_hosts`. `probe` = 0 turns the asking off (the user agent
check stays), `watch_others` = 0 turns this whole part off.

## Core change

`auth.php` and `RtmpViewerAuth` log a restreamer line's `IP_BAN` refusal even
when client logs are off (`client_logs_save`), so the module always sees its
attempts. Nothing else in the core changes; the module adds nothing to the
streaming path.

## Disabling the module

While the module is disabled its cron does not run: the protected lines keep
their allowed IPs, and a new server of the partner is refused without a
notification. Turn protection off on the lines first, or uninstall the
module, which does it.

## Tables

`restream_watch_lines` (protected lines, with the list they had),
`restream_watch_ips` (every address the module knows: state, source,
attempts, program, ISP), `restream_watch_events` (notifications, kept 90
days), `restream_watch_settings` (settings and the `lines_logs` cursor),
`restream_watch_seen` (the other lines' addresses of the last day) and
`restream_watch_hosts` (what answered at each address asked, kept to ask
again a day later).

## Overview

`RestreamWatchService::attention()` gives the unread red and warning
notifications of the last day, for the Overview module's "Needs attention".
