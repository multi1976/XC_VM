<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Module\SourceHealth\AutoRank;
use XcVm\Module\SourceHealth\SourceAuditPage;
use XcVm\Module\SourceHealth\SourceHealthRepository;
use XcVm\Module\SourceHealth\SourceProber;
use XcVm\Module\SourceHealth\SourceScores;
use XcVm\Tests\Support\InstallSchema;

/**
 * What golive reads (source_health_scores) and the account peaks Overview
 * reads (source_health_accounts.peak_active / peak_at): the requests of
 * 9 December 2026.
 */
final class SourceScoresTest extends TestCase {
	private const A = 'http://a.example/live/u/p/1.ts';
	private const B = 'http://b.example/live/u/p/2.ts';
	private const C = 'golive://c.example/live/u/p/3.ts';

	public static function setUpBeforeClass(): void {
		$rDir = glob(dirname(__DIR__, 2) . '/src/Modules/source-health_*')[0] ?? null;
		if ($rDir === null) {
			self::markTestSkipped('The source-health module is not installed in this tree.');
		}
		foreach (['SourceFingerprint', 'GoliveSignals', 'GoliveLines', 'LoopGuard', 'SourceSnapshot', 'SourceScores', 'StreamAliases', 'SourceHealthCalculator', 'SourceHealthRepository', 'SourceProber', 'SourceHealthTab', 'ProviderAccount', 'ProviderImport', 'SourceAudit', 'SourceActions', 'SourceFinder', 'StreamHealth', 'SourceAuditPage', 'AutoRank', 'AutoProbe', 'SourceHealthCron'] as $rClass) {
			require_once $rDir . '/' . $rClass . '.php';
		}
	}

	public function testExclusionsHaveHysteresisAndNeverEmptyAStream(): void {
		$s = static fn (string $h, ?int $score, string $status = ''): array => ['hash' => $h, 'score' => $score, 'status' => $status];
		// Under 20, down, dead or a loop: out. 20 and up, or no score yet: in.
		$this->assertSame(['b' => 'score 12 under 20', 'c' => 'down by Source Audit', 'e' => 'a loop'],
			SourceScores::exclusions([$s('a', 55), $s('b', 12), $s('c', 70, 'down'), $s('d', null), $s('e', 80, 'loop'), $s('f', 20)], [], 20, 30));
		// Once out, back only above 30.
		$this->assertSame(['b' => 'not back above 30 yet (score 25)'], SourceScores::exclusions([$s('a', 55), $s('b', 25), $s('c', 60)], ['b' => true], 20, 30));
		$this->assertSame([], SourceScores::exclusions([$s('a', 55), $s('b', 31), $s('c', 60)], ['b' => true], 20, 30));
		$this->assertSame(['b' => 'not back above 30 yet'], SourceScores::exclusions([$s('a', 55), $s('b', null), $s('c', 60)], ['b' => true], 20, 30));
		// Two sources: none out. Nothing left: none out.
		$this->assertSame([], SourceScores::exclusions([$s('a', 55), $s('b', 3)], [], 20, 30));
		$this->assertSame([], SourceScores::exclusions([$s('a', 5), $s('b', 3), $s('c', 1, 'dead')], [], 20, 30));

		$this->assertSame(['video_codec' => 'h264', 'width' => 1920, 'height' => 1080, 'audio_codec' => 'aac'], SourceScores::group('h264 1920x1080 25p · aac 48k 2ch'));
		$this->assertSame(['video_codec' => 'hevc', 'width' => 3840, 'height' => 2160, 'audio_codec' => ''], SourceScores::group('hevc 3840x2160 50p'));
		$this->assertSame(['video_codec' => '', 'width' => 0, 'height' => 0, 'audio_codec' => 'mp2'], SourceScores::group('mp2 48k 2ch'));
		$this->assertSame(['video_codec' => '', 'width' => 0, 'height' => 0, 'audio_codec' => ''], SourceScores::group(''));

		$this->assertNotNull(SourceScores::refuseThresholds(30, 20));
		$this->assertNotNull(SourceScores::refuseThresholds(-1, 20));
		$this->assertNull(SourceScores::refuseThresholds(20, 20));
	}

	public function testAutoRankWritesWhatGoliveReadsAndAccountsKeepTheirPeak(): void {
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
			$rDb->query("INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `stream_source`) VALUES (1, 1, 'Klan HD', ?), (2, 1, 'Two Sources', ?)",
				json_encode([self::A, self::B, self::C]), json_encode([self::A, self::B]));
			SourceHealthRepository::saveAudit(SourceProber::key(self::B), 'b.example', ['status' => 'down', 'kind' => null, 'reason' => 'http 503', 'fails' => 3, 'first_fail' => $rNow - 3600, 'last_ok' => 0], null, $rNow);
			$rDb->query("INSERT INTO `source_health_probes` (`stream_id`, `source_hash`, `checked_at`, `kind`, `ok`, `label`) VALUES (1, ?, ?, 'probe', 1, 'h264 1280x720 25p · mp2 48k 2ch')", SourceProber::key(self::C), $rNow - 600);
			AutoRank::run($rNow);

			$rRows = SourceScores::forStream(1);
			$this->assertSame([SourceProber::key(self::A), SourceProber::key(self::B), SourceProber::key(self::C)], array_column($rRows, 'source_hash'));
			$this->assertSame(md5('http://c.example/live/u/p/3.ts'), $rRows[2]['source_hash']);                     // the golive source under its http key
			$this->assertSame([0, 1, 0], array_map('intval', array_column($rRows, 'excluded')));
			$this->assertSame('down by Source Audit', $rRows[1]['excluded_why']);
			$this->assertSame('down', $rRows[1]['status']);
			$this->assertSame(['h264', 1280, 720, 'mp2'], [$rRows[2]['video_codec'], (int) $rRows[2]['width'], (int) $rRows[2]['height'], $rRows[2]['audio_codec']]);
			$rSince = (int) $rRows[1]['excluded_since'];
			$this->assertGreaterThan(0, $rSince);
			// Two sources: nothing kept out, even a down one.
			$this->assertSame([0, 0], array_map('intval', array_column(SourceScores::forStream(2), 'excluded')));

			// Next evaluation: still out, same "since". A source taken off the stream is forgotten.
			$rDb->query('UPDATE `streams` SET `stream_source` = ? WHERE `id` = 1', json_encode([self::A, self::B, self::C, 'http://d.example/live/u/p/4.ts']));
			AutoRank::run($rNow + AutoRank::EVAL_EVERY_SEC);
			$rRows = SourceScores::forStream(1);
			$this->assertCount(4, $rRows);
			$this->assertSame($rSince, (int) $rRows[1]['excluded_since']);
			$rDb->query('UPDATE `streams` SET `stream_source` = ? WHERE `id` = 1', json_encode([self::A, self::C, 'http://d.example/live/u/p/4.ts']));
			AutoRank::run($rNow + 2 * AutoRank::EVAL_EVERY_SEC);
			$this->assertNotContains(SourceProber::key(self::B), array_column(SourceScores::forStream(1), 'source_hash'));

			// The page shows the box and the thresholds can be set.
			SourceScores::setThresholds(15, 35);
			$this->assertSame(['below' => 15, 'above' => 35], SourceScores::thresholds());
			$rPage = SourceAuditPage::render(['view' => 'rank'], $rNow);
			$this->assertStringContainsString('Scores for golive', $rPage);
			$this->assertStringContainsString('id="sa-below" value="15"', $rPage);

			// Account peaks over the last day.
			$rInfo = static fn (int $rActive): array => ['api' => true, 'auth' => true, 'status' => 'Active', 'max' => 4, 'active' => $rActive, 'exp' => null];
			SourceHealthRepository::saveAccount('acc1', 'a.example', $rInfo(3), $rNow - 200000);   // older than two days: not the peak, pruned
			SourceHealthRepository::saveAccount('acc1', 'a.example', $rInfo(4), $rNow - 7200);
			SourceHealthRepository::saveAccount('acc1', 'a.example', $rInfo(1), $rNow);
			$rAcct = SourceHealthRepository::accounts()['acc1'];
			$this->assertSame([1, 4, $rNow - 7200], [$rAcct['active'], $rAcct['peak'], $rAcct['peak_at']]);
			$this->assertSame(4, (int) $rDb->fetchValue("SELECT `peak_active` FROM `source_health_accounts` WHERE `account_hash` = 'acc1'"));
			SourceHealthRepository::pruneAccounts($rNow);
			$this->assertSame(2, (int) $rDb->fetchValue("SELECT COUNT(*) FROM `source_health_account_samples` WHERE `account_hash` = 'acc1'"));

			SourceHealthRepository::deleteForStreams([1]);
			$this->assertSame([], SourceScores::forStream(1));
		} finally {
			DatabaseFactory::reset();
		}
	}
}
