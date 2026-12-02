// Edit Stream: the "On air" mark on the source each server is using.
// Runs the view's own script against a small fake of the sources list.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const view = fs.readFileSync(path.join(__dirname, '../../src/Public/Views/admin/stream.php'), 'utf8');
const start = view.indexOf('        (function() {\n            var streamID');
const end = view.indexOf('        })();', start) + '        })();'.length;
assert.ok(start > 0 && end > start, 'the On air script is in stream.php');
const code = view.slice(start, end).replace(/<\?=[\s\S]*?\?>/g, php =>
    php.includes('(int)') ? '7' : JSON.stringify(php.includes('source_on_air') ? 'On air' : php.includes('source_starting') ? 'Starting' : 'Last used'));

function node(cls) {
    return {
        className: cls || '', children: [], text: '', dataset: {},
        appendChild(c) { this.children.push(c); },
        get innerHTML() { return this.children.map(c => c.className + '|' + c.text).join(';'); },
        set innerHTML(v) { this.children = []; },
        textContent: ''
    };
}
function row(value) {
    const classes = new Set(['source-row']);
    const input = { value };
    const onair = node('src-onair');
    return {
        input, onair, dataset: {},
        classList: { add: (...c) => c.forEach(x => classes.add(x)), remove: (...c) => c.forEach(x => classes.delete(x)), has: c => classes.has(c) },
        querySelector: sel => sel === '.src-input' ? input : onair,
        badges: () => onair.children.map(b => b.text)
    };
}
const rows = [row('http://a.test/live/u/p/1.ts'), row('golive://B.test:80/live/u/p/2.ts'), row('http://b.test:80/live/u/p/3.ts')];
const listeners = {};
const list = { querySelectorAll: () => rows, addEventListener: (e, fn) => { listeners[e] = fn; } };
const requests = [];
const $ = { ajax: cfg => { const r = { cfg, done(fn) { r.fn = fn; return r; } }; requests.push(r); return r; } };
const document = {
    hidden: false,
    addEventListener: () => {},
    createElement: () => {
        const n = node();
        n.appendChild = function (c) { if (c && c.isText) { this.text += c.value; } };
        return n;
    },
    createTextNode: value => ({ isText: true, value })
};
const timers = [];
vm.runInNewContext(code, { list, $, document, setInterval: (fn, ms) => timers.push(ms), setTimeout: fn => fn() });

assert.equal(requests.length, 1, 'asked once on load');
assert.equal(requests[0].cfg.url, './api?action=source_onair&id=7');
assert.deepEqual(timers, [15000], 'then every 15 s');

// One server: the exact row is marked, without a server name.
requests[0].fn({ ok: true, servers: [{ server_id: 1, server: 'Main', source: 'http://b.test:80/live/u/p/3.ts', state: 'on_air' }] });
assert.deepEqual(rows.map(r => r.classList.has('src-live')), [false, false, true]);
assert.deepEqual(rows[2].badges(), ['On air']);
assert.deepEqual(rows[1].badges(), []);

// Two servers on different sources: each mark names its server; a golive:// row matches
// its http:// form only when no row has the exact text.
listeners.input();
const two = [
    { server_id: 1, server: 'Main', source: 'http://b.test/live/u/p/2.ts', state: 'on_air' },
    { server_id: 2, server: 'LB1', source: 'http://a.test/live/u/p/1.ts', state: 'last_used' }
];
listeners.click(); // a row moved or edited: repainted from the last answer
assert.deepEqual(rows[2].badges(), ['On air']);
requests[0].fn({ ok: true, servers: two }); // a later poll's answer
assert.deepEqual(rows[1].badges(), ['On air: Main']);
assert.ok(rows[1].classList.has('src-live'));
assert.deepEqual(rows[0].badges(), ['Last used: LB1']);
assert.ok(rows[0].classList.has('src-last') && !rows[0].classList.has('src-live'));
assert.deepEqual(rows[2].badges(), [], 'the old mark is gone');

// The strongest state colours a row that two servers share.
requests[0].fn({ ok: true, servers: [
    { server_id: 1, server: 'Main', source: 'http://a.test/live/u/p/1.ts', state: 'last_used' },
    { server_id: 2, server: 'LB1', source: 'http://a.test/live/u/p/1.ts', state: 'starting' }
] });
assert.deepEqual(rows[0].badges(), ['Last used: Main', 'Starting: LB1']);
assert.ok(rows[0].classList.has('src-starting') && !rows[0].classList.has('src-last'));

// A source no longer in the list marks nothing.
requests[0].fn({ ok: true, servers: [{ server_id: 1, server: 'Main', source: 'http://gone.test/x.ts', state: 'on_air' }] });
assert.deepEqual(rows.map(r => r.badges().length), [0, 0, 0]);
console.log('source-onair: ok');
