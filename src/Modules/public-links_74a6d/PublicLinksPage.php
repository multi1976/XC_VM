<?php

namespace XcVm\Module\PublicLinks;

/**
 * The Public Links page: EPG links, then channel icons. Plain Bootstrap 5
 * cards, like the panel's own settings pages; the actions post to
 * `api?action=public_links_*`.
 */
final class PublicLinksPage {
	/**
	 * @param array{settings: array{epg_tokens: bool, epg_base: string, images_base: string}, tokens: array{tokens: int, lines: int}, icons: array{total: int, empty: int, local: array<string, int>, external: int, hosts: array<string, int>}, rules?: array{country: array<string, string>, category: array<int, string>}, categories?: list<array{id: int, type: string, name: string}>, servers?: array<int, string>, coverage?: array<string, array<int, string|null>>} $rData
	 */
	public static function render(array $rData): string {
		$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
		$rSet = $rData['settings'];
		$rIcons = $rData['icons'];

		$rLocal = '';
		foreach ($rIcons['local'] as $rServer => $rCount) {
			$rLocal .= '<li>' . $e((string) $rServer) . ': <strong>' . (int) $rCount . '</strong></li>';
		}
		$rHosts = '';
		foreach ($rIcons['hosts'] as $rHost => $rCount) {
			$rHosts .= '<li><code>' . $e((string) $rHost) . '</code>: ' . (int) $rCount . '</li>';
		}
		$rManyServers = count($rIcons['local']) > 1;

		return '<div class="card mb-6"><div class="card-header"><h5 class="card-title mb-1">EPG links</h5>'
			. '<p class="text-body-secondary mb-0">The EPG link a line gets in its playlist, on the Lines page and on its own profile. '
			. 'With token links on, it carries a token that opens that line\'s EPG and nothing else, instead of its username and password. '
			. 'Apps that log in with the Xtream API still build <code>xmltv.php?username=…&amp;password=…</code> themselves.</p></div>'
			. '<div class="card-body">'
			. '<div class="form-check form-switch mb-4"><input class="form-check-input" type="checkbox" id="pl-epg-tokens"' . ($rSet['epg_tokens'] ? ' checked' : '') . '>'
			. '<label class="form-check-label" for="pl-epg-tokens">Give lines EPG links with a token</label></div>'
			. '<div class="mb-4"><label class="form-label" for="pl-epg-base">EPG address</label>'
			. '<input type="url" class="form-control" id="pl-epg-base" placeholder="https://epg.example.com" value="' . $e($rSet['epg_base']) . '">'
			. '<div class="form-text">Where EPG links point. Empty: the address the playlist was asked from. '
			. 'Any domain that reaches this panel works: the link is <code>epg.php?t=…</code> on it.</div>'
			. '<div class="invalid-feedback">Give an address such as https://epg.example.com: a scheme and a host, no username, no ?query.</div></div>'
			. '<p class="mb-4">' . (int) $rData['tokens']['tokens'] . ' of ' . (int) $rData['tokens']['lines'] . ' lines have a token. '
			. 'A line gets one the first time its link is given out.</p>'
			. '<div class="row g-3 align-items-end mb-2"><div class="col-sm-6"><label class="form-label" for="pl-rotate-user">New token for one line</label>'
			. '<input type="text" class="form-control" id="pl-rotate-user" placeholder="Username" autocomplete="off"></div>'
			. '<div class="col-auto"><button type="button" class="btn btn-outline-primary" id="pl-rotate-one">Give a new token</button></div>'
			. '<div class="col-auto"><button type="button" class="btn btn-outline-danger" id="pl-rotate-all">New tokens for every line</button></div></div>'
			. '<div class="form-text mb-0">The old link stops working at once. The line gets its new link with its next playlist.</div>'
			. '</div></div>'

			. '<div class="card mb-6"><div class="card-header"><h5 class="card-title mb-1">Channel icons</h5>'
			. '<p class="text-body-secondary mb-0">An icon kept on the panel is given out at the address of the server that keeps it; an icon on another host, at that host\'s address, and it is gone when that host is.</p></div>'
			. '<div class="card-body">'
			. '<div class="mb-4"><label class="form-label" for="pl-images-base">Images address</label>'
			. '<input type="url" class="form-control" id="pl-images-base" placeholder="https://img.example.com" value="' . $e($rSet['images_base']) . '">'
			. '<div class="form-text">One address for every image kept on the panel (icons, covers): the link is <code>images/…</code> on it. '
			. 'Empty: each server\'s own address. It has to reach the server that keeps the images.</div>'
			. '<div class="invalid-feedback">Give an address such as https://img.example.com: a scheme and a host, no username, no ?query.</div></div>'
			. ($rManyServers ? '<div class="alert alert-warning">The icons are kept on more than one server. One images address serves only the server it reaches: the icons on the others would not be found there.</div>' : '')
			. '<div class="row mb-4"><div class="col-md-4"><p class="mb-1">Channels: <strong>' . (int) $rIcons['total'] . '</strong>, without an icon: ' . (int) $rIcons['empty'] . '</p>'
			. '<p class="mb-1">Kept on the panel:</p><ul class="mb-0">' . ($rLocal !== '' ? $rLocal : '<li>none</li>') . '</ul></div>'
			. '<div class="col-md-8"><p class="mb-1">On other hosts: <strong id="pl-external">' . (int) $rIcons['external'] . '</strong></p>'
			. '<ul class="mb-0">' . $rHosts . '</ul></div></div>'
			. '<button type="button" class="btn btn-outline-primary" id="pl-copy-icons"' . ($rIcons['external'] === 0 ? ' disabled' : '') . '>Keep the icons from other hosts on this panel</button>'
			. '<div class="form-text">jpg and png only; an icon that cannot be fetched keeps its address and is listed below.</div>'
			. '<div id="pl-copy-result" class="mt-3"></div>'
			. '</div></div>'

			. '<div class="mb-6"><button type="button" class="btn btn-primary" id="pl-save">Save</button> <span id="pl-saved" class="ms-2"></span></div>'
			. self::domainCard($rData)
			. self::script();
	}

	/**
	 * Domain rules: by country, by category; which hostname each server has
	 * in each domain; a DNS check; where a viewer would be sent.
	 */
	private static function domainCard(array $rData): string {
		$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
		$rRules = $rData['rules'] ?? ['country' => [], 'category' => []];
		$rServers = $rData['servers'] ?? [];
		$rCoverage = $rData['coverage'] ?? [];
		$rTypes = ['live' => 'Live', 'radio' => 'Radio', 'movie' => 'Movies', 'series' => 'Series'];
		$rOptions = '<option value="">Category…</option>';
		$rGroup = null;
		foreach ($rData['categories'] ?? [] as $rCategory) {
			if ($rCategory['type'] !== $rGroup) {
				$rOptions .= ($rGroup === null ? '' : '</optgroup>') . '<optgroup label="' . $e($rTypes[$rCategory['type']] ?? ucfirst($rCategory['type'])) . '">';
				$rGroup = $rCategory['type'];
			}
			$rOptions .= '<option value="' . (int) $rCategory['id'] . '">' . $e($rCategory['name']) . '</option>';
		}
		$rOptions .= $rGroup === null ? '' : '</optgroup>';

		$rCoverageHtml = '';
		if ($rCoverage !== []) {
			$rCoverageHtml = '<div class="table-responsive mb-3"><table class="table table-sm mb-0"><thead><tr><th>Domain</th>';
			foreach ($rServers as $rName) {
				$rCoverageHtml .= '<th>' . $e($rName) . '</th>';
			}
			$rCoverageHtml .= '</tr></thead><tbody>';
			foreach ($rCoverage as $rDomain => $rHosts) {
				$rCoverageHtml .= '<tr><td><code>' . $e((string) $rDomain) . '</code></td>';
				foreach (array_keys($rServers) as $rID) {
					$rHost = $rHosts[$rID] ?? null;
					$rCoverageHtml .= '<td>' . ($rHost !== null ? '<code>' . $e($rHost) . '</code>' : '<span class="text-warning">own address</span>') . '</td>';
				}
				$rCoverageHtml .= '</tr>';
			}
			$rCoverageHtml .= '</tbody></table></div>'
				. '<p class="form-text mb-2">A server gets a hostname in a domain from its <em>Domain Name</em> list (Servers → Edit): add <code>lb-de.de-domain.com</code> to the German server\'s list, after the address it already has. '
				. '"Own address": that server has none in the domain, and a viewer sent there keeps the server\'s usual address.</p>'
				. '<button type="button" class="btn btn-sm btn-outline-secondary" id="pl-dns">Check DNS</button><div id="pl-dns-result" class="mt-2 mb-4"></div>';
		}

		return '<div class="card mb-6"><div class="card-header"><h5 class="card-title mb-1">Domain rules</h5>'
			. '<p class="text-body-secondary mb-0">The domain a viewer is sent to when a channel is opened. The panel still picks the load balancer; a rule picks the name it is reached by. '
			. 'The viewer\'s country comes first, for every category; then the channel\'s category; without a rule, the server\'s usual address.</p></div>'
			. '<div class="card-body">'
			. '<div class="row g-4"><div class="col-lg-6"><h6>By country</h6><div id="pl-rules-country"></div>'
			. '<button type="button" class="btn btn-sm btn-outline-primary mt-2" id="pl-add-country">Add a country</button></div>'
			. '<div class="col-lg-6"><h6>By category</h6><div id="pl-rules-category"></div>'
			. '<button type="button" class="btn btn-sm btn-outline-primary mt-2" id="pl-add-category">Add a category</button></div></div>'
			. '<div class="mt-4 mb-4"><button type="button" class="btn btn-primary" id="pl-save-rules">Save the rules</button> <span id="pl-rules-saved" class="ms-2"></span></div>'
			. $rCoverageHtml
			. '<h6>Where would a viewer be sent?</h6>'
			. '<div class="row g-2 align-items-end"><div class="col-auto"><label class="form-label" for="pl-test-country">Country</label><input type="text" class="form-control" id="pl-test-country" maxlength="2" placeholder="DE" style="width:5em"></div>'
			. '<div class="col-auto"><label class="form-label" for="pl-test-stream">Stream id</label><input type="number" class="form-control" id="pl-test-stream" min="1" style="width:9em"></div>'
			. '<div class="col-auto"><button type="button" class="btn btn-outline-primary" id="pl-test">Show</button></div></div>'
			. '<div id="pl-test-result" class="mt-3"></div>'
			. '</div></div>'
			. '<template id="pl-row-country"><div class="input-group mb-2 pl-row"><input type="text" class="form-control pl-key" maxlength="2" placeholder="DE" style="max-width:5em"><input type="text" class="form-control pl-domain" placeholder="de-domain.com"><button type="button" class="btn btn-outline-danger pl-remove" title="Remove">&times;</button></div></template>'
			. '<template id="pl-row-category"><div class="input-group mb-2 pl-row"><select class="form-select pl-key" style="max-width:55%">' . $rOptions . '</select><input type="text" class="form-control pl-domain" placeholder="al-domain.com"><button type="button" class="btn btn-outline-danger pl-remove" title="Remove">&times;</button></div></template>'
			. '<script>window.plRules = ' . json_encode(['country' => $rRules['country'], 'category' => $rRules['category'], 'servers' => $rServers], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>';
	}

	private static function script(): string {
		return <<<'JS'
<script>
(function () {
	function post(action, data, done) {
		jQuery.post('./api?action=' + action, data, done, 'json').fail(function () { alert('The request failed.'); });
	}
	var fields = {epg_base_url: 'pl-epg-base', images_base_url: 'pl-images-base'};
	document.getElementById('pl-save').addEventListener('click', function () {
		var saved = document.getElementById('pl-saved');
		Object.keys(fields).forEach(function (k) { document.getElementById(fields[k]).classList.remove('is-invalid'); });
		post('public_links_save', {
			epg_tokens: document.getElementById('pl-epg-tokens').checked ? 1 : 0,
			epg_base: document.getElementById('pl-epg-base').value,
			images_base: document.getElementById('pl-images-base').value
		}, function (r) {
			if (r && r.result) { saved.textContent = 'Saved.'; saved.className = 'ms-2 text-success'; return; }
			if (r && fields[r.field]) { document.getElementById(fields[r.field]).classList.add('is-invalid'); }
			saved.textContent = 'Not saved.'; saved.className = 'ms-2 text-danger';
		});
	});
	document.getElementById('pl-rotate-one').addEventListener('click', function () {
		var user = document.getElementById('pl-rotate-user').value.trim();
		if (!user) { return; }
		post('public_links_rotate', {username: user}, function (r) {
			alert(r && r.result ? (r.rotated ? 'The line has a new token.' : 'The line had no token yet: it gets one with its next link.') : ((r && r.message) || 'No new token.'));
		});
	});
	document.getElementById('pl-rotate-all').addEventListener('click', function () {
		if (!confirm('Every line\'s EPG link stops working until the line takes its playlist again. Give every line a new token?')) { return; }
		post('public_links_rotate', {all: 1}, function (r) {
			if (r && r.result) { location.reload(); } else { alert('No new tokens.'); }
		});
	});
	var copy = document.getElementById('pl-copy-icons');
	copy.addEventListener('click', function () {
		var out = document.getElementById('pl-copy-result'), seen = 0, copied = 0, kept = [];
		copy.disabled = true;
		function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
		function step(after) {
			out.textContent = 'Looked at ' + seen + ' icons, kept ' + copied + ' on the panel…';
			post('public_links_icons', {after: after}, function (r) {
				if (!r || !r.result) { out.textContent = 'Stopped: the request failed.'; copy.disabled = false; return; }
				seen += r.seen; copied += r.copied; kept = kept.concat(r.kept);
				if (r.next !== null) { step(r.next); return; }
				out.innerHTML = '<p class="mb-1">Done: ' + copied + ' of ' + seen + ' icons are now kept on the panel.</p>'
					+ (kept.length ? '<p class="mb-1">These ' + kept.length + ' kept their address:</p><ul class="mb-0">'
						+ kept.slice(0, 200).map(function (k) { return '<li><a href="./stream?id=' + k.id + '">' + esc(k.name) + '</a>: <code>' + esc(k.icon) + '</code></li>'; }).join('')
						+ '</ul>' : '');
				document.getElementById('pl-external').textContent = String(kept.length);
			});
		}
		step(0);
	});
	(function () {
		var rules = window.plRules || {country: {}, category: {}, servers: {}};
		function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
		function addRow(kind, key, domain) {
			var box = document.getElementById('pl-rules-' + kind);
			var row = document.getElementById('pl-row-' + kind).content.firstElementChild.cloneNode(true);
			row.querySelector('.pl-key').value = key || '';
			row.querySelector('.pl-domain').value = domain || '';
			row.querySelector('.pl-remove').addEventListener('click', function () { row.remove(); });
			box.appendChild(row);
		}
		Object.keys(rules.country).forEach(function (k) { addRow('country', k, rules.country[k]); });
		Object.keys(rules.category).forEach(function (k) { addRow('category', k, rules.category[k]); });
		document.getElementById('pl-add-country').addEventListener('click', function () { addRow('country'); });
		document.getElementById('pl-add-category').addEventListener('click', function () { addRow('category'); });
		function rows(kind) {
			return Array.prototype.map.call(document.querySelectorAll('#pl-rules-' + kind + ' .pl-row'), function (r) {
				return [r.querySelector('.pl-key').value.trim(), r.querySelector('.pl-domain').value.trim()];
			});
		}
		document.getElementById('pl-save-rules').addEventListener('click', function () {
			var out = document.getElementById('pl-rules-saved');
			document.querySelectorAll('.pl-row').forEach(function (r) { r.querySelectorAll('input, select').forEach(function (f) { f.classList.remove('is-invalid'); }); });
			post('public_links_domains', {countries: JSON.stringify(rows('country')), categories: JSON.stringify(rows('category'))}, function (r) {
				if (r && r.result) { out.textContent = 'Saved.'; out.className = 'ms-2 text-success'; setTimeout(function () { location.reload(); }, 600); return; }
				(r && r.bad || []).forEach(function (b) {
					var p = b.split(':'), row = document.querySelectorAll('#pl-rules-' + p[0] + ' .pl-row')[+p[1]];
					if (row) { row.querySelectorAll('input, select').forEach(function (f) { f.classList.add('is-invalid'); }); }
				});
				out.textContent = 'Not saved: check the rows in red (a two-letter country, a category, a domain such as de-domain.com).'; out.className = 'ms-2 text-danger';
			});
		});
		var dns = document.getElementById('pl-dns');
		if (dns) {
			dns.addEventListener('click', function () {
				var out = document.getElementById('pl-dns-result');
				out.textContent = 'Checking…';
				post('public_links_dns', {}, function (r) {
					if (!r || !r.result) { out.textContent = 'The check failed.'; return; }
					if (!r.hosts.length) { out.textContent = 'No hostname to check.'; return; }
					out.innerHTML = '<ul class="mb-0">' + r.hosts.map(function (h) {
						return '<li class="' + (h.ok ? 'text-success' : 'text-danger') + '"><code>' + esc(h.host) + '</code> → '
							+ (h.found.length ? esc(h.found.join(', ')) : 'does not resolve')
							+ (h.ok ? ': reaches ' + esc(h.server) : ': ' + esc(h.server) + ' is ' + esc(h.expected)) + '</li>';
					}).join('') + '</ul>';
				});
			});
		}
		document.getElementById('pl-test').addEventListener('click', function () {
			var out = document.getElementById('pl-test-result');
			post('public_links_route', {country: document.getElementById('pl-test-country').value, stream: document.getElementById('pl-test-stream').value}, function (r) {
				if (!r || !r.result) { out.textContent = (r && r.message) || 'Nothing to show.'; return; }
				var why = r.rule ? (r.rule.by.indexOf('country:') === 0 ? 'the rule for ' + esc(r.rule.by.slice(8)) : 'the rule for category ' + esc(r.rule.by.slice(9))) + ': <code>' + esc(r.rule.domain) + '</code>' : 'no rule: every server keeps its usual address';
				out.innerHTML = '<p class="mb-1"><strong>' + esc(r.stream) + '</strong>, ' + why + '.</p>'
					+ (r.servers.length ? '<ul class="mb-0">' + r.servers.map(function (s) {
						return '<li>' + esc(s.name) + ': ' + (s.host ? '<code>' + esc(s.host) + '</code>' : 'its usual address') + '</li>';
					}).join('') + '</ul>' : '<p class="mb-0">The stream runs on no server.</p>');
			});
		});
	})();
})();
</script>
JS;
	}
}
