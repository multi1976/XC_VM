<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Module\SourceHealth\AutoProbe;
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
		foreach (['SourceFingerprint', 'GoliveSignals', 'GoliveLines', 'LoopGuard', 'SourceScores', 'SourceSnapshot', 'StreamAliases', 'SourceHealthCalculator', 'SourceHealthRepository', 'SourceProber', 'SourceHealthTab', 'ProviderAccount', 'ProviderImport', 'SourceAudit', 'SourceActions', 'SourceFinder', 'StreamHealth', 'SourceAuditPage', 'AutoRank', 'AutoProbe', 'SourceHealthCron'] as $rClass) {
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
			['server_id' => 1, 'date' => 300, 'error' => '[golive] no data from the source for 8s: holding the last picture'],
			['server_id' => 1, 'date' => 305, 'error' => '[golive] source back after 7 s of held picture'],                    // 15 s without pictures: small
			['server_id' => 1, 'date' => 310, 'error' => '[golive] source back after 3 s of held picture; it sends in bursts: the next hold waits 16s'],
			['server_id' => 1, 'date' => 320, 'error' => '[golive] reconnect failed: source answered HTTP 407; retrying'],
			['server_id' => 1, 'date' => 330, 'error' => '[golive] reconnected after 1.2 s (attempt 1)'],   // handled without a trace: not counted
			['server_id' => 1, 'date' => 340, 'error' => 'ffmpeg: something else'],
			['server_id' => 1, 'date' => 350, 'error' => '[golive] no data from the source for 2s: holding the last picture'],  // golive 0.8.0
			['server_id' => 1, 'date' => 355, 'error' => '[golive] source back after 1 s of held picture'],                    // 3 s: the buffer's
			['server_id' => 1, 'date' => 360, 'error' => '[golive] source back after 40 s of held picture'],                   // 8 + 40 s: an outage
		]);
		$this->assertSame([
			[100, 'STREAM_START', self::S1], [200, GoliveSignals::FAILED, self::S1], [200, 'STREAM_START', self::S2],
			[305, GoliveSignals::HOLD, ''], [310, GoliveSignals::BURST, ''], [320, GoliveSignals::ISSUE, ''], [360, GoliveSignals::OUTAGE, ''],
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

	public function testHeldPicturesCountByHowLongThePictureWasMissing(): void {
		$t0 = 1_000_000 - 1_000_000 % 3600;
		$rNow = $t0 + 22 * 3600;
		$rSources = [self::S1, self::S2];
		$rPlain = [['server_id' => 1, 'action' => 'STREAM_START', 'source' => self::S2, 'date' => $t0]];
		$rClean = SourceHealthCalculator::compute($rSources, GoliveSignals::translate($rPlain, $rSources), $t0, $rNow, [1 => self::S2]);

		// 8286, 17 December: golive 0.8.0 held after 2 s, hundreds of times, the player never noticed.
		$rErrors = [];
		for ($i = 0; $i < 771; $i++) {
			$t = $t0 + 60 + $i * 100;
			$rErrors[] = ['server_id' => 1, 'date' => $t, 'error' => '[golive] no data from the source for 2s: holding the last picture'];
			$rErrors[] = ['server_id' => 1, 'date' => $t + 1, 'error' => '[golive] source back after 1 s of held picture'];
		}
		$rShort = SourceHealthCalculator::compute($rSources, GoliveSignals::translate($rPlain, $rSources, $rErrors), $t0, $rNow, [1 => self::S2]);
		$this->assertSame($rClean[1]['score'], $rShort[1]['score']);
		$this->assertSame([0, 0], [$rShort[1]['quality_issues'], $rShort[1]['holds']]);

		// Ten holds of 15 s in one hour: one small issue. One hold of 5 minutes in that hour: an incident, and worse.
		$rMany = [];
		for ($i = 0; $i < 10; $i++) {
			$rMany[] = ['server_id' => 1, 'date' => $t0 + 7200 + $i * 300, 'error' => '[golive] no data from the source for 8s: holding the last picture'];
			$rMany[] = ['server_id' => 1, 'date' => $t0 + 7207 + $i * 300, 'error' => '[golive] source back after 7 s of held picture'];
		}
		$rOne = [
			['server_id' => 1, 'date' => $t0 + 7200, 'error' => '[golive] no data from the source for 8s: holding the last picture'],
			['server_id' => 1, 'date' => $t0 + 7500, 'error' => '[golive] source back after 292 s of held picture'],
		];
		$rA = SourceHealthCalculator::compute($rSources, GoliveSignals::translate($rPlain, $rSources, $rMany), $t0, $rNow, [1 => self::S2])[1];
		$rB = SourceHealthCalculator::compute($rSources, GoliveSignals::translate($rPlain, $rSources, $rOne), $t0, $rNow, [1 => self::S2])[1];
		$this->assertSame([10, 150, 1, 0], [$rA['holds'], $rA['held_sec'], $rA['quality_issues'], $rA['incidents']]);
		$this->assertSame([1, 300, 0, 1], [$rB['holds'], $rB['held_sec'], $rB['quality_issues'], $rB['incidents']]);
		$this->assertGreaterThanOrEqual($rB['score'], $rA['score']);
		$this->assertLessThan($rClean[1]['score'], $rA['score']);
		$this->assertSame($rClean[1]['uptime_sec'], $rB['uptime_sec']);                     // golive held it: the run went on

		// The same small holds every hour of the day: still above one 5-minute outage every hour.
		$rDaily = $rHourly = [];
		for ($h = 0; $h < 22; $h++) {
			foreach ([0, 600, 1200] as $o) {
				$rDaily[] = ['server_id' => 1, 'date' => $t0 + $h * 3600 + $o + 60, 'error' => '[golive] source back after 10 s of held picture'];
			}
			$rHourly[] = ['server_id' => 1, 'date' => $t0 + $h * 3600 + 60, 'error' => '[golive] source back after 292 s of held picture'];
		}
		$rC = SourceHealthCalculator::compute($rSources, GoliveSignals::translate($rPlain, $rSources, $rDaily), $t0, $rNow, [1 => self::S2])[1];
		$rD = SourceHealthCalculator::compute($rSources, GoliveSignals::translate($rPlain, $rSources, $rHourly), $t0, $rNow, [1 => self::S2])[1];
		$this->assertSame(22, $rC['quality_issues']);
		$this->assertGreaterThan($rD['score'], $rC['score']);
	}

	public function testTheBackupsOfAGoliveChannelAreProbedForTheirProfile(): void {
		[$g1, $g2, $g3] = ['golive://a.example/live/u1/p1/921.ts', 'golive://b.example/live/u2/p2/921.ts', 'http://c.example/live/u3/p3/921.ts'];   // three accounts
		$rDb = new TestDb();
		foreach (['streams', 'streams_servers', 'streams_logs', 'streams_errors', 'settings', 'lines', 'lines_activity', 'lines_live'] as $rTable) {
			$rDb->exec(InstallSchema::table($rTable));
		}
		foreach (array_filter(array_map('trim', explode(';', (string) file_get_contents(glob(dirname(__DIR__, 2) . '/src/Modules/source-health_*')[0] . '/database.sql')))) as $rStatement) {
			$rDb->exec($rStatement);
		}
		DatabaseFactory::set($rDb);
		try {
			$rNow = time();
			$rDb->query("INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `stream_source`) VALUES (921, 1, 'golive', ?), (5, 1, 'plain', ?)",
				json_encode([$g1, $g2, $g3]), json_encode(['http://p.example/1.ts', 'http://q.example/2.ts']));
			// Source 3 already has a profile from a probe; the plain stream was not on air this week.
			$rDb->query("INSERT INTO `source_health_probes` (`stream_id`, `source_hash`, `checked_at`, `kind`, `ok`, `label`) VALUES (921, ?, ?, 'probe', 1, 'h264 1280x720 25p · aac 48k 2ch')", SourceProber::key($g3), $rNow - 3600);
			$rCandidates = (new \ReflectionMethod(AutoProbe::class, 'candidates'))->invoke(null, $rNow);
			$this->assertSame([[921, $g1, 'golive'], [921, $g2, 'golive']], array_map(static fn (array $c): array => [$c['stream_id'], $c['source'], $c['why']], $rCandidates));
			$this->assertTrue(AutoProbe::isGolive([$g3, $g2]));
			$this->assertFalse(AutoProbe::isGolive([$g3]));

			// Never the source on air; a golive one before an ordinary profile probe; tried again after GOLIVE_EVERY_SEC.
			$rPlan = AutoProbe::plan(array_merge([['stream_id' => 7, 'source' => 'http://r.example/3.ts', 'why' => 'profile', 'every' => AutoProbe::PROFILE_EVERY_SEC, 'last' => 0]], $rCandidates), [$g1], [], [], $rNow, 1);
			$this->assertSame([$g2], array_column($rPlan, 'source'));
			$rLater = [['stream_id' => 921, 'source' => $g2, 'why' => 'golive', 'every' => AutoProbe::GOLIVE_EVERY_SEC, 'last' => $rNow - 3600]];
			$this->assertSame([], AutoProbe::plan($rLater, [], [], [], $rNow));
		} finally {
			DatabaseFactory::reset();
		}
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
