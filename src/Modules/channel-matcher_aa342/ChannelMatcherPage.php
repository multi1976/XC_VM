<?php

namespace XcVm\Module\ChannelMatcher;

/**
 * The Channel Matcher page. The table is drawn in the browser from
 * `api?action=channel_matcher_epg`; nothing is stored until Apply.
 */
final class ChannelMatcherPage {
	/**
	 * @param array{categories: list<array{id: int, name: string}>, sources: array<int, string>, last: array{batch: string, at: int, count: int}|null, last_logo?: array{batch: string, at: int, count: int}|null} $rData
	 */
	public static function render(array $rData): string {
		$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
		$rCategories = '<option value="0">All live categories</option>';
		foreach ($rData['categories'] as $rCategory) {
			$rCategories .= '<option value="' . (int) $rCategory['id'] . '">' . $e($rCategory['name']) . '</option>';
		}
		$rSources = '<option value="0">Every EPG source</option>';
		foreach ($rData['sources'] as $rID => $rName) {
			$rSources .= '<option value="' . (int) $rID . '">' . $e($rName) . '</option>';
		}
		$rLast = $rData['last'];
		$rUndo = $rLast === null ? '' : '<button type="button" class="btn btn-outline-secondary" id="cm-undo">Undo the last apply (' . (int) $rLast['count'] . ' channels, ' . $e(date('d.m H:i', $rLast['at'])) . ')</button>';

		return '<ul class="nav nav-tabs mb-4" role="tablist">'
			. '<li class="nav-item"><button type="button" class="nav-link active" data-bs-toggle="tab" data-bs-target="#cm-tab-epg" role="tab">EPG</button></li>'
			. '<li class="nav-item"><button type="button" class="nav-link" data-bs-toggle="tab" data-bs-target="#cm-tab-logos" role="tab">Logos</button></li></ul>'
			. '<div class="tab-content p-0"><div class="tab-pane fade show active" id="cm-tab-epg" role="tabpanel">'
			. '<div class="card mb-6"><div class="card-header"><h5 class="card-title mb-1">Channel Matcher: EPG</h5>'
			. '<p class="text-body-secondary mb-0">The channels of a category against the channels of an EPG source. Each row has its best matches and how alike the names are; '
			. 'rows at ' . (int) EpgMatcher::PICK . '% or more are ticked for you, ' . (int) EpgMatcher::WEAK . '–' . ((int) EpgMatcher::PICK - 1) . '% are yours to check, below ' . (int) EpgMatcher::WEAK . '% there is no match worth taking. '
			. 'Numbers must agree: RTSH 1 never matches RTSH 2. Nothing is stored until <strong>Apply</strong>.</p></div>'
			. '<div class="card-body">'
			. '<div class="row g-3 align-items-end mb-4">'
			. '<div class="col-md-3"><label class="form-label" for="cm-category">Category</label><select class="form-select" id="cm-category">' . $rCategories . '</select></div>'
			. '<div class="col-md-3"><label class="form-label" for="cm-source">EPG source</label><select class="form-select" id="cm-source">' . $rSources . '</select></div>'
			. '<div class="col-md-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cm-all"><label class="form-check-label" for="cm-all">Also channels that have EPG</label></div></div>'
			. '<div class="col-md-3 text-md-end"><button type="button" class="btn btn-primary" id="cm-find">Find matches</button></div></div>'
			. '<div id="cm-summary" class="mb-3"></div>'
			. '<div class="table-responsive"><table class="table table-sm align-middle" id="cm-table" hidden><thead><tr>'
			. '<th style="width:2em"><input class="form-check-input" type="checkbox" id="cm-check-all" title="All"></th><th>Channel</th><th>EPG now</th><th>Proposal</th><th>%</th><th>On air in that guide</th></tr></thead><tbody></tbody></table></div>'
			. '<div class="d-flex flex-wrap gap-2 mt-3"><button type="button" class="btn btn-success" id="cm-apply" disabled>Apply the ticked rows</button>' . $rUndo . '<span id="cm-result" class="ms-2 align-self-center"></span></div>'
			. ($rData['sources'] === [] ? '<div class="alert alert-warning mt-3 mb-0">No EPG source with channels yet: add one under EPG, or import a provider\'s guide (Providers → Import EPG Source), then reload it.</div>' : '')
			. '</div></div></div>'
			. '<div class="tab-pane fade" id="cm-tab-logos" role="tabpanel">' . self::logosPane($rCategories, $rData['last_logo'] ?? null) . '</div></div>'
			. '<script>window.cmConfig = ' . json_encode(['pick' => EpgMatcher::PICK, 'weak' => EpgMatcher::WEAK], JSON_HEX_TAG) . ';</script>'
			. self::script() . self::logosScript();
	}

	private static function script(): string {
		return <<<'JS'
<script>
(function () {
	var cfg = window.cmConfig, rows = [], tbody = document.querySelector('#cm-table tbody');
	function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
	function post(action, data, done) {
		jQuery.post('./api?action=' + action, data, done, 'json').fail(function () { alert('The request failed.'); });
	}
	function badge(score) {
		var cls = score >= cfg.pick ? 'bg-success' : (score >= cfg.weak ? 'bg-warning' : 'bg-danger');
		return '<span class="badge ' + cls + '">' + Math.round(score) + '%</span>';
	}
	function key(m) { return m.epg_id + '|' + m.channel_id; }
	function option(m) {
		return '<option value="' + esc(key(m)) + '">' + esc(m.name) + ' — ' + esc(m.channel_id) + (m.source ? ' (' + esc(m.source) + ')' : '') + (m.score != null ? ' · ' + Math.round(m.score) + '%' : '') + '</option>';
	}
	var airing = {};
	function airingCell(r) {
		var sel = r.chosen && airing[key(r.chosen)];
		if (!r.chosen) { return ''; }
		if (!sel) { return '<span class="text-body-secondary">—</span>'; }
		return (sel.now ? esc(sel.now) : '<span class="text-body-secondary">nothing now</span>') + (sel.next ? '<br><small class="text-body-secondary">' + esc(sel.next) + '</small>' : '');
	}
	function draw() {
		tbody.innerHTML = rows.map(function (r, i) {
			var current = r.current ? esc(r.current.name) + '<br><small class="text-body-secondary">' + esc(r.current.channel_id) + '</small>' : '<span class="text-body-secondary">none</span>';
			if (r.locked) {
				return '<tr class="table-secondary"><td></td><td><a href="./stream?id=' + r.id + '">' + esc(r.name) + '</a></td><td>' + current + '</td><td colspan="3"><small>Takes its guide from an EPG selection: change it in Edit Stream.</small></td></tr>';
			}
			var opts = r.matches.map(option).join('') + (r.extra || []).map(option).join('');
			return '<tr data-i="' + i + '"><td><input class="form-check-input cm-pick" type="checkbox"' + (r.pick ? ' checked' : '') + (r.chosen ? '' : ' disabled') + '></td>'
				+ '<td><a href="./stream?id=' + r.id + '" target="_blank">' + esc(r.name) + '</a></td><td>' + current + '</td>'
				+ '<td><div class="input-group input-group-sm"><select class="form-select form-select-sm cm-choice"' + (opts ? '' : ' disabled') + '>' + (opts || '<option>No match</option>') + '</select>'
				+ '<button type="button" class="btn btn-outline-secondary cm-find-one" title="Search the source">Search</button></div>'
				+ '<input type="search" class="form-control form-control-sm mt-1 cm-q" placeholder="Name or id, then Enter" hidden></td>'
				+ '<td class="cm-score">' + (r.chosen && r.chosen.score != null ? badge(r.chosen.score) : (r.chosen ? '<span class="badge bg-info">by hand</span>' : '')) + '</td>'
				+ '<td class="cm-airing">' + airingCell(r) + '</td></tr>';
		}).join('');
		rows.forEach(function (r, i) {
			var tr = tbody.querySelector('tr[data-i="' + i + '"]');
			if (tr && r.chosen) { tr.querySelector('.cm-choice').value = key(r.chosen); }
		});
		document.getElementById('cm-table').hidden = rows.length === 0;
		count();
	}
	function count() {
		var n = tbody.querySelectorAll('.cm-pick:checked').length;
		var btn = document.getElementById('cm-apply');
		btn.disabled = n === 0;
		btn.textContent = 'Apply the ticked rows (' + n + ')';
	}
	function loadAiring() {
		var pairs = [];
		rows.forEach(function (r) { r.matches.concat(r.extra || []).forEach(function (m) { pairs.push([m.epg_id, m.channel_id]); }); });
		if (!pairs.length) { return; }
		post('channel_matcher_airing', {channels: JSON.stringify(pairs)}, function (r) {
			if (!r || !r.result) { return; }
			airing = r.airing || {};
			tbody.querySelectorAll('tr[data-i]').forEach(function (tr) { tr.querySelector('.cm-airing').innerHTML = airingCell(rows[+tr.dataset.i]); });
		});
	}
	document.getElementById('cm-find').addEventListener('click', function () {
		var btn = this, summary = document.getElementById('cm-summary');
		btn.disabled = true; summary.textContent = 'Matching…';
		post('channel_matcher_epg', {
			category: document.getElementById('cm-category').value,
			source: document.getElementById('cm-source').value,
			all: document.getElementById('cm-all').checked ? 1 : 0
		}, function (r) {
			btn.disabled = false;
			if (!r || !r.result) { summary.textContent = 'Nothing to show.'; return; }
			rows = r.rows.map(function (row) { row.chosen = row.matches[0] || null; return row; });
			var picked = rows.filter(function (x) { return x.pick; }).length;
			var check = rows.filter(function (x) { return !x.pick && !x.locked && x.chosen && x.chosen.score >= cfg.weak; }).length;
			var none = rows.filter(function (x) { return !x.locked && (!x.chosen || x.chosen.score < cfg.weak); }).length;
			summary.innerHTML = rows.length ? rows.length + ' channels: <span class="text-success">' + picked + ' ticked</span>, <span class="text-warning">' + check + ' to check</span>, <span class="text-danger">' + none + ' without a good match</span>.' : 'No channel to match in this category.';
			draw();
			loadAiring();
		});
	});
	tbody.addEventListener('change', function (ev) {
		var tr = ev.target.closest('tr[data-i]');
		if (!tr) { return; }
		var r = rows[+tr.dataset.i];
		if (ev.target.classList.contains('cm-choice')) {
			var v = ev.target.value;
			r.chosen = r.matches.concat(r.extra || []).filter(function (m) { return key(m) === v; })[0] || null;
			tr.querySelector('.cm-score').innerHTML = r.chosen && r.chosen.score != null ? badge(r.chosen.score) : '<span class="badge bg-info">by hand</span>';
			tr.querySelector('.cm-airing').innerHTML = airingCell(r);
			tr.querySelector('.cm-pick').checked = true;
			r.pick = true;
		}
		if (ev.target.classList.contains('cm-pick')) { r.pick = ev.target.checked; }
		count();
	});
	tbody.addEventListener('click', function (ev) {
		if (!ev.target.classList.contains('cm-find-one')) { return; }
		var q = ev.target.closest('td').querySelector('.cm-q');
		q.hidden = !q.hidden;
		if (!q.hidden) { q.focus(); }
	});
	tbody.addEventListener('keydown', function (ev) {
		if (!ev.target.classList.contains('cm-q') || ev.key !== 'Enter') { return; }
		ev.preventDefault();
		var tr = ev.target.closest('tr[data-i]'), r = rows[+tr.dataset.i];
		post('channel_matcher_epg_search', {q: ev.target.value, source: document.getElementById('cm-source').value}, function (res) {
			var found = (res && res.channels) || [];
			if (!found.length) { alert('No channel in the source has that name or id.'); return; }
			var known = r.matches.concat(r.extra || []).map(key);
			r.extra = (r.extra || []).concat(found.filter(function (m) { return known.indexOf(key(m)) === -1; }).map(function (m) { m.score = null; return m; }));
			r.chosen = found[0];
			r.pick = true;
			draw();
			loadAiring();
		});
	});
	document.getElementById('cm-check-all').addEventListener('change', function () {
		var on = this.checked;
		tbody.querySelectorAll('.cm-pick:not(:disabled)').forEach(function (c) { c.checked = on; rows[+c.closest('tr').dataset.i].pick = on; });
		count();
	});
	document.getElementById('cm-apply').addEventListener('click', function () {
		var keep = rows.filter(function (r) { return r.pick && r.chosen && !r.locked; });
		if (!keep.length || !confirm('Store the EPG of ' + keep.length + ' channels? The guide appears with the next EPG reload.')) { return; }
		post('channel_matcher_epg_apply', {rows: JSON.stringify(keep.map(function (r) { return [r.id, r.chosen.epg_id, r.chosen.channel_id]; }))}, function (r) {
			var out = document.getElementById('cm-result');
			if (!r || !r.result) { out.textContent = (r && r.message) || 'Nothing stored.'; out.className = 'ms-2 text-danger'; return; }
			out.textContent = r.applied + ' channels stored' + (r.refused.length ? ', ' + r.refused.length + ' refused' : '') + '. Reload EPG (EPG → Force Reload) to see their guide now.';
			out.className = 'ms-2 text-success';
			setTimeout(function () { location.reload(); }, 2500);
		});
	});
	var undo = document.getElementById('cm-undo');
	if (undo) {
		undo.addEventListener('click', function () {
			if (!confirm('Put back the EPG those channels had before the last apply?')) { return; }
			post('channel_matcher_epg_undo', {}, function (r) {
				if (r && r.result) { alert(r.restored + ' channels put back.'); location.reload(); } else { alert('Nothing undone.'); }
			});
		});
	}
})();
</script>
JS;
	}
	/** @param array{batch: string, at: int, count: int}|null $rLast */
	private static function logosPane(string $rCategories, ?array $rLast): string {
		$rUndo = $rLast === null ? '' : '<button type="button" class="btn btn-outline-secondary" id="cl-undo">Undo the last apply (' . (int) $rLast['count'] . ' logos, ' . htmlspecialchars(date('d.m H:i', $rLast['at']), ENT_QUOTES) . ')</button>';
		return '<div class="card mb-6"><div class="card-header"><h5 class="card-title mb-1">Channel Matcher: logos</h5>'
			. '<p class="text-body-secondary mb-0">The logos your providers and EPG sources have for each channel, by name. Click the one that is right, then <strong>Apply</strong>: '
			. 'it is kept on the panel (jpg and png), or as a link when it cannot be. Nothing is picked for you.</p></div>'
			. '<div class="card-body">'
			. '<div class="row g-3 align-items-end mb-4">'
			. '<div class="col-md-4"><label class="form-label" for="cl-category">Category</label><select class="form-select" id="cl-category">' . $rCategories . '</select></div>'
			. '<div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" id="cl-all"><label class="form-check-label" for="cl-all">Also channels that have a logo</label></div></div>'
			. '<div class="col-md-4 text-md-end"><button type="button" class="btn btn-primary" id="cl-find">Find logos</button></div></div>'
			. '<div id="cl-summary" class="mb-3"></div><div id="cl-rows"></div>'
			. '<div class="d-flex flex-wrap gap-2 mt-3"><button type="button" class="btn btn-success" id="cl-apply" disabled>Apply the picked logos</button>' . $rUndo . '<span id="cl-result" class="ms-2 align-self-center"></span></div>'
			. '</div></div>';
	}

	private static function logosScript(): string {
		return <<<'JS'
<script>
(function () {
	var rows = [], box = document.getElementById('cl-rows');
	function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
	function thumb(url) { return './resize?maxw=120&maxh=64&url=' + encodeURIComponent(url); }
	function post(action, data, done) {
		jQuery.post('./api?action=' + action, data, done, 'json').fail(function () { alert('The request failed.'); });
	}
	function count() {
		var n = rows.filter(function (r) { return r.picked != null; }).length, btn = document.getElementById('cl-apply');
		btn.disabled = n === 0;
		btn.textContent = 'Apply the picked logos (' + n + ')';
	}
	function draw() {
		box.innerHTML = rows.map(function (r, i) {
			// The stored value: an s: address is the panel's own, which the resizer trusts.
			var now = r.icon ? '<img src="' + esc(thumb(r.icon)) + '" alt="" style="max-width:120px;max-height:64px">' : '<span class="text-body-secondary">none</span>';
			var cands = r.candidates.length ? r.candidates.map(function (c, j) {
				return '<button type="button" class="btn p-1 border cl-cand' + (r.picked === j ? ' border-primary border-3' : '') + '" data-i="' + i + '" data-j="' + j + '" title="' + esc(c.name + ' · ' + c.source + ' · ' + Math.round(c.score) + '%') + '">'
					+ '<div style="width:120px;height:64px;display:flex;align-items:center;justify-content:center;background:#8882"><img src="' + esc(thumb(c.url)) + '" alt="" loading="lazy" style="max-width:120px;max-height:64px"></div>'
					+ '<small class="d-block text-truncate" style="max-width:120px">' + esc(c.name) + '</small></button>';
			}).join('') : '<span class="text-body-secondary">No known logo for this name.</span>';
			return '<div class="d-flex flex-wrap align-items-center gap-3 py-2 border-bottom"><div style="width:14rem"><a href="./stream?id=' + r.id + '" target="_blank">' + esc(r.name) + '</a></div>'
				+ '<div style="width:130px">' + now + '</div><div class="d-flex flex-wrap gap-2">' + cands + '</div></div>';
		}).join('');
		count();
	}
	box.addEventListener('click', function (ev) {
		var b = ev.target.closest('.cl-cand');
		if (!b) { return; }
		var r = rows[+b.dataset.i], j = +b.dataset.j;
		r.picked = r.picked === j ? null : j;
		draw();
	});
	document.getElementById('cl-find').addEventListener('click', function () {
		var btn = this, summary = document.getElementById('cl-summary');
		btn.disabled = true; summary.textContent = 'Looking…';
		post('channel_matcher_logos', {category: document.getElementById('cl-category').value, all: document.getElementById('cl-all').checked ? 1 : 0}, function (r) {
			btn.disabled = false;
			if (!r || !r.result) { summary.textContent = 'Nothing to show.'; return; }
			rows = r.rows.map(function (row) { row.picked = null; return row; });
			var some = rows.filter(function (x) { return x.candidates.length; }).length;
			summary.textContent = rows.length ? rows.length + ' channels, ' + some + ' with logos to choose from.' : 'No channel to show in this category.';
			draw();
		});
	});
	document.getElementById('cl-apply').addEventListener('click', function () {
		var keep = rows.filter(function (r) { return r.picked != null; });
		if (!keep.length || !confirm('Give ' + keep.length + ' channels the logos picked?')) { return; }
		var out = document.getElementById('cl-result');
		out.textContent = 'Storing…';
		post('channel_matcher_logo_apply', {rows: JSON.stringify(keep.map(function (r) { return [r.id, r.candidates[r.picked].url]; }))}, function (r) {
			if (!r || !r.result) { out.textContent = (r && r.message) || 'Nothing stored.'; out.className = 'ms-2 text-danger'; return; }
			out.textContent = r.applied + ' logos stored' + (r.links ? ' (' + r.links + ' as links: not a jpg or png, or the host did not answer)' : '') + (r.refused.length ? ', ' + r.refused.length + ' refused' : '') + '.';
			out.className = 'ms-2 text-success';
			setTimeout(function () { location.reload(); }, 2500);
		});
	});
	var undo = document.getElementById('cl-undo');
	if (undo) {
		undo.addEventListener('click', function () {
			if (!confirm('Put back the logos those channels had before the last apply?')) { return; }
			post('channel_matcher_logo_undo', {}, function (r) {
				if (r && r.result) { alert(r.restored + ' logos put back.'); location.reload(); } else { alert('Nothing undone.'); }
			});
		});
	}
})();
</script>
JS;
	}
}
