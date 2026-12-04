<?php

namespace XcVm\Module\PublicLinks;

/**
 * The Public Links page: EPG links, then channel icons. Plain Bootstrap 5
 * cards, like the panel's own settings pages; the actions post to
 * `api?action=public_links_*`.
 */
final class PublicLinksPage {
	/**
	 * @param array{settings: array{epg_tokens: bool, epg_base: string, images_base: string}, tokens: array{tokens: int, lines: int}, icons: array{total: int, empty: int, local: array<string, int>, external: int, hosts: array<string, int>}} $rData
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
			. self::script();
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
})();
</script>
JS;
	}
}
