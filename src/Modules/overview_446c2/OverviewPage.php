<?php

namespace XcVm\Module\Overview;

/**
 * The Overview page markup: a frame of empty cards and the script that fills
 * them. Numbers come from four polls:
 *
 * - `api?action=stats` every 5 s: the tiles and the server cards;
 * - `api?action=graph_stats` every minute: the last hour, for the traffic
 *   chart and the tiles' lines;
 * - `api?action=overview_data` every minute: checks, notices, lines, channel
 *   health, countries;
 * - `api?action=stream_events&latest=1` every 15 s: the event list;
 * - `api?action=overview_library` every 10 minutes: most watched channels,
 *   movies and series, and TMDb's trending titles.
 *
 * Polling stops while the tab is hidden. Built on the panel's own card and
 * badge classes, so it follows the light and the dark theme.
 */
final class OverviewPage {
	/**
	 * The servers for the cards, in the panel's order: id, name and role.
	 *
	 * @param array<int, array<string, mixed>> $rServers
	 * @return list<array{id:int,name:string,role:string}>
	 */
	public static function serverList(array $rServers, int $rMainID): array {
		$rList = [];
		foreach ($rServers as $rID => $rServer) {
			if (empty($rServer['enabled'])) {
				continue;
			}
			$rID = (int) ($rServer['id'] ?? $rID);
			$rType = (int) ($rServer['server_type'] ?? 0);
			$rList[] = [
				'id' => $rID,
				'name' => (string) ($rServer['server_name'] ?? '#' . $rID),
				'role' => $rID === $rMainID ? 'Main server' : ($rType === 1 ? 'Proxy' : 'Load balancer'),
				'order' => (int) ($rServer['order'] ?? 0),
			];
		}
		usort($rList, static fn (array $a, array $b): int => [$a['role'] !== 'Main server', $a['order'], $a['id']] <=> [$b['role'] !== 'Main server', $b['order'], $b['id']]);
		return array_map(static fn (array $s): array => ['id' => $s['id'], 'name' => $s['name'], 'role' => $s['role']], $rList);
	}

	/** @param array{user:string,servers:list<array{id:int,name:string,role:string}>,can:array<string,bool>} $rCfg */
	public static function render(array $rCfg): string {
		$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
		$rCan = $rCfg['can'];
		$rActions = '';
		if (!empty($rCan['manage_streams'])) {
			$rActions .= '<a class="btn btn-outline-secondary" href="./streams">Manage streams</a>';
		}
		if (!empty($rCan['add_stream'])) {
			$rActions .= '<a class="btn btn-outline-secondary" href="./stream">Add stream</a>';
		}
		if (!empty($rCan['manage_lines'])) {
			$rActions .= '<a class="btn btn-outline-secondary" href="./lines">Manage lines</a>';
		}
		if (!empty($rCan['add_line'])) {
			$rActions .= '<a class="btn btn-outline-secondary" href="./line">Add line</a>';
		}
		if (!empty($rCan['source_audit'])) {
			$rActions .= '<a class="btn btn-outline-secondary" href="./source_audit">Source audit</a>';
		}
		if (!empty($rCan['restart'])) {
			$rActions .= '<button type="button" class="btn btn-primary" id="ov-restart" disabled>Restart down streams</button>';
		}
		$rJson = json_encode(['user' => $rCfg['user'], 'servers' => $rCfg['servers'], 'events' => !empty($rCan['events']), 'links' => ['streams' => !empty($rCan['streams']), 'movies' => !empty($rCan['movies']), 'series' => !empty($rCan['series'])]], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

		return '<div id="ov">' . self::style()
			. '<section class="ov-head">'
			. '<div><h4 class="mb-1" id="ov-hello">Overview</h4><p class="mb-0 text-body-secondary" id="ov-sub">Connections and traffic refresh every 5 s, the rest every minute.</p></div>'
			. '<div class="ov-actions">' . $rActions . '</div>'
			. '</section>'

			. '<section class="ov-kpis" aria-label="Key numbers">'
			. self::kpi('conn', 'Online connections', 'ov-c1')
			. self::kpi('lines', 'Active lines', 'ov-c2')
			. self::kpi('live', 'Live streams', 'ov-c3')
			. self::kpi('down', 'Down streams', 'ov-c4')
			. self::kpi('out', 'Network output', 'ov-c5', 'Mbps')
			. self::kpi('in', 'Network input', 'ov-c6', 'Mbps')
			. '</section>'

			. '<section class="ov-row">'
			. '<div class="card"><div class="card-body ov-col">'
			. '<div class="ov-title"><h5 class="mb-0">Needs attention</h5><span class="text-body-secondary small" id="ov-att-count"></span></div>'
			. '<div class="ov-col ov-tight"><div class="ov-title"><h6 class="mb-0">System</h6><span class="badge rounded-pill bg-label-secondary" id="ov-sys-badge">…</span></div>'
			. '<div id="ov-sys" class="ov-col ov-tight"></div><a href="./dashboard" class="small">All system checks</a></div>'
			. '<hr class="my-0">'
			. '<div class="ov-col ov-tight"><h6 class="mb-0">Panel</h6><div id="ov-notices" class="ov-col ov-tight"></div></div>'
			. '</div></div>'

			. '<div class="card"><div class="card-body ov-col">'
			. '<div class="ov-title"><h5 class="mb-0">Traffic, last 60 minutes</h5><span class="ov-legend"><span><i style="background:#3b6fd4"></i>Output</span><span><i style="background:#e0662f"></i>Input</span></span></div>'
			. '<div id="ov-traffic" class="ov-chart"><p class="text-body-secondary mb-0">Loading…</p></div>'
			. '<div class="ov-trow"><div><span class="small text-body-secondary">Output now</span><b class="ov-num" id="ov-t-out">–</b></div><div><span class="small text-body-secondary">Input now</span><b class="ov-num" id="ov-t-in">–</b></div><div><span class="small text-body-secondary">Peak output</span><b class="ov-num" id="ov-t-peak">–</b></div></div>'
			. '</div></div>'

			. '<div class="card"><div class="card-body ov-col">'
			. '<h5 class="mb-0">Channel health</h5>'
			. '<div class="ov-gauge"><svg viewBox="0 0 200 110" role="img" aria-labelledby="ov-g-pct ov-g-sub" id="ov-gauge-svg"></svg><div class="ov-gauge-text"><div class="ov-num ov-big" id="ov-g-pct">–</div></div></div><div class="small text-body-secondary text-center" id="ov-g-sub" style="margin-top:-.4rem"></div>'
			. '<div class="ov-legend ov-legend-col" id="ov-g-legend"></div>'
			. '<div><h6 class="mb-1">Most restarts, 24 h</h6><div id="ov-restarts" class="small"></div></div>'
			. '</div></div>'
			. '</section>'

			. '<section class="card" aria-label="Channel sources"><div class="card-body ov-col">'
			. '<div class="ov-title"><h5 class="mb-0">Channel sources, last 24 h</h5><span class="small text-body-secondary" id="ov-src-sum"></span></div>'
			. '<div class="ov-src" id="ov-src"><p class="text-body-secondary mb-0">Loading…</p></div>'
			. '<div><button type="button" class="btn btn-sm btn-outline-secondary" id="ov-src-more" hidden></button></div>'
			. '</div></section>'

			. '<section class="ov-col" aria-label="Servers"><div class="ov-title"><h5 class="mb-0">Servers</h5><span class="small text-body-secondary" id="ov-srv-sum"></span></div><div class="ov-servers" id="ov-servers"></div></section>'

			. '<section class="ov-bottom">'
			. '<div class="card ov-b1"><div class="card-body ov-col">'
			. '<h5 class="mb-0">Lines, next 30 days</h5>'
			. '<div><span class="ov-num ov-big" id="ov-l-soon">–</span> <span class="text-body-secondary" id="ov-l-sub"></span></div>'
			. '<div class="ov-seg" id="ov-l-bar"></div><div class="ov-legend" id="ov-l-legend"></div>'
			. '<div class="ov-pill-row"><span>Trial lines active</span><span class="ov-num fw-semibold" id="ov-l-trials">–</span></div>'
			. '</div></div>'

			. '<div class="card ov-b1"><div class="card-body ov-col">'
			. '<div class="ov-title"><h5 class="mb-0">Connections by country</h5><div class="btn-group btn-group-sm" role="group" aria-label="Period"><button type="button" class="btn btn-primary" data-ov-period="now">Now</button><button type="button" class="btn btn-outline-secondary" data-ov-period="week">7 days</button></div></div>'
			. '<div id="ov-countries" class="ov-col ov-tight"></div>'
			. '</div></div>'

			. '<div class="card ov-b2"><div class="card-body ov-col">'
			. '<div class="ov-title"><h5 class="mb-0"><span class="ov-dot ov-live"></span>Live events</h5><span class="small text-body-secondary">every 15 s</span></div>'
			. '<div class="table-responsive"><table class="table table-sm mb-0 ov-events"><thead><tr><th>Time</th><th>Event</th><th>Channel</th><th>Server</th></tr></thead><tbody id="ov-events"><tr><td colspan="4" class="text-body-secondary">Loading…</td></tr></tbody></table></div>'
			. '</div></div>'
			. '</section>'
			. '<section class="ov-col" aria-label="Library">'
			. '<div class="ov-title"><h5 class="mb-0">Library</h5><span class="small text-body-secondary">refresh every 10 min</span></div>'
			. '<div class="ov-row">'
			. '<div class="card"><div class="card-body ov-col"><div class="ov-title"><h5 class="mb-0">Most watched channels</h5>' . '<div class="btn-group btn-group-sm" role="group" aria-label="Show"><button type="button" class="btn btn-primary" data-ov-chan="now">Now</button><button type="button" class="btn btn-outline-secondary" data-ov-chan="week">7 days</button></div>' . '</div><ol class="ov-rank" id="ov-lib-chan"><li class="text-body-secondary">Loading…</li></ol></div></div>'
			. '<div class="card"><div class="card-body ov-col"><div class="ov-title"><h5 class="mb-0">Watched this week</h5>' . '<div class="btn-group btn-group-sm" role="group" aria-label="Show"><button type="button" class="btn btn-primary" data-ov-vod="movies">Movies</button><button type="button" class="btn btn-outline-secondary" data-ov-vod="series">Series</button></div>' . '</div><ol class="ov-rank" id="ov-lib-vod"><li class="text-body-secondary">Loading…</li></ol></div></div>'
			. '<div class="card"><div class="card-body ov-col"><div class="ov-title"><h5 class="mb-0">Trending on TMDb</h5>' . '<div class="btn-group btn-group-sm" role="group" aria-label="Show"><button type="button" class="btn btn-primary" data-ov-trend="movies">Movies</button><button type="button" class="btn btn-outline-secondary" data-ov-trend="series">Series</button></div>' . '</div><ol class="ov-rank" id="ov-lib-trend"><li class="text-body-secondary">Loading…</li></ol><div class="small text-body-secondary" id="ov-lib-trend-note"></div></div></div>'
			. '</div></section>'
			. '</div>'
			. '<script>window.XC_OVERVIEW=' . $rJson . ';</script>'
			. '<script>' . self::script() . '</script>';
	}

	private static function kpi(string $rKey, string $rLabel, string $rColour, string $rUnit = ''): string {
		return '<div class="card ov-kpi"><div class="card-body">'
			. '<div class="ov-kpi-label"><i class="ov-sw ' . $rColour . '"></i>' . $rLabel . '</div>'
			. '<div><span class="ov-num ov-kpi-val" id="ov-k-' . $rKey . '">–</span>' . ($rUnit !== '' ? ' <span class="text-body-secondary">' . $rUnit . '</span>' : '') . '</div>'
			. '<svg class="ov-spark ' . $rColour . '" id="ov-s-' . $rKey . '" viewBox="0 0 160 36" preserveAspectRatio="none" aria-hidden="true"></svg>'
			. '<div class="small text-body-secondary ov-note" id="ov-n-' . $rKey . '">&nbsp;</div>'
			. '</div></div>';
	}

	private static function style(): string {
		return <<<'CSS'
<style>
#ov{display:flex;flex-direction:column;gap:1.25rem;min-width:0}
#ov .ov-head{display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;gap:1rem}
#ov .ov-actions{display:flex;flex-wrap:wrap;gap:.5rem}
#ov .ov-col{display:flex;flex-direction:column;gap:.9rem}
#ov .ov-tight{gap:.45rem}
#ov .ov-title{display:flex;justify-content:space-between;align-items:center;gap:.5rem;flex-wrap:wrap}
#ov .ov-num{font-variant-numeric:tabular-nums}
#ov .ov-big{font-size:1.9rem;font-weight:600;line-height:1.1}
#ov .ov-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(150px,100%),1fr));gap:1rem}
#ov .ov-kpi .card-body{display:flex;flex-direction:column;gap:.5rem;padding:1rem 1.1rem}
#ov .ov-kpi-label{display:flex;align-items:center;gap:.5rem;font-weight:500}
#ov .ov-kpi-val{font-size:2rem;font-weight:600;line-height:1.1}
#ov .ov-sw{display:inline-block;width:10px;height:10px;border-radius:3px;background:currentColor}
#ov .ov-spark{width:100%;height:36px;overflow:visible}
#ov .ov-spark polyline{fill:none;stroke:currentColor;stroke-width:2;stroke-linejoin:round;vector-effect:non-scaling-stroke}
#ov .ov-note{min-height:1.2em;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
#ov .ov-c1{color:#6c5dba}#ov .ov-c2{color:#1e9e80}#ov .ov-c3{color:#2a9bb5}#ov .ov-c4{color:#d24b86}#ov .ov-c5{color:#3b6fd4}#ov .ov-c6{color:#e0662f}
#ov .ov-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(320px,100%),1fr));gap:1rem}
#ov .ov-item{display:flex;gap:.6rem;align-items:flex-start;padding:.55rem .7rem;border-radius:.5rem;background:var(--bs-tertiary-bg)}
#ov .ov-item a{margin-left:auto;white-space:nowrap}
#ov .ov-dot{display:inline-block;width:8px;height:8px;border-radius:50%;flex:none;margin-top:.45rem}
#ov .ov-live{background:#22a586;margin:0 .5rem 0 0;vertical-align:middle}
#ov .ov-high{background:#d63939}#ov .ov-medium{background:#d98e04}#ov .ov-okdot{background:#22a586}
#ov .ov-legend{display:flex;flex-wrap:wrap;gap:.4rem 1rem;font-size:.85rem}
#ov .ov-legend span{display:inline-flex;align-items:center;gap:.4rem}
#ov .ov-legend i{display:inline-block;width:12px;height:10px;border-radius:2px}
#ov .ov-legend-col{flex-direction:column}
#ov .ov-chart svg{width:100%;height:auto;display:block}
#ov .ov-chart text{fill:var(--bs-secondary-color);font-size:11px}
#ov .ov-chart .grid{stroke:var(--bs-border-color)}
#ov .ov-gauge{position:relative;display:flex;justify-content:center}
#ov .ov-trow{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:.5rem;margin-top:auto}
#ov .ov-trow div{padding:.5rem .7rem;border-radius:.5rem;background:var(--bs-tertiary-bg)}
#ov .ov-trow b{display:block;font-size:1.15rem;font-weight:600}
#ov .ov-gauge svg{width:220px;height:auto}
#ov .ov-gauge-text{position:absolute;bottom:2px;text-align:center}
#ov .ov-servers{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(340px,100%),1fr));gap:1rem}
#ov .ov-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.6rem .5rem}
#ov .ov-stats b{display:block;font-size:1.15rem;font-weight:600;font-variant-numeric:tabular-nums}
#ov .ov-stats span{font-size:.78rem;color:var(--bs-secondary-color)}
#ov .ov-meters{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.5rem 1rem}
#ov .ov-meter-top{display:flex;justify-content:space-between;font-size:.8rem}
#ov .ov-track{height:6px;border-radius:3px;background:var(--bs-secondary-bg);overflow:hidden}
#ov .ov-track div{height:6px;border-radius:3px}
#ov .ov-off{opacity:.65}
#ov .ov-bottom{display:flex;flex-wrap:wrap;gap:1rem}
#ov .ov-b1{flex:1 1 300px;min-width:0}
#ov .ov-b2{flex:2 1 300px;min-width:0}
#ov .ov-seg{display:flex;height:26px;border-radius:6px;overflow:hidden;gap:3px;background:var(--bs-secondary-bg)}
#ov .ov-pill-row{display:flex;justify-content:space-between;padding:.5rem .7rem;border-radius:.5rem;background:var(--bs-tertiary-bg)}
#ov .ov-country{display:flex;align-items:center;gap:.6rem}
#ov .ov-country .n{width:7.5rem;flex:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
#ov .ov-country .ov-track{flex:1;height:8px}
#ov .ov-country .ov-track div{height:8px;background:#6c5dba}
#ov .ov-country b{width:2.5rem;text-align:right;font-variant-numeric:tabular-nums}
#ov .ov-src{display:flex;flex-direction:column}
#ov .ov-src-r{display:grid;grid-template-columns:minmax(9rem,1.1fr) minmax(0,2fr) 5.5rem minmax(0,1.9fr);gap:.25rem 1rem;padding:.6rem .2rem;border-top:1px solid var(--bs-border-color-translucent);align-items:start}
#ov .ov-src-r:first-child{border-top:0}
#ov .ov-src-h{font-size:.8rem;color:var(--bs-secondary-color);padding-top:0}
#ov .ov-src-n{display:flex;gap:.6rem;min-width:0}
#ov .ov-src-n a{overflow-wrap:anywhere}
@media (max-width:767.98px){#ov .ov-src-h{display:none}#ov .ov-src-r{grid-template-columns:minmax(0,1fr);gap:.15rem}#ov .ov-src-r>:not(.ov-src-n){padding-left:1.1rem}#ov .ov-src-off:empty{display:none}#ov .ov-src-off::before{content:'Off air '}}
#ov .ov-events td{vertical-align:middle;white-space:nowrap}
#ov .ov-rank{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:.15rem;counter-reset:ov}
#ov .ov-rank li.r{display:flex;align-items:center;gap:.6rem;padding:.4rem .2rem;border-bottom:1px solid var(--bs-border-color-translucent);counter-increment:ov}
#ov .ov-rank li.r:last-child{border-bottom:0}
#ov .ov-rank li.r::before{content:counter(ov);width:1.4rem;flex:none;text-align:right;color:var(--bs-secondary-color);font-variant-numeric:tabular-nums;font-size:.85rem}
#ov .ov-rank .t{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
#ov .ov-rank .m{flex:none;font-variant-numeric:tabular-nums;color:var(--bs-secondary-color);font-size:.85rem}
#ov .ov-rank .b{flex:none;width:5.6rem;text-align:right}
#ov .ov-events td:nth-child(3){white-space:normal}
@media (max-width:575.98px){#ov .ov-actions .btn{flex:1 1 auto}#ov .ov-kpi-val{font-size:1.6rem}#ov .ov-stats b{font-size:1rem}#ov .ov-stats span{font-size:.7rem}}
</style>
CSS;
	}

	private static function script(): string {
		return <<<'JS'
(function () {
  'use strict';
  var CFG = window.XC_OVERVIEW || {servers: [], events: false};
  var $ = function (id) { return document.getElementById(id); };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); };
  var num = function (n) { return Number(n || 0).toLocaleString(); };
  var mbps = function (bytes) { return Math.floor((Number(bytes) || 0) / 125000); };
  var setText = function (id, v) { var el = $(id); if (el) { el.textContent = v; } };
  var state = {overview: null, period: 'now', lib: null, chan: 'now', vod: 'movies', trend: 'movies', src: false};

  (function hello() {
    var h = new Date().getHours();
    var part = h < 12 ? 'Good morning' : (h < 18 ? 'Good afternoon' : 'Good evening');
    setText('ov-hello', CFG.user ? part + ', ' + CFG.user : part);
  })();

  function get(action, cb) {
    fetch('./api?action=' + action, {headers: {'X-Requested-With': 'XMLHttpRequest'}, credentials: 'same-origin'})
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) { cb(d); })
      .catch(function () { cb(null); });
  }

  function every(ms, fn) {
    var timer = null;
    function tick() { if (!document.hidden) { fn(); } timer = setTimeout(tick, ms); }
    tick();
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { clearTimeout(timer); tick(); } });
  }

  // ── sparklines and the traffic chart ─────────────────────────────
  function spark(id, series) {
    var el = $(id);
    if (!el) { return; }
    if (!series || series.length < 2) { el.innerHTML = ''; return; }
    var ys = series.map(function (p) { return Number(p[1]) || 0; });
    var max = Math.max.apply(null, ys), min = Math.min.apply(null, ys);
    var span = max - min || 1;
    var pts = ys.map(function (y, i) { return (i / (ys.length - 1) * 160).toFixed(1) + ',' + (32 - (y - min) / span * 28).toFixed(1); });
    el.innerHTML = '<polyline points="' + pts.join(' ') + '"></polyline>';
  }

  function niceMax(v) {
    if (v <= 10) { return 10; }
    var p = Math.pow(10, Math.floor(Math.log10(v)));
    var m = [1, 2, 2.5, 5, 10].find(function (k) { return k * p >= v; });
    return m * p;
  }

  function traffic(g) {
    var box = $('ov-traffic');
    var out = (g && g.output) || [], inp = (g && g.input) || [];
    if (out.length < 2 && inp.length < 2) { box.innerHTML = '<p class="text-body-secondary mb-0">No samples in the last hour yet.</p>'; return; }
    var all = out.concat(inp);
    var t0 = Math.min.apply(null, all.map(function (p) { return p[0]; })), t1 = Math.max.apply(null, all.map(function (p) { return p[0]; }));
    var top = niceMax(Math.max.apply(null, all.map(function (p) { return Number(p[1]) || 0; })));
    var W = 520, H = 190, L = 38, T = 12, B = 170;
    var x = function (t) { return L + (t1 === t0 ? 0 : (t - t0) / (t1 - t0)) * (W - L); };
    var y = function (v) { return B - (Number(v) || 0) / top * (B - T); };
    var line = function (s) { return s.slice().sort(function (a, b) { return a[0] - b[0]; }).map(function (p) { return x(p[0]).toFixed(1) + ',' + y(p[1]).toFixed(1); }).join(' '); };
    var svg = '<svg viewBox="0 0 ' + W + ' ' + (H + 4) + '" role="img" aria-label="Output and input traffic over the last hour, in Mbps">';
    for (var i = 0; i <= 4; i++) {
      var v = top / 4 * i, yy = y(v);
      svg += '<line class="grid" x1="' + L + '" x2="' + W + '" y1="' + yy + '" y2="' + yy + '"></line><text x="0" y="' + (yy + 4) + '">' + Math.round(v) + '</text>';
    }
    svg += '<text x="' + L + '" y="' + (H + 2) + '">−60 min</text><text x="' + (L + (W - L) / 2 - 10) + '" y="' + (H + 2) + '">−30</text><text x="' + (W - 24) + '" y="' + (H + 2) + '">now</text>';
    if (out.length > 1) {
      svg += '<polygon points="' + x(t0) + ',' + B + ' ' + line(out) + ' ' + x(t1) + ',' + B + '" fill="#3b6fd4" fill-opacity="0.08"></polygon><polyline points="' + line(out) + '" fill="none" stroke="#3b6fd4" stroke-width="2.2"></polyline>';
    }
    if (inp.length > 1) {
      svg += '<polyline points="' + line(inp) + '" fill="none" stroke="#e0662f" stroke-width="2.2"></polyline>';
    }
    box.innerHTML = svg + '</svg>';
  }

  // ── stats: tiles and servers, every 5 s ──────────────────────────
  function meter(label, p) {
    p = Math.max(0, Math.min(100, Number(p) || 0));
    var c = p >= 90 ? '#d63939' : (p >= 70 ? '#d98e04' : '#3b6fd4');
    return '<div><div class="ov-meter-top"><span>' + label + '</span><span class="ov-num">' + p + '%</span></div><div class="ov-track"><div style="width:' + Math.max(p, 1) + '%;background:' + c + '"></div></div></div>';
  }

  function servers(d) {
    var byId = {};
    ((d && d.servers) || []).forEach(function (s) { byId[s.server_id] = s; });
    var online = 0;
    var html = CFG.servers.map(function (sv) {
      var s = byId[sv.id];
      if (!s) {
        return '<div class="card ov-off"><div class="card-body ov-col"><div class="ov-title"><div><div class="fw-semibold">' + esc(sv.name) + '</div><div class="small text-body-secondary">' + esc(sv.role) + '</div></div><span class="badge rounded-pill bg-label-danger">Offline</span></div></div></div>';
      }
      online++;
      var stats = [['Connections', num(s.open_connections)], ['Users', num(s.online_users)], ['Streams live', num(s.total_running_streams)], ['Down', num(s.offline_streams)],
        ['Requests/s', num(s.requests_per_second)], ['Input Mbps', num(mbps(s.bytes_received))], ['Output Mbps', num(mbps(s.bytes_sent))], ['Streams', num(s.total_streams)]];
      return '<div class="card"><div class="card-body ov-col">'
        + '<div class="ov-title"><div><div class="fw-semibold">' + esc(sv.name) + '</div><div class="small text-body-secondary">' + esc(sv.role) + ', up ' + esc(s.uptime || '--') + '</div></div><span class="badge rounded-pill bg-label-success">Online</span></div>'
        + '<div class="ov-stats">' + stats.map(function (x) { return '<div><b>' + x[1] + '</b><span>' + x[0] + '</span></div>'; }).join('') + '</div>'
        + '<div class="ov-meters">' + meter('CPU', s.cpu) + meter('Memory', s.mem) + meter('IO wait', s.io) + meter('Disk', s.fs) + '</div>'
        + '</div></div>';
    }).join('');
    $('ov-servers').innerHTML = html;
    setText('ov-srv-sum', online + ' of ' + CFG.servers.length + ' online, refresh every 5 s');
  }

  function stats() {
    get('stats', function (d) {
      if (!d) { return; }
      setText('ov-k-conn', num(d.open_connections));
      setText('ov-n-conn', num(d.online_users) + ' users watching');
      setText('ov-k-live', num(d.total_running_streams));
      setText('ov-n-live', 'of ' + num(d.total_streams) + ' enabled');
      setText('ov-k-down', num(d.offline_streams));
      var rb = $('ov-restart');
      if (rb) { rb.disabled = !(d.offline_streams > 0); }
      setText('ov-k-out', num(mbps(d.bytes_sent)));
      setText('ov-k-in', num(mbps(d.bytes_received)));
      setText('ov-t-out', num(mbps(d.bytes_sent)) + ' Mbps');
      setText('ov-t-in', num(mbps(d.bytes_received)) + ' Mbps');
      servers(d);
    });
  }

  function graphs() {
    get('graph_stats', function (g) {
      if (!g) { return; }
      var series = function (k) { return (g[k] || []).slice().sort(function (a, b) { return a[0] - b[0]; }); };
      spark('ov-s-conn', series('connections'));
      spark('ov-s-live', series('streams'));
      spark('ov-s-out', series('output'));
      spark('ov-s-in', series('input'));
      var peak = function (k) { return Math.max.apply(null, [0].concat(series(k).map(function (p) { return Number(p[1]) || 0; }))); };
      setText('ov-n-out', 'peak last hour ' + num(peak('output')) + ' Mbps');
      setText('ov-n-in', 'peak last hour ' + num(peak('input')) + ' Mbps');
      setText('ov-t-peak', num(peak('output')) + ' Mbps');
      traffic(g);
    });
  }

  // ── overview_data: every minute ──────────────────────────────────
  function item(level, title, detail, url) {
    return '<div class="ov-item"><span class="ov-dot ov-' + level + '"></span><span class="flex-grow-1"><span class="d-block fw-medium">' + esc(title) + '</span>'
      + (detail ? '<span class="d-block small text-body-secondary">' + esc(detail) + '</span>' : '') + '</span>'
      + (url ? '<a class="small" href="./' + esc(url) + '">Open</a>' : '') + '</div>';
  }

  function attention(o) {
    var sys = o.system, notices = o.notices || [];
    var open = notices.length + (sys ? sys.items.length : 0);
    setText('ov-att-count', open ? open + ' open' : 'all clear');
    var badge = $('ov-sys-badge');
    if (!sys) {
      badge.className = 'badge rounded-pill bg-label-secondary'; badge.textContent = 'not read';
      $('ov-sys').innerHTML = '<p class="small text-body-secondary mb-0">The system checks could not be read.</p>';
    } else {
      badge.className = 'badge rounded-pill ' + (sys.items.length ? 'bg-label-danger' : 'bg-label-success');
      badge.textContent = sys.ok + ' of ' + sys.total + ' checks OK';
      $('ov-sys').innerHTML = sys.items.length ? sys.items.map(function (c) { return item(c.state === 'fail' ? 'high' : 'medium', c.title, c.detail, ''); }).join('')
        : '<div class="ov-item"><span class="ov-dot ov-okdot"></span><span>No potential issues have been detected.</span></div>';
    }
    $('ov-notices').innerHTML = notices.length ? notices.map(function (n) { return item(n.level, n.text, '', n.url); }).join('')
      : '<div class="ov-item"><span class="ov-dot ov-okdot"></span><span>Nothing else needs you right now.</span></div>';
  }

  function arc(a0, a1) {
    var p = function (a) { var r = Math.PI * a / 180; return [(100 - 80 * Math.cos(r)).toFixed(2), (100 - 80 * Math.sin(r)).toFixed(2)]; };
    var s = p(a0), e = p(a1);
    return 'M' + s[0] + ' ' + s[1] + ' A80 80 0 0 1 ' + e[0] + ' ' + e[1];
  }

  function health(o) {
    var s = o.streams, svg = $('ov-gauge-svg');
    if (!s) { setText('ov-g-sub', 'could not be read'); return; }
    var parts = [['Online', s.online, '#22a586'], ['Down', s.down, '#d63939'], ['Idle or starting', s.idle, '#9aa3b2']];
    var total = s.online + s.down + s.idle;
    var html = '<path d="' + arc(0, 180) + '" fill="none" stroke="var(--bs-secondary-bg)" stroke-width="16" stroke-linecap="round"></path>';
    if (total > 0) {
      var a = 0;
      parts.forEach(function (p) {
        if (!p[1]) { return; }
        var sweep = p[1] / total * 180, from = a + (a > 0 ? 2 : 0), to = a + sweep;
        if (to - from > 0.5) { html += '<path d="' + arc(from, to) + '" fill="none" stroke="' + p[2] + '" stroke-width="16"></path>'; }
        a += sweep;
      });
    }
    svg.innerHTML = html;
    var live = s.online + s.down;
    setText('ov-g-pct', live ? Math.round(s.online / live * 100) + '%' : '–');
    setText('ov-g-sub', 'online, ' + num(s.online) + ' of ' + num(live) + ' running');
    $('ov-g-legend').innerHTML = parts.map(function (p) { return '<span><i style="background:' + p[2] + '"></i>' + p[0] + ', ' + num(p[1]) + '</span>'; }).join('');
    var r = o.restarts, box = $('ov-restarts');
    if (!o.logging) {
      box.innerHTML = '<span class="text-body-secondary">Turn on “Save restart logs” in Settings to count restarts.</span>';
    } else if (!r || !r.top.length) {
      box.innerHTML = '<span class="text-body-secondary">No restarts in the last 24 h.</span>';
    } else {
      box.innerHTML = r.top.slice(0, 3).map(function (t) { return '<div class="d-flex justify-content-between"><a href="./stream?id=' + t.id + '">' + esc(t.name) + '</a><span class="ov-num fw-semibold">' + t.count + '</span></div>'; }).join('')
        + '<div class="text-body-secondary mt-1">' + num(r.total) + ' in all</div>';
    }
    setText('ov-n-down', r ? num(r.total) + ' restarts in 24 h' : '');
  }

  function lines(o) {
    var l = o.lines;
    if (!l) { setText('ov-l-sub', 'could not be read'); return; }
    setText('ov-k-lines', num(l.active));
    setText('ov-n-lines', l.today ? num(l.today) + ' expire today' : 'none expire today');
    setText('ov-l-soon', num(l.week + l.month));
    setText('ov-l-sub', 'of ' + num(l.active) + ' active lines expire in 30 days');
    var segs = [['More than 30 days', l.safe, '#22a586'], ['8–30 days', l.month, '#e8a33a'], ['Within 7 days', l.week, '#d63939']];
    $('ov-l-bar').innerHTML = segs.filter(function (s) { return s[1] > 0; }).map(function (s) { return '<div style="flex:' + s[1] + ';background:' + s[2] + '" title="' + s[0] + ': ' + s[1] + '"></div>'; }).join('');
    $('ov-l-legend').innerHTML = segs.map(function (s) { return '<span><i style="background:' + s[2] + '"></i>' + s[0] + ', ' + num(s[1]) + '</span>'; }).join('');
    setText('ov-l-trials', num(l.trials));
  }

  function countries() {
    var o = state.overview, box = $('ov-countries');
    if (!o) { return; }
    var c = o.countries || {};
    var data = c[state.period];
    if (state.period === 'week' && !c.week_on) { box.innerHTML = '<p class="small text-body-secondary mb-0">Turn on “Save closed connections” in Settings to see the last 7 days.</p>'; return; }
    if (!data) { box.innerHTML = '<p class="small text-body-secondary mb-0">Could not be read.</p>'; return; }
    if (!data.rows.length) { box.innerHTML = '<p class="small text-body-secondary mb-0">' + (state.period === 'now' ? 'Nobody is connected right now.' : 'No connections in the last 7 days.') + '</p>'; return; }
    box.innerHTML = data.rows.map(function (r) { return '<div class="ov-country"><span class="n" title="' + esc(r.name) + '">' + esc(r.name) + '</span><div class="ov-track"><div style="width:' + Math.max(r.pct, 2) + '%"></div></div><b>' + num(r.count) + '</b></div>'; }).join('');
  }

  function overview() {
    get('overview_data', function (o) {
      if (!o) { return; }
      state.overview = o;
      attention(o); health(o); sources(); lines(o); countries();
    });
  }

  // How the channels' sources behaved: the ones that need something first, the rest behind the button.
  function sources() {
    var o = state.overview, box = $('ov-src'), more = $('ov-src-more');
    if (!o) { return; }
    var s = o.sources, note = function (t) { box.innerHTML = '<p class="small text-body-secondary mb-0">' + t + '</p>'; more.hidden = true; setText('ov-src-sum', ''); };
    if (!o.logging) { note('Turn on “Save restart logs” in Settings to follow the sources.'); return; }
    if (!s) { note('Could not be read.'); return; }
    var act = s.rows.filter(function (r) { return r.level !== 'ok'; }), first = act.slice(0, 8);
    setText('ov-src-sum', (act.length ? num(act.length) + ' to look at' : 'nothing to do') + ', ' + num(s.quiet) + ' golive channel' + (s.quiet === 1 ? '' : 's') + ' without a failure');
    var show = state.src ? s.rows : first, hidden = s.rows.length - first.length;
    box.innerHTML = !show.length ? '<div class="ov-item"><span class="ov-dot ov-okdot"></span><span>' + (s.rows.length ? 'Some sources failed and golive covered them; no channel needs a change.' : 'No source failed.') + '</span></div>'
      : '<div class="ov-src-r ov-src-h" aria-hidden="true"><span>Channel</span><span>What happened</span><span>Off air</span><span>What to do</span></div>' + show.map(function (r) {
        var since = r.since ? new Date(r.since * 1000).toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'}) : '';
        return '<div class="ov-src-r"><div class="ov-src-n"><span class="ov-dot ov-' + (r.level === 'ok' ? 'okdot' : r.level) + '"></span><span><a class="fw-medium" href="./stream?id=' + r.id + '">' + esc(r.name) + '</a>'
          + (since ? '<span class="d-block small text-body-secondary">sources changed, counted from ' + esc(since) + '</span>' : '') + '</span></div>'
          + '<div>' + (r.what.length ? r.what.map(function (w) { return '<div>' + esc(w) + '</div>'; }).join('') : '<span class="text-body-secondary">No switch logged</span>') + '</div>'
          + '<div class="ov-src-off ov-num">' + (r.off ? num(r.off) + (r.off === 1 ? ' time' : ' times') : '') + '</div>'
          + '<div' + (r.level === 'ok' ? ' class="text-body-secondary"' : '') + '>' + esc(r.advice) + '</div></div>';
      }).join('');
    more.hidden = hidden < 1;
    more.textContent = state.src ? 'Show less' : 'Show ' + num(hidden) + ' more';
  }
  $('ov-src-more').addEventListener('click', function () { state.src = !state.src; sources(); });

  document.querySelectorAll('[data-ov-period]').forEach(function (b) {
    b.addEventListener('click', function () {
      state.period = b.getAttribute('data-ov-period');
      document.querySelectorAll('[data-ov-period]').forEach(function (x) { x.className = 'btn ' + (x === b ? 'btn-primary' : 'btn-outline-secondary'); });
      countries();
    });
  });


  // ── library: every 10 minutes ────────────────────────────────────
  var LINKS = CFG.links || {};
  function rank(id, rows, empty) {
    $(id).innerHTML = rows.length ? rows.join('') : '<li class="text-body-secondary small">' + esc(empty) + '</li>';
  }
  function named(name, href) {
    return href ? '<a class="t" href="' + href + '" title="' + esc(name) + '">' + esc(name) + '</a>' : '<span class="t" title="' + esc(name) + '">' + esc(name) + '</span>';
  }
  function libChannels() {
    var l = state.lib;
    if (!l) { return; }
    if (state.chan === 'now') {
      if (!l.channels_now) { rank('ov-lib-chan', [], 'Could not be read.'); return; }
      rank('ov-lib-chan', l.channels_now.map(function (c) {
        return '<li class="r">' + named(c.name, LINKS.streams ? './stream?id=' + c.id : '') + '<span class="m">' + num(c.viewers) + (c.viewers === 1 ? ' viewer' : ' viewers') + '</span></li>';
      }), 'Nobody is watching a channel right now.');
      return;
    }
    weekList('ov-lib-chan', 'channels', LINKS.streams ? './stream?id=' : '');
  }
  function weekList(id, kind, base) {
    var l = state.lib;
    if (!l.week_on) { rank(id, [], 'Turn on “Save closed connections” in Settings to count hours watched.'); return; }
    if (!l.week || !l.week[kind]) { rank(id, [], 'Could not be read.'); return; }
    rank(id, l.week[kind].map(function (r) {
      return '<li class="r">' + named(r.name, base ? base + r.id : '') + '<span class="m" title="' + num(r.viewers) + ' lines">' + r.hours.toLocaleString(undefined, {maximumFractionDigits: 1}) + ' h</span></li>';
    }), 'Nothing watched in the last 7 days.');
  }
  function libVod() {
    if (!state.lib) { return; }
    if (state.vod === 'movies') { weekList('ov-lib-vod', 'movies', LINKS.movies ? './movie?id=' : ''); } else { weekList('ov-lib-vod', 'series', LINKS.series ? './serie?id=' : ''); }
  }
  function libTrend() {
    var l = state.lib, note = $('ov-lib-trend-note');
    if (!l) { return; }
    var t = l.trending;
    if (!t) { rank('ov-lib-trend', [], 'Could not be read.'); note.textContent = ''; return; }
    var list = t[state.trend] || [];
    var base = state.trend === 'movies' ? (LINKS.movies ? './movie?id=' : '') : (LINKS.series ? './serie?id=' : '');
    rank('ov-lib-trend', list.map(function (r) {
      var badge = r.owned
        ? (base ? '<a class="badge rounded-pill bg-label-success" href="' + base + r.owned + '">In library</a>' : '<span class="badge rounded-pill bg-label-success">In library</span>')
        : '<a class="badge rounded-pill bg-label-secondary" href="' + esc(r.url) + '" target="_blank" rel="noopener noreferrer">Missing</a>';
      return '<li class="r"><span class="t" title="' + esc(r.title) + '">' + esc(r.title) + (r.year ? ' <span class="text-body-secondary">(' + esc(r.year) + ')</span>' : '') + '</span><span class="m">' + (r.rating ? r.rating.toFixed(1) : '') + '</span><span class="b">' + badge + '</span></li>';
    }), t.error || 'TMDb returned no titles.');
    var owned = list.filter(function (r) { return r.owned; }).length;
    var at = t.at ? new Date(t.at * 1000) : null;
    var when = !at ? '' : (at.toDateString() === new Date().toDateString() ? at.toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'}) : at.toLocaleDateString([], {weekday: 'short', day: 'numeric', month: 'short'}));
    note.textContent = (list.length ? owned + ' of ' + list.length + ' in your library. ' : '') + (when ? 'Ratings from TMDb, updated ' + when + '.' : '') + (t.ok || !list.length ? '' : ' ' + t.error);
  }
  function library() {
    get('overview_library', function (l) {
      if (!l) { return; }
      state.lib = l;
      libChannels(); libVod(); libTrend();
    });
  }
  [['chan', libChannels], ['vod', libVod], ['trend', libTrend]].forEach(function (g) {
    document.querySelectorAll('[data-ov-' + g[0] + ']').forEach(function (b) {
      b.addEventListener('click', function () {
        state[g[0]] = b.getAttribute('data-ov-' + g[0]);
        document.querySelectorAll('[data-ov-' + g[0] + ']').forEach(function (x) { x.className = 'btn ' + (x === b ? 'btn-primary' : 'btn-outline-secondary'); });
        g[1]();
      });
    });
  });

  // ── live events: every 15 s ──────────────────────────────────────
  var PILL = {STREAM_START: 'success', STREAM_RESTART: 'warning', AUTO_RESTART: 'info', STREAM_STOP: 'secondary', STREAM_FAILED: 'danger', STREAM_START_FAIL: 'danger', FFMPEG_ERROR: 'danger', AUDIO_LOSS: 'warning', FORCE_SOURCE: 'info', PRIORITY_SWITCH: 'info', DELAY_START: 'secondary'};
  function events() {
    get('stream_events&latest=1', function (d) {
      var body = $('ov-events');
      if (!d || d.error) { body.innerHTML = '<tr><td colspan="4" class="text-body-secondary">The events could not be read.</td></tr>'; return; }
      var list = (d.events || []).slice(0, 8);
      if (!list.length) { body.innerHTML = '<tr><td colspan="4" class="text-body-secondary">No events. They are kept when “Save restart logs” is on in Settings.</td></tr>'; return; }
      body.innerHTML = list.map(function (e) {
        var t = new Date(e.time * 1000);
        return '<tr><td class="ov-num text-body-secondary">' + t.toLocaleTimeString([], {hour: '2-digit', minute: '2-digit', second: '2-digit'}) + '</td>'
          + '<td><span class="badge rounded-pill bg-label-' + (PILL[e.action] || 'secondary') + '">' + esc(e.label) + '</span></td>'
          + '<td><a href="./stream?id=' + Number(e.stream_id) + '">' + esc(e.stream) + '</a></td><td class="text-body-secondary">' + esc(e.server) + '</td></tr>';
      }).join('');
    });
  }

  // ── restart down streams (the core's Quick Tools action) ─────────
  var rb = $('ov-restart');
  if (rb) {
    rb.addEventListener('click', function () {
      var ask = window.xcConfirm ? window.xcConfirm('Restart every stream that is down?') : Promise.resolve(confirm('Restart every stream that is down?'));
      ask.then(function (ok) {
        if (!ok) { return; }
        rb.disabled = true;
        var fd = new FormData();
        fd.append('restart_down_streams', 'Run');
        fetch('post.php?action=quick_tools', {method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'}, credentials: 'same-origin'})
          .then(function (r) { return r.text(); })
          .then(function (txt) {
            var d = {}; try { d = JSON.parse(txt); } catch (e) { d = {result: false}; }
            var msg = d && d.result !== false ? 'Restart requested' + (typeof d.submitted === 'number' ? ' for ' + d.submitted + ' of ' + d.matched + ' streams.' : '.') : 'The restart could not be requested.';
            if (window.showSuccess && d.result !== false) { window.showSuccess(msg); } else if (window.showError && d.result === false) { window.showError(msg); } else { alert(msg); }
            setTimeout(stats, 3000);
          })
          .catch(function () { if (window.showError) { window.showError('The restart could not be requested.'); } rb.disabled = false; });
      });
    });
  }

  every(5000, stats);
  every(60000, graphs);
  every(60000, overview);
  every(600000, library);
  if (CFG.events) { every(15000, events); } else { $('ov-events').innerHTML = '<tr><td colspan="4" class="text-body-secondary">Your account cannot see stream events.</td></tr>'; }
})();
JS;
	}
}
