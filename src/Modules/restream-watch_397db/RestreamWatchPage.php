<?php

namespace XcVm\Module\RestreamWatch;

/**
 * The Restream Watch page: the notifications, the restreamer lines, one
 * line's addresses (or the first list, before protection is on) and the
 * settings.
 */
final class RestreamWatchPage {
	/** State => [label, badge class, explanation]. */
	public const STATES = [
		'pending' => ['Trying', 'bg-label-info', 'New address, refused while it shows it keeps trying from a restream tool'],
		'blocked' => ['Blocked', 'bg-label-danger', 'Second or later new address within the hour: refused until you let it in'],
		'held' => ['Player', 'bg-label-warning', 'Not a restream tool (a player, an app, a browser): refused until you let it in'],
		'allowed' => ['Allowed', 'bg-label-success', 'In the line\'s allowed IPs'],
		'abandoned' => ['Gave up', 'bg-label-secondary', 'Tried and stopped; refused'],
		'removed' => ['Taken off', 'bg-label-dark', 'Taken off the line by hand; refused and not learned again'],
		'expired' => ['Unused', 'bg-label-secondary', 'Not used for the set days and taken off; it starts as new if it comes back'],
	];

	public const SOURCES = ['admin' => 'Administrator', 'learned' => 'First list', 'new' => 'Learned'];

	public const LEVELS = ['red' => 'bg-label-danger', 'warn' => 'bg-label-warning', 'info' => 'bg-label-secondary'];

	/** Notifications about the other lines (0.2): their line opens the line's page. */
	public const OTHER_KINDS = ['hidden', 'resale', 'tool'];

	public static function render(int $rUserID, string $rView, int $rNow, bool $rCanEdit): string {
		$rTabs = '<ul class="nav nav-pills mb-3">';
		foreach (['' => 'Restreamer lines', 'events' => 'Notifications', 'settings' => 'Settings'] as $rKey => $rLabel) {
			$rTabs .= '<li class="nav-item"><a class="nav-link' . ($rView === $rKey && $rUserID === 0 ? ' active' : '') . '" href="./restream_watch' . ($rKey !== '' ? '?view=' . $rKey : '') . '">' . $rLabel . '</a></li>';
		}
		$rTabs .= '</ul>';
		$rBody = match (true) {
			$rUserID > 0 => self::line($rUserID, $rNow, $rCanEdit),
			$rView === 'events' => self::events(RestreamWatchService::events(300), $rCanEdit, true),
			$rView === 'settings' => self::settings(RestreamWatchService::config(), $rCanEdit),
			default => self::lines(RestreamWatchService::lines(), RestreamWatchService::attention($rNow)),
		};
		return $rTabs . $rBody . self::script();
	}

	public static function lines(array $rLines, array $rAttention): string {
		$h = self::h(...);
		$rHtml = '';
		if ($rAttention['red'] + $rAttention['warn'] > 0) {
			$rHtml .= '<div class="alert ' . ($rAttention['red'] > 0 ? 'alert-danger' : 'alert-warning') . '">'
				. ($rAttention['red'] > 0 ? $rAttention['red'] . ' red ' : '') . ($rAttention['warn'] > 0 ? ($rAttention['red'] > 0 ? 'and ' : '') . $rAttention['warn'] . ' warning ' : '')
				. 'notification' . ($rAttention['red'] + $rAttention['warn'] === 1 ? '' : 's') . ' not read in the last day. <a href="./restream_watch?view=events">See them</a></div>';
		}
		$rHtml .= '<p class="text-muted">A protected line works only from its servers\' addresses (its allowed IPs); the core refuses every other address. '
			. 'One new address that keeps trying from a restream tool is added, with a notification. Two or more new addresses within an hour stay refused, with a red notification. '
			. 'A player that tries the line is refused and reported.</p>';
		if ($rLines === []) {
			return $rHtml . '<p class="mb-0">No restreamer lines.</p>';
		}
		$rHtml .= '<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Line</th><th>Owner</th><th class="text-center">Max</th><th class="text-center">Now</th><th>Protection</th><th>Addresses</th><th></th></tr></thead><tbody>';
		foreach ($rLines as $rLine) {
			$rStates = '';
			foreach (['blocked', 'held', 'pending'] as $rState) {
				if (!empty($rLine['states'][$rState])) {
					$rStates .= ' <span class="badge ' . self::STATES[$rState][1] . '" title="' . $h(self::STATES[$rState][2]) . '">' . (int) $rLine['states'][$rState] . ' ' . strtolower(self::STATES[$rState][0]) . '</span>';
				}
			}
			$rProtection = $rLine['watch']
				? '<span class="badge bg-label-success">On</span>'
				: ($rLine['ips'] !== [] ? '<span class="badge bg-label-secondary" title="The administrator set its allowed IPs; turning protection on keeps them">Off, own list</span>' : '<span class="badge bg-label-warning" title="Every address can use this line">Off, open</span>');
			$rDisabled = !(int) $rLine['admin_enabled'] || !(int) $rLine['enabled'];
			$rHtml .= '<tr><td><a href="./line?id=' . (int) $rLine['id'] . '">' . $h($rLine['username']) . '</a>' . ($rDisabled ? ' <span class="badge bg-label-dark">disabled</span>' : '') . '</td>'
				. '<td>' . $h($rLine['owner'] ?? '') . '</td>'
				. '<td class="text-center">' . (int) $rLine['max_connections'] . '</td>'
				. '<td class="text-center" title="Connections now, from how many addresses">' . (int) $rLine['cons'] . ($rLine['cons'] > 0 ? ' <small class="text-muted">/ ' . (int) $rLine['live_ips'] . ' IP</small>' : '') . '</td>'
				. '<td>' . $rProtection . '</td>'
				. '<td>' . count($rLine['ips']) . $rStates . '</td>'
				. '<td class="text-end"><a class="btn btn-sm btn-outline-primary" href="./restream_watch?id=' . (int) $rLine['id'] . '">Open</a></td></tr>';
		}
		return $rHtml . '</tbody></table></div>';
	}

	public static function line(int $rUserID, int $rNow, bool $rCanEdit): string {
		$h = self::h(...);
		$rLine = RestreamWatchService::line($rUserID);
		if ($rLine === null) {
			return '<p class="mb-0">Not a restreamer line. <a href="./restream_watch">Back</a></p>';
		}
		$rHtml = '<h5><a href="./line?id=' . $rUserID . '">' . $h($rLine['username']) . '</a> <small class="text-muted">' . (int) $rLine['max_connections'] . ' connections, ' . (int) $rLine['cons'] . ' now</small></h5>';
		if (!$rLine['watch']) {
			$rHtml .= self::proposal($rLine, RestreamWatchService::proposal($rUserID, $rNow), $rCanEdit);
		} else {
			$rHtml .= self::addresses($rUserID, RestreamWatchService::ips($rUserID), $rCanEdit, $rNow);
		}
		$rEvents = RestreamWatchService::events(50, $rUserID);
		if ($rEvents !== []) {
			$rHtml .= '<h6 class="mt-4">Notifications of this line</h6>' . self::events($rEvents, $rCanEdit, false);
		}
		return $rHtml;
	}

	public static function proposal(array $rLine, array $rRows, bool $rCanEdit): string {
		$h = self::h(...);
		$rHtml = '<p>Protection is off: ' . ($rLine['ips'] !== [] ? 'the line works only from the addresses you set (' . $h(implode(', ', $rLine['ips'])) . '). Turning protection on keeps them and adds the ones chosen below.' : 'every address can use this line.') . '</p>'
			. '<p class="text-muted">Its addresses of the last ' . RestreamWatchService::PROPOSAL_DAYS . ' days. Those connected an hour or more, or connected now, are chosen. '
			. 'In the first hours after turning protection on, a server the list missed is added by itself one by one, with a notification.</p>';
		if ($rRows === [] && $rLine['ips'] === []) {
			return $rHtml . '<p class="mb-0">The line has not been used in these days, so there is nothing to start from.</p>';
		}
		$rHtml .= '<div class="table-responsive"><table class="table table-sm"><thead><tr><th></th><th>Address</th><th class="text-center">Hours</th><th class="text-center">Sessions</th><th>Last</th><th>ISP</th><th>Program</th></tr></thead><tbody>';
		foreach ($rRows as $rRow) {
			$rHtml .= '<tr><td><input type="checkbox" class="rw-pick" value="' . $h($rRow['ip']) . '"' . ($rRow['proposed'] ? ' checked' : '') . ($rCanEdit ? '' : ' disabled') . '></td>'
				. '<td>' . $h($rRow['ip']) . ($rRow['live'] ? ' <span class="badge bg-label-success">now</span>' : '') . '</td>'
				. '<td class="text-center">' . $h($rRow['hours']) . '</td><td class="text-center">' . (int) $rRow['sessions'] . '</td>'
				. '<td class="text-nowrap">' . self::when((int) $rRow['last']) . '</td>'
				. '<td>' . $h(trim($rRow['isp'] . ($rRow['country'] !== '' ? ', ' . $rRow['country'] : ''), ', ')) . '</td>'
				. '<td><small>' . $h(html_entity_decode($rRow['user_agent'], ENT_QUOTES)) . '</small></td></tr>';
		}
		$rHtml .= '</tbody></table></div>';
		if ($rCanEdit) {
			$rHtml .= '<button class="btn btn-primary rw-enable" data-id="' . (int) $rLine['id'] . '">Turn protection on</button>';
		}
		return $rHtml;
	}

	public static function addresses(int $rUserID, array $rRows, bool $rCanEdit, int $rNow): string {
		$h = self::h(...);
		$rHtml = '<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Address</th><th>State</th><th>From</th><th>First seen</th><th>Last seen</th><th class="text-center">Refused</th><th>ISP</th><th>Program</th><th></th></tr></thead><tbody>';
		foreach ($rRows as $rRow) {
			$rState = self::STATES[$rRow['state']] ?? [$rRow['state'], 'bg-label-secondary', ''];
			$rButton = '';
			if ($rCanEdit) {
				$rButton = $rRow['state'] === 'allowed'
					? '<button class="btn btn-sm btn-outline-danger rw-ip" data-do="remove" data-id="' . $rUserID . '" data-ip="' . $h($rRow['ip']) . '">Take off</button>'
					: '<button class="btn btn-sm btn-outline-success rw-ip" data-do="allow" data-id="' . $rUserID . '" data-ip="' . $h($rRow['ip']) . '">Let in</button>';
			}
			$rHtml .= '<tr><td>' . $h($rRow['ip']) . '</td>'
				. '<td><span class="badge ' . $rState[1] . '" title="' . $h($rState[2]) . '">' . $h($rState[0]) . '</span></td>'
				. '<td>' . $h(self::SOURCES[$rRow['source']] ?? $rRow['source']) . '</td>'
				. '<td class="text-nowrap">' . self::when((int) $rRow['first_seen']) . '</td>'
				. '<td class="text-nowrap">' . self::when((int) $rRow['last_seen']) . '</td>'
				. '<td class="text-center">' . ((int) $rRow['attempts'] ?: '') . '</td>'
				. '<td>' . $h(trim($rRow['isp'] . ($rRow['country'] !== '' ? ', ' . $rRow['country'] : ''), ', ')) . '</td>'
				. '<td><small>' . $h(html_entity_decode((string) $rRow['user_agent'], ENT_QUOTES)) . '</small></td>'
				. '<td class="text-end">' . $rButton . '</td></tr>';
		}
		$rHtml .= '</tbody></table></div>';
		if ($rCanEdit) {
			$rHtml .= '<div class="d-flex gap-2 mt-2"><input type="text" class="form-control form-control-sm" style="max-width:220px" id="rw-new-ip" placeholder="Address to let in">'
				. '<button class="btn btn-sm btn-outline-success rw-ip" data-do="allow" data-id="' . $rUserID . '" data-from="rw-new-ip">Let in</button>'
				. '<button class="btn btn-sm btn-outline-secondary ms-auto rw-disable" data-id="' . $rUserID . '">Turn protection off</button></div>';
		}
		unset($rNow);
		return $rHtml;
	}

	public static function events(array $rEvents, bool $rCanEdit, bool $rAll): string {
		$h = self::h(...);
		if ($rEvents === []) {
			return '<p class="mb-0">No notifications yet.</p>';
		}
		$rHtml = '';
		if ($rAll && $rCanEdit) {
			$rHtml .= '<button class="btn btn-sm btn-outline-secondary mb-2 rw-seen">Mark all as read</button>';
		}
		$rHtml .= '<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Time</th>' . ($rAll ? '<th>Line</th>' : '') . '<th>What</th><th>Addresses</th><th>Details</th></tr></thead><tbody>';
		foreach ($rEvents as $rEvent) {
			$rWhat = ['hidden' => 'Hidden restreamer', 'resale' => 'Resale', 'tool' => 'Restream tool', 'added' => 'New address added', 'burst' => 'New addresses blocked', 'held' => 'Player refused', 'abandoned' => 'Tried and gave up', 'expired' => 'Unused addresses taken off', 'allowed' => 'Let in', 'removed' => 'Taken off', 'enabled' => 'Protection on', 'disabled' => 'Protection off'][$rEvent['kind']] ?? $rEvent['kind'];
			$rHtml .= '<tr' . (!(int) $rEvent['seen'] && $rEvent['level'] !== 'info' ? ' class="fw-semibold"' : '') . '><td class="text-nowrap">' . self::when((int) $rEvent['time']) . '</td>'
				. ($rAll ? '<td><a href="./' . (in_array($rEvent['kind'], self::OTHER_KINDS, true) ? 'line' : 'restream_watch') . '?id=' . (int) $rEvent['user_id'] . '">' . $h($rEvent['username'] ?? ('#' . $rEvent['user_id'])) . '</a></td>' : '')
				. '<td><span class="badge ' . (self::LEVELS[$rEvent['level']] ?? 'bg-label-secondary') . '">' . $h($rWhat) . '</span></td>'
				. '<td>' . $h($rEvent['ips']) . '</td><td><small>' . $h($rEvent['detail']) . '</small></td></tr>';
		}
		return $rHtml . '</tbody></table></div>';
	}

	public static function settings(array $rConfig, bool $rCanEdit): string {
		$h = self::h(...);
		$rFields = [
			'attempts' => 'Refusals a new address needs before it is added',
			'minutes' => '… spread over at least (minutes)',
			'window_minutes' => 'Two or more new addresses within (minutes) are blocked',
			'abandon_minutes' => 'An address that stops trying for (minutes) gave up',
			'learn_hours' => 'After protection is turned on, new servers are learned one by one for (hours)',
			'expire_days' => 'A learned address unused for (days) is taken off',
		];
		$rHtml = '<form id="rw-settings" style="max-width:640px">';
		foreach ($rFields as $rKey => $rLabel) {
			$rHtml .= '<div class="mb-2 row"><label class="col-8 col-form-label">' . $h($rLabel) . '</label><div class="col-4"><input type="number" class="form-control form-control-sm" name="' . $rKey . '" value="' . (int) $rConfig[$rKey] . '"' . ($rCanEdit ? '' : ' disabled') . '></div></div>';
		}
		$rHtml .= '<div class="mb-2"><label class="form-label">Restream tools (user agents, part of the name, comma-separated). An address from anything else is a player and is never added by itself.</label>'
			. '<textarea class="form-control form-control-sm" rows="3" name="tools"' . ($rCanEdit ? '' : ' disabled') . '>' . $h($rConfig['tools']) . '</textarea></div>';
		$rHtml .= '<h6 class="mt-4">Other lines (notifications only, nothing is refused)</h6>';
		$rOthers = [
			'watch_others' => 'Watch the other lines (1 = on, 0 = off)',
			'resale_window_minutes' => 'Resale: within (minutes)',
			'resale_extra_ips' => 'Resale: more addresses than the line\'s connections plus',
			'resale_countries' => 'Resale: or this many countries',
			'probe' => 'Hidden restreamers: ask the addresses once a day whether they run a panel (1 = on, 0 = off)',
			'probe_per_run' => 'Addresses asked per minute',
		];
		foreach ($rOthers as $rKey => $rLabel) {
			$rHtml .= '<div class="mb-2 row"><label class="col-8 col-form-label">' . $h($rLabel) . '</label><div class="col-4"><input type="number" class="form-control form-control-sm" name="' . $rKey . '" value="' . (int) $rConfig[$rKey] . '"' . ($rCanEdit ? '' : ' disabled') . '></div></div>';
		}
		$rHtml .= '<div class="mb-2"><label class="form-label">Ports asked (comma-separated, at most 10): <code>/player_api.php</code> without an account; an Xtream-style panel answers it even so.</label>'
			. '<input type="text" class="form-control form-control-sm" name="probe_ports" value="' . $h($rConfig['probe_ports']) . '"' . ($rCanEdit ? '' : ' disabled') . '></div>';
		if ($rCanEdit) {
			$rHtml .= '<button type="submit" class="btn btn-primary">Save</button>';
		}
		return $rHtml . '</form>';
	}

	private static function script(): string {
		return <<<'HTML'
<script>
(function () {
	function post(params, confirmText) {
		if (confirmText && !confirm(confirmText)) { return; }
		jQuery.post('./api?action=restream_watch_action', params, function (r) {
			if (r && r.result) { location.reload(); } else { alert((r && r.message) || 'The request failed.'); }
		}, 'json').fail(function () { alert('The request failed.'); });
	}
	document.querySelectorAll('.rw-enable').forEach(function (b) {
		b.addEventListener('click', function () {
			var ips = Array.prototype.map.call(document.querySelectorAll('.rw-pick:checked'), function (c) { return c.value; });
			post({do: 'enable', id: b.dataset.id, ips: JSON.stringify(ips)}, 'Turn protection on with ' + ips.length + ' address(es)? Every other address will be refused.');
		});
	});
	document.querySelectorAll('.rw-disable').forEach(function (b) {
		b.addEventListener('click', function () { post({do: 'disable', id: b.dataset.id}, 'Turn protection off? The line keeps only the addresses you set by hand, or is open to every address if there are none.'); });
	});
	document.querySelectorAll('.rw-ip').forEach(function (b) {
		b.addEventListener('click', function () {
			var ip = b.dataset.from ? document.getElementById(b.dataset.from).value.trim() : b.dataset.ip;
			if (!ip) { return; }
			post({do: b.dataset.do, id: b.dataset.id, ip: ip}, (b.dataset.do === 'allow' ? 'Let ' + ip + ' use this line?' : 'Take ' + ip + ' off this line? It will be refused.'));
		});
	});
	document.querySelectorAll('.rw-seen').forEach(function (b) {
		b.addEventListener('click', function () { post({do: 'seen'}); });
	});
	var f = document.getElementById('rw-settings');
	if (f) {
		f.addEventListener('submit', function (e) {
			e.preventDefault();
			var s = {};
			Array.prototype.forEach.call(f.elements, function (el) { if (el.name) { s[el.name] = el.value; } });
			post({do: 'settings', settings: JSON.stringify(s)});
		});
	}
})();
</script>
HTML;
	}

	private static function when(int $rTime): string {
		return $rTime > 0 ? date('Y-m-d H:i', $rTime) : '';
	}

	private static function h(mixed $v): string {
		return htmlspecialchars((string) $v, ENT_QUOTES);
	}
}
