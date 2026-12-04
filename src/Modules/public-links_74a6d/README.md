# Public Links

The links the panel gives out for the EPG and the channel icons.

**Profile → Public Links** (needs the `settings` permission).

## EPG links with a token

With *Give lines EPG links with a token* on, a line's EPG link is

    https://<EPG address>/epg.php?t=<token>

instead of `…/epg/<username>/<password>` (the playlist header) or
`…/xmltv.php?username=…&password=…` (the Lines page, the line's profile).

- The token opens that line's EPG and nothing else: it plays no stream and is
  not the line's access token. A line that expires, is disabled or banned
  gets no EPG through it either.
- A line gets its token the first time its link is given out. *Give a new
  token* (one line, by username) or *New tokens for every line* ends the old
  link at once; the line gets the new one with its next playlist.
- **EPG address**: any domain or address that reaches the panel. Empty: the
  address the playlist was asked from.
- Apps that log in with the Xtream API (`player_api.php`) build
  `xmltv.php?username=…&password=…` themselves: they keep doing so. The token
  link is for M3U playlists and for apps that take the EPG link they are given.
- Where the database cannot be reached (a load balancer in cluster mode 2), a
  playlist keeps the core's own EPG link.

## Channel icons

- **Images address**: one address for every image kept on the panel
  (`s:<server>:/images/…`: icons, covers), instead of the address of the
  server that keeps it. It has to reach that server (`images/` is served from
  `/home/xc_vm/storage/images/`). The page warns when the icons are kept on
  more than one server.
- **Keep the icons from other hosts on this panel**: copies the icons of live
  channels, created channels and radio that are still links to other hosts
  into the panel's images, 25 at a time, and points the channels at the copies.
  jpg and png only; an icon that cannot be fetched keeps its link and is listed.
  New and edited channels are kept on the panel already when *Download images*
  is on in Settings.

## Where it lives

The links are the core's (`Core\Util\PublicLinks`): the settings
`epg_token_links`, `epg_base_url`, `images_base_url` and the table
`line_epg_tokens` (migration `900_add_public_links`), because the playlist and
EPG endpoints run where no module is loaded. This module is the page.
