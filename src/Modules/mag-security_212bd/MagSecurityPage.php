<?php

namespace XcVm\Module\MagSecurity;

/**
 * The MAG Security page: what happened at the MAG portal, from the core's
 * `mag_portal_log`. One tab per question (which MACs other boxes tried, which
 * addresses scan, every device), and a page per device with its history.
 * Read-only: the actions are links to the panel's own pages.
 */
final class MagSecurityPage {
	private const MAX_ROWS = 500;
	private const TABS = ['overview' => 'Overview', 'tried' => 'MACs tried by other boxes', 'scanners' => 'Scanning addresses', 'devices' => 'Devices'];
	private const FILTERS = ['' => 'All devices', 'exposed' => 'Exposed', 'refused' => 'With refusals', 'new_net' => 'New network', 'forgotten' => 'Forgotten'];
	private const LEVELS = [
		'stolen' => ['Stolen MAC', 'danger'], 'list' => ['Has a MAC list', 'danger'], 'scanner' => ['Scanner', 'danger'],
		'suspicious' => ['Suspicious', 'warning'], 'replaced' => ['Box replaced', 'warning'], 'ok' => ['—', 'secondary'],
	];
	private const EVENTS = [
		'login_ok' => ['Accepted from a new network', 'info'], 'bind_sn' => ['Serial bound', 'primary'], 'changed' => ['Box changed', 'info'],
		'refused_sn' => ['Refused: another serial', 'danger'], 'refused_lock' => ['Refused: device lock', 'danger'],
		'refused_type' => ['Refused: box or firmware not allowed', 'warning'], 'refused_ua' => ['Refused: user agent', 'warning'],
		'unknown_mac' => ['Unknown MAC', 'secondary'], 'reset' => ['Changed in the panel', 'dark'],
	];

	/** @param array<string, mixed> $rQuery GET parameters: view, days, filter, q, id */
	public static function render(array $rQuery, int $rNow): string {
		if (!MagSecurityRepository::ready()) {
			return '<div class="alert alert-warning mb-0">The MAG portal log is not there yet: run <code>console.php db:migrate</code> (migration 903) on the main server. The portal starts recording as soon as it exists.</div>';
		}
		$rView = (string) ($rQuery['view'] ?? '');
		if ($rView === 'device') {
			return self::devicePage((int) ($rQuery['id'] ?? 0), $rNow);
		}
		$rView = isset(self::TABS[$rView]) ? $rView : 'overview';
		$rDays = (int) ($rQuery['days'] ?? 7) === 1 ? 1 : 7;
		$rFilter = isset(self::FILTERS[(string) ($rQuery['filter'] ?? '')]) ? (string) ($rQuery['filter'] ?? '') : '';
		$rSearch = mb_substr(trim((string) ($rQuery['q'] ?? '')), 0, 64);
		$rFrom = $rNow - $rDays * 86400;

		$rEvents = MagSecurityRepository::events($rFrom);
		$rByDevice = [];
		foreach ($rEvents as $e) {
			if ($e['mag_id'] !== null) {
				$rByDevice[(int) $e['mag_id']][] = $e;
			}
		}
		$rDevices = MagSecurityRepository::devices();
		$rLive = MagSecurityRepository::live();
		$rFindings = [];
		foreach ($rDevices as $rID => $d) {
			$rFindings[$rID] = MagSecurityAnalyzer::device($d, $rByDevice[$rID] ?? [], $rLive[(int) $d['user_id']] ?? [], $rNow);
		}
		$rScanners = MagSecurityAnalyzer::scanners($rEvents, MagSecurityRepository::blocked(), $rNow);
		$rOwners = MagSecurityRepository::owners(array_column($rDevices, 'member_id'));

		$rTried = array_filter($rFindings, static fn (array $f): bool => $f['level'] !== 'ok');
		uasort($rTried, static fn (array $a, array $b): int => [MagSecurityAnalyzer::rank($b['level']), $b['last']] <=> [MagSecurityAnalyzer::rank($a['level']), $a['last']]);
		$rBad = array_filter($rScanners, static fn (array $s): bool => $s['level'] !== 'ok');
		$rCounts = ['tried' => count($rTried), 'scanners' => count($rBad)];

		$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
		$rLink = static fn (array $rArgs): string => './mag_security?' . http_build_query(array_filter($rArgs + ['days' => $rDays === 1 ? 1 : null], static fn ($v): bool => $v !== null && $v !== ''));
		$rHtml = '<ul class="nav nav-tabs mb-3">';
		foreach (self::TABS as $rKey => $rLabel) {
			$rHtml .= '<li class="nav-item"><a class="nav-link' . ($rView === $rKey ? ' active' : '') . '" href="' . $h($rLink(['view' => $rKey])) . '">' . $h($rLabel)
				. (isset($rCounts[$rKey]) ? ' <span class="badge rounded-pill ' . ($rCounts[$rKey] > 0 ? 'bg-label-danger' : 'bg-label-secondary') . '">' . $rCounts[$rKey] . '</span>' : '') . '</a></li>';
		}
		$rHtml .= '</ul><form method="get" action="./mag_security" class="d-flex flex-wrap gap-2 mb-3 align-items-center"><input type="hidden" name="view" value="' . $h($rView) . '">'
			. '<select name="days" class="form-select form-select-sm" style="width:auto"><option value="1"' . ($rDays === 1 ? ' selected' : '') . '>Last 24 hours</option><option value="7"' . ($rDays === 7 ? ' selected' : '') . '>Last 7 days</option></select>';
		if ($rView === 'devices') {
			$rHtml .= '<select name="filter" class="form-select form-select-sm" style="width:auto">';
			foreach (self::FILTERS as $rKey => $rLabel) {
				$rHtml .= '<option value="' . $h($rKey) . '"' . ($rFilter === $rKey ? ' selected' : '') . '>' . $h($rLabel) . '</option>';
			}
			$rHtml .= '</select><input type="search" name="q" value="' . $h($rSearch) . '" class="form-control form-control-sm" style="width:220px" placeholder="MAC or username">';
		}
		$rHtml .= '<button class="btn btn-sm btn-primary" type="submit">Apply</button><small class="text-muted ms-2">' . count($rDevices) . ' devices · ' . count($rEvents) . ' portal events in the window</small></form>';

		$rCtx = ['devices' => $rDevices, 'owners' => $rOwners, 'now' => $rNow, 'h' => $h];
		return $rHtml . match ($rView) {
			'tried' => self::triedTab($rTried, $rCtx),
			'scanners' => self::scannersTab($rScanners, $rDevices, $rCtx),
			'devices' => self::devicesTab($rFindings, $rFilter, $rSearch, $rCtx),
			default => self::overview($rFindings, $rTried, $rBad, $rEvents, $rLink, $rCtx),
		};
	}

	private static function overview(array $rFindings, array $rTried, array $rBad, array $rEvents, \Closure $rLink, array $rCtx): string {
		$h = $rCtx['h'];
		$rLevels = array_count_values(array_column($rTried, 'level'));
		$rTiles = [
			['MACs tried by other boxes', ($rLevels['stolen'] ?? 0), 'danger', $rLink(['view' => 'tried']), 'refused from another place while the customer\'s box was in use'],
			['Suspicious devices', ($rLevels['suspicious'] ?? 0) + ($rLevels['replaced'] ?? 0), 'warning', $rLink(['view' => 'tried']), MagSecurityAnalyzer::SUSPICIOUS_REFUSALS . '+ refusals in 24 hours, or taken from elsewhere after a reset'],
			['Scanning addresses', count($rBad), 'danger', $rLink(['view' => 'scanners']), 'addresses trying many MACs, or the panel\'s own'],
			['Exposed devices', count(array_filter($rFindings, static fn (array $f): bool => $f['exposed'] !== '')), 'secondary', $rLink(['view' => 'devices', 'filter' => 'exposed']), 'no device lock, or never used'],
			['New networks', count(array_filter($rFindings, static fn (array $f): bool => $f['new_nets'] > 0)), 'info', $rLink(['view' => 'devices', 'filter' => 'new_net']), 'devices accepted from a network they had not used'],
			['Forgotten devices', count(array_filter($rFindings, static fn (array $f): bool => $f['forgotten'])), 'secondary', $rLink(['view' => 'devices', 'filter' => 'forgotten']), 'line on, unused for ' . MagSecurityAnalyzer::FORGOTTEN_DAYS . ' days'],
		];
		$rHtml = '<div class="row g-3 mb-3">';
		foreach ($rTiles as [$rLabel, $rCount, $rColor, $rUrl, $rHint]) {
			$rHtml .= '<div class="col-sm-6 col-lg-4"><a href="' . $h($rUrl) . '" class="card h-100 border text-body"><div class="card-body py-3">'
				. '<div class="d-flex align-items-baseline gap-2"><span class="fs-3 fw-semibold' . ($rCount > 0 ? ' text-' . $rColor : '') . '">' . (int) $rCount . '</span><span>' . $h($rLabel) . '</span></div>'
				. '<small class="text-muted">' . $h($rHint) . '</small></div></a></div>';
		}
		$rHtml .= '</div>';
		$rByEvent = array_count_values(array_column($rEvents, 'event'));
		$rHtml .= '<h6 class="mb-2">Portal events in the window</h6><div class="d-flex flex-wrap gap-2">';
		foreach (self::EVENTS as $rKey => [$rLabel, $rColor]) {
			$rHtml .= '<span class="badge bg-label-' . $rColor . '">' . $h($rLabel) . ': ' . (int) ($rByEvent[$rKey] ?? 0) . '</span>';
		}
		return $rHtml . '</div>';
	}

	private static function triedTab(array $rTried, array $rCtx): string {
		if ($rTried === []) {
			return '<p class="text-muted mb-0">No device was tried by another box in this window.</p>';
		}
		$h = $rCtx['h'];
		$rHtml = '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Device</th><th>Finding</th><th>Customer\'s box</th><th>Refusals</th><th>From</th><th>Serials / boxes tried</th><th>Last</th></tr></thead><tbody>';
		foreach (array_slice($rTried, 0, self::MAX_ROWS, true) as $rID => $f) {
			$d = $rCtx['devices'][$rID];
			$rHome = $f['home'];
			$rHtml .= '<tr><td>' . self::deviceCell($rID, $d, $rCtx) . '</td>'
				. '<td>' . self::level($f['level']) . '<div class="small text-muted">' . $h($f['why']) . '</div></td>'
				. '<td>' . $h(MagSecurityAnalyzer::place($rHome)) . ($f['online'] ? ' <span class="badge bg-label-success">watching now</span>' : '') . '<div class="small text-muted">' . $h($rHome['ip']) . '</div></td>'
				. '<td>' . $f['refusals'] . '<div class="small text-muted">' . $h(self::reasons($f['reasons'])) . '</div></td>'
				. '<td>' . $f['from_ips'] . ' IP<div class="small text-muted">' . $h(implode(' · ', array_slice($f['from_places'], 0, 4))) . '</div></td>'
				. '<td>' . $h(implode(', ', array_map(static fn (string $s): string => '…' . $s, $f['sn_tails'])) ?: '—') . '<div class="small text-muted">' . $h(implode(', ', $f['boxes'])) . '</div></td>'
				. '<td class="text-nowrap">' . self::ago($f['last'], $rCtx['now']) . '</td></tr>';
		}
		return $rHtml . '</tbody></table></div>';
	}

	private static function scannersTab(array $rScanners, array $rDevices, array $rCtx): string {
		if ($rScanners === []) {
			return '<p class="text-muted mb-0">No address tried more than one MAC in this window.</p>';
		}
		$h = $rCtx['h'];
		$rHtml = '<p class="small text-muted">Addresses that tried more than one MAC. An address that hits MACs the panel has holds a list of them, which is worse than one that guesses. Block an address at <a href="./ips">Blocked IPs</a>.</p>'
			. '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Address</th><th>Finding</th><th>Place</th><th>MACs tried</th><th>Unknown MACs</th><th>Panel devices hit</th><th>Worst hour</th><th>First / last</th></tr></thead><tbody>';
		foreach (array_slice($rScanners, 0, self::MAX_ROWS, true) as $rIP => $s) {
			$rHits = array_map(static fn (int $rID): string => self::deviceLink($rID, (string) ($rDevices[$rID]['mac'] ?? '#' . $rID), $h), array_slice($s['devices'], 0, 5));
			$rHtml .= '<tr><td class="text-nowrap">' . $h($rIP) . ($s['blocked'] ? ' <span class="badge bg-label-dark">blocked</span>' : '') . '</td>'
				. '<td>' . self::level($s['level']) . '<div class="small text-muted">' . $h($s['why']) . '</div></td>'
				. '<td>' . $h(MagSecurityAnalyzer::place($s + ['ip' => ''])) . '</td><td>' . $s['macs'] . '</td><td>' . $s['unknown'] . '</td>'
				. '<td>' . $s['hits'] . ($rHits ? '<div class="small">' . implode(', ', $rHits) . (count($s['devices']) > 5 ? ' …' : '') . '</div>' : '') . '</td>'
				. '<td>' . $s['worst_hour'] . '</td><td class="text-nowrap small">' . self::ago($s['first'], $rCtx['now']) . '<br>' . self::ago($s['last'], $rCtx['now']) . '</td></tr>';
		}
		return $rHtml . '</tbody></table></div>';
	}

	private static function devicesTab(array $rFindings, string $rFilter, string $rSearch, array $rCtx): string {
		$h = $rCtx['h'];
		$rRows = array_filter($rFindings, static function (array $f, int $rID) use ($rFilter, $rSearch, $rCtx): bool {
			$d = $rCtx['devices'][$rID];
			if ($rSearch !== '' && mb_stripos((string) $d['mac'], $rSearch) === false && mb_stripos((string) ($d['username'] ?? ''), $rSearch) === false) {
				return false;
			}
			return match ($rFilter) {
				'exposed' => $f['exposed'] !== '',
				'refused' => $f['refusals'] > 0,
				'new_net' => $f['new_nets'] > 0,
				'forgotten' => $f['forgotten'],
				default => true,
			};
		}, ARRAY_FILTER_USE_BOTH);
		if ($rRows === []) {
			return '<p class="text-muted mb-0">No device matches.</p>';
		}
		uasort($rRows, static fn (array $a, array $b): int => [MagSecurityAnalyzer::rank($b['level']), $b['refusals'], $b['home']['at']] <=> [MagSecurityAnalyzer::rank($a['level']), $a['refusals'], $a['home']['at']]);
		$rHtml = '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Device</th><th>Where</th><th>Box</th><th>Protection</th><th>Last used</th><th>Refusals</th><th>New networks</th><th>Finding</th></tr></thead><tbody>';
		foreach (array_slice($rRows, 0, self::MAX_ROWS, true) as $rID => $f) {
			$d = $rCtx['devices'][$rID];
			$rProtection = [(string) $d['sn'] !== '' ? 'serial bound' : 'no serial yet', (int) $d['lock_device'] ? 'device lock' : 'no device lock'];
			if ((int) $d['lock_user_agent']) {
				$rProtection[] = 'user agent lock';
			}
			$rHtml .= '<tr><td>' . self::deviceCell($rID, $d, $rCtx) . '</td>'
				. '<td>' . $h(MagSecurityAnalyzer::place($f['home'])) . ($f['online'] ? ' <span class="badge bg-label-success">now</span>' : '') . '<div class="small text-muted">' . $h($f['home']['ip'] ?: '—') . '</div></td>'
				. '<td>' . $h((string) $d['stb_type'] ?: '—') . '<div class="small text-muted">' . $h(trim((string) $d['image_version'] . ' ' . (string) $d['hw_version'])) . '</div></td>'
				. '<td class="small">' . $h(implode(' · ', $rProtection)) . ($f['exposed'] !== '' ? '<div class="text-warning">' . $h($f['exposed']) . '</div>' : '') . '</td>'
				. '<td class="text-nowrap">' . ((int) $d['last_active'] > 0 ? self::ago((int) $d['last_active'], $rCtx['now']) : 'never') . ($f['forgotten'] ? ' <span class="badge bg-label-secondary">forgotten</span>' : '') . '</td>'
				. '<td>' . ($f['refusals'] ?: '—') . '</td><td>' . ($f['new_nets'] ?: '—') . '</td>'
				. '<td>' . ($f['level'] !== 'ok' ? self::level($f['level']) : '—') . '</td></tr>';
		}
		$rMore = count($rRows) > self::MAX_ROWS ? '<p class="small text-muted">' . (count($rRows) - self::MAX_ROWS) . ' more: narrow the search.</p>' : '';
		return $rHtml . '</tbody></table></div>' . $rMore;
	}

	/** The page of one device: what the panel knows of it and its portal history, newest first. */
	private static function devicePage(int $rID, int $rNow): string {
		$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
		$d = MagSecurityRepository::devices($rID)[$rID] ?? null;
		if ($d === null) {
			return '<p class="text-muted mb-0">No such device.</p>';
		}
		$rEvents = MagSecurityRepository::events($rNow - 365 * 86400, $rID);
		$rLive = MagSecurityRepository::live()[(int) $d['user_id']] ?? [];
		$f = MagSecurityAnalyzer::device($d, array_values(array_filter($rEvents, static fn (array $e): bool => (int) $e['time'] >= $rNow - 7 * 86400)), $rLive, $rNow);
		$rOwner = MagSecurityRepository::owners([(int) $d['member_id']])[(int) $d['member_id']] ?? '';

		$rFacts = [
			'MAC' => (string) $d['mac'], 'Line' => (string) ($d['username'] ?? '—') . ($rOwner !== '' ? ' (' . $rOwner . ')' : ''),
			'Expires' => (int) $d['exp_date'] > 0 ? date('Y-m-d', (int) $d['exp_date']) : 'never',
			'Box' => trim((string) $d['stb_type'] . ' · ' . (string) $d['image_version'] . ' · ' . (string) $d['hw_version'], ' ·'),
			'Serial' => (string) $d['sn'] !== '' ? '…' . mb_substr((string) $d['sn'], -4) . ' (bound)' : 'not bound yet',
			'Device lock' => (int) $d['lock_device'] ? 'on' : 'off', 'Where' => MagSecurityAnalyzer::place($f['home']) . ($f['home']['ip'] !== '' ? ' · ' . $f['home']['ip'] : ''),
			'Last used' => (int) $d['last_active'] > 0 ? date('Y-m-d H:i', (int) $d['last_active']) : 'never',
		];
		$rHtml = '<p><a href="./mag_security?view=devices">&larr; Devices</a></p><div class="d-flex flex-wrap justify-content-between gap-2 mb-3"><div><h5 class="mb-1">' . $h($d['mac']) . ' ' . ($f['level'] !== 'ok' ? self::level($f['level']) : '') . '</h5>'
			. ($f['why'] !== '' ? '<div class="text-muted">' . $h($f['why']) . '</div>' : '') . ($f['exposed'] !== '' ? '<div class="text-warning">' . $h(ucfirst($f['exposed'])) . '</div>' : '') . '</div>'
			. '<div><a class="btn btn-sm btn-outline-primary" href="./mag?id=' . $rID . '">Edit MAG</a></div></div>'
			. '<dl class="row mb-4">';
		foreach ($rFacts as $rKey => $rValue) {
			$rHtml .= '<dt class="col-sm-3 col-lg-2 fw-normal text-muted">' . $h($rKey) . '</dt><dd class="col-sm-9 col-lg-4">' . $h($rValue) . '</dd>';
		}
		$rHtml .= '</dl><h6 class="mb-2">Portal history, last 12 months</h6>';
		if ($rEvents === []) {
			return $rHtml . '<p class="text-muted mb-0">Nothing recorded yet.</p>';
		}
		$rHtml .= '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>When</th><th>What</th><th>From</th><th>Serial</th><th>Box</th><th>Detail</th></tr></thead><tbody>';
		foreach (array_slice(array_reverse($rEvents), 0, self::MAX_ROWS) as $e) {
			[$rLabel, $rColor] = self::EVENTS[$e['event']] ?? [$e['event'], 'secondary'];
			$rHtml .= '<tr><td class="text-nowrap">' . $h(date('Y-m-d H:i', (int) $e['time'])) . '</td><td><span class="badge bg-label-' . $rColor . '">' . $h($rLabel) . '</span></td>'
				. '<td>' . $h(MagSecurityAnalyzer::place($e)) . '<div class="small text-muted">' . $h($e['ip']) . '</div></td>'
				. '<td>' . ((string) $e['sn_tail'] !== '' ? '…' . $h($e['sn_tail']) : '—') . '</td>'
				. '<td class="small">' . $h(trim((string) $e['stb_type'] . ' ' . (string) $e['firmware'])) . '</td><td class="small">' . $h($e['detail']) . '</td></tr>';
		}
		return $rHtml . '</tbody></table></div>';
	}

	private static function deviceCell(int $rID, array $d, array $rCtx): string {
		$h = $rCtx['h'];
		$rOwner = $rCtx['owners'][(int) ($d['member_id'] ?? 0)] ?? '';
		return self::deviceLink($rID, (string) $d['mac'], $h) . '<div class="small text-muted">' . $h((string) ($d['username'] ?? '—')) . ($rOwner !== '' ? ' · ' . $h($rOwner) : '') . (empty($d['enabled']) ? ' · <span class="text-danger">off</span>' : '') . '</div>';
	}

	private static function deviceLink(int $rID, string $rMAC, \Closure $h): string {
		return '<a href="./mag_security?view=device&amp;id=' . $rID . '" class="fw-semibold">' . $h($rMAC) . '</a>';
	}

	private static function level(string $rLevel): string {
		[$rLabel, $rColor] = self::LEVELS[$rLevel] ?? [$rLevel, 'secondary'];
		return '<span class="badge bg-label-' . $rColor . '">' . htmlspecialchars($rLabel, ENT_QUOTES) . '</span>';
	}

	/** @param array<string, int> $rReasons */
	private static function reasons(array $rReasons): string {
		$rOut = [];
		foreach ($rReasons as $rEvent => $rCount) {
			$rOut[] = $rCount . ' ' . strtolower(substr(self::EVENTS[$rEvent][0] ?? $rEvent, strlen('Refused: ')));
		}
		return implode(', ', $rOut);
	}

	private static function ago(int $rTime, int $rNow): string {
		if ($rTime <= 0) {
			return '—';
		}
		$s = max(0, $rNow - $rTime);
		$rText = match (true) {
			$s < 3600 => intdiv($s, 60) . ' min ago',
			$s < 86400 => intdiv($s, 3600) . ' h ago',
			default => intdiv($s, 86400) . ' days ago',
		};
		return '<span title="' . date('Y-m-d H:i', $rTime) . '">' . $rText . '</span>';
	}
}
