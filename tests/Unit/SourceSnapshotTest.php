<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Module\SourceHealth\SourceAuditPage;
use XcVm\Module\SourceHealth\SourceHealthRepository;
use XcVm\Module\SourceHealth\SourceHealthTab;
use XcVm\Module\SourceHealth\SourceSnapshot;
use XcVm\Tests\Support\InstallSchema;

/**
 * Pictures of sources: what may be opened, the stream's own picture from its
 * segments, three at a time, a day kept, and the buttons on the pages.
 */
final class SourceSnapshotTest extends TestCase {
	private const A = 'http://a.example/live/u/p/1.ts';
	private const B = 'http://b.example/live/v/q/2.ts';
	private string $rTmp = '';
	/** @var list<list<string>> */
	private array $rCalls = [];

	public static function setUpBeforeClass(): void {
		$rDir = glob(dirname(__DIR__, 2) . '/src/Modules/source-health_*')[0] ?? null;
		if ($rDir === null) {
			self::markTestSkipped('The source-health module is not installed in this tree.');
		}
		foreach (['SourceFingerprint', 'GoliveSignals', 'GoliveLines', 'LoopGuard', 'SourceScores', 'SourceHealthCalculator', 'SourceHealthRepository', 'SourceProber', 'SourceHealthTab', 'ProviderAccount', 'ProviderImport', 'SourceAudit', 'SourceActions', 'SourceFinder', 'StreamHealth', 'StreamAliases', 'SourceSnapshot', 'SourceAuditPage', 'AutoRank', 'AutoProbe', 'SourceHealthCron'] as $rClass) {
			require_once $rDir . '/' . $rClass . '.php';
		}
	}

	protected function setUp(): void {
		$this->rTmp = sys_get_temp_dir() . '/sa-snap-' . bin2hex(random_bytes(4)) . '/';
		mkdir($this->rTmp . 'streams', 0777, true);
		SourceSnapshot::$rDir = $this->rTmp . 'snaps/';
		$this->rCalls = [];
		SourceSnapshot::$rRunner = function (array $rArgv, string $rOut): int {
			$this->rCalls[] = $rArgv;
			file_put_contents($rOut, "\xFF\xD8jpeg");
			return 0;
		};
	}

	protected function tearDown(): void {
		SourceSnapshot::$rRunner = null;
		SourceSnapshot::$rDir = null;
		exec('rm -rf ' . escapeshellarg($this->rTmp));
	}

	public function testPicturesAreTakenOnlyWhereTheyHarmNothing(): void {
		$rDb = new TestDb();
		foreach (['streams', 'streams_servers', 'streams_logs', 'streams_errors', 'settings', 'providers', 'providers_streams', 'lines', 'lines_activity', 'lines_live'] as $rTable) {
			$rDb->exec(InstallSchema::table($rTable));
		}
		foreach (array_filter(array_map('trim', explode(';', (string) file_get_contents(glob(dirname(__DIR__, 2) . '/src/Modules/source-health_*')[0] . '/database.sql')))) as $rStatement) {
			$rDb->exec($rStatement);
		}
		DatabaseFactory::set($rDb);
		try {
			$rNow = time();
			$rDb->query("INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `stream_source`) VALUES (1, 1, 'Klan HD', ?)", json_encode([self::A, self::B]));

			// A backup: one frame, 960 px wide (shown small, enlarged on a click), under the stream's own fetch options.
			$r = SourceSnapshot::take(self::B, 1, 'ffmpeg', $rNow);
			$this->assertTrue($r['ok']);
			$this->assertSame(md5(self::B), $r['key']);
			$this->assertNotNull(SourceSnapshot::file($r['key'], $rNow));
			$rArgv = implode(' ', $this->rCalls[0]);
			$this->assertStringContainsString('-frames:v 1', $rArgv);
			$this->assertStringContainsString('scale=960:-2', $rArgv);
			$this->assertSame(self::B, SourceSnapshot::sourceOf(1, md5(self::B)));
			$this->assertNull(SourceSnapshot::sourceOf(1, md5('http://elsewhere/x')));   // only the stream's own sources

			// Not opened: dead by Source Audit, not http.
			SourceHealthRepository::saveAudit(md5(self::A), 'a.example', ['status' => 'dead', 'kind' => null, 'reason' => 'http 404', 'fails' => 3, 'first_fail' => $rNow - 3600, 'last_ok' => 0], null, $rNow);
			$this->assertSame('Source Audit found it dead', SourceSnapshot::take(self::A, 1, 'ffmpeg', $rNow)['why']);
			$this->assertSame('only http(s) sources', SourceSnapshot::take('udp://239.0.0.1:1234', 1, 'ffmpeg', $rNow)['why']);
			$this->assertCount(1, $this->rCalls);

			// A provider's channel only when the provider lists it.
			$rDb->query("INSERT INTO `providers` (`id`, `name`, `ip`, `port`, `username`, `password`, `enabled`, `status`, `legacy`, `data`) VALUES (4, 'P', 'p.example', 80, 'u', 'x', 1, 1, 1, '{}')");
			$rDb->query("INSERT INTO `providers_streams` (`provider_id`, `stream_id`, `type`, `stream_display_name`) VALUES (4, 55, 'live', 'Klan HD')");
			$this->assertSame('http://p.example:80/live/u/x/55.ts', SourceSnapshot::channelOf(4, 55));
			$this->assertNull(SourceSnapshot::channelOf(4, 56));

			// The stream's own picture comes from its playlist on disk, and is reused for a minute.
			$this->assertSame('the stream is not on air on this server', SourceSnapshot::live(1, 'ffmpeg', $rNow, $this->rTmp . 'streams/')['why']);
			file_put_contents($this->rTmp . 'streams/1_.m3u8', "#EXTM3U\n");
			$this->assertTrue(SourceSnapshot::live(1, 'ffmpeg', $rNow, $this->rTmp . 'streams/')['ok']);
			$this->assertStringContainsString($this->rTmp . 'streams/1_.m3u8', implode(' ', end($this->rCalls)));
			$n = count($this->rCalls);
			$this->assertTrue(SourceSnapshot::live(1, 'ffmpeg', $rNow + 10, $this->rTmp . 'streams/')['ok']);
			$this->assertCount($n, $this->rCalls);

			// Three at a time.
			$rHeld = [];
			for ($i = 0; $i < SourceSnapshot::SLOTS; $i++) {
				$rHeld[$i] = fopen(SourceSnapshot::dir() . '.slot' . $i, 'c');
				flock($rHeld[$i], LOCK_EX);
			}
			$this->assertStringContainsString('being taken already', SourceSnapshot::take(self::B, 1, 'ffmpeg', $rNow)['why']);
			foreach ($rHeld as $rHandle) {
				flock($rHandle, LOCK_UN);
				fclose($rHandle);
			}

			// A failed picture leaves nothing; keys from the browser are checked.
			SourceSnapshot::$rRunner = static fn (array $a, string $o): int => 1;
			$this->assertStringContainsString('did not open', SourceSnapshot::take('http://c.example/x.ts', 1, 'ffmpeg', $rNow)['why']);
			$this->assertNull(SourceSnapshot::file(md5('http://c.example/x.ts'), $rNow));
			$this->assertNull(SourceSnapshot::file('../../etc/passwd', $rNow));

			// A day later they are gone.
			touch(SourceSnapshot::dir() . md5(self::B) . '.jpg', $rNow - SourceSnapshot::KEEP_SEC - 1);
			$this->assertNull(SourceSnapshot::file(md5(self::B), $rNow));
			$this->assertSame(1, SourceSnapshot::prune($rNow));

			// The buttons, with no URL in them.
			$rTab = SourceHealthTab::render(['id' => 1, 'stream_source' => json_encode([self::A, self::B]), 'stream_display_name' => 'Klan HD'], 'edit');
			$this->assertStringContainsString('data-hash="' . md5(self::B) . '"', $rTab);
			$this->assertStringContainsString('source_audit_snapshot', $rTab);
			$this->assertStringContainsString('sa-snap-zoom', $rTab);
			$this->assertStringNotContainsString('/live/v/q/', $rTab);
		} finally {
			DatabaseFactory::reset();
		}
	}
}
