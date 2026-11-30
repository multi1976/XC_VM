const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { probeDom, probeButton, media } = require('./provider-probe-fixture.cjs');
const view = fs.readFileSync(path.join(__dirname, '../../src/Public/Views/admin/stream.php'), 'utf8');
const button = view.slice(view.indexOf('            function providerAddButton(row)'), view.indexOf('            var provTable'));
const handler = view.slice(view.indexOf('            var providerProbeRequest = null;'), view.indexOf("            $('#datatable-provider-streams tbody').on('click', '.prov-add'"));
const clean = code => code.replace(/<\?=[\s\S]*?\?>/g, php => JSON.stringify(php.includes("'online'") ? 'Online' : php.includes("'probe_failed'") ? 'Probe failed' : php.includes("'account_busy'") ? 'Account in use' : 'Scan Source'));
const handlers = {};
const modal = { addEventListener: (event, fn) => { handlers[event] = fn; } };
const result = {};
const requests = [];
const $ = selector => probeDom(selector) || ({ on: (event, selector, fn) => { handlers[selector] = fn; } });
$.ajax = config => {
    const hooks = {};
    const request = {
        config,
        done(fn) { hooks.done = fn; return request; },
        fail(fn) { hooks.fail = fn; return request; },
        always(fn) { hooks.always = fn; return request; },
        resolve(html) { hooks.done(html); hooks.always(); },
        abort() { hooks.fail(); hooks.always(); }
    };
    requests.push(request);
    return request;
};
const esc = text => String(text).replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;');
const urls = [];
const sourceInputs = [{ value: ' https://example.test/already ' }];
const context = { $, esc, escAttr: esc,
    document: { getElementById: id => id === 'providerModal' ? modal : result, querySelectorAll: () => sourceInputs },
    probingBadge: 'Probing',
    probeURL: url => { urls.push(url); return 'existing-probe-with-selected-server'; },
    previewURL: (url, force) => 'preview:' + url + (force ? ':force' : ''),
    previewHtml: (r, small) => r && r.ok ? '<img src="' + r.image + '">' : 'no picture',
    renderProbe: html => 'existing renderer: ' + html
};
vm.runInNewContext(clean(button + handler), context);
const html = context.providerAddButton({ name: 'Channel', stream_url: 'https://example.test/"<unsafe>' });
assert.match(html, /prov-add/);
assert.match(html, /prov-check/);
assert.equal(html.includes('"<unsafe>'), false);
// A source already in the stream shows as added, and cannot be added twice.
const listed = context.providerAddButton({ name: 'Channel', stream_url: 'https://example.test/already' });
assert.match(listed, /prov-add[^>]*disabled/);
assert.doesNotMatch(html, /prov-add[^>]*disabled/);
// A table cell the picture goes into.
const cell = { innerHTML: 'logo' };
const buttonNode = probeButton({ dataset: { url: 'https://source.test/live' }, closest: () => ({ querySelector: () => cell }) });
handlers['.prov-check'].call(buttonNode);
handlers['.prov-check'].call(buttonNode);
// The picture is asked first (it is refused before any connection when the account is busy)…
assert.equal(requests.length, 1);
assert.equal(requests[0].config.url, 'preview:https://source.test/live');
assert.equal(requests[0].config.timeout, 45000);
requests[0].resolve({ ok: true, image: 'data:image/jpeg;base64,AAAA' });
assert.equal(cell.innerHTML, '<img src="data:image/jpeg;base64,AAAA">', 'the picture replaces the logo');
// …then the codecs through the existing probe.
assert.equal(requests.length, 2);
assert.deepEqual(urls, ['https://source.test/live']);
assert.equal(requests[1].config.url, 'existing-probe-with-selected-server');
assert.equal(requests[1].config.timeout, 45000);
assert.equal(buttonNode.disabled, true, 'still busy while the codecs are read');
requests[1].resolve(media);
assert.equal(buttonNode.textContent, 'Online · 1920 x 1080 · h264 · aac · 25');
assert.equal(buttonNode.classes.has('btn-label-success'), true);
assert.equal(buttonNode.disabled, false);
// No picture: the codecs are still read, and a failed probe says so.
handlers['.prov-check'].call(buttonNode);
requests[2].abort();
requests[3].resolve('<table><tr><td>Stream probe failed!</td></tr></table>');
assert.equal(buttonNode.textContent, 'Probe failed');
assert.equal(buttonNode.classes.has('btn-label-danger'), true);
assert.equal(buttonNode.disabled, false);
// An account feeding a running stream: no probe at all.
handlers['.prov-check'].call(buttonNode);
requests[4].resolve({ ok: false, conflict: true, error: 'busy "x"' });
assert.equal(requests.length, 5, 'no connection to the provider');
assert.equal(buttonNode.textContent, 'Account in use');
assert.match(cell.innerHTML, /Account in use/);
assert.equal(buttonNode.disabled, false);
// Closing the list while a check runs stops it.
handlers['.prov-check'].call(buttonNode);
handlers['hidden.bs.modal']();
assert.equal(buttonNode.disabled, false);
assert.equal(requests.length, 6, 'no probe after the list closed');
assert.equal(result.innerHTML, undefined, 'probe output belongs in the clicked button');
console.log('Add Stream provider check: picture first, existing probeURL, busy account, failure and close passed');
