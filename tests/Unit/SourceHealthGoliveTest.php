<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Module\SourceHealth\AutoProbe;
use XcVm\Module\SourceHealth\ProviderAccount;
use XcVm\Module\SourceHealth\SourceHealthRepository;
use XcVm\Module\SourceHealth\SourceProber;
use XcVm\Module\SourceHealth\SourceSnapshot;
use XcVm\Tests\Support\InstallSchema;

/**
 * golive:// and golives:// are the same source as http:// and https:// for
 * Source Health (the golive request of 2 December): one key, one account,
 * probed and pictured at the http(s) address.
 */
final class SourceHealthGoliveTest extends TestCase {
	private const HTTP = 'http://prov.example:80/live/u/p/4801.ts';
	private const GOLIVE = 'golive://prov.example:80/live/u/p/4801.ts';

	public static function setUpBeforeClass(): void {
		$rDir = glob(dirname(__DIR__, 2) . '/src/Modules/source-health_*')[0] ?? null;
		if ($rDir === null) {
			self::markTestSkipped('The source-health module is not installed in this tree.');
		}
		foreach (['SourceFingerprint', 'GoliveSignals', 'GoliveLines', 'LoopGuard', 'SourceScores', 'SourceSnapshot', 'SourceHealthCalculator', 'SourceHealthRepository', 'SourceProber', 'SourceHealthTab', 'ProviderAccount', 'ProviderImport', 'SourceAudit', 'SourceActions', 'SourceFinder', 'StreamHealth', 'SourceAuditPage', 'AutoRank', 'AutoProbe', 'SourceHealthCron'] as $rClass) {
			require_once $rDir . '/' . $rClass . '.php';
		}
	}

	public function testGoliveIsTheSameSourceAsHttp(): void {
		$this->assertSame(self::HTTP, SourceProber::normalize('  ' . self::GOLIVE . ' '));
		$this->assertSame('https://h.example/live/u/p/1.ts', SourceProber::normalize('GoLiveS://h.example/live/u/p/1.ts'));
		$this->assertSame('rtmp://h/x', SourceProber::normalize('rtmp://h/x'));
		$this->assertSame('udp://239.0.0.1:1234', SourceProber::normalize('udp://239.0.0.1:1234'));

		// One key: the history (profile, scores, time on air) carries over when the scheme changes.
		$this->assertSame(md5(self::HTTP), SourceProber::key(self::GOLIVE));
		$this->assertSame(SourceProber::key(self::HTTP), SourceProber::key(' ' . self::HTTP));

		// One account, one connection limit.
		$this->assertSame(SourceProber::accountKey(self::HTTP), SourceProber::accountKey(self::GOLIVE));
		$this->assertSame(SourceProber::accountKey('https://h.example:443/live/u/p/1.ts'), SourceProber::accountKey('golives://h.example/live/u/p/1.ts'));
		$this->assertSame(['u', 'p', 'prov.example'], [ProviderAccount::parse(self::GOLIVE)['user'], ProviderAccount::parse(self::GOLIVE)['pass'], ProviderAccount::parse(self::GOLIVE)['host']]);

		// Probed like any network source (it used to be skipped as "not a network source").
		$t = 1_000_000;
		$rPlan = AutoProbe::plan([['stream_id' => 4801, 'source' => self::GOLIVE, 'why' => 'backup', 'every' => 3600, 'last' => 0]], [], [], [], $t);
		$this->assertCount(1, $rPlan);
		// The account in use through http counts for golive too.
		$this->assertSame([], AutoProbe::plan([['stream_id' => 4801, 'source' => self::GOLIVE, 'why' => 'backup', 'every' => 3600, 'last' => 0]], ['http://prov.example:80/live/u/p/9.ts'], [], [], $t));
	}

	public function testPicturesOpenTheHttpAddress(): void {
		$rDb = new TestDb();
		foreach (['streams', 'streams_servers', 'streams_logs', 'streams_errors', 'settings', 'lines', 'lines_activity', 'lines_live'] as $rTable) {
			$rDb->exec(InstallSchema::table($rTable));
		}
		foreach (array_filter(array_map('trim', explode(';', (string) file_get_contents(glob(dirname(__DIR__, 2) . '/src/Modules/source-health_*')[0] . '/database.sql')))) as $rStatement) {
			$rDb->exec($rStatement);
		}
		DatabaseFactory::set($rDb);
		$rTmp = sys_get_temp_dir() . '/sh-golive-' . bin2hex(random_bytes(4)) . '/';
		SourceSnapshot::$rDir = $rTmp;
		$rArgv = [];
		SourceSnapshot::$rRunner = static function (array $a, string $rOut) use (&$rArgv): int {
			$rArgv = $a;
			file_put_contents($rOut, 'x');
			return 0;
		};
		try {
			$rDb->query("INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `stream_source`) VALUES (4801, 1, 'Klan', ?)", json_encode([self::GOLIVE]));
			$this->assertSame(self::GOLIVE, SourceSnapshot::sourceOf(4801, SourceProber::key(self::GOLIVE)));
			$r = SourceSnapshot::take(self::GOLIVE, 4801, 'ffmpeg', time());
			$this->assertTrue($r['ok']);
			$this->assertSame(md5(self::HTTP), $r['key']);
			$this->assertContains(self::HTTP, $rArgv);
			$this->assertNotContains(self::GOLIVE, $rArgv);
			// History kept under the raw golive md5 before 0.9.2 moves to the key; the key's own rows win.
			$rDb->query("INSERT INTO `source_health_probes` (`stream_id`, `source_hash`, `checked_at`, `kind`, `ok`) VALUES (4801, ?, 100, 'probe', 1), (4801, ?, 200, 'probe', 1)", md5(self::GOLIVE), md5(self::GOLIVE));
			$rDb->query("INSERT INTO `source_health_hosts` (`stream_id`, `source_hash`, `host`, `last_seen`) VALUES (4801, ?, 'edge.example', 1), (4801, ?, 'edge.example', 2)", md5(self::GOLIVE), md5(self::HTTP));
			$this->assertSame(1, SourceHealthRepository::rekey());
			$this->assertSame(2, (int) $rDb->fetchValue('SELECT COUNT(*) FROM `source_health_probes` WHERE `source_hash` = ?', md5(self::HTTP)));
			$this->assertSame(0, (int) $rDb->fetchValue('SELECT COUNT(*) FROM `source_health_hosts` WHERE `source_hash` = ?', md5(self::GOLIVE)));
			$this->assertSame(2, (int) $rDb->fetchValue('SELECT `last_seen` FROM `source_health_hosts` WHERE `source_hash` = ?', md5(self::HTTP)));
			SourceHealthRepository::rekey();
			$this->assertSame(2, (int) $rDb->fetchValue('SELECT COUNT(*) FROM `source_health_probes` WHERE `source_hash` = ?', md5(self::HTTP)));
			// A dead verdict saved under the http key holds for the golive source.
			SourceHealthRepository::saveAudit(md5(self::HTTP), 'prov.example', ['status' => 'dead', 'kind' => null, 'reason' => 'http 404', 'fails' => 3, 'first_fail' => time() - 60, 'last_ok' => 0], null, time());
			$this->assertSame('Source Audit found it dead', SourceSnapshot::take(self::GOLIVE, 4801, 'ffmpeg', time())['why']);
		} finally {
			SourceSnapshot::$rRunner = null;
			SourceSnapshot::$rDir = null;
			exec('rm -rf ' . escapeshellarg($rTmp));
			DatabaseFactory::reset();
		}
	}
}
