<?php

namespace XcVm\Module\SourceHealth;

/**
 * The Source Audit page: every source of every live stream, by state, with a
 * per-provider summary. Read-only.
 */
final class SourceAuditPage {
	private const MAX_ROWS = 1000;
	private const LABELS = [
		'dead'    => ['Dead', 'bg-label-danger', 'Off on repeated checks, or the provider says it is gone. Replace or remove.'],
		'down'    => ['Down', 'bg-label-warning', 'Failed its last check(s); not yet enough evidence to call it dead.'],
		'ok'      => ['OK', 'bg-label-success', 'Answered with media on its last check.'],
		'on_air'  => ['On air', 'bg-label-primary', 'In use by a live stream right now: up, and never checked, so the live line is not disturbed.'],
		'waiting' => ['Waiting', 'bg-label-secondary', 'Not checked yet: its provider account is in use by a live stream, and the provider has not said a connection is free (or cannot be asked). It is checked once it does.'],
		'pending' => ['Not checked yet', 'bg-label-secondary', 'Queued: sources are checked a few per provider every five minutes.'],
		'skip'    => ['Not HTTP', 'bg-label-secondary', 'Only http(s) sources are checked.'],
	];

	/** @param array<string, mixed> $rQuery the page's GET parameters (status, host) */
	public static function render(array $rQuery, int $rNow): string {
		$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
		$rView = in_array($rQuery['view'] ?? '', ['streams', 'find', 'rank', 'loops', 'aliases', 'accounts', 'changes'], true) ? (string) $rQuery['view'] : 'sources';
		$rLoopsAll = LoopGuard::all();
		$rLoopCount = array_sum(array_map(static fn (array $s): int => count(array_filter($s, static fn (array $l): bool => $l['kind'] === 'loop')), $rLoopsAll));
		$rTabs = '<ul class="nav nav-tabs mb-3"><li class="nav-item"><a class="nav-link' . ($rView === 'sources' ? ' active' : '') . '" href="./source_audit">Sources</a></li>'
			. '<li class="nav-item"><a class="nav-link' . ($rView === 'streams' ? ' active' : '') . '" href="./source_audit?view=streams">Streams</a></li>'
			. '<li class="nav-item"><a class="nav-link' . ($rView === 'find' ? ' active' : '') . '" href="./source_audit?view=find">Find sources</a></li>'
			. '<li class="nav-item"><a class="nav-link' . ($rView === 'rank' ? ' active' : '') . '" href="./source_audit?view=rank">Auto-rank ' . (AutoRank::applying() ? '<span class="badge bg-label-success">safe changes on</span>' : '<span class="badge bg-label-secondary">shadow</span>') . '</a></li>'
			. '<li class="nav-item"><a class="nav-link' . ($rView === 'loops' ? ' active' : '') . '" href="./source_audit?view=loops">Loops <span class="badge ' . ($rLoopCount > 0 ? 'bg-danger' : 'bg-label-secondary') . '">' . $rLoopCount . '</span></a></li>'
			. '<li class="nav-item"><a class="nav-link' . ($rView === 'aliases' ? ' active' : '') . '" href="./source_audit?view=aliases">Old IDs</a></li>'
			. '<li class="nav-item"><a class="nav-link' . ($rView === 'accounts' ? ' active' : '') . '" href="./source_audit?view=accounts">Provider accounts</a></li>'
			. '<li class="nav-item"><a class="nav-link' . ($rView === 'changes' ? ' active' : '') . '" href="./source_audit?view=changes">Changes &amp; undo</a></li></ul>';
		if ($rView === 'accounts') {
			return $rTabs . self::accounts($rNow);
		}
		if ($rView === 'changes') {
			return $rTabs . self::changes($rNow) . self::actionScript();
		}
		if ($rView === 'aliases') {
			return $rTabs . self::aliases($rNow);
		}
		if ($rView === 'loops') {
			return $rTabs . self::loops($rLoopsAll, $rNow) . self::actionScript();
		}
		$rState = SourceHealthRepository::auditState();
		$rAccounts = SourceHealthRepository::accounts();
		$rOnAir = SourceHealthRepository::onAirSources();
		$rLive = array_flip(array_map(static fn (string $s): string => SourceProber::key($s), $rOnAir));
		$rBusy = [];
		foreach ($rOnAir as $rSource) {
			$rBusy[(string) SourceProber::accountKey($rSource)] = true;
		}

		$rRows = [];
		$rCounts = array_fill_keys(array_keys(self::LABELS), 0);
		$rHosts = [];
		$rAccountStates = [];
		foreach (SourceHealthRepository::liveStreams() as $rStream) {
			foreach ($rStream['sources'] as $i => $rSource) {
				if ($rSource === '') {
					continue;
				}
				$rHash = SourceProber::key($rSource);
				$rAudit = $rState[$rHash] ?? null;
				$rStatus = match (true) {
					isset($rLive[$rHash])                                     => 'on_air',
					!SourceAudit::checkable($rSource)                         => 'skip',
					$rAudit !== null                                          => (string) $rAudit['status'],
					isset($rBusy[(string) SourceProber::accountKey($rSource)]) => 'waiting',
					default                                                   => 'pending',
				};
				$rStatus = isset(self::LABELS[$rStatus]) ? $rStatus : 'pending';
				$rHost = SourceAudit::host($rSource) ?: '(none)';
				$rAccountKey = SourceProber::accountKey($rSource);
				$rAccount = $rAccountKey !== null ? ($rAccounts[md5($rAccountKey)] ?? null) : null;
				$rCounts[$rStatus]++;
				$rHosts[$rHost][$rStatus] = ($rHosts[$rHost][$rStatus] ?? 0) + 1;
				if ($rAccount !== null && $rAccount['api']) {
					$rAccountStates[$rHost][md5((string) $rAccountKey)] = ProviderAccount::deadReason($rAccount, $rNow) === null ? 'active' : 'off';
				}
				$rRows[] = ['stream' => $rStream, 'index' => $i, 'source' => $rSource, 'host' => $rHost, 'status' => $rStatus, 'audit' => $rAudit, 'account' => $rAccount];
			}
		}

		if ($rView === 'streams') {
			return $rTabs . self::streams($rRows, $rQuery) . self::actionScript();
		}
		if ($rView === 'rank') {
			return $rTabs . self::autoRank($rNow, (string) ($rQuery['verdict'] ?? ''));
		}
		if ($rView === 'find') {
			return $rTabs . self::find($rRows, $rQuery, $rState, $rAccounts, $rNow);
		}

		$rWant = (string) ($rQuery['status'] ?? 'problems');
		$rWantHost = strtolower(trim((string) ($rQuery['host'] ?? '')));
		$rSearch = mb_substr(trim((string) ($rQuery['q'] ?? '')), 0, 100);
		$rShown = array_values(array_filter($rRows, static function (array $r) use ($rWant, $rWantHost, $rSearch): bool {
			if ($rWantHost !== '' && $r['host'] !== $rWantHost) {
				return false;
			}
			// Search what the page shows: stream name, provider host, reason. Never the full URL (it holds the account).
			if ($rSearch !== '' && mb_stripos($r['stream']['name'] . ' ' . $r['host'] . ' ' . (string) ($r['audit']['reason'] ?? ''), $rSearch) === false) {
				return false;
			}
			return $rWant === 'all' || ($rWant === 'problems' ? in_array($r['status'], ['dead', 'down'], true) : $r['status'] === $rWant);
		}));
		usort($rShown, static fn (array $a, array $b): int => [self::rank($a['status']), $a['stream']['name']] <=> [self::rank($b['status']), $b['stream']['name']]);

		$rLink = static fn (string $rStatus, string $rHost = ''): string => './source_audit?status=' . rawurlencode($rStatus) . ($rHost !== '' ? '&host=' . rawurlencode($rHost) : '') . ($rSearch !== '' ? '&q=' . rawurlencode($rSearch) : '');
		$rHtml = $rTabs . '<p class="text-muted small">Every source of every live stream, checked with one short HTTP request (first 2 KB, no ffmpeg): about once a day while it answers, every '
			. intdiv(SourceAudit::FAIL_INTERVAL_SEC, 3600) . ' h while it does not, at most ' . SourceAudit::PER_HOST_PER_RUN . ' per provider every five minutes. '
			. 'A source on air is never checked; one on a provider account a live stream is using only when the provider\'s own API says the account has a connection to spare. '
			. 'The provider API also reports expired, banned or refused accounts. The checks change nothing; only the Move to end and Delete buttons do, after showing what they will change.</p>'
			. '<form method="get" action="./source_audit" class="d-flex flex-wrap gap-2 mb-3" style="max-width:640px">'
			. '<input type="hidden" name="status" value="' . $h($rWant) . '">' . ($rWantHost !== '' ? '<input type="hidden" name="host" value="' . $h($rWantHost) . '">' : '')
			. '<input type="search" name="q" value="' . $h($rSearch) . '" class="form-control form-control-sm" style="flex:1;min-width:220px" placeholder="Search stream name, provider host or reason">'
			. '<button class="btn btn-sm btn-primary" type="submit">Search</button>'
			. ($rSearch !== '' ? '<a class="btn btn-sm btn-outline-secondary" href="./source_audit?status=' . rawurlencode($rWant) . ($rWantHost !== '' ? '&host=' . rawurlencode($rWantHost) : '') . '">Clear</a>' : '')
			. '</form>';

		// Summary.
		$rHtml .= '<div class="d-flex flex-wrap gap-2 mb-3">';
		foreach (['problems' => ['Dead + down', 'bg-label-danger']] + array_map(static fn (array $l): array => [$l[0], $l[1]], self::LABELS) as $rKey => [$rLabel, $rClass]) {
			$n = $rKey === 'problems' ? $rCounts['dead'] + $rCounts['down'] : $rCounts[$rKey];
			$rHtml .= '<a href="' . $h($rLink($rKey, $rWantHost)) . '" class="badge ' . $rClass . ' p-2' . ($rWant === $rKey ? ' border border-dark' : '') . '" title="' . $h(self::LABELS[$rKey][2] ?? '') . '">'
				. $h($rLabel) . ': ' . $n . '</a>';
		}
		$rHtml .= '<a href="' . $h($rLink('all', $rWantHost)) . '" class="badge bg-label-dark p-2' . ($rWant === 'all' ? ' border border-dark' : '') . '">All: ' . count($rRows) . '</a></div>';

		// Per provider.
		uasort($rHosts, static fn (array $a, array $b): int => (($b['dead'] ?? 0) + ($b['down'] ?? 0)) <=> (($a['dead'] ?? 0) + ($a['down'] ?? 0)));
		$rHtml .= '<h6 class="mb-1">By provider</h6><p class="text-muted small mb-2">Providers with sources off first. When every checked source of a provider is off, it is likely the provider (or the account) that is down, not each channel.</p>'
			. '<div class="table-responsive" style="max-height:320px;overflow:auto"><table class="table table-sm mb-3"><thead><tr><th>Host</th><th class="text-center">Sources</th>';
		foreach (['dead', 'down', 'ok', 'on_air', 'waiting', 'pending'] as $rKey) {
			$rHtml .= '<th class="text-center">' . $h(self::LABELS[$rKey][0]) . '</th>';
		}
		$rHtml .= '<th title="Provider accounts behind these sources, as the provider\'s API reports them">Accounts</th><th></th></tr></thead><tbody>';
		foreach ($rHosts as $rHost => $rByStatus) {
			$rChecked = ($rByStatus['dead'] ?? 0) + ($rByStatus['down'] ?? 0) + ($rByStatus['ok'] ?? 0);
			$rAllOff = $rChecked >= 2 && ($rByStatus['ok'] ?? 0) === 0 && ($rByStatus['on_air'] ?? 0) === 0;
			$rHtml .= '<tr' . ($rWantHost === $rHost ? ' class="table-active"' : '') . '><td><a href="' . $h($rLink('all', $rHost)) . '">' . $h($rHost) . '</a></td><td class="text-center">' . array_sum($rByStatus) . '</td>';
			foreach (['dead', 'down', 'ok', 'on_air', 'waiting', 'pending'] as $rKey) {
				$n = $rByStatus[$rKey] ?? 0;
				$rHtml .= '<td class="text-center' . ($n === 0 ? ' text-muted' : '') . '">' . ($n ?: '·') . '</td>';
			}
			$rStates = array_count_values($rAccountStates[$rHost] ?? []);
			$rHtml .= '<td class="small">' . ($rStates === [] ? '<span class="text-muted">–</span>' : (($rStates['active'] ?? 0) > 0 ? ($rStates['active'] . ' active') : '') . (($rStates['off'] ?? 0) > 0 ? (($rStates['active'] ?? 0) > 0 ? ', ' : '') . '<span class="text-danger">' . $rStates['off'] . ' expired/refused</span>' : '')) . '</td>';
			$rHtml .= '<td class="text-nowrap">' . ($rAllOff ? '<span class="badge bg-label-danger">every checked source off</span> ' : '')
				. (($rByStatus['dead'] ?? 0) + ($rByStatus['down'] ?? 0) > 0 ? '<button type="button" class="btn btn-xs btn-sm py-0 btn-outline-warning sa-act" data-do="move_end" data-host="' . $h($rHost) . '" title="Move every dead or down source of this provider to the end of its stream">Move off to end</button> ' : '')
				. (($rByStatus['dead'] ?? 0) > 0 ? '<button type="button" class="btn btn-xs btn-sm py-0 btn-outline-danger sa-act" data-do="delete" data-host="' . $h($rHost) . '" title="Delete every dead source of this provider from its stream">Delete dead</button>' : '')
				. '</td></tr>';
		}
		$rHtml .= '</tbody></table></div>';

		// Sources.
		$rHtml .= '<div class="d-flex align-items-center gap-2 mb-1"><h6 class="mb-0">Sources' . ($rWantHost !== '' ? ' on ' . $h($rWantHost) . ' <a class="small" href="' . $h($rLink($rWant)) . '">(all providers)</a>' : '')
			. ' <small class="text-muted">' . count($rShown) . '</small></h6>';
		$rRequeue = array_values(array_unique(array_map(static fn (array $r): string => SourceProber::key($r['source']), array_filter($rShown, static fn (array $r): bool => in_array($r['status'], ['dead', 'down', 'ok'], true)))));
		if ($rRequeue !== []) {
			$rHtml .= '<button type="button" class="btn btn-sm btn-outline-primary ms-auto" id="sa-requeue" data-hashes="' . $h(json_encode($rRequeue)) . '" title="Put these sources at the front of the queue: the cron checks them within the next runs, a few per provider every five minutes">Recheck all shown (' . count($rRequeue) . ')</button>';
		}
		$rHtml .= '</div>';
		$rHtml .= '<div class="d-flex flex-wrap gap-2 mb-2 align-items-center"><small class="text-muted">Selected:</small>'
			. '<button type="button" class="btn btn-sm btn-outline-warning sa-act" data-do="move_end" data-selected="1" disabled>Move to end</button>'
			. '<button type="button" class="btn btn-sm btn-outline-danger sa-act" data-do="delete" data-selected="1" disabled>Delete</button>'
			. '<small class="text-muted">Only dead sources can be deleted, dead or down ones moved; never the source on air, and a stream is never left without sources. Every change can be undone for '
			. intdiv(SourceActions::UNDO_SEC, 86400) . ' days (Changes &amp; undo).</small></div>';
		if ($rShown === []) {
			return $rHtml . '<p class="text-muted mb-0">Nothing to show for this filter.</p>';
		}
		$rHtml .= '<div class="table-responsive"><table class="table table-sm"><thead><tr><th><input type="checkbox" id="sa-pick-all" title="Select all shown"></th><th>Stream</th><th class="text-center">#</th><th>Source</th><th>State</th><th>Reason</th>'
			. '<th>Off since</th><th>Last seen up</th><th>Checked</th><th></th></tr></thead><tbody>';
		$rChannels = ProviderImport::channelCheck(array_map(static fn (array $r): array => ['source' => $r['source'], 'name' => $r['stream']['name']], array_slice($rShown, 0, self::MAX_ROWS)));
		foreach (array_slice($rShown, 0, self::MAX_ROWS) as $r) {
			$rChannel = $rChannels[SourceProber::key($r['source'])] ?? null;
			$rAudit = $r['audit'];
			[$rLabel, $rClass, $rTitle] = self::LABELS[$r['status']];
			$rKind = $rAudit !== null && $rAudit['kind'] !== null ? (string) $rAudit['kind'] : null;
			$rWhen = static fn (int $t): string => $t > 0 ? $h(date('Y-m-d H:i', $t)) . '<br><small class="text-muted">' . $h(SourceHealthTab::duration(max(0, $rNow - $t))) . ' ago</small>' : '<span class="text-muted">–</span>';
			$rPickable = in_array($r['status'], ['dead', 'down'], true);
			$rHtml .= '<tr><td>' . ($rPickable ? '<input type="checkbox" class="sa-pick" data-stream="' . (int) $r['stream']['id'] . '" data-hash="' . SourceProber::key($r['source']) . '" data-status="' . $h($r['status']) . '">' : '') . '</td>'
				. '<td><a href="./stream?id=' . (int) $r['stream']['id'] . '" target="_blank" rel="noopener">' . $h($r['stream']['name']) . '</a>'
				. ' <a class="small text-muted" href="./source_health?id=' . (int) $r['stream']['id'] . '" target="_blank" rel="noopener" title="Source Health report">↗</a></td>'
				. '<td class="text-center">' . ((int) $r['index'] + 1) . '<small class="text-muted">/' . count($r['stream']['sources']) . '</small></td>'
				. '<td><code class="small">' . $h(SourceHealthTab::mask($r['source'])) . '</code></td>'
				. '<td><span class="badge ' . $rClass . '" title="' . $h($rTitle) . '">' . $h($rLabel) . '</span>'
				. ($rAudit !== null && (int) $rAudit['fails'] > 0 ? '<br><small class="text-muted">' . (int) $rAudit['fails'] . ' failed check(s)</small>' : '')
				. self::accountNote($r['account'], $rNow) . '</td>'
				. '<td><small>' . ($rAudit !== null && $rAudit['reason'] !== '' ? '<code class="text-wrap">' . $h($rAudit['reason']) . '</code>' : '') . '</small>'
				. ($rChannel !== null && !$rChannel['listed']
					? '<br><small class="text-danger" title="The channel id in this source is not in the channel list the panel last fetched for Stream Provider ' . $h($rChannel['provider']) . '">not in the provider\'s channel list</small>'
						. ($rChannel['suggest'] !== [] ? '<br><small class="text-success">same name there: ' . implode(', ', array_map(static fn (array $c): string => 'ID ' . $c['id'] . ' (' . $h($c['name']) . ')', $rChannel['suggest'])) . '</small>' : '')
					: '')
				. ($rKind === 'gone' ? ' <span class="badge bg-label-danger">permanent</span>' : '') . ($rKind === 'temporary' ? ' <span class="badge bg-label-secondary">temporary</span>' : '') . '</td>'
				. '<td><small>' . ($rAudit !== null && (int) $rAudit['first_fail'] > 0 ? $rWhen((int) $rAudit['first_fail']) : '<span class="text-muted">–</span>') . '</small></td>'
				. '<td><small>' . ($rAudit !== null ? $rWhen((int) $rAudit['last_ok']) : '<span class="text-muted">–</span>') . '</small></td>'
				. '<td><small>' . ($rAudit !== null && (int) $rAudit['checked_at'] > 0 ? $rWhen((int) $rAudit['checked_at']) : ($rAudit !== null ? '<span class="text-muted">queued</span>' : '<span class="text-muted">–</span>')) . '</small></td>'
				. '<td>' . (in_array($r['status'], ['on_air', 'skip'], true) ? '' : '<button type="button" class="btn btn-sm btn-outline-secondary sa-recheck" data-hash="' . SourceProber::key($r['source']) . '" data-stream="' . (int) $r['stream']['id'] . '" title="Check this source now (same rules: not if its account has no connection to spare)">Recheck</button>') . '</td></tr>';
		}
		$rHtml .= '</tbody></table></div>' . self::script() . self::actionScript();
		if (count($rShown) > self::MAX_ROWS) {
			$rHtml .= '<p class="text-muted small">Showing the first ' . self::MAX_ROWS . ' of ' . count($rShown) . '; filter by provider to see the rest.</p>';
		}
		return $rHtml;
	}

	/** The Provider accounts view: every account the sources use, and whether it is a Stream Provider. */
	private static function accounts(int $rNow): string {
		$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
		$rFound = ProviderImport::discover();
		$rInfo = SourceHealthRepository::accounts();
		$rOurs = SourceHealthRepository::accountConnections();
		$rCrowd = [];
		foreach ($rFound as $rHash => $rAcct) {
			$rCrowd[$rHash] = ProviderAccount::contention((int) ($rOurs[$rAcct['key']] ?? 0), $rInfo[$rHash] ?? null);
		}
		// Crowded accounts first: they are what knocks streams off.
		uasort($rFound, static fn (array $a, array $b): int => [$rCrowd[md5($a['key'])] === null, $a['provider'] !== null, $a['host'], $a['user']]
			<=> [$rCrowd[md5($b['key'])] === null, $b['provider'] !== null, $b['host'], $b['user']]);
		$rCrowded = count(array_filter($rCrowd));
		$rNew = array_keys(array_filter($rFound, static fn (array $a): bool => $a['provider'] === null));
		$rHtml = '<p class="text-muted small">The provider accounts found in the sources of live streams (Xtream-style URLs: host, port, username, password). '
			. 'An account added here becomes a Stream Provider exactly as through <em>Add Provider</em>: the core then fetches its details and channel lists every hour, '
			. 'and Source Audit uses that list to tell a channel the provider has dropped, and which channel carries its name now, without opening a stream.</p>'
			. '<div class="alert alert-warning small py-2">The hourly provider sync downloads each provider\'s full live, VOD and series lists, one provider after another, and the core stops it after five minutes in all: '
			. 'with many providers, the last ones may not be synced every hour. Accounts added here are set to sync their live channels only (on a panel that supports per-list sync), '
			. 'which is all the audit needs; change it per provider in its form.</div>';
		if ($rFound === []) {
			return $rHtml . '<p class="text-muted mb-0">No Xtream-style accounts in the sources.</p>';
		}
		$rHtml .= '<div class="d-flex flex-wrap align-items-center gap-2 mb-2">'
			. '<button type="button" class="btn btn-sm btn-primary" id="sa-add-selected" disabled>Add selected to Stream Providers</button>'
			. ($rNew !== [] ? '<button type="button" class="btn btn-sm btn-outline-primary" id="sa-add-all" data-hashes="' . $h(json_encode($rNew)) . '">Add all not yet added (' . count($rNew) . ')</button>' : '')
			. '<label class="small ms-2"><input type="checkbox" id="sa-add-enabled" checked> enabled (hourly sync)</label>'
			. '<span class="small text-muted ms-auto">' . count($rFound) . ' accounts · ' . (count($rFound) - count($rNew)) . ' already Stream Providers'
			. ($rCrowded > 0 ? ' · <span class="text-danger fw-semibold">' . $rCrowded . ' crowded</span>' : '') . '</span></div>'
			. ($rCrowded > 0 ? '<div class="alert alert-danger small py-2">' . $rCrowded . ' account(s) have no connection to spare for the streams on them (listed first): providers cut a connection or refuse the next one past their limit, '
				. 'so streams sharing such an account knock each other off. Give the streams accounts of their own, raise the limit with the provider, or move such backups after sources on other accounts.</div>' : '')
			. '<div class="table-responsive"><table class="table table-sm"><thead><tr><th><input type="checkbox" id="sa-all"></th><th>Host</th><th>Port</th><th>User</th><th>Provider API</th>'
			. '<th class="text-center">Connections</th><th class="text-center" title="The most connections the provider reported active on the account in the last 24 hours (answers come every few minutes for an account in use: a peak between two can be missed)">Most in 24 h</th><th class="text-center" title="Live connections this panel holds on the account right now">This panel</th><th>Expires</th><th class="text-center">Sources</th><th class="text-center">Streams</th><th>Stream Provider</th></tr></thead><tbody>';
		foreach ($rFound as $rHash => $rAcct) {
			$rApi = $rInfo[$rHash] ?? null;
			$rDead = ProviderAccount::deadReason($rApi, $rNow);
			$rUser = mb_substr($rAcct['user'], 0, 3) . (mb_strlen($rAcct['user']) > 3 ? '…' : '');
			$rHtml .= '<tr><td>' . ($rAcct['provider'] === null ? '<input type="checkbox" class="sa-acct" value="' . $h($rHash) . '">' : '') . '</td>'
				. '<td>' . $h($rAcct['host']) . '</td><td>' . (int) $rAcct['port'] . '</td><td><code>' . $h($rUser) . '</code></td>'
				. '<td><small>' . ($rApi === null ? '<span class="text-muted">not asked yet</span>' : (!$rApi['api'] ? '<span class="text-muted">no answer</span>'
					: ($rDead !== null ? '<span class="text-danger">' . $h(substr($rDead, 9)) . '</span>' : '<span class="text-success">' . $h($rApi['status'] ?: 'active') . '</span>'))) . '</small></td>'
				. '<td class="text-center"><small>' . ($rApi !== null && $rApi['api'] && $rApi['max'] !== null ? (int) $rApi['active'] . ' / ' . (int) $rApi['max'] : '–') . '</small></td>'
				. '<td class="text-center"><small>' . ($rApi !== null && ($rApi['peak'] ?? null) !== null
					? '<span class="' . ($rApi['max'] !== null && $rApi['peak'] >= $rApi['max'] ? 'text-danger fw-semibold' : '') . '" title="' . $h(date('Y-m-d H:i', (int) $rApi['peak_at'])) . '">' . (int) $rApi['peak'] . ($rApi['max'] !== null ? ' / ' . (int) $rApi['max'] : '') . '</span>'
					: '–') . '</small></td>'
				. '<td class="text-center"><small>' . (int) ($rOurs[$rAcct['key']] ?? 0) . '</small>'
				. ($rCrowd[$rHash] !== null ? '<br><span class="badge bg-label-danger text-wrap" title="' . $h($rCrowd[$rHash]['text']) . '">' . $h(match ($rCrowd[$rHash]['level']) { 'over' => 'over the limit', 'full' => 'full', default => 'full: shared' }) . '</span>' : '') . '</td>'
				. '<td><small>' . ($rApi !== null && $rApi['exp'] !== null ? $h(date('Y-m-d', $rApi['exp'])) : '–') . '</small></td>'
				. '<td class="text-center">' . (int) $rAcct['sources'] . '</td><td class="text-center">' . count($rAcct['streams']) . '</td>'
				. '<td>' . ($rAcct['provider'] !== null
					? '<a href="./provider?id=' . (int) $rAcct['provider']['id'] . '" target="_blank" rel="noopener">' . $h($rAcct['provider']['name']) . '</a>'
						. (!$rAcct['provider']['enabled'] ? ' <span class="badge bg-label-secondary">disabled</span>' : '')
						. ($rAcct['provider']['enabled'] && (int) ($rAcct['provider']['data']['streams'] ?? 0) > 0 ? ' <small class="text-muted">' . (int) $rAcct['provider']['data']['streams'] . ' channels</small>' : '')
					: '<span class="text-muted">–</span>') . '</td></tr>';
		}
		return $rHtml . '</tbody></table></div>' . <<<'JS'
<script>
(function () {
	var sel = document.getElementById('sa-add-selected'), all = document.getElementById('sa-all');
	function picked() { return Array.prototype.map.call(document.querySelectorAll('.sa-acct:checked'), function (c) { return c.value; }); }
	function sync() { sel.disabled = picked().length === 0; sel.textContent = 'Add selected to Stream Providers' + (picked().length ? ' (' + picked().length + ')' : ''); }
	document.querySelectorAll('.sa-acct').forEach(function (c) { c.addEventListener('change', sync); });
	if (all) { all.addEventListener('change', function () { document.querySelectorAll('.sa-acct').forEach(function (c) { c.checked = all.checked; }); sync(); }); }
	function add(hashes, btn) {
		if (!hashes.length || !confirm('Add ' + hashes.length + ' account(s) to Stream Providers?')) { return; }
		btn.disabled = true; btn.textContent = 'Adding…';
		jQuery.post('./api?action=source_audit_providers', {hashes: JSON.stringify(hashes), enabled: document.getElementById('sa-add-enabled').checked ? 1 : 0}, function (r) {
			if (r && r.result) { alert(r.added + ' added, ' + r.existing + ' already there' + (r.failed ? ', ' + r.failed + ' failed' : '') + '.'); location.reload(); }
			else { btn.textContent = 'Failed'; }
		}, 'json').fail(function () { btn.disabled = false; btn.textContent = 'Failed: retry'; });
	}
	sel.addEventListener('click', function () { add(picked(), sel); });
	var a = document.getElementById('sa-add-all');
	if (a) { a.addEventListener('click', function () { add(JSON.parse(a.dataset.hashes), a); }); }
})();
</script>
JS;
	}

	private const STREAM_LEVELS = [
		'no_working' => ['No working source', 'table-danger', 'bg-label-danger', 'Every checked source is off and none is up: the stream has nothing to play.'],
		'first_off'  => ['First source off', 'table-warning', 'bg-label-danger', 'The first source has priority: every start and restart tries it first, and a stream set to return to its first source keeps going back to it. Move it to the end.'],
		'no_backup'  => ['No backup', 'table-warning', 'bg-label-warning', 'One source works and every other is off: the next drop has nothing to fall back to.'],
		'mostly_off' => ['Half or more off', 'table-warning', 'bg-label-warning', 'Half or more of the sources are off.'],
		'some_off'   => ['Some off', '', 'bg-label-info', 'Some sources are off; others work.'],
		'healthy'    => ['Healthy', '', 'bg-label-success', 'No source is off.'],
	];
	private const STRIP = [
		'on_air' => ['#28c76f', 'on air'], 'ok' => ['#7bdcb5', 'ok'], 'dead' => ['#ea5455', 'dead'], 'down' => ['#ff9f43', 'down'],
		'waiting' => ['#c9ccd3', 'waiting'], 'pending' => ['#c9ccd3', 'not checked yet'], 'skip' => ['#e9eaee', 'not http'],
	];

	/**
	 * The Streams view: every live stream by the state of its sources, worst
	 * first, the healthy ones left out unless asked for.
	 *
	 * @param list<array<string, mixed>> $rRows one per source, as the Sources view builds them
	 * @param array<string, mixed> $rQuery
	 */
	private static function streams(array $rRows, array $rQuery): string {
		$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
		$rByStream = [];
		foreach ($rRows as $r) {
			$rID = (int) $r['stream']['id'];
			$rByStream[$rID] ??= ['id' => $rID, 'name' => $r['stream']['name'], 'count' => count($r['stream']['sources']), 'sources' => [], 'all_sources' => $r['stream']['sources']];
			$rByStream[$rID]['sources'][] = ['index' => (int) $r['index'], 'status' => $r['status'], 'host' => $r['host'], 'hash' => SourceProber::key($r['source']), 'reason' => (string) ($r['audit']['reason'] ?? '')];
		}
		$rCounts = array_fill_keys(StreamHealth::LEVELS, 0);
		foreach ($rByStream as &$rStream) {
			$rStream['health'] = StreamHealth::assess(array_column($rStream['sources'], 'status'));
			$rCounts[$rStream['health']['level']]++;
		}
		unset($rStream);

		$rWant = in_array($rQuery['level'] ?? '', array_merge(StreamHealth::LEVELS, ['problems', 'all']), true) ? (string) $rQuery['level'] : 'problems';
		$rSearch = mb_substr(trim((string) ($rQuery['q'] ?? '')), 0, 100);
		$rShown = array_values(array_filter($rByStream, static fn (array $s): bool =>
			($rWant === 'all' || ($rWant === 'problems' ? $s['health']['level'] !== 'healthy' : $s['health']['level'] === $rWant))
			&& ($rSearch === '' || mb_stripos($s['name'], $rSearch) !== false)));
		usort($rShown, [StreamHealth::class, 'compare']);
		$rLink = static fn (string $rLevel): string => './source_audit?view=streams&level=' . rawurlencode($rLevel) . ($rSearch !== '' ? '&q=' . rawurlencode($rSearch) : '');

		$rHtml = '<p class="text-muted small">Every live stream by the state of its sources, as Source Audit last found them, the worst first. '
			. 'The strip shows each source in list order: <span style="color:#28c76f">&#9632;</span> on air, <span style="color:#7bdcb5">&#9632;</span> ok, '
			. '<span style="color:#ea5455">&#9632;</span> dead, <span style="color:#ff9f43">&#9632;</span> down, <span style="color:#c9ccd3">&#9632;</span> not checked yet. '
			. 'Sources that are off ahead of the first working one make every failover wait on them: <em>Move off to end</em> puts them behind the working ones.</p>'
			. '<form method="get" action="./source_audit" class="d-flex flex-wrap gap-2 mb-3" style="max-width:520px"><input type="hidden" name="view" value="streams">'
			. '<input type="hidden" name="level" value="' . $h($rWant) . '">'
			. '<input type="search" name="q" value="' . $h($rSearch) . '" class="form-control form-control-sm" style="flex:1;min-width:200px" placeholder="Search stream name">'
			. '<button class="btn btn-sm btn-primary" type="submit">Search</button></form>';
		$rHtml .= '<div class="d-flex flex-wrap gap-2 mb-3"><a href="' . $h($rLink('problems')) . '" class="badge bg-label-danger p-2' . ($rWant === 'problems' ? ' border border-dark' : '') . '">With problems: ' . (count($rByStream) - $rCounts['healthy']) . '</a>';
		foreach (self::STREAM_LEVELS as $rLevel => [$rLabel, , $rBadge, $rTitle]) {
			$rHtml .= '<a href="' . $h($rLink($rLevel)) . '" class="badge ' . $rBadge . ' p-2' . ($rWant === $rLevel ? ' border border-dark' : '') . '" title="' . $h($rTitle) . '">' . $h($rLabel) . ': ' . $rCounts[$rLevel] . '</a>';
		}
		$rHtml .= '<a href="' . $h($rLink('all')) . '" class="badge bg-label-dark p-2' . ($rWant === 'all' ? ' border border-dark' : '') . '">All: ' . count($rByStream) . '</a></div>';
		if ($rShown === []) {
			return $rHtml . '<p class="text-muted mb-0">Nothing to show for this filter.</p>';
		}
		$rHtml .= '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Stream</th><th>State</th><th>Sources</th>'
			. '<th class="text-center">Off</th><th class="text-center">Working</th><th class="text-center">Not checked</th><th>First working</th><th></th></tr></thead><tbody>';
		foreach (array_slice($rShown, 0, self::MAX_ROWS) as $s) {
			$rHealth = $s['health'];
			[$rLabel, $rRowClass, $rBadge, $rTitle] = self::STREAM_LEVELS[$rHealth['level']];
			$rStrip = '';
			foreach ($s['sources'] as $rSource) {
				[$rColour, $rWhat] = self::STRIP[$rSource['status']] ?? ['#c9ccd3', $rSource['status']];
				$rStrip .= '<span title="' . $h('#' . ($rSource['index'] + 1) . ' ' . $rSource['host'] . ': ' . $rWhat . ($rSource['reason'] !== '' ? ' — ' . $rSource['reason'] : '')) . '" '
					. 'style="display:inline-block;width:14px;height:14px;border-radius:3px;margin-right:2px;background:' . $rColour . '"></span>';
			}
			$rOffItems = array_values(array_map(static fn (array $x): array => [$s['id'], $x['hash']], array_filter($s['sources'], static fn (array $x): bool => in_array($x['status'], ['dead', 'down'], true))));
			$rMovable = $rHealth['off_before_working'] > 0;
			// Worth moving only when an off source sits ahead of a working one.
			$rLastWorking = -1;
			foreach ($s['sources'] as $k => $x) {
				if (in_array($x['status'], ['on_air', 'ok'], true)) {
					$rLastWorking = $k;
				}
			}
			$rAheadOfWorking = false;
			foreach ($s['sources'] as $k => $x) {
				$rAheadOfWorking = $rAheadOfWorking || ($k < $rLastWorking && in_array($x['status'], ['dead', 'down'], true));
			}
			$rHtml .= '<tr class="' . $rRowClass . '"><td><a href="./stream?id=' . $s['id'] . '" target="_blank" rel="noopener">' . $h($s['name']) . '</a>'
				. ' <a class="small text-muted" href="./source_health?id=' . $s['id'] . '" target="_blank" rel="noopener" title="Source Health report">&#8599;</a></td>'
				. '<td><span class="badge ' . $rBadge . '" title="' . $h($rTitle) . '">' . $h($rLabel) . '</span>'
				. ($rHealth['level'] !== 'no_backup' && $rHealth['no_backup'] ? ' <span class="badge bg-label-warning" title="' . $h(self::STREAM_LEVELS['no_backup'][3]) . '">No backup</span>' : '')
				. self::sharedLogins($s['all_sources']) . '</td>'
				. '<td style="white-space:nowrap">' . $rStrip . '</td>'
				. '<td class="text-center">' . $rHealth['off'] . '<small class="text-muted">/' . $rHealth['total'] . '</small>'
				. ($rHealth['off'] > 0 ? '<br><small class="text-muted">' . $rHealth['dead'] . ' dead · ' . $rHealth['down'] . ' down</small>' : '') . '</td>'
				. '<td class="text-center">' . $rHealth['working'] . '</td>'
				. '<td class="text-center' . ($rHealth['unknown'] === 0 ? ' text-muted' : '') . '">' . $rHealth['unknown'] . '</td>'
				. '<td>' . ($rHealth['first_working'] === null ? '<span class="text-danger">none</span>'
					: '#' . ($rHealth['first_working'] + 1) . ($rMovable ? ' <small class="text-warning" title="Sources that are off sit ahead of it in the list">(' . $rHealth['off_before_working'] . ' off before it)</small>' : '')) . '</td>'
				. '<td>' . ($rOffItems !== [] && $rAheadOfWorking ? '<button type="button" class="btn btn-sm py-0 btn-outline-warning sa-act" data-do="move_end" data-items="' . $h(json_encode($rOffItems)) . '" title="Move this stream\'s dead and down sources to the end of its list">Move off to end</button>' : '') . '</td></tr>';
		}
		$rHtml .= '</tbody></table></div>';
		if (count($rShown) > self::MAX_ROWS) {
			$rHtml .= '<p class="text-muted small">Showing the first ' . self::MAX_ROWS . ' of ' . count($rShown) . '.</p>';
		}
		return $rHtml;
	}

	/**
	 * The Loops view: sources whose server pulls the stream back from this panel.
	 *
	 * @param array<int, array<string, array<string, mixed>>> $rLoops LoopGuard::all()
	 */
	private static function loops(array $rLoops, int $rNow): string {
		$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
		$rStreams = array_column(SourceHealthRepository::liveStreams(), null, 'id');
		$rLive = array_flip(array_map(static fn (string $s): string => SourceProber::key($s), SourceHealthRepository::onAirSources()));
		$rRows = [];
		foreach ($rLoops as $rStreamID => $rList) {
			$s = $rStreams[$rStreamID] ?? null;
			if ($s === null) {
				continue;
			}
			foreach ($rList as $rHash => $l) {
				foreach ($s['sources'] as $i => $rSource) {
					if (SourceProber::key($rSource) === $rHash) {
						$rRows[] = ['stream' => $s, 'index' => $i, 'source' => $rSource, 'hash' => $rHash, 'on_air' => isset($rLive[$rHash])] + $l;
					}
				}
			}
		}
		usort($rRows, static fn (array $a, array $b): int => [$a['kind'] === 'loop' ? 0 : 1, $a['on_air'] ? 0 : 1, $a['index'], $a['stream']['name']]
			<=> [$b['kind'] === 'loop' ? 0 : 1, $b['on_air'] ? 0 : 1, $b['index'], $b['stream']['name']]);
		$rLoopRows = array_values(array_filter($rRows, static fn (array $r): bool => $r['kind'] === 'loop'));
		$rChecked = max([0, ...array_column($rRows, 'checked_at')]);
		$rHtml = '<p class="text-muted small">A <strong>loop</strong> is a source whose server pulls the same stream from this panel through a restreamer line: when the stream fails over to it, '
			. 'it plays itself, the same few seconds repeating on both servers until a viewer complains. The host of every source (and every host a probe was redirected to) is resolved every '
			. (LoopGuard::CHECK_EVERY_SEC / 60) . ' minutes and compared with the addresses restreamer lines pulled from in the last ' . (LoopGuard::WINDOW_SEC / 86400) . ' days. '
			. 'Auto-rank and auto-probe never put a loop forward, and a loop at the top counts as off. <strong>Its server restreams this panel</strong> marks a source of a provider that '
			. 'pulls other streams from here: a loop as soon as it pulls this one too. Only exact addresses are compared: a provider that pulls from one server and serves from another is not seen.'
			. ($rChecked > 0 ? ' Last check: ' . $h(date('Y-m-d H:i', $rChecked)) . '.' : '') . '</p>';
		if ($rRows === []) {
			return $rHtml . '<p class="text-muted mb-0">' . ($rChecked > 0 || $rLoops !== [] ? 'No loop found.' : 'Nothing found yet: the first check runs with the next Source Health cron.') . '</p>';
		}
		if ($rLoopRows !== []) {
			$rHtml .= '<div class="alert alert-danger small py-2"><strong>' . count($rLoopRows) . ' loop(s)</strong>, ' . count(array_filter($rLoopRows, static fn (array $r): bool => $r['on_air'])) . ' on air now. '
				. '<button type="button" class="btn btn-sm py-0 btn-danger sa-act ms-2" data-do="move_end" data-items="' . $h(json_encode(array_map(static fn (array $r): array => [(int) $r['stream']['id'], $r['hash']], $rLoopRows))) . '">Move every loop to the end</button></div>';
		}
		$rHtml .= '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Stream</th><th>Source</th><th>What</th><th>Server</th><th>Restreamer line</th><th></th></tr></thead><tbody>';
		foreach (array_slice($rRows, 0, self::MAX_ROWS) as $r) {
			$rLoop = $r['kind'] === 'loop';
			$rHtml .= '<tr class="' . ($rLoop ? 'table-danger' : '') . '"><td><a href="./stream?id=' . (int) $r['stream']['id'] . '" target="_blank" rel="noopener">' . $h($r['stream']['name']) . '</a>'
				. ' <a class="small text-muted" href="./source_health?id=' . (int) $r['stream']['id'] . '" target="_blank" rel="noopener" title="Source Health report">&#8599;</a></td>'
				. '<td><strong>#' . ($r['index'] + 1) . '</strong> <code class="small">' . $h(SourceHealthTab::mask($r['source'])) . '</code>' . ($r['on_air'] ? ' <span class="badge bg-label-success">on air</span>' : '') . '</td>'
				. '<td><span class="badge ' . ($rLoop ? 'bg-danger' : 'bg-label-warning') . '" title="' . $h(LoopGuard::describe($r)) . '">' . ($rLoop ? 'loop: comes from this panel' : 'its server restreams this panel') . '</span></td>'
				. '<td class="small">' . $h($r['host']) . '<br><span class="text-muted">' . $h($r['ip']) . '</span></td>'
				. '<td class="small"><a href="./line?id=' . (int) $r['line_id'] . '" target="_blank" rel="noopener">' . $h($r['line_name']) . '</a></td>'
				. '<td>' . ($rLoop ? '<button type="button" class="btn btn-sm py-0 btn-outline-danger sa-act" data-do="move_end" data-items="' . $h(json_encode([[(int) $r['stream']['id'], $r['hash']]])) . '">Move to end</button>' : '') . '</td></tr>';
		}
		return $rHtml . '</tbody></table></div>' . (count($rRows) > self::MAX_ROWS ? '<p class="text-muted small">Showing the first ' . self::MAX_ROWS . ' of ' . count($rRows) . '.</p>' : '');
	}

	/**
	 * Source scores for golive: which sources are kept out of an in-process
	 * failover, the two thresholds, and how the scores fall, to set them on
	 * real numbers.
	 */
	private static function scoresBox(): string {
		$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
		$t = SourceScores::thresholds();
		$s = SourceScores::summary();
		$rMax = max(1, ...$s['bands']);
		$rBars = '';
		foreach ($s['bands'] as $i => $n) {
			$rLo = $i * 10;
			$rCls = $rLo + 10 <= $t['below'] ? 'bg-danger' : ($rLo < $t['above'] ? 'bg-warning' : 'bg-success');
			$rBars .= '<div class="d-flex align-items-center small" style="height:16px"><span class="text-muted" style="width:52px">' . $rLo . '–' . ($i === 9 ? 100 : $rLo + 9) . '</span>'
				. '<div class="flex-grow-1 me-2"><div class="' . $rCls . ' rounded" style="height:10px;opacity:.7;width:' . max(0.5, round($n / $rMax * 100, 1)) . '%"></div></div><span style="width:40px" class="text-end">' . $n . '</span></div>';
		}
		$rWhy = '';
		foreach ($s['by_why'] as $w => $n) {
			$rWhy .= ($rWhy !== '' ? ', ' : '') . $n . ' ' . $h($w);
		}
		return '<details class="border rounded p-3 mb-3"' . ($s['sources'] === 0 ? '' : '') . '><summary class="fw-semibold">Scores for golive <span class="text-muted fw-normal small">— '
			. $s['excluded'] . ' of ' . $s['sources'] . ' sources kept out of an in-process failover, on ' . $s['streams'] . ' streams</span></summary>'
			. '<p class="small text-muted mt-2">For each source of every stream with two sources or more, auto-rank writes its score, its profile group (video codec, size, audio codec) and whether golive may switch to it '
			. '(table <code>source_health_scores</code>, read by golive, written here only). A source is kept out when Source Audit finds it down or dead, when it is a loop, or when its score is under the first number; '
			. 'it comes back only above the second, so a source near the line does not come and go. Nothing is kept out on a stream with two sources, nor when nothing would be left. Kept-out sources are still probed and scored.</p>'
			. '<div class="row g-3"><div class="col-lg-5"><form class="d-flex flex-wrap gap-2 align-items-center" id="sa-scores-form" onsubmit="return false">'
			. '<label class="small">Keep out under <input type="number" min="0" max="100" class="form-control form-control-sm d-inline-block" style="width:80px" id="sa-below" value="' . $t['below'] . '"></label>'
			. '<label class="small">back above <input type="number" min="0" max="100" class="form-control form-control-sm d-inline-block" style="width:80px" id="sa-above" value="' . $t['above'] . '"></label>'
			. '<button type="button" class="btn btn-sm btn-primary" id="sa-scores-save">Save</button></form>'
			. '<p class="small text-muted mt-2 mb-0">Kept out now: ' . ($rWhy !== '' ? $rWhy : 'none') . '. ' . $s['unscored'] . ' sources have no score yet (not enough seen). New numbers apply as each stream is evaluated again, within about 30 minutes.</p></div>'
			. '<div class="col-lg-7"><div class="small fw-semibold mb-1">Scores of the sources, by bands of ten</div>' . $rBars . '</div></div>'
			. '<script>document.getElementById("sa-scores-save").addEventListener("click",function(){var b=this;b.disabled=true;'
			. 'jQuery.post("./api?action=source_audit_scores",{below:document.getElementById("sa-below").value,above:document.getElementById("sa-above").value},function(r){if(!r||r.result===false){alert((r&&r.message)||"Refused.");b.disabled=false;return;}location.reload();},"json")'
			. '.fail(function(){alert("The request failed.");b.disabled=false;});});</script></details>';
	}

	/** The Old IDs view: deleted stream IDs still asked for, and the ones pointed at a stream. */
	private static function aliases(int $rNow): string {
		$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
		$rStreams = StreamAliases::streams();
		$rAliases = StreamAliases::rows();
		$rPointed = array_column($rAliases, 'new_id', 'old_id');
		$rOrphans = array_values(array_filter(StreamAliases::orphanRequests($rNow), static fn (array $o): bool => !isset($rPointed[$o['stream_id']])));
		$rLive = array_filter($rStreams, static fn (array $s): bool => in_array($s['type'], [1, 3, 4], true));
		uasort($rLive, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
		$rHtml = '<p class="text-muted small">A stream deleted and created again gets a new ID, but every playlist and every restream panel that holds the old one keeps asking for it, '
			. 'and the panel refuses it as NOT_IN_BOUQUET (a deleted ID is in no bouquet). Pointing the old ID at the new stream has the panel\'s nginx turn every request for the old ID '
			. '(<code>/live/user/pass/OLD.ts</code>, <code>.m3u8</code>, <code>/user/pass/OLD</code>) into one for the new, before anything else reads it. The line, its bouquet and its '
			. 'connection limit are then checked as for any request: a line that may not open the new stream is still refused. The rules are checked with <code>nginx -t</code> before nginx '
			. 'reloads (viewers are not cut), and put back by the cron if a panel update empties <code>custom.conf</code>. Next time, change the sources of the stream instead of deleting it: '
			. 'the ID stays.</p>'
			. '<datalist id="sa-streams">';
		foreach ($rLive as $s) {
			$rHtml .= '<option value="' . $s['id'] . '">' . $h($s['name']) . '</option>';
		}
		$rHtml .= '</datalist><h6 class="mt-3">Deleted IDs still asked for <small class="text-muted">(refused as NOT_IN_BOUQUET, last ' . (StreamAliases::WINDOW_SEC / 86400) . ' days)</small></h6>';
		if ($rOrphans === []) {
			$rHtml .= '<p class="text-muted">None.</p>';
		} else {
			$rHtml .= '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Old ID</th><th class="text-end">Requests</th><th class="text-end">Lines</th><th>Asked most by</th><th>Last</th><th>Point it at</th></tr></thead><tbody>';
			foreach ($rOrphans as $o) {
				$rHtml .= '<tr><td><strong>#' . $o['stream_id'] . '</strong></td><td class="text-end">' . $o['requests'] . '</td><td class="text-end">' . $o['lines'] . '</td>'
					. '<td class="small">' . $h(implode(', ', $o['names'])) . '</td><td class="small">' . $h(date('Y-m-d H:i', $o['last'])) . '</td>'
					. '<td><div class="d-flex gap-1"><input type="text" list="sa-streams" class="form-control form-control-sm sa-alias-new" style="width:180px" placeholder="new stream ID" data-old="' . $o['stream_id'] . '">'
					. '<button type="button" class="btn btn-sm btn-primary sa-alias-add" data-old="' . $o['stream_id'] . '">Point</button></div></td></tr>';
			}
			$rHtml .= '</tbody></table></div>';
		}
		$rHtml .= '<h6 class="mt-4">Pointed</h6><form class="d-flex flex-wrap gap-2 mb-3 align-items-center" onsubmit="return false"><span class="small text-muted">Another deleted ID:</span>'
			. '<input type="number" min="1" class="form-control form-control-sm" style="width:120px" placeholder="old ID" id="sa-alias-old">'
			. '<input type="text" list="sa-streams" class="form-control form-control-sm" style="width:180px" placeholder="new stream ID" id="sa-alias-new">'
			. '<button type="button" class="btn btn-sm btn-outline-primary" id="sa-alias-manual">Point</button></form>';
		if ($rAliases === []) {
			$rHtml .= '<p class="text-muted">None yet.</p>';
		} else {
			$rHtml .= '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Old ID</th><th>Goes to</th><th>Since</th><th>By</th><th></th></tr></thead><tbody>';
			foreach ($rAliases as $a) {
				$s = $rStreams[$a['new_id']] ?? null;
				$rHtml .= '<tr><td><strong>#' . $a['old_id'] . '</strong></td><td>' . ($s !== null ? '<a href="./stream?id=' . $a['new_id'] . '" target="_blank" rel="noopener">#' . $a['new_id'] . ' ' . $h($s['name']) . '</a>'
					: '<span class="text-danger">#' . $a['new_id'] . ' (deleted: requests are refused again)</span>') . '</td>'
					. '<td class="small">' . $h(date('Y-m-d H:i', $a['created_at'])) . '</td><td class="small text-muted">' . ($a['user_id'] !== null ? 'user #' . $a['user_id'] : '–') . '</td>'
					. '<td><button type="button" class="btn btn-sm py-0 btn-outline-secondary sa-alias-remove" data-old="' . $a['old_id'] . '">Remove</button></td></tr>';
			}
			$rHtml .= '</tbody></table></div>';
		}
		return $rHtml . <<<'JS'
<script>
(function () {
	function send(params, b) {
		b.disabled = true;
		jQuery.post('./api?action=source_audit_alias', params, function (r) {
			if (!r || r.result === false) { alert((r && r.message) || 'Refused.'); b.disabled = false; return; }
			location.reload();
		}, 'json').fail(function (x) {
			var m = x.responseJSON && x.responseJSON.message; alert(m || 'The request failed.'); b.disabled = false;
		});
	}
	document.querySelectorAll('.sa-alias-add').forEach(function (b) {
		b.addEventListener('click', function () {
			var i = document.querySelector('.sa-alias-new[data-old="' + b.dataset.old + '"]');
			if (!i.value) { i.focus(); return; }
			send({op: 'add', old: b.dataset.old, 'new': i.value}, b);
		});
	});
	var m = document.getElementById('sa-alias-manual');
	if (m) { m.addEventListener('click', function () {
		var o = document.getElementById('sa-alias-old').value, n = document.getElementById('sa-alias-new').value;
		if (o && n) { send({op: 'add', old: o, 'new': n}, m); }
	}); }
	document.querySelectorAll('.sa-alias-remove').forEach(function (b) {
		b.addEventListener('click', function () {
			if (confirm('Stop pointing #' + b.dataset.old + '? Requests for it are refused again.')) { send({op: 'remove', old: b.dataset.old}, b); }
		});
	});
})();
</script>
JS;
	}

	/** Verdict => [label, badge class, what it means]. */
	private const RANK_VERDICTS = [
		'partly'      => ['partly helped', 'bg-label-success', 'the first source never got on air; the proposed one did and passed its probes, but did not hold: the better of two weak sources'],
		'helped'      => ['would have helped', 'bg-label-success', 'the first source failed in the day after, the proposed one was seen working (at most one failure an hour on air, most probes passed)'],
		'hurt'        => ['would have hurt', 'bg-label-danger', 'the proposed source failed in the day after while the first did not, or failed at over twice its rate'],
		'both_failed' => ['both failed', 'bg-label-warning', 'both sources failed in the day after: a better order would not have saved the stream, it needs another source (Find sources)'],
		'same'        => ['no difference', 'bg-label-secondary', 'neither failed in the day after'],
		'idle'        => ['not used', 'bg-label-secondary', 'the stream was not started that day: nothing to compare'],
		'unknown'     => ['not enough seen', 'bg-label-secondary', 'the first source failed, but too little was seen of the proposed one (no probe, no time on air) to tell'],
		'gone'        => ['source gone', 'bg-label-secondary', 'one of the two sources is no longer in the stream'],
	];

	/** The Auto-rank view: what shadow mode would have changed, and how it turned out. */
	private static function autoRank(int $rNow, string $rFilter = ''): string {
		$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
		$rFrom = $rNow - 7 * 86400;
		$rRows = AutoRank::decisions($rFrom);
		$rCov = AutoRank::coverage($rNow);
		$rApplying = AutoRank::applying();
		$rHtml = '<div class="d-flex flex-wrap align-items-center gap-3 mb-3 p-3 border rounded' . ($rApplying ? ' border-success' : '') . '"><div class="form-check form-switch mb-0">'
			. '<input class="form-check-input" type="checkbox" id="sa-autorank-apply"' . ($rApplying ? ' checked' : '') . '>'
			. '<label class="form-check-label fw-semibold" for="sa-autorank-apply">Apply safe changes</label></div>'
			. '<div class="small text-muted flex-grow-1">' . ($rApplying ? '<span class="text-success fw-semibold">On.</span> ' : '<span class="fw-semibold">Off: shadow mode, nothing is changed.</span> ')
			. 'When on, a record is applied only when the source it replaces, the first or the next in line, is dead or down by Source Audit: the stream\'s sources are put in the proposed order, at most '
			. AutoRank::APPLY_PER_RUN . ' streams a run. The source on air is never cut: the new order takes effect at the next failover or restart. Each change is in <a href="./source_audit?view=changes">Changes &amp; undo</a> for a week. '
			. 'A choice between two working sources, or by profile alone, is still only recorded.</div></div>'
			. '<script>document.getElementById("sa-autorank-apply").addEventListener("change",function(e){var c=e.target;c.disabled=true;'
			. 'jQuery.post("./api?action=source_audit_autorank",{apply:c.checked?"1":"0"},function(r){if(!r||r.result===false){c.checked=!c.checked;alert("Could not change the switch.");c.disabled=false;return;}location.reload();},"json")'
			. '.fail(function(){c.checked=!c.checked;c.disabled=false;alert("Could not change the switch.");});});</script>';
		$rHtml .= self::scoresBox();
		$rHtml .= '<div class="alert alert-secondary small mb-3"><strong>How records are made.</strong> Every stream with two sources or more is evaluated about every '
			. intdiv(AutoRank::EVAL_EVERY_SEC, 60) . ' minutes with its Source Health scores. A change is recorded when a source further down is clearly better than the first: '
			. 'it has enough data (medium confidence or better, an hour on air or ' . AutoRank::MIN_PROBES_OK . ' good probes), a score of ' . AutoRank::MIN_SCORE . ' or more, ranks above the first, Source Audit does not find it dead or down, and either the first source is dead or down by Source Audit or the other one ranks '
			. (int) AutoRank::MARGIN . ' points higher. The same proposal must come out ' . AutoRank::CONFIRM . ' evaluations in a row, a stream gets at most one record every '
			. intdiv(AutoRank::MIN_INTERVAL_SEC, 3600) . ' h, and a proposal still standing is not recorded twice. Once switched on, a new order would only take effect at the stream\'s next failover or restart, never by cutting the source on air. '
			. 'A day after each record, the day is read again: how the first source did, and what was seen of the proposed one.<br>'
			. '<strong>Profiles.</strong> Sources with the same profile (codec, size, frame rate, scan, audio: the letter beside each) replace each other with only a time jump; '
			. 'a change of profile makes players re-initialise their decoder, where many set-top boxes freeze or lose sound. A is the profile the stream is watched with most. '
			. 'A source of profile A is preferred first when it ranks within ' . (int) AutoRank::PROFILE_SLACK . ' points of the best, and a second kind of record, <em>next in line</em>, proposes '
			. 'putting a source of the first one\'s profile right behind it, so a drop is caught without a profile change. Backups get their profile from a probe: auto-rank makes up to '
			. AutoProbe::PER_RUN . ' of its own every five minutes (never the source on air, nor an account in use unless the provider says a connection is free). '
			. 'A day later, the record also counts the failovers of that day and how many changed profile.</div>';
		$rHtml .= '<p class="small mb-2">Evaluated in the last hour: <strong>' . $rCov['evaluated'] . '</strong> stream(s) of ' . $rCov['streams'] . ' known; proposals waiting for confirmation: <strong>' . $rCov['pending'] . '</strong>.</p>';

		$rCount = array_fill_keys(array_keys(self::RANK_VERDICTS), 0);
		$rOpen = 0;
		foreach ($rRows as &$r) {
			$r['verdict'] = AutoRank::verdictOf($r);
			if ($r['verdict'] === null) {
				$rOpen++;
			} elseif (isset($rCount[$r['verdict']])) {
				$rCount[$r['verdict']]++;
			}
		}
		unset($r);
		// The counters filter the table: one click shows only that verdict.
		$rFilter = $rFilter === 'waiting' || isset(self::RANK_VERDICTS[$rFilter]) ? $rFilter : '';
		$rChip = static fn (string $rKey, string $rClass, string $rText, string $rTitle = ''): string => '<a href="./source_audit?view=rank' . ($rKey !== '' ? '&amp;verdict=' . $rKey : '') . '" class="badge ' . $rClass . ' p-2 text-decoration-none'
			. ($rFilter === $rKey ? ' border border-2 border-dark' : '') . '"' . ($rTitle !== '' ? ' title="' . $h($rTitle) . '"' : '') . '>' . $h($rText) . '</a>';
		$rHtml .= '<div class="d-flex flex-wrap gap-2 mb-3">' . $rChip('', 'bg-label-primary', 'Recorded, last 7 days: ' . count($rRows))
			. $rChip('waiting', 'bg-label-info', 'Waiting a day: ' . $rOpen, 'less than a day old');
		foreach (self::RANK_VERDICTS as $rKey => [$rLabel, $rBadge, $rWhat]) {
			$rHtml .= $rChip($rKey, $rBadge, ucfirst($rLabel) . ': ' . $rCount[$rKey], $rWhat);
		}
		$rHtml .= '</div>';
		if ($rFilter !== '') {
			$rRows = array_values(array_filter($rRows, static fn (array $r): bool => $rFilter === 'waiting' ? $r['verdict'] === null : $r['verdict'] === $rFilter));
		}
		if ($rRows === []) {
			return $rHtml . '<p class="text-muted mb-0">' . ($rFilter !== '' ? 'Nothing with this verdict in the last 7 days.</p>' : 'Nothing recorded yet. The first records come after two evaluations of a stream, about an hour after the module starts evaluating.</p>');
		}
		$rHtml .= '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>When</th><th>Stream</th><th>Proposal</th><th>Why</th>'
			. '<th class="text-center" title="Source Health score of the first source / the proposed one">Scores</th><th title="how the two did in the day after">The day after</th><th>Verdict</th></tr></thead><tbody>';
		foreach (array_slice($rRows, 0, self::MAX_ROWS) as $r) {
			$rSources = array_values(array_filter(array_map(static fn ($v): string => is_string($v) ? trim($v) : '', (array) json_decode(SourceHealthRepository::raw((string) ($r['sources'] ?? '')), true))));
			$rLabel = static function (string $rHash, int $rIndex, string $rProfile = '') use ($rSources, $h): string {
				$rTag = $rProfile !== '' && $rProfile !== '?' ? ' <span class="badge bg-label-dark" title="profile group: A is the one the stream is watched with">' . $h($rProfile) . '</span>' : '';
				// The place it had when the record was made; where it is now, if that changed (an applied record).
				foreach ($rSources as $i => $rSource) {
					if (SourceProber::key($rSource) === $rHash) {
						return '<strong>#' . ($rIndex + 1) . '</strong>' . $rTag . ($i !== $rIndex ? ' <span class="text-muted small">now #' . ($i + 1) . '</span>' : '') . ' <code class="small">' . $h(SourceHealthTab::mask($rSource)) . '</code>';
					}
				}
				return '<strong>#' . ($rIndex + 1) . '</strong>' . $rTag . ' <span class="text-muted small">(no longer in the stream)</span>';
			};
			$rIsOrder = ($r['kind'] ?? 'first') === 'order';
			$rProfileChange = ($r['old_profile'] ?? '') !== '' && ($r['new_profile'] ?? '') !== '' && $r['old_profile'] !== '?' && $r['new_profile'] !== '?' && $r['old_profile'] !== $r['new_profile'];
			if ($r['outcome_at'] === null) {
				$rAfter = '<span class="text-muted small">read in ' . SourceHealthTab::duration(max(60, (int) $r['decided_at'] + AutoRank::OUTCOME_SEC - $rNow)) . '</span>';
				$rVerdict = '<span class="badge bg-label-info">waiting</span>';
			} else {
				$rAfter = '<small>' . ($rIsOrder ? 'next in line' : 'first') . ': ' . (int) $r['old_incidents'] . ' incident(s)' . ((int) $r['old_start_fails'] > 0 ? ', ' . (int) $r['old_start_fails'] . ' failed start(s)' : '')
					. ((int) $r['old_uptime'] > 0 ? ', ' . SourceHealthTab::duration((int) $r['old_uptime']) . ' on air' : '') . '<br>'
					. 'proposed: ' . ((int) $r['new_probe_total'] > 0 ? (int) $r['new_probe_ok'] . '/' . (int) $r['new_probe_total'] . ' probes ok' : 'no probe')
					. ((int) $r['new_uptime'] > 0 ? ', ' . SourceHealthTab::duration((int) $r['new_uptime']) . ' on air, ' . (int) $r['new_incidents'] . ' incident(s)' : '')
					. ((int) ($r['new_start_fails'] ?? 0) > 0 ? ', ' . (int) $r['new_start_fails'] . ' failed start(s)' : '')
					. ($r['failovers'] !== null ? '<br>failovers: ' . (int) $r['failovers'] . ((int) $r['failovers'] > 0 ? ', ' . (int) $r['profile_switches'] . ' to another profile' : '') : '') . '</small>';
				[$rL, $rB, $rW] = self::RANK_VERDICTS[$r['verdict']] ?? [$r['verdict'], 'bg-label-secondary', ''];
				$rVerdict = '<span class="badge ' . $rB . '" title="' . $h($rW) . '">' . $h($rL) . '</span>';
			}
			$rHtml .= '<tr><td><small>' . $h(date('Y-m-d H:i', (int) $r['decided_at'])) . '</small></td>'
				. '<td><a href="./source_health?id=' . (int) $r['stream_id'] . '" target="_blank" rel="noopener">' . $h(SourceHealthRepository::raw((string) ($r['name'] ?? '#' . $r['stream_id']))) . '</a></td>'
				. '<td><small>' . ($rIsOrder ? '<span class="badge bg-label-info" title="the first source stays; the one a drop falls back on changes">next in line</span> ' : '<span class="badge bg-label-primary">first</span> ')
				. $rLabel((string) $r['new_hash'], (int) $r['new_index'], (string) ($r['new_profile'] ?? '')) . '<br><span class="text-muted">instead of</span> ' . $rLabel((string) $r['old_hash'], (int) $r['old_index'], (string) ($r['old_profile'] ?? ''))
				. ((int) $r['on_air'] === 1 ? ' <span class="badge bg-label-success" title="the first source was on air when this was recorded">on air</span>' : '')
				. (($r['applied_batch'] ?? null) !== null ? ' <a href="./source_audit?view=changes" class="badge bg-success text-decoration-none" title="auto-rank put the sources in this order; undo it in Changes &amp; undo">applied</a>' : '')
				. ($rProfileChange && !$rIsOrder ? '<br><span class="badge bg-label-warning" title="players re-initialise their decoder at this switch">profile change ' . $h($r['old_profile'] . '→' . $r['new_profile']) . '</span>' : '')
				. (($r['order_after'] ?? '') !== '' ? '<br><span class="text-muted">order: ' . $h(str_replace(',', ', ', (string) $r['order_after'])) . ' (now ' . $h(str_replace(',', ', ', (string) $r['order_before'])) . ')</span>' : '') . '</small></td>'
				. '<td><small>' . $h($r['reason'])
				. ((!$rIsOrder && (($r['new_score'] !== null && (int) $r['new_score'] < AutoRank::MIN_SCORE) || (float) $r['new_value'] <= (float) $r['old_value']))
					|| ($rIsOrder && AutoRank::oldWasOff((string) $r['reason']) && ($r['new_score'] === null || (int) $r['new_score'] < AutoRank::MIN_SCORE))
					? '<br><span class="badge bg-label-secondary" title="recorded under the first rules: a source scoring under ' . AutoRank::MIN_SCORE . ', or ranking below the first, is no longer proposed">not proposed today</span>' : '')
				. '</small></td>'
				. '<td class="text-center"><small>' . ($r['old_score'] === null ? '–' : (int) $r['old_score']) . ' → <strong>' . ($r['new_score'] === null ? '–' : (int) $r['new_score']) . '</strong></small></td>'
				. '<td>' . $rAfter . '</td><td>' . $rVerdict . '</td></tr>';
		}
		return $rHtml . '</tbody></table></div>' . (count($rRows) > self::MAX_ROWS ? '<p class="text-muted small">The first ' . self::MAX_ROWS . ' of ' . count($rRows) . '.</p>' : '');
	}

	/**
	 * Sources of one stream on one login (user and password), on one domain or
	 * several: one account, one connection limit, down together. Not backups
	 * of each other.
	 *
	 * @param list<string> $rSources
	 */
	private static function sharedLogins(array $rSources): string {
		$rBy = [];
		foreach ($rSources as $i => $rSource) {
			$rLogin = SourceFinder::login((string) $rSource);
			if ($rLogin !== null) {
				$rBy[$rLogin][] = '#' . ($i + 1);
			}
		}
		$rOut = '';
		foreach ($rBy as $rList) {
			if (count($rList) > 1) {
				$rText = 'Sources ' . implode(', ', $rList) . ' log in with the same user and password (on one domain or several): one account, one connection limit, down together. They are not backups of each other.';
				$rOut .= ' <span class="badge bg-label-warning" title="' . htmlspecialchars($rText, ENT_QUOTES) . '">one account: ' . htmlspecialchars(implode(' ', $rList), ENT_QUOTES) . '</span>';
			}
		}
		return $rOut;
	}

	/**
	 * The Find sources view: streams with a problem and the channels of the
	 * Stream Providers that carry their name (SourceFinder), to add.
	 *
	 * @param list<array<string, mixed>> $rRows one per source, as the Sources view builds them
	 */
	private static function find(array $rRows, array $rQuery, array $rState, array $rAccounts, int $rNow): string {
		$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
		$rByStream = [];
		$rHost = [];
		foreach ($rRows as $r) {
			$rID = (int) $r['stream']['id'];
			$rByStream[$rID] ??= ['id' => $rID, 'name' => $r['stream']['name'], 'sources' => $r['stream']['sources'], 'status' => []];
			$rByStream[$rID]['status'][] = $r['status'];
			if (in_array($r['status'], ['on_air', 'ok', 'dead', 'down'], true)) {
				$rHost[$r['host']]['checked'] = ($rHost[$r['host']]['checked'] ?? 0) + 1;
				$rHost[$r['host']]['working'] = ($rHost[$r['host']]['working'] ?? 0) + (in_array($r['status'], ['on_air', 'ok'], true) ? 1 : 0);
			}
		}
		$rHostHealth = [];
		foreach ($rHost as $rName => $c) {
			if ($c['checked'] >= 5) {
				$rHostHealth[(string) $rName] = $c['working'] / $c['checked'];
			}
		}
		$rCounts = array_fill_keys(StreamHealth::LEVELS, 0);
		foreach ($rByStream as &$rStream) {
			$rStream['health'] = StreamHealth::assess($rStream['status']);
			$rCounts[$rStream['health']['level']]++;
		}
		unset($rStream);

		$rWant = in_array($rQuery['level'] ?? '', ['no_working', 'first_off', 'no_backup', 'problems', 'all'], true) ? (string) $rQuery['level'] : 'no_working';
		$rSearch = mb_substr(trim((string) ($rQuery['q'] ?? '')), 0, 100);
		$rShown = array_values(array_filter($rByStream, static fn (array $s): bool =>
			($rWant === 'all' || ($rWant === 'problems' ? $s['health']['level'] !== 'healthy' : ($s['health']['level'] === $rWant || ($rWant === 'no_backup' && $s['health']['no_backup']))))
			&& ($rSearch === '' || mb_stripos($s['name'], $rSearch) !== false)));
		usort($rShown, [StreamHealth::class, 'compare']);
		$rShown = array_slice($rShown, 0, self::MAX_ROWS);

		$rProviders = SourceFinder::providers();
		$rFound = SourceFinder::candidates($rShown, SourceFinder::channels(array_map(static fn (array $s): string => ProviderImport::normalizeName($s['name']), $rShown), $rProviders), $rProviders, $rState, $rAccounts, $rHostHealth, $rNow, LoopGuard::checker($rNow));
		$rLink = static fn (string $rLevel): string => './source_audit?view=find&level=' . rawurlencode($rLevel) . ($rSearch !== '' ? '&q=' . rawurlencode($rSearch) : '');

		$rHtml = '<p class="text-muted small">Channels of your <a href="./providers">Stream Providers</a> named like the stream: the same name once case, HD/FHD/4K, a country prefix (AL:, |AL|) and punctuation are taken off, never a near name. '
			. 'Channels the stream already has, accounts the provider\'s API calls expired or refused, and sources the audit found dead are left out. '
			. 'Best first: an account with a connection to spare, then the provider whose checked sources work best. '
			. 'A channel on a login the stream already uses (the same user and password, even through another domain) is marked <em>not a real backup</em> and comes last: it shares that account\'s connection limit and goes down with it. '
			. 'Only providers whose channel list the core has fetched are searched (Stream Providers, synced hourly). '
			. 'An added source goes first in a stream where nothing works, last otherwise; Changes &amp; undo takes it out again. Check the name before adding: two channels can share one.</p>'
			. '<form method="get" action="./source_audit" class="d-flex flex-wrap gap-2 mb-3" style="max-width:520px"><input type="hidden" name="view" value="find">'
			. '<input type="hidden" name="level" value="' . $h($rWant) . '">'
			. '<input type="search" name="q" value="' . $h($rSearch) . '" class="form-control form-control-sm" style="flex:1;min-width:200px" placeholder="Search stream name">'
			. '<button class="btn btn-sm btn-primary" type="submit">Search</button></form>';
		$rHtml .= '<div class="d-flex flex-wrap gap-2 mb-3">';
		foreach (['no_working' => $rCounts['no_working'], 'first_off' => $rCounts['first_off'], 'no_backup' => $rCounts['no_backup']] as $rLevel => $rN) {
			$rHtml .= '<a href="' . $h($rLink($rLevel)) . '" class="badge ' . self::STREAM_LEVELS[$rLevel][2] . ' p-2' . ($rWant === $rLevel ? ' border border-dark' : '') . '">' . $h(self::STREAM_LEVELS[$rLevel][0]) . ($rLevel === 'no_backup' ? '' : ': ' . $rN) . '</a>';
		}
		$rHtml .= '<a href="' . $h($rLink('problems')) . '" class="badge bg-label-danger p-2' . ($rWant === 'problems' ? ' border border-dark' : '') . '">With problems</a>'
			. '<a href="' . $h($rLink('all')) . '" class="badge bg-label-dark p-2' . ($rWant === 'all' ? ' border border-dark' : '') . '">All streams</a></div>';
		if ($rProviders === []) {
			return $rHtml . '<p class="text-muted mb-0">No enabled Stream Provider with a channel list yet. Add the accounts from <a href="./source_audit?view=accounts">Provider accounts</a>; the core fetches their lists within the hour.</p>';
		}
		$rHtml .= '<p class="small mb-2"><strong>' . count($rFound) . '</strong> of ' . count($rShown) . ' stream(s) shown have a channel to offer; the other '
			. (count($rShown) - count($rFound)) . ' have none in ' . count($rProviders) . ' provider list(s).</p>';
		if ($rFound === []) {
			return $rHtml;
		}
		$rHtml .= '<div class="d-flex flex-wrap gap-2 align-items-center mb-2">'
			. '<button type="button" class="btn btn-sm btn-outline-primary" id="sa-find-best">Pick the best one for each</button>'
			. '<button type="button" class="btn btn-sm btn-primary" id="sa-find-add" disabled>Add selected</button>'
			. '<button type="button" class="btn btn-sm btn-outline-secondary sa-snap-all" title="A picture of every channel offered on this page and of each stream on air, ' . SourceSnapshot::SLOTS . ' at a time: to see that each one carries the channel it is named after">&#128247; Pictures of all shown</button>'
			. '<small class="text-muted">At most ' . SourceActions::ADD_PER_STREAM . ' per stream at a time.</small></div>';
		$rHtml .= '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Stream</th><th>State</th><th>Sources now</th><th>Channels found</th></tr></thead><tbody>';
		foreach ($rShown as $s) {
			if (!isset($rFound[$s['id']])) {
				continue;
			}
			[$rLabel, $rRowClass, $rBadge] = self::STREAM_LEVELS[$s['health']['level']];
			$rStrip = '';
			foreach ($s['status'] as $rStatus) {
				$rStrip .= '<span title="' . $h(self::STRIP[$rStatus][1] ?? $rStatus) . '" style="display:inline-block;width:12px;height:12px;border-radius:3px;margin-right:2px;background:' . (self::STRIP[$rStatus][0] ?? '#c9ccd3') . '"></span>';
			}
			$rCands = '';
			foreach ($rFound[$s['id']] as $i => $c) {
				$rFull = $c['spare'] !== null && $c['spare'] <= 0;
				$rCands .= '<div class="form-check mb-1"><input class="form-check-input sa-find" type="checkbox" id="saf-' . $s['id'] . '-' . $i . '" data-rank="' . $i . '" data-stream="' . $s['id'] . '" '
					. 'data-item="' . $h(json_encode([$s['id'], $c['provider'], $c['channel']])) . '">'
					. '<label class="form-check-label small" for="saf-' . $s['id'] . '-' . $i . '"><strong>' . $h($c['provider_name']) . '</strong> — ' . $h($c['name'])
					. ' <span class="text-muted">#' . $c['channel'] . '</span>'
					. ($c['max'] !== null ? ' · <span class="' . ($rFull ? 'text-danger' : 'text-muted') . '" title="connections in use / allowed on the account">' . $c['active'] . '/' . $c['max'] . ($rFull ? ' full' : '') . '</span>' : '')
					. ($c['health'] !== null ? ' · <span class="text-muted" title="share of this provider\'s checked sources that work">' . (int) round($c['health'] * 100) . '% of its sources work</span>' : '')
					. ($c['note'] !== '' ? ' · <span class="text-success">' . $h($c['note']) . '</span>' : '')
					. ($c['same'] !== '' ? '<br><span class="badge bg-label-warning" title="' . $h($c['same']) . '">not a real backup</span> <small class="text-warning">' . $h($c['same']) . '</small>' : '')
					. (!empty($c['feeds']) ? '<br><span class="badge bg-label-warning" title="this provider\'s server pulls other streams from this panel through a restreamer line: a loop as soon as it pulls this one">its server restreams this panel</span>' : '') . '</label>'
					. ' <button type="button" class="btn btn-sm py-0 px-1 btn-outline-secondary sa-snap" data-stream="' . $s['id'] . '" data-item="' . $h(json_encode([$s['id'], $c['provider'], $c['channel']])) . '" title="A picture of this channel: does it carry what it is named after?">&#128247;</button>'
					. '<div class="sa-snap-out"></div></div>';
			}
			$rHtml .= '<tr class="' . $rRowClass . '"><td><a href="./stream?id=' . $s['id'] . '" target="_blank" rel="noopener">' . $h($s['name']) . '</a>'
				. '<div class="mt-1"><button type="button" class="btn btn-sm py-0 px-1 btn-outline-secondary sa-snap" data-stream="' . $s['id'] . '" data-live="1" title="A picture of the stream as it plays now, from its own segments on this server (no provider connection), to compare">&#128247; on air</button><div class="sa-snap-out"></div></div></td>'
				. '<td><span class="badge ' . $rBadge . '">' . $h($rLabel) . '</span></td><td style="white-space:nowrap">' . $rStrip . '</td><td>' . $rCands . '</td></tr>';
		}
		return $rHtml . '</tbody></table></div>' . self::findScript() . SourceSnapshot::script();
	}

	/** Pick, confirm, add through `api?action=source_audit_add`, then reload. */
	private static function findScript(): string {
		return <<<'JS'
<script>
(function () {
	var boxes = Array.prototype.slice.call(document.querySelectorAll('.sa-find'));
	var add = document.getElementById('sa-find-add'), best = document.getElementById('sa-find-best');
	function picked() { return boxes.filter(function (c) { return c.checked; }); }
	function sync() { var n = picked().length; add.disabled = n === 0; add.textContent = 'Add selected' + (n ? ' (' + n + ')' : ''); }
	boxes.forEach(function (c) { c.addEventListener('change', sync); });
	best.addEventListener('click', function () { boxes.forEach(function (c) { c.checked = c.dataset.rank === '0'; }); sync(); });
	add.addEventListener('click', function () {
		var p = picked(), streams = {};
		p.forEach(function (c) { streams[c.dataset.stream] = 1; });
		if (!p.length || !window.confirm('Add ' + p.length + ' source(s) to ' + Object.keys(streams).length + ' stream(s)? Changes & undo can take them out again.')) { return; }
		add.disabled = true;
		jQuery.post('./api?action=source_audit_add', {items: JSON.stringify(p.map(function (c) { return JSON.parse(c.dataset.item); }))}, function (r) {
			if (!r || r.result !== true) { window.alert((r && r.message) || 'Nothing was added.'); add.disabled = false; return; }
			var why = {};
			(r.refused || []).forEach(function (x) { why[x.why] = (why[x.why] || 0) + 1; });
			var left = Object.keys(why).map(function (k) { return '  - ' + why[k] + '× ' + k; });
			window.alert(r.sources + ' source(s) added to ' + r.streams + ' stream(s).' + (left.length ? String.fromCharCode(10) + 'Not added:' + String.fromCharCode(10) + left.join(String.fromCharCode(10)) : ''));
			window.location.reload();
		}, 'json').fail(function () { window.alert('The request failed.'); add.disabled = false; });
	});
})();
</script>
JS;
	}

	/** The Changes view: what was deleted or moved in the last UNDO_SEC, with Undo. */
	private static function changes(int $rNow): string {
		$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
		$rRows = SourceActions::history($rNow);
		$rHtml = '<p class="text-muted small">Sources deleted from, moved to the end of, or added to their streams from this page in the last ' . intdiv(SourceActions::UNDO_SEC, 86400) . ' days. '
			. 'Undo puts them back where they were (a deleted source is not added twice if it is in the stream again; an added one is taken out). Older entries are forgotten.</p>';
		if ($rRows === []) {
			return $rHtml . '<p class="text-muted mb-0">No changes.</p>';
		}
		$rHtml .= '<div class="table-responsive"><table class="table table-sm"><thead><tr><th>When</th><th>Change</th><th class="text-center">Streams</th><th class="text-center">Sources</th><th>By</th><th></th></tr></thead><tbody>';
		foreach ($rRows as $r) {
			$rHtml .= '<tr><td>' . $h(date('Y-m-d H:i', $r['created_at'])) . '</td>'
				. '<td>' . match ($r['action']) {
					'delete' => '<span class="badge bg-label-danger">deleted</span>',
					'add'    => '<span class="badge bg-label-success">added</span>',
					'rank'   => '<span class="badge bg-label-primary">reordered by auto-rank</span>',
					default  => '<span class="badge bg-label-warning">moved to end</span>',
				} . '</td>'
				. '<td class="text-center">' . $r['streams'] . '</td><td class="text-center">' . $r['sources'] . '</td>'
				. '<td><small class="text-muted">' . ($r['user_id'] !== null ? 'user #' . $r['user_id'] : ($r['action'] === 'rank' ? 'auto-rank' : '–')) . '</small></td>'
				. '<td>' . ($r['undone_at'] !== null ? '<small class="text-muted">undone ' . $h(date('Y-m-d H:i', $r['undone_at'])) . '</small>'
					: '<button type="button" class="btn btn-sm btn-outline-secondary sa-undo" data-batch="' . $h($r['batch']) . '">Undo</button>') . '</td></tr>';
		}
		return $rHtml . '</tbody></table></div>';
	}

	/** Selection, preview, apply and undo: every change is shown and confirmed first. */
	private static function actionScript(): string {
		return <<<'JS'
<script>
(function () {
	var picks = document.querySelectorAll('.sa-pick'), all = document.getElementById('sa-pick-all');
	function picked() { return Array.prototype.filter.call(picks, function (c) { return c.checked; }); }
	function sync() {
		var p = picked(), dead = p.filter(function (c) { return c.dataset.status === 'dead'; }).length;
		document.querySelectorAll('.sa-act[data-selected]').forEach(function (b) {
			var n = b.dataset.do === 'delete' ? dead : p.length;
			b.disabled = n === 0;
			b.textContent = (b.dataset.do === 'delete' ? 'Delete' : 'Move to end') + (n ? ' (' + n + ')' : '');
		});
	}
	picks.forEach(function (c) { c.addEventListener('change', sync); });
	if (all) { all.addEventListener('change', function () { picks.forEach(function (c) { c.checked = all.checked; }); sync(); }); }
	function call(params, done) {
		jQuery.post('./api?action=source_audit_action', params, done, 'json').fail(function () { alert('The request failed.'); });
	}
	document.querySelectorAll('.sa-act').forEach(function (b) {
		b.addEventListener('click', function () {
			var verb = b.dataset.do === 'delete' ? 'Delete' : 'Move to the end';
			var params = {do: b.dataset.do, host: b.dataset.host || '', items: b.dataset.items || '[]'};
			if (b.dataset.selected) {
				params.items = JSON.stringify(picked().filter(function (c) { return b.dataset.do !== 'delete' || c.dataset.status === 'dead'; }).map(function (c) { return [+c.dataset.stream, c.dataset.hash]; }));
			}
			call(Object.assign({op: 'preview'}, params), function (r) {
				if (!r || !r.result) { alert((r && r.message) || 'Nothing to do.'); return; }
				var n = 0, lines = [];
				r.changes.forEach(function (c) { n += c.sources.length; if (lines.length < 25) { lines.push('• ' + c.name + ': ' + c.sources.join(', ')); } });
				if (r.changes.length > 25) { lines.push('… and ' + (r.changes.length - 25) + ' more streams'); }
				var why = {};
				r.refused.forEach(function (x) { why[x.why] = (why[x.why] || 0) + 1; });
				var refused = Object.keys(why).map(function (k) { return '  - ' + why[k] + '× ' + k; });
				var NL = String.fromCharCode(10);
				var left = refused.length ? NL + NL + 'Left alone:' + NL + refused.join(NL) : '';
				if (n === 0) { alert('Nothing to do.' + left); return; }
				if (!confirm(verb + ' ' + n + ' source(s) in ' + r.changes.length + ' stream(s)?' + NL + NL + lines.join(NL) + left + NL + NL + 'It can be undone for 7 days.')) { return; }
				b.disabled = true;
				call(Object.assign({op: 'apply'}, params), function (a) {
					if (a && a.result) { alert(a.sources + ' source(s) in ' + a.streams + ' stream(s): done.' + (a.refused.length ? ' ' + a.refused.length + ' left alone.' : '')); location.reload(); }
					else { alert('Failed.'); b.disabled = false; }
				});
			});
		});
	});
	document.querySelectorAll('.sa-undo').forEach(function (b) {
		b.addEventListener('click', function () {
			if (!confirm('Put these sources back where they were?')) { return; }
			b.disabled = true;
			jQuery.post('./api?action=source_audit_undo', {batch: b.dataset.batch}, function (r) {
				if (r && r.result) { alert(r.sources + ' source(s) in ' + r.streams + ' stream(s) put back.'); location.reload(); } else { alert('Failed.'); b.disabled = false; }
			}, 'json').fail(function () { b.disabled = false; });
		});
	});
})();
</script>
JS;
	}

	/** @param array{api:bool, auth:?bool, status:string, max:?int, active:?int, exp:?int, checked_at:int}|null $rAcct */
	private static function accountNote(?array $rAcct, int $rNow): string {
		if ($rAcct === null || !$rAcct['api']) {
			return '';
		}
		$rDead = ProviderAccount::deadReason($rAcct, $rNow);
		if ($rDead !== null) {
			return '<br><small class="text-danger">' . htmlspecialchars($rDead, ENT_QUOTES) . '</small>';
		}
		return '<br><small class="text-muted" title="What the provider\'s API said ' . htmlspecialchars(SourceHealthTab::duration(max(0, $rNow - $rAcct['checked_at'])), ENT_QUOTES) . ' ago">account '
			. ($rAcct['max'] !== null ? (int) $rAcct['active'] . '/' . (int) $rAcct['max'] . ' conn.' : 'active')
			. ($rAcct['exp'] !== null ? ' · until ' . date('Y-m-d', $rAcct['exp']) : '') . '</small>';
	}

	private static function script(): string {
		return <<<'JS'
<script>
(function () {
	document.querySelectorAll('.sa-recheck').forEach(function (b) {
		b.addEventListener('click', function () {
			b.disabled = true; b.textContent = 'Checking…';
			jQuery.post('./api?action=source_audit_recheck', {hash: b.dataset.hash, stream_id: b.dataset.stream}, function (r) {
				var msg = (r && r.message) || 'Failed';
				var cell = b.closest('tr').querySelector('td:nth-child(6)');
				if (cell) { cell.innerHTML = '<small><strong>' + (r && r.result ? 'Now: ' : 'Not checked: ') + '</strong></small>'; cell.firstChild.appendChild(document.createTextNode(msg)); }
				b.textContent = r && r.result ? 'Done' : 'Recheck'; b.disabled = !!(r && r.result);
			}, 'json').fail(function () { b.disabled = false; b.textContent = 'Recheck'; });
		});
	});
	var q = document.getElementById('sa-requeue');
	if (q) {
		q.addEventListener('click', function () {
			q.disabled = true;
			jQuery.post('./api?action=source_audit_recheck', {hashes: q.dataset.hashes}, function (r) {
				q.textContent = r && r.result ? r.queued + ' queued: checked within the next runs' : 'Failed';
			}, 'json').fail(function () { q.disabled = false; });
		});
	}
})();
</script>
JS;
	}

	private static function rank(string $rStatus): int {
		return (int) array_search($rStatus, ['dead', 'down', 'pending', 'waiting', 'ok', 'on_air', 'skip'], true);
	}
}
