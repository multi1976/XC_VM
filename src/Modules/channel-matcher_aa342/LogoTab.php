<?php

namespace XcVm\Module\ChannelMatcher;

/**
 * Edit Stream's "Find logo" tab: the logos the panel knows (providers' and
 * EPG sources' channels) for the stream's name, shown through the panel's
 * own image resizer; "Use this logo" puts the address in the Logo field,
 * which Save stores like any other.
 */
final class LogoTab {
	public static function render(?array $rStream, string $rMode): string {
		$rName = htmlspecialchars((string) ($rStream['stream_display_name'] ?? ''), ENT_QUOTES);
		return '<p class="text-body-secondary">The logos your providers and EPG sources have for a channel of this name. '
			. '<strong>Use this logo</strong> puts it in the Logo field on the Details tab; <strong>Save</strong> stores it '
			. '(and keeps a copy on the panel when <em>Download images</em> is on in Settings).</p>'
			. '<div class="input-group mb-3" style="max-width:32rem"><input type="search" class="form-control" id="cm-logo-q" value="' . $rName . '" placeholder="Channel name">'
			. '<button type="button" class="btn btn-primary" id="cm-logo-find">Find logo</button></div>'
			. '<div id="cm-logo-results" class="d-flex flex-wrap gap-3"></div>'
			. <<<'JS'
<script>
(function () {
	var q = document.getElementById('cm-logo-q'), out = document.getElementById('cm-logo-results');
	function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
	function find() {
		var name = q.value.trim() || ((document.getElementById('stream_display_name') || {}).value || '');
		if (!name) { return; }
		out.textContent = 'Looking…';
		jQuery.post('./api?action=channel_matcher_logo_search', {q: name}, function (r) {
			var logos = (r && r.logos) || [];
			if (!logos.length) { out.textContent = 'No provider or EPG source has a logo for a channel of that name.'; return; }
			out.innerHTML = logos.map(function (l, i) {
				return '<div class="card p-2 text-center" style="width:11rem"><div style="height:80px;display:flex;align-items:center;justify-content:center;background:#8882">'
					+ '<img src="./resize?maxw=150&maxh=80&url=' + encodeURIComponent(l.url) + '" alt="" style="max-width:150px;max-height:80px" loading="lazy"></div>'
					+ '<small class="mt-1 text-truncate" title="' + esc(l.name) + '">' + esc(l.name) + '</small>'
					+ '<small class="text-body-secondary text-truncate" title="' + esc(l.source) + '">' + esc(l.source) + ' · ' + Math.round(l.score) + '%</small>'
					+ '<button type="button" class="btn btn-sm btn-outline-primary mt-1 cm-logo-use" data-i="' + i + '">Use this logo</button></div>';
			}).join('');
			out.querySelectorAll('.cm-logo-use').forEach(function (b) {
				b.addEventListener('click', function () {
					var field = document.getElementById('stream_icon');
					if (!field) { return; }
					field.value = logos[+b.dataset.i].url;
					var preview = document.getElementById('icon-preview');
					if (preview) { preview.click(); }
					out.querySelectorAll('.cm-logo-use').forEach(function (x) { x.classList.replace('btn-primary', 'btn-outline-primary'); x.textContent = 'Use this logo'; });
					b.classList.replace('btn-outline-primary', 'btn-primary');
					b.textContent = 'In the Logo field';
				});
			});
		}, 'json').fail(function () { out.textContent = 'The search failed.'; });
	}
	document.getElementById('cm-logo-find').addEventListener('click', find);
	q.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); find(); } });
})();
</script>
JS;
	}
}
