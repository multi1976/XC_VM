<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Module\SourceHealth\AutoRank;
use XcVm\Module\SourceHealth\GoliveSignals;
use XcVm\Module\SourceHealth\SourceHealthCalculator;
use XcVm\Module\SourceHealth\SourceProber;
use XcVm\Module\SourceHealth\SourceScores;
use XcVm\Tests\Support\InstallSchema;

/**
 * golive's records in the score: the request of 13 and 16 December 2026
 * (a loop on 3210, the provider closing with HTTP 407 every few minutes on
 * 23/539/921/5114, a source that sends in bursts on 921).
 */
final class GoliveSignalsTest extends TestCase {
	private const S1 = 'golive://1sn.example/live/u/p/921.ts';
	private const S2 = 'golive://two.example/live/u/p/921.ts';
	private const S3 = 'http://three.example/live/u/p/921.ts';

	public static function setUpBeforeClass(): void {
		$rDir = glob(dirname(__DIR__, 2) . '/src/Modules/source-health_*')[0] ?? null;
		if ($rDir === null) {
			self::markTestSkipped('The source-health module is not installed in this tree.');
		}
		foreach (['SourceFingerprint', 'GoliveSignals', 'LoopGuard', 'SourceScores', 'SourceSnapshot', 'StreamAliases', 'SourceHealthCalculator', 'SourceHealthRepository', 'SourceProber', 'SourceHealthTab', 'ProviderAccount', 'ProviderImport', 'SourceAudit', 'SourceActions', 'SourceFinder', 'StreamHealth', 'SourceAuditPage', 'AutoRank', 'AutoProbe', 'SourceHealthCron'] as $rClass) {
			require_once $rDir . '/' . $rClass . '.php';
		}
	}

	public function testGolivesRecordsBecomeTheCalculatorsEvents(): void {
		$rSources = [self::S1, self::S2, self::S3];
		$rOut = GoliveSignals::translate([
			['server_id' => 1, 'action' => 'STREAM_START', 'source' => self::S1, 'date' => 100],
			['server_id' => 1, 'action' => 'SOURCE_SWITCH', 'source' => 'source 1 -> source 2 (HTTP 407)', 'date' => 200],
			['server_id' => 1, 'action' => 'SOURCE_SWITCH', 'source' => 'source 2 -> source 1 (back to source 1, nobody watching)', 'date' => 900],
			['server_id' => 1, 'action' => 'SOURCE_LOOP', 'source' => 'source 1: same pictures again (12 s)', 'date' => 1000],
			['server_id' => 1, 'action' => 'SOURCE_SWITCH', 'source' => 'source 9 -> source 3 (lost)', 'date' => 1100],   // a source the list no longer has
		], $rSources, [
			['server_id' => 1, 'date' => 300, 'error' => '2026/12/16 10:00:00 [golive] no data from the source for 8s: holding the last picture'],
			['server_id' => 1, 'date' => 310, 'error' => '[golive] source back after 3 s of held picture; it sends in bursts: the next hold waits 16s'],
			['server_id' => 1, 'date' => 320, 'error' => '[golive] reconnect failed: source answered HTTP 407; retrying'],
			['server_id' => 1, 'date' => 330, 'error' => '[golive] reconnected after 1.2 s (attempt 1)'],   // handled without a trace: not counted
			['server_id' => 1, 'date' => 340, 'error' => 'ffmpeg: something else'],
		]);
		$this->assertSame([
			[100, 'STREAM_START', self::S1], [200, GoliveSignals::FAILED, self::S1], [200, 'STREAM_START', self::S2],
			[300, GoliveSignals::ISSUE, ''], [310, GoliveSignals::BURST, ''], [320, GoliveSignals::ISSUE, ''],
			[900, 'STREAM_START', self::S1], [1000, 'AUDIO_LOSS', self::S1], [1100, 'STREAM_START', self::S3],
		], array_map(static fn (array $e): array => [$e['date'], $e['action'], $e['source']], $rOut));
	}

	public function testASourceThatClosesOrSendsInBurstsLosesItsScore(): void {
		$t0 = 1_000_000;
		$rNow = $t0 + 6 * 3600;
		$rSources = [self::S1, self::S2];
		// Six hours on the panel's side: one run of source 1, nothing wrong.
		$rPlain = [['server_id' => 1, 'action' => 'STREAM_START', 'source' => self::S1, 'date' => $t0]];
		$rBefore = SourceHealthCalculator::compute($rSources, $rPlain, $t0, $rNow, [1 => self::S1]);
		$this->assertGreaterThanOrEqual(60, $rBefore[0]['score']);

		// What golive saw meanwhile: the provider closes source 1 every 4 minutes with HTTP 407 (921, 1sn.ns1.name).
		$rEvents = $rPlain;
		for ($t = $t0 + 240; $t < $rNow - 60; $t += 480) {
			$rEvents[] = ['server_id' => 1, 'action' => 'SOURCE_SWITCH', 'source' => 'source 1 -> source 2 (HTTP 407)', 'date' => $t];
			$rEvents[] = ['server_id' => 1, 'action' => 'SOURCE_SWITCH', 'source' => 'source 2 -> source 1 (back to source 1, nobody watching)', 'date' => $t + 240];
		}
		$rAfter = SourceHealthCalculator::compute($rSources, GoliveSignals::translate($rEvents, $rSources), $t0, $rNow, [1 => self::S1]);
		$this->assertLessThan(20, $rAfter[0]['score']);
		$this->assertGreaterThan(0, $rAfter[1]['uptime_sec']);                              // source 2's time on air is its own now
		$this->assertLessThan($rBefore[0]['uptime_sec'], $rAfter[0]['uptime_sec']);

		// Bursts: a few seconds of data, then nothing, over and over.
		$rErrors = [];
		for ($i = 0; $i < 4; $i++) {
			$rErrors[] = ['server_id' => 1, 'date' => $t0 + 600 + $i * 600, 'error' => '[golive] source back after 2 s of held picture; it sends in bursts: the next hold waits 16s'];
		}
		$rBursty = SourceHealthCalculator::compute($rSources, GoliveSignals::translate($rPlain, $rSources, $rErrors), $t0, $rNow, [1 => self::S1]);
		$this->assertSame(4, $rBursty[0]['bursts']);
		$this->assertSame(GoliveSignals::BURST_CAP, $rBursty[0]['score']);
		$this->assertSame($rBefore[0]['score'] > GoliveSignals::BURST_CAP ? 'capped' : 'low', isset($rBursty[0]['score_before_cap']) ? 'capped' : 'low');
	}

	public function testAnOpenGoliveLoopKeepsTheSourceOut(): void {
		$rDb = new TestDb();
		foreach (['streams', 'streams_servers', 'streams_logs', 'streams_errors', 'settings', 'lines', 'lines_activity', 'lines_live'] as $rTable) {
			$rDb->exec(InstallSchema::table($rTable));
		}
		foreach (array_filter(array_map('trim', explode(';', (string) file_get_contents(glob(dirname(__DIR__, 2) . '/src/Modules/source-health_*')[0] . '/database.sql')))) as $rStatement) {
			$rDb->exec($rStatement);
		}
		DatabaseFactory::set($rDb);
		try {
			$this->assertSame([], GoliveSignals::openLoops());                                 // golive not installed: nothing
			$rDb->exec("CREATE TABLE `golive_loops` (`stream_id` int NOT NULL, `server_id` int NOT NULL DEFAULT 0, `since` int NOT NULL, `source` varchar(32) NOT NULL DEFAULT '', `msg` varchar(190) NOT NULL DEFAULT '', `switched_to` varchar(32) NOT NULL DEFAULT '', `ended` int NOT NULL DEFAULT 0, `seen` int NOT NULL DEFAULT 0, PRIMARY KEY (`stream_id`, `server_id`, `since`))");
			$rNow = time();
			$rDb->query("INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `stream_source`) VALUES (3210, 1, 'RTSH Sport', ?)", json_encode([self::S1, self::S2, self::S3]));
			$rDb->query("INSERT INTO `golive_loops` (`stream_id`, `server_id`, `since`, `source`, `msg`) VALUES (3210, 1, ?, 'source 1', 'same pictures again'), (3210, 1, ?, 'source 2', 'old one')", $rNow - 600, $rNow - 9000);
			$rDb->query("UPDATE `golive_loops` SET `ended` = ? WHERE `source` = 'source 2'", $rNow - 8000);

			$rLoops = GoliveSignals::openLoops();
			$this->assertSame([SourceProber::key(self::S1)], array_keys($rLoops[3210]));        // the ended one is not
			$this->assertSame('loop', $rLoops[3210][SourceProber::key(self::S1)]['kind']);
			$this->assertArrayHasKey(3210, GoliveSignals::loops());

			AutoRank::run($rNow);
			$rRows = SourceScores::forStream(3210);
			$this->assertSame(['loop', 1, 'a loop'], [$rRows[0]['status'], (int) $rRows[0]['excluded'], $rRows[0]['excluded_why']]);
			$this->assertSame(0, (int) $rRows[1]['excluded']);
		} finally {
			DatabaseFactory::reset();
		}
	}
}
