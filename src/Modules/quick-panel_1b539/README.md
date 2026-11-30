# Quick Panel (phone)

One page for a phone: `/admin/quick` (Lines → Quick Panel (phone)).

- **Lines**: find a line by username, note or contact. The card shows its
  status, days left, expiry, package and who is watching now (channel, IP,
  country, player). Extend by 1, 3, 6 or 12 months, enable or disable it,
  kick its connections, share its M3U Plus link with the phone's share menu.
- **New line**: pick a line package (official, Lines ticked); username and
  password are generated unless typed. The line is made by the core's
  `LineService::process` from the package's bouquets, outputs, connections,
  duration and flags.
- **Streams**: live streams that are down, restart one or all (the core's
  Restart Down Streams selection).

Every call checks the admin's own permissions (`users`, `add_user`,
`edit_user`, `live_connections`, `streams`, `edit_stream`); writes are POST
with a per-session token. Phase 1 is for administrators; resellers come in
phase 2. No tables of its own; add the page to the phone's home screen from
the browser menu.
