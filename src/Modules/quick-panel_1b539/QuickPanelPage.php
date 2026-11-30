<?php

namespace XcVm\Module\QuickPanel;

/**
 * The Quick Panel page: one HTML document with its own small CSS and JS, no
 * panel chrome, built for a phone held in one hand. Data comes from the
 * qp_* actions and the core's line/stream actions; everything shown is
 * escaped in the browser.
 */
final class QuickPanelPage {
	/** @param array{token:string,site_url:string,can:array<string,bool>} $rConfig */
	public static function render(array $rConfig): string {
		$rJson = json_encode($rConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
		return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
			. '<meta name="theme-color" content="#14213d">'
			. '<meta name="apple-mobile-web-app-capable" content="yes">'
			. '<link rel="manifest" href="quick_manifest">'
			. '<title>Quick Panel</title><style>' . self::CSS . '</style></head><body>'
			. self::BODY
			. '<script>window.QP=' . $rJson . ';</script><script>' . self::JS . '</script></body></html>';
	}

	private const CSS = <<<'CSS'
:root{
  --ink:#14213d; --paper:#f2f4f8; --card:#ffffff; --line:#dde2ea; --muted:#5d6878;
  --live:#178a5d; --soon:#b7791f; --dead:#c2412d; --off:#6b7280; --act:#5b4bd8;
  --radius-row:10px; --radius-sheet:18px;
  color-scheme: light dark;
}
@media (prefers-color-scheme: dark){
  :root{ --ink:#e8ecf3; --paper:#0f1a2e; --card:#16233b; --line:#263552; --muted:#9aa6ba;
         --live:#3cc48c; --soon:#e3a43b; --dead:#ef6b57; --off:#8d97a8; --act:#8b7ff2; }
}
*{box-sizing:border-box}
html,body{margin:0;background:var(--paper);color:var(--ink);
  font:16px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;-webkit-text-size-adjust:100%}
button,input,select,textarea{font:inherit;color:inherit}
.num{font-variant-numeric:tabular-nums}
main{padding:12px 14px calc(84px + env(safe-area-inset-bottom));max-width:640px;margin:0 auto}
h1{font-size:1.35rem;margin:6px 2px 12px;font-weight:700;letter-spacing:-.01em}
.search{position:sticky;top:0;z-index:2;background:var(--paper);padding:6px 0 10px}
.search input{width:100%;padding:14px 16px;border-radius:14px;border:1.5px solid var(--line);background:var(--card);font-size:1.05rem}
.search input:focus,.field input:focus,.field textarea:focus{outline:none;border-color:var(--act);box-shadow:0 0 0 3px color-mix(in srgb,var(--act) 25%,transparent)}
.hint{color:var(--muted);padding:18px 4px;font-size:.95rem}
.err{color:var(--dead)}
.rows{display:flex;flex-direction:column;gap:8px}
.row{display:flex;align-items:center;gap:12px;width:100%;text-align:left;border:0;background:var(--card);
  border-radius:var(--radius-row);padding:12px 14px 12px 12px;border-left:6px solid var(--off);cursor:pointer}
.row:focus-visible,.btn:focus-visible,.tab:focus-visible{outline:3px solid var(--act);outline-offset:2px}
.row[data-s=active]{border-left-color:var(--live)} .row[data-s=soon]{border-left-color:var(--soon)}
.row[data-s=expired],.row[data-s=banned]{border-left-color:var(--dead)} .row[data-s=disabled]{border-left-color:var(--off)}
.row .who{flex:1;min-width:0}
.row .u,.row .n{display:block}
.row .u{font-weight:650;font-size:1.05rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.row .n{color:var(--muted);font-size:.85rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.row .side{text-align:right;font-size:.85rem;color:var(--muted);white-space:nowrap}
.row .side b{display:block;color:var(--ink);font-size:.95rem}
.on{color:var(--live)}
nav.tabs{position:fixed;left:0;right:0;bottom:0;z-index:5;display:flex;background:var(--card);border-top:1px solid var(--line);
  padding-bottom:env(safe-area-inset-bottom)}
.tab{flex:1;border:0;background:none;padding:12px 4px 10px;font-size:.9rem;color:var(--muted);font-weight:600}
.tab[aria-selected=true]{color:var(--act);box-shadow:inset 0 3px 0 var(--act)}
.btn{border:0;border-radius:12px;padding:14px 12px;font-weight:650;background:color-mix(in srgb,var(--ink) 8%,transparent);min-height:50px}
.btn.primary{background:var(--act);color:#fff}
.btn.warn{color:var(--dead)}
.btn.armed{background:var(--dead);color:#fff}
.btn:disabled{opacity:.45}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.seg{display:grid;grid-template-columns:repeat(4,1fr);gap:8px}
/* the line sheet */
.sheet{position:fixed;inset:0;z-index:10;background:var(--paper);overflow-y:auto;transform:translateY(100%);transition:transform .22s ease-out;
  padding:0 14px calc(24px + env(safe-area-inset-bottom))}
.sheet.open{transform:none}
@media (prefers-reduced-motion: reduce){.sheet{transition:none}}
.sheet header{position:sticky;top:0;background:var(--paper);display:flex;align-items:center;gap:10px;padding:12px 0 8px;z-index:1}
.sheet header .t{flex:1;min-width:0;font-weight:700;font-size:1.15rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.close{border:0;background:color-mix(in srgb,var(--ink) 8%,transparent);border-radius:12px;width:44px;height:44px;font-size:1.3rem}
.big{display:flex;align-items:baseline;gap:10px;margin:8px 2px 4px}
.big .d{font-size:3.2rem;font-weight:750;line-height:1;letter-spacing:-.03em}
.big .l{color:var(--muted)}
.state{display:inline-block;padding:3px 10px;border-radius:99px;font-weight:650;font-size:.85rem;color:#fff;background:var(--off)}
.state[data-s=active]{background:var(--live)} .state[data-s=soon]{background:var(--soon)} .state[data-s=expired],.state[data-s=banned]{background:var(--dead)}
.facts{display:grid;grid-template-columns:auto 1fr;gap:6px 14px;margin:14px 2px;font-size:.95rem}
.facts dt{color:var(--muted)} .facts dd{margin:0;overflow-wrap:anywhere}
section.block{background:var(--card);border-radius:14px;padding:14px;margin:12px 0}
section.block h2{font-size:1rem;margin:0 0 10px}
.conn{padding:8px 0;border-top:1px solid var(--line);font-size:.92rem}
.conn:first-of-type{border-top:0}
.conn .c{font-weight:600}
.conn .m{color:var(--muted);font-size:.85rem;overflow-wrap:anywhere}
.field{display:block;margin:0 0 12px}
.field span{display:block;font-size:.9rem;color:var(--muted);margin:0 0 4px}
.field input,.field textarea{width:100%;padding:12px 14px;border-radius:12px;border:1.5px solid var(--line);background:var(--card)}
.pk{display:flex;align-items:center;gap:12px;background:var(--card);border:1.5px solid var(--line);border-radius:12px;padding:12px 14px;margin:0 0 8px}
.pk input{width:22px;height:22px;accent-color:var(--act)}
.pk .pn{font-weight:650} .pk .pd{color:var(--muted);font-size:.85rem}
.toast{position:fixed;left:50%;bottom:calc(86px + env(safe-area-inset-bottom));transform:translateX(-50%);z-index:20;background:var(--ink);color:var(--paper);
  padding:10px 16px;border-radius:12px;font-size:.95rem;max-width:90vw;opacity:0;pointer-events:none;transition:opacity .2s}
.toast.show{opacity:1}
.link{word-break:break-all;font-size:.85rem;color:var(--muted);margin:8px 0 0}
CSS;

	private const BODY = <<<'HTML'
<main>
  <div id="v-lines">
    <div class="search"><input id="q" type="search" inputmode="search" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="Find a line: username, note or contact" aria-label="Find a line"></div>
    <div id="results" class="rows" aria-live="polite"></div>
  </div>
  <div id="v-new" hidden>
    <h1>New line</h1>
    <form id="new-form" autocomplete="off">
      <div id="packages"></div>
      <label class="field"><span>Username (empty: made for you)</span><input name="username" autocapitalize="off" spellcheck="false"></label>
      <label class="field"><span>Password (empty: made for you)</span><input name="password" autocapitalize="off" spellcheck="false"></label>
      <label class="field"><span>Note</span><input name="notes"></label>
      <label class="field"><span>Contact (phone, e-mail)</span><input name="contact" inputmode="tel"></label>
      <button class="btn primary" style="width:100%" type="submit" id="create-btn">Create line</button>
    </form>
  </div>
  <div id="v-streams" hidden>
    <h1>Streams down</h1>
    <div id="down" class="rows"></div>
  </div>
</main>
<nav class="tabs" role="tablist">
  <button class="tab" role="tab" data-v="lines" aria-selected="true">Lines</button>
  <button class="tab" role="tab" data-v="new" aria-selected="false">New line</button>
  <button class="tab" role="tab" data-v="streams" aria-selected="false">Streams</button>
</nav>
<div class="sheet" id="sheet" role="dialog" aria-modal="true" aria-labelledby="sheet-t">
  <header><div class="t" id="sheet-t"></div><button class="close" id="sheet-x" aria-label="Close">×</button></header>
  <div id="sheet-body"></div>
</div>
<div class="toast" id="toast" role="status"></div>
HTML;

	private const JS = <<<'JS'
(function(){
'use strict';
var C = window.QP, $ = function(id){ return document.getElementById(id); };
var esc = function(s){ var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
var toastT;
function toast(msg){ var t = $('toast'); t.textContent = msg; t.classList.add('show'); clearTimeout(toastT); toastT = setTimeout(function(){ t.classList.remove('show'); }, 2600); }
function get(params){
  var q = Object.keys(params).map(function(k){ return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]); }).join('&');
  return fetch('./api?' + q, {headers: {'X-Requested-With': 'XMLHttpRequest'}, credentials: 'same-origin'}).then(function(r){ return r.json(); });
}
function post(action, data){
  var b = new URLSearchParams(); Object.keys(data).forEach(function(k){ b.append(k, data[k]); });
  return fetch('./api?action=' + encodeURIComponent(action), {method: 'POST', body: b, credentials: 'same-origin',
    headers: {'X-Requested-With': 'XMLHttpRequest', 'X-QP-Token': C.token}}).then(function(r){ return r.json(); });
}
// A destructive button asks for a second tap within four seconds.
function armed(btn, run){
  if (btn.classList.contains('armed')) { btn.classList.remove('armed'); btn.textContent = btn.dataset.label; run(); return; }
  btn.dataset.label = btn.textContent; btn.classList.add('armed'); btn.textContent = 'Tap again to confirm';
  setTimeout(function(){ if (btn.classList.contains('armed')) { btn.classList.remove('armed'); btn.textContent = btn.dataset.label; } }, 4000);
}
function shown(s, days){ return s === 'active' && days !== null && days <= 7 ? 'soon' : s; }
var LABEL = {active: 'Active', soon: 'Expiring', expired: 'Expired', disabled: 'Disabled', banned: 'Banned'};
function fmtDate(ts){ return ts ? new Date(ts * 1000).toLocaleDateString(undefined, {day: 'numeric', month: 'short', year: 'numeric'}) : 'Never'; }
function left(l){
  if (l.exp_date === null) return 'no expiry';
  if (l.days_left < 0) return 'expired ' + (-l.days_left) + ' d ago';
  return l.days_left + ' d left';
}

/* tabs */
var loaded = {};
document.querySelectorAll('.tab').forEach(function(t){
  t.addEventListener('click', function(){
    document.querySelectorAll('.tab').forEach(function(o){ o.setAttribute('aria-selected', o === t ? 'true' : 'false'); });
    ['lines', 'new', 'streams'].forEach(function(v){ $('v-' + v).hidden = v !== t.dataset.v; });
    if (t.dataset.v === 'new' && !loaded.packages) loadPackages();
    if (t.dataset.v === 'streams') loadDown();
    if (t.dataset.v === 'lines') $('q').focus();
  });
});
if (!C.can.add) document.querySelector('.tab[data-v=new]').hidden = true;
if (!C.can.streams) document.querySelector('.tab[data-v=streams]').hidden = true;

/* search */
var qT, seq = 0;
$('results').innerHTML = '<p class="hint">Type at least two letters.</p>';
$('q').addEventListener('input', function(){
  clearTimeout(qT); var v = this.value.trim();
  if (v.length < 2) { $('results').innerHTML = '<p class="hint">Type at least two letters.</p>'; return; }
  qT = setTimeout(function(){ search(v); }, 280);
});
function search(v){
  var my = ++seq;
  get({action: 'qp_search', q: v}).then(function(r){
    if (my !== seq) return;
    if (!r.result) throw 0;
    if (!r.lines.length) { $('results').innerHTML = '<p class="hint">No line matches “' + esc(v) + '”.</p>'; return; }
    $('results').innerHTML = r.lines.map(rowHtml).join('');
  }).catch(function(){ if (my === seq) $('results').innerHTML = '<p class="hint err">The search failed. Check the connection and try again.</p>'; });
}
function rowHtml(l){
  var s = shown(l.status, l.days_left);
  return '<button class="row" data-id="' + l.id + '" data-s="' + s + '">'
    + '<span class="who"><span class="u">' + esc(l.username) + '</span><span class="n">' + esc(l.note || l.contact || LABEL[s]) + '</span></span>'
    + '<span class="side num"><b class="' + (l.connections ? 'on' : '') + '">' + l.connections + '/' + l.max_connections + '</b>' + esc(left(l)) + '</span></button>';
}
$('results').addEventListener('click', function(e){ var b = e.target.closest('.row'); if (b) openLine(+b.dataset.id); });

/* the line sheet */
var cur = null;
function openLine(id){
  get({action: 'qp_line', id: id}).then(function(r){ if (!r.result) throw 0; cur = r.line; renderLine(); $('sheet').classList.add('open'); $('sheet-x').focus(); })
    .catch(function(){ toast('The line could not be opened.'); });
}
function closeSheet(){ $('sheet').classList.remove('open'); cur = null; }
$('sheet-x').addEventListener('click', closeSheet);
document.addEventListener('keydown', function(e){ if (e.key === 'Escape' && cur) closeSheet(); });
function playlist(l){ return C.site_url + '/get.php?username=' + encodeURIComponent(l.username) + '&password=' + encodeURIComponent(l.password) + '&type=m3u_plus&output=ts'; }
function renderLine(){
  var l = cur, s = shown(l.status, l.days_left);
  $('sheet-t').textContent = l.username;
  var big = l.exp_date === null ? '<span class="d">∞</span><span class="l">never expires</span>'
    : (l.days_left < 0 ? '<span class="d num">' + (-l.days_left) + '</span><span class="l">days since it expired</span>'
    : '<span class="d num">' + l.days_left + '</span><span class="l">days left</span>');
  var h = '<span class="state" data-s="' + s + '">' + LABEL[s] + (l.trial ? ' · trial' : '') + '</span>'
    + '<div class="big">' + big + '</div>'
    + '<dl class="facts num"><dt>Expires</dt><dd>' + esc(fmtDate(l.exp_date)) + '</dd>'
    + '<dt>Watching</dt><dd>' + l.connections + ' of ' + l.max_connections + '</dd>'
    + (l.package ? '<dt>Package</dt><dd>' + esc(l.package) + '</dd>' : '')
    + (l.contact ? '<dt>Contact</dt><dd>' + esc(l.contact) + '</dd>' : '')
    + (l.note ? '<dt>Note</dt><dd>' + esc(l.note) + '</dd>' : '') + '</dl>';
  h += '<section class="block"><h2>Playlist</h2><button class="btn primary" style="width:100%" id="share">Share playlist</button>'
    + '<p class="link" id="m3u">' + esc(playlist(l)) + '</p></section>';
  if (C.can.edit && l.exp_date !== null) {
    h += '<section class="block"><h2>Extend by months</h2><div class="seg">'
      + [1, 3, 6, 12].map(function(m){ return '<button class="btn num" data-ext="' + m + '" aria-label="Extend by ' + m + ' month' + (m === 1 ? '' : 's') + '">+' + m + '</button>'; }).join('') + '</div></section>';
  }
  if (C.can.edit) {
    h += '<section class="block"><div class="grid">'
      + (l.status === 'disabled' ? '<button class="btn" id="en">Enable</button>' : '<button class="btn warn" id="dis"' + (l.status === 'banned' ? ' disabled' : '') + '>Disable</button>')
      + '<button class="btn warn" id="kill"' + (l.connections ? '' : ' disabled') + '>Kick connections</button></div></section>';
  }
  if (l.live && l.live.length) {
    h += '<section class="block"><h2>Watching now</h2>' + l.live.map(function(c){
      return '<div class="conn"><div class="c">' + esc(c.channel) + '</div><div class="m num">' + esc([c.country, c.ip].filter(Boolean).join(' ')) + (c.since ? ' · since ' + esc(new Date(c.since * 1000).toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'})) : '') + '</div>'
        + (c.player ? '<div class="m">' + esc(c.player) + '</div>' : '') + '</div>';
    }).join('') + '</section>';
  }
  $('sheet-body').innerHTML = h;
  $('share').addEventListener('click', share);
  document.querySelectorAll('[data-ext]').forEach(function(b){ b.addEventListener('click', function(){ extend(+b.dataset.ext, b); }); });
  if ($('dis')) $('dis').addEventListener('click', function(){ var b = this; armed(b, function(){ lineAct('disable', 'Line disabled.'); }); });
  if ($('en')) $('en').addEventListener('click', function(){ lineAct('enable', 'Line enabled.'); });
  if ($('kill')) $('kill').addEventListener('click', function(){ var b = this; armed(b, function(){ lineAct('kill', 'Connections kicked.'); }); });
}
function share(){
  var url = playlist(cur);
  if (navigator.share) { navigator.share({title: cur.username, text: url}).catch(function(){}); return; }
  copy(url);
}
function copy(text){
  (navigator.clipboard ? navigator.clipboard.writeText(text) : Promise.reject()).then(function(){ toast('Playlist link copied.'); })
    .catch(function(){ var r = document.createRange(); r.selectNodeContents($('m3u')); var s = getSelection(); s.removeAllRanges(); s.addRange(r); toast('Select and copy the link.'); });
}
function reload(msg){ var id = cur.id; get({action: 'qp_line', id: id}).then(function(r){ if (r.result) { cur = r.line; renderLine(); } toast(msg); }); }
function lineAct(sub, msg){
  get({action: 'line', sub: sub, user_id: cur.id}).then(function(r){ if (!r || r.result !== true) throw 0; reload(msg); })
    .catch(function(){ toast('That did not work. Try again.'); });
}
function extend(m, btn){
  btn.disabled = true;
  post('qp_extend', {id: cur.id, months: m}).then(function(r){
    btn.disabled = false;
    if (!r.result) { toast(r.message || 'Not extended.'); return; }
    reload('Extended to ' + fmtDate(r.exp_date) + '.');
  }).catch(function(){ btn.disabled = false; toast('Not extended. Try again.'); });
}

/* new line */
function loadPackages(){
  $('packages').innerHTML = '<p class="hint">Loading packages…</p>';
  get({action: 'qp_packages'}).then(function(r){
    if (!r.result) throw 0; loaded.packages = true;
    if (!r.packages.length) { $('packages').innerHTML = '<p class="hint">No line packages yet. Add one under Users → Packages, with Lines ticked.</p>'; $('create-btn').disabled = true; return; }
    $('packages').innerHTML = r.packages.map(function(p, i){
      return '<label class="pk"><input type="radio" name="package" value="' + p.id + '"' + (i === 0 ? ' checked' : '') + '>'
        + '<span><span class="pn">' + esc(p.name) + '</span><br><span class="pd">' + p.duration + ' ' + esc(p.duration === 1 ? String(p.duration_in).replace(/s$/, '') : p.duration_in) + ' · ' + p.max_connections + ' connection' + (p.max_connections === 1 ? '' : 's') + '</span></span></label>';
    }).join('');
  }).catch(function(){ $('packages').innerHTML = '<p class="hint err">The packages could not be loaded.</p>'; });
}
$('new-form').addEventListener('submit', function(e){
  e.preventDefault();
  var f = new FormData(this), d = {}; f.forEach(function(v, k){ d[k] = v; });
  if (!d.package) { toast('Choose a package.'); return; }
  var btn = $('create-btn'); btn.disabled = true; btn.textContent = 'Creating…';
  post('qp_create', d).then(function(r){
    btn.disabled = false; btn.textContent = 'Create line';
    if (!r.result) { toast(r.message || 'The line could not be created.'); return; }
    e.target.reset(); loaded.packages = false; loadPackages();
    cur = r.line; renderLine(); $('sheet').classList.add('open'); toast('Line created.');
  }).catch(function(){ btn.disabled = false; btn.textContent = 'Create line'; toast('The line could not be created.'); });
});

/* streams down */
function loadDown(){
  $('down').innerHTML = '<p class="hint">Checking streams…</p>';
  get({action: 'qp_down'}).then(function(r){
    if (!r.result) throw 0;
    if (!r.streams.length) { $('down').innerHTML = '<p class="hint">Every stream is up.</p>'; return; }
    var h = r.streams.map(function(s){
      return '<div class="row" data-s="expired" style="cursor:default"><span class="who"><span class="u">' + esc(s.name) + '</span><span class="n">' + esc(s.server) + '</span></span>'
        + (C.can.restart ? '<button class="btn" data-sid="' + s.stream_id + '" data-srv="' + s.server_id + '">Restart</button>' : '') + '</div>';
    }).join('');
    if (C.can.restart && r.streams.length > 1) h += '<button class="btn warn" id="all" style="width:100%;margin-top:6px">Restart all ' + r.streams.length + '</button>';
    $('down').innerHTML = h;
    if ($('all')) $('all').addEventListener('click', function(){ var b = this; armed(b, function(){
      post('qp_restart_down', {}).then(function(x){ toast(x.result ? 'Restarting ' + x.submitted + ' of ' + x.matched + '.' : 'Restart failed.'); setTimeout(loadDown, 4000); });
    }); });
  }).catch(function(){ $('down').innerHTML = '<p class="hint err">The streams could not be checked.</p>'; });
}
$('down').addEventListener('click', function(e){
  var b = e.target.closest('[data-sid]'); if (!b) return;
  b.disabled = true; b.textContent = 'Restarting…';
  get({action: 'stream', sub: 'restart', stream_id: b.dataset.sid, server_id: b.dataset.srv}).then(function(r){
    if (!r || r.result !== true) throw 0; b.textContent = 'Sent'; toast('Restart sent.');
  }).catch(function(){ b.disabled = false; b.textContent = 'Restart'; toast('Restart failed.'); });
});

$('q').focus();
})();
JS;
}
