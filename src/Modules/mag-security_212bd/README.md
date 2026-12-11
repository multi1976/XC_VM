# MAG Security

What happens at the MAG portal, for the administrator. MAG boxes are known by
their MAC, and MACs are scanned and stolen easily; the panel itself shows
little of it. This module reads the core's MAG portal log (`mag_portal_log`,
migration 903, written by `XcVm\Domain\Device\MagPortalLog`) and shows:

- **MACs tried by other boxes**: a device refused for another serial or a
  changed device lock from another country, ISP or network while the
  customer's box was in use (*Stolen MAC*); three or more refusals in 24 hours
  (*Suspicious*); a device taken from elsewhere after a reset (*Box replaced*).
- **Scanning addresses**: addresses that try many MACs in an hour, and worse,
  addresses refused for several of the panel's own devices (they hold a list).
- **Devices**: every device with where it is, its box, its protection (serial
  bound, device lock, user agent lock), when it was last used, its refusals and
  new networks; filters for exposed (no device lock, or never used),
  refused, new network and forgotten (line on, unused for 60 days).
- **A page per device**: its portal history for the last 12 months.

Read-only and admin only (`manage_mag`): it changes nothing and resellers do
not see it. What to do about a finding (turn on the device lock, give the
customer a new MAC, block an address) stays with the administrator, through
the panel's own pages. Nothing is automatic: better two people on one line
than a paying customer left without a picture.

No tables of its own. Until migration 903 has run (`console.php db:migrate`)
the page says so.

The thresholds are in `MagSecurityAnalyzer` (3 refusals a day, 20 MACs an
hour, 3 panel devices a day, 60 days unused, 24 hours around a refusal) and
are a starting point, to be tuned on what the server shows.
