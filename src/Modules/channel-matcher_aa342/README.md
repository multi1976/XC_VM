# Channel Matcher

EPG and logos for many channels at once, reviewed before they are stored.
**Content → Streams → Channel Matcher** (needs `edit_stream`), and a
**Find logo** tab in Edit Stream.

## EPG

Pick a category and an EPG source (or every source), and whether channels that
already have EPG are included, then **Find matches**. Each row has the best
matches in the source and how alike the names are:

- **90% or more**: ticked for you;
- **70–89%**: for you to check (not ticked);
- **below 70%**: no match worth taking.

Names are compared without a country prefix (`AL:`, `|AL|`, `AL -`), quality
tags (HD, FHD, 4K, HEVC…), accents (ë → e, ç → c) and punctuation, word by
word and as a whole; the EPG channel's id helps too (`TopChannel.al`).
**Numbers must agree**: RTSH 1 never matches RTSH 2, nor Kanal 1 its +1.

**On air in that guide** shows what the proposed EPG channel is airing now and
next: the quickest way to catch a wrong match. It comes from a preview the EPG
cron keeps of every channel of every source (`tmp/epg_preview/<source>.json`),
so a source shows it after its next reload.

Any row can take another match from its list, or one found with **Search**.
**Apply** stores the ticked rows; the guide appears with the next EPG reload.
**Undo** puts back what the last apply changed. A channel that takes its guide
from an EPG selection (Edit Stream) is left alone.

## Logos

The logos the panel already knows, by channel name: those of your providers'
channels (`providers_streams`) and of the EPG sources' channels (the cron now
keeps each one's `<icon>`). Nothing is picked for you: click the right logo
for each channel, then **Apply**. A logo taken is kept on the panel (jpg, png);
one that cannot be (another format, the host does not answer) is kept as a
link. Only a logo a provider or an EPG source has can be taken. **Undo** puts
back the logos the last apply replaced.

In Edit Stream, **Find logo** searches the same logos for the stream's name;
**Use this logo** puts it in the Logo field, and Save stores it.

Previews go through the panel's own image resizer (`./resize`), which refuses
private addresses: your browser does not fetch the providers' hosts.

## Core changes it relies on

- `epg_channels.icon` (migration `902_add_epg_channel_icon`), filled by the EPG cron.
- `EPG::getData()` keeps a preview of the programmes, written by
  `EpgCronJob::writePreview()`.
