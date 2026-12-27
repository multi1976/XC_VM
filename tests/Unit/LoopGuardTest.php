<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Module\SourceHealth\AutoProbe;
use XcVm\Module\SourceHealth\AutoRank;
use XcVm\Module\SourceHealth\LoopGuard;
use XcVm\Module\SourceHealth\SourceActions;
use XcVm\Module\SourceHealth\SourceAuditPage;
use XcVm\Module\SourceHealth\SourceFinder;
use XcVm\Module\SourceHealth\SourceHealthRepository;
use XcVm\Module\SourceHealth\SourceHealthTab;
use XcVm\Tests\Support\InstallSchema;

/**
 * Loops: a source whose server pulls the same stream from this panel through
 * a restreamer line (BandookTelegram, 30.11: bandookk.ydns.eu resolved to an
 * address that line pulled ZDF from, and ZDF had a bandookk source).
 */
final class LoopGuardTest extends TestCase {
	private const LOOP = 'http://loop.example:80/live/u/p/12036.ts';
	private const FEEDS = 'http://loop.example:80/live/u/p/999.ts';
	private const OK = 'http://ok.example/live/v/q/1.ts';
	private const IP = '185.53.90.64';

	public static function setUpBeforeClass(): void {
		$rDir = glob(dirname(__DIR__, 2) . '/src/Modules/source-health_*')[0] ?? null;
		if ($rDir === null) {
			self::markTestSkipped('The source-health module is not installed in this tree.');
		}
		foreach (['SourceFingerprint', 'GoliveSignals', 'GoliveLines', 'LoopGuard', 'SourceScores', 'SourceSnapshot', 'SourceHealthCalculator', 'SourceHealthRepository', 'SourceProber', 'SourceHealthTab', 'ProviderAccount', 'ProviderImport', 'SourceAudit', 'SourceActions', 'SourceFinder', 'StreamHealth', 'SourceAuditPage', 'AutoRank', 'AutoProbe', 'SourceHealthCron'] as $rClass) {
			require_once $rDir . '/' . $rClass . '.php';
		}
	}

	public function testFindTellsALoopFromAProviderThatRestreamsThePanel(): void {
		$rPulls = ['ips' => [self::IP => ['line_id' => 7, 'line_name' => 'BandookTelegram']], 'streams' => [944 => [self::IP => true]]];
		$rResolve = static fn (string $h): array => $h === 'loop.example' ? ['10.0.0.1', self::IP] : ['10.9.9.9'];
		$rFound = LoopGuard::find([
			['stream_id' => 944, 'source' => self::LOOP, 'hosts' => ['loop.example']],       // ZDF: pulled through that line
			['stream_id' => 945, 'source' => self::FEEDS, 'hosts' => ['loop.example']],      // another stream: not pulled (yet)
			['stream_id' => 946, 'source' => self::OK, 'hosts' => ['ok.example']],
			['stream_id' => 947, 'source' => 'http://redirect.example/x', 'hosts' => ['redirect.example', self::IP]],   // a probe was redirected there
		], $rPulls, $rResolve);
		$this->assertSame(['loop', 'feeds', 'feeds'], array_column($rFound, 'kind'));
		$this->assertSame([944, 945, 947], array_column($rFound, 'stream_id'));
		$this->assertSame(['loop.example', self::IP, 'BandookTelegram'], [$rFound[0]['host'], $rFound[0]['ip'], $rFound[0]['line_name']]);

		// Auto-rank: a loop is off, even on air, and never put forward.
		$rAudit = LoopGuard::mark([], [md5(self::LOOP) => ['kind' => 'loop'], md5(self::OK) => ['kind' => 'feeds']]);
		$this->assertSame('loop', $rAudit[md5(self::LOOP)]['status']);
		$this->assertArrayNotHasKey(md5(self::OK), $rAudit);
		$rRow = static fn (int $i, string $s, int $score, bool $running = false): array => ['index' => $i, 'source' => $s, 'score' => $score, 'confidence' => 'high', 'uptime_sec' => 7200, 'probe_ok' => 4, 'running' => $running, 'profile' => ''];
		$this->assertSame('a loop: its server pulls this stream from the panel', AutoRank::ineligible($rRow(1, self::LOOP, 90), $rAudit));
		$rRows = [$rRow(0, self::LOOP, 70, true), $rRow(1, self::OK, 60)];
		$t = 1_000_000;
		$r = AutoRank::decide($rRows, $rAudit, AutoRank::decide($rRows, $rAudit, null, $t)['state'], $t + 1800);
		$this->assertSame('the first source is a loop by Source Audit', $r['decision']['reason']);
		$this->assertTrue(AutoRank::safe($r['decision']));
		$this->assertSame('2,1', $r['decision']['order_after']);

		// Auto-probe leaves a loop alone: probing it measures the panel itself.
		$rCands = [['stream_id' => 944, 'source' => self::LOOP, 'why' => 'backup', 'every' => 3600, 'last' => 0]];
		$this->assertSame([], AutoProbe::plan($rCands, [], [], [], $t, 4, [944 => [md5(self::LOOP) => ['kind' => 'loop']]]));
		$this->assertCount(1, AutoProbe::plan($rCands, [], [], [], $t, 4, []));
	}

	public function testRunSavesTheLoopsAndThePagesShowThem(): void {
		$rDb = new TestDb();
		foreach (['streams', 'streams_servers', 'streams_logs', 'streams_errors', 'settings', 'lines', 'lines_activity', 'lines_live', 'providers', 'providers_streams'] as $rTable) {
			$rDb->exec(InstallSchema::table($rTable));
		}
		foreach (array_filter(array_map('trim', explode(';', (string) file_get_contents(glob(dirname(__DIR__, 2) . '/src/Modules/source-health_*')[0] . '/database.sql')))) as $rStatement) {
			$rDb->exec($rStatement);
		}
		DatabaseFactory::set($rDb);
		try {
			$rNow = time();
			$rResolve = static fn (string $h): array => $h === 'loop.example' ? [self::IP] : ['10.9.9.9'];
			$rDb->query("INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `stream_source`) VALUES (944, 1, 'ZDF', ?), (945, 1, 'Rai 4', ?)",
				json_encode([self::OK, self::LOOP]), json_encode([self::FEEDS, self::OK]));
			$rDb->query("INSERT INTO `lines` (`id`, `username`, `password`, `is_restreamer`) VALUES (7, 'BandookTelegram', 'x', 1), (8, 'viewer', 'x', 0)");
			$rDb->query('INSERT INTO `lines_activity` (`user_id`, `stream_id`, `server_id`, `user_ip`, `date_start`, `date_end`) VALUES (7, 944, 1, ?, ?, ?), (8, 945, 1, ?, ?, ?)',
				self::IP, $rNow - 7200, $rNow - 3600, self::IP, $rNow - 7200, $rNow - 3600);   // a viewer line on that address is no restreamer

			$this->assertSame(2, LoopGuard::run($rNow, $rResolve));
			$this->assertNull(LoopGuard::run($rNow + 60, $rResolve));                                      // not due yet
			$rAll = LoopGuard::all();
			$this->assertSame('loop', $rAll[944][md5(self::LOOP)]['kind']);
			$this->assertSame('feeds', $rAll[945][md5(self::FEEDS)]['kind']);

			$rPage = SourceAuditPage::render(['view' => 'loops'], $rNow);
			$this->assertStringContainsString('Loops <span class="badge bg-danger">1</span>', $rPage);
			$this->assertStringContainsString('loop: comes from this panel', $rPage);
			$this->assertStringContainsString('its server restreams this panel', $rPage);
			$this->assertStringContainsString('BandookTelegram', $rPage);
			$this->assertStringNotContainsString('/live/u/p/', $rPage);                                    // no login on the page
			$this->assertStringContainsString('loop: comes from this panel', SourceHealthTab::render(['id' => 944, 'stream_source' => json_encode([self::OK, self::LOOP]), 'stream_display_name' => 'ZDF'], 'edit'));

			// A loop moves to the end like a source that is off; a feeding one does not.
			SourceHealthRepository::saveAudit(md5(self::LOOP), 'loop.example', ['status' => 'ok', 'kind' => null, 'reason' => '', 'fails' => 0, 'first_fail' => 0, 'last_ok' => $rNow], null, $rNow);
			$rDb->query('UPDATE `streams` SET `stream_source` = ? WHERE `id` = 944', json_encode([self::LOOP, self::OK]));
			$r = SourceActions::apply('move_end', [[944, md5(self::LOOP)]], '', 1, $rNow);
			$this->assertSame(1, $r['sources']);
			$this->assertSame(json_encode([self::OK, self::LOOP]), $rDb->fetchValue('SELECT `stream_source` FROM `streams` WHERE `id` = 944'));

			// Find sources never offers a provider that pulls this stream from the panel.
			$rCheck = LoopGuard::checker($rNow, $rResolve);
			$this->assertSame('loop', $rCheck(944, 'loop.example'));
			$this->assertSame('feeds', $rCheck(946, 'loop.example'));
			$this->assertSame('', $rCheck(944, 'ok.example'));
			$rProviders = [1 => ['id' => 1, 'name' => 'Bandook', 'host' => 'loop.example', 'ip' => 'loop.example', 'port' => 80, 'ssl' => false, 'hls' => false, 'legacy' => true, 'user' => 'u', 'pass' => 'p', 'exp' => null, 'max' => null, 'active' => 0]];
			$rFound = SourceFinder::candidates([['id' => 944, 'name' => 'ZDF', 'sources' => [self::OK]], ['id' => 946, 'name' => 'Arte', 'sources' => [self::OK]]],
				['zdf' => [['provider' => 1, 'channel' => 5, 'name' => 'ZDF']], 'arte' => [['provider' => 1, 'channel' => 6, 'name' => 'Arte']]], $rProviders, [], [], [], $rNow, $rCheck);
			$this->assertArrayNotHasKey(944, $rFound);
			$this->assertTrue($rFound[946][0]['feeds']);

			// Stream deleted: its loops go with it.
			SourceHealthRepository::deleteForStreams([944]);
			$this->assertArrayNotHasKey(944, LoopGuard::all());
		} finally {
			DatabaseFactory::reset();
		}
	}
}
