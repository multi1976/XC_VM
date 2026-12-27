// Edit Stream: a source that cannot be right is marked as it is typed.
// Runs the view's own sourceProblem() against the cases it must tell apart.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const view = fs.readFileSync(path.join(__dirname, '../../src/Public/Views/admin/stream.php'), 'utf8');
const start = view.indexOf('        var srcText = {');
const end = view.indexOf('        function markSource(row)', start);
assert.ok(start > 0 && end > start, 'sourceProblem() is in stream.php');
const schemes = ['http', 'https', 'rtmp', 'udp', 'srt', 'golive', 'golives'];
const code = view.slice(start, end).replace(/<\?=[\s\S]*?\?>/g, php => php.includes('SourceDriverRegistry::schemes()')
    ? JSON.stringify(schemes)
    : JSON.stringify({ source_unknown_scheme: 'unknown {scheme}', source_did_you_mean: 'meant {scheme}' }[/'(source[a-z_]*)'/.exec(php)[1]] ?? /'(source[a-z_]*)'/.exec(php)[1]));
const ctx = {};
vm.runInNewContext(code + '\nthis.sourceProblem = sourceProblem; this.mixedSources = mixedSources; this.asGolive = asGolive;', ctx);
const p = ctx.sourceProblem;

for (const ok of ['', '   ', 'http://a.test/live/u/p/1.ts', 'https://a.test:443/x.m3u8', 'golive://a.test:80/live/u/p/1.ts',
    'golives://bandookk.ydns.eu:443/live/u/p/16404.ts', 'rtmp://a.test/app/key live=1', 'udp://239.0.0.1:1234', 'srt://a.test:9000']) {
    assert.equal(p(ok), '', JSON.stringify(ok));
}
assert.equal(p('golives//bandookk.ydns.eu:443/live/u/p/1.ts'), 'source_missing_colon');
assert.equal(p('http//a.test/1.ts'), 'source_missing_colon');
assert.equal(p('bandookk.ydns.eu:443/live/u/p/1.ts'), 'source_no_scheme');
assert.equal(p('://a.test/1.ts'), 'source_no_scheme');
assert.equal(p('/live/u/p/1.ts'), 'source_no_scheme');
assert.equal(p('http://a.test/live/u p/1.ts'), 'source_has_space');
assert.equal(p('golives://a.test/live/world\\x/1.ts'), 'source_has_backslash');
assert.equal(p('golivess://bandookk.ydns.eu:443/live/u/p/1.ts'), 'unknown golivess meant golives');
assert.equal(p('htps://a.test/1.ts'), 'unknown htps meant https');
assert.equal(p('xyz://a.test/1.ts'), 'unknown xyz');
assert.equal(p('GOLIVE://a.test/1.ts'), '');

const mixed = v => Array.from(ctx.mixedSources(v));
assert.deepEqual(mixed(['golive://a/1', 'golives://b/2', 'http://c/3', '', 'https://d/4']), [3, 5]);
assert.deepEqual(mixed(['http://a/1', 'GOLIVE://b/2']), [1]);
assert.deepEqual(mixed(['http://a/1', 'https://b/2']), [], 'all http: nothing to say');
assert.deepEqual(mixed(['golive://a/1', 'golives://b/2', '']), []);
assert.deepEqual(mixed(['golive://a/1', 'rtmp://b/2']), [], 'golive cannot read rtmp: not a slip');
assert.equal(ctx.asGolive('https://d:443/x?u=http://y'), 'golives://d:443/x?u=http://y');
assert.equal(ctx.asGolive(' HTTP://d/x '), 'golive://d/x');
assert.equal(ctx.asGolive('rtmp://d/x'), 'rtmp://d/x');
assert.deepEqual(mixed(['golive://a/1', 'https://b/2.m3u8?t=1', 'http://c/3.M3U8']), [], 'golive cannot read HLS: http is right');
assert.deepEqual(mixed(['golive://a/1', 'https://b/2.m3u8', 'http://c/3.ts?x=.m3u8x']), [3]);
assert.equal(ctx.asGolive('https://b/2.m3u8?t=1'), 'https://b/2.m3u8?t=1');
assert.equal(ctx.asGolive('golive://d/x'), 'golive://d/x');
console.log('source-check: ok');
