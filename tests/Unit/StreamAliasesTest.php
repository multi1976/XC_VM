<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Module\SourceHealth\SourceAuditPage;
use XcVm\Module\SourceHealth\StreamAliases;
use XcVm\Tests\Support\InstallSchema;

/**
 * Old stream IDs pointed at new ones: the nginx rules, what may be pointed,
 * nginx refusing a change, the cron putting the include back after an update.
 */
final class StreamAliasesTest extends TestCase {
	private string $rDir = '';
	/** @var list<list<string>> */
	private array $rCalls = [];

	public static function setUpBeforeClass(): void {
		$rDir = glob(dirname(__DIR__, 2) . '/src/Modules/source-health_*')[0] ?? null;
		if ($rDir === null) {
			self::markTestSkipped('The source-health module is not installed in this tree.');
		}
		foreach (['SourceFingerprint', 'GoliveSignals', 'GoliveLines', 'LoopGuard', 'SourceScores', 'SourceSnapshot', 'SourceHealthCalculator', 'SourceHealthRepository', 'SourceProber', 'SourceHealthTab', 'ProviderAccount', 'ProviderImport', 'SourceAudit', 'SourceActions', 'SourceFinder', 'StreamHealth', 'StreamAliases', 'SourceAuditPage', 'AutoRank', 'AutoProbe', 'SourceHealthCron'] as $rClass) {
			require_once $rDir . '/' . $rClass . '.php';
		}
	}

	protected function setUp(): void {
		$this->rDir = sys_get_temp_dir() . '/sa-nginx-' . bin2hex(random_bytes(4)) . '/conf';
		mkdir($this->rDir, 0777, true);
		file_put_contents($this->rDir . '/custom.conf', '');
		$this->rCalls = [];
		StreamAliases::$rRunner = function (array $rArgv): array {
			$this->rCalls[] = $rArgv;
			return [0, ''];
		};
	}

	protected function tearDown(): void {
		StreamAliases::$rRunner = null;
		array_map('unlink', glob($this->rDir . '/*') ?: []);
		@rmdir($this->rDir);
		@rmdir(dirname($this->rDir));
	}

	public function testRulesTurnEveryFormOfTheOldIdIntoTheNew(): void {
		$rRules = StreamAliases::render([1234 => 5678]);
		preg_match('/rewrite "(.+)" (\S+);/', $rRules, $m);
		$rTurn = static fn (string $rUri): ?string => preg_match('#' . $m[1] . '#', $rUri, $g) === 1
			? str_replace(['$1', '$2', '$3', '$4'], [$g[1] ?? '', $g[2] ?? '', $g[3] ?? '', $g[4] ?? ''], $m[2]) : null;
		$this->assertSame('/live/user/pass/5678.ts', $rTurn('/live/user/pass/1234.ts'));
		$this->assertSame('/live/user/pass/5678.m3u8', $rTurn('/live/user/pass/1234.m3u8'));
		$this->assertSame('/live/user/pass/5678', $rTurn('/live/user/pass/1234'));
		$this->assertSame('/user/pass/5678.ts', $rTurn('/user/pass/1234.ts'));
		$this->assertNull($rTurn('/live/user/pass/12345.ts'));                                  // another ID
		$this->assertNull($rTurn('/series/user/pass/1234.mkv'));                                // not a live path
		$this->assertNull($rTurn('/live/user/pass/1234.ts/extra'));

		$rStreams = [5678 => ['id' => 5678, 'type' => 1, 'name' => 'Klan'], 77 => ['id' => 77, 'type' => 2, 'name' => 'A Movie'], 1234 => ['id' => 1234, 'type' => 1, 'name' => 'Old']];
		$this->assertStringContainsString('still exists', (string) StreamAliases::refuse(1234, 5678, $rStreams, []));
		$this->assertNull(StreamAliases::refuse(999, 5678, $rStreams, []));
		$this->assertStringContainsString('no stream #', (string) StreamAliases::refuse(999, 4444, $rStreams, []));
		$this->assertStringContainsString('not a live channel', (string) StreamAliases::refuse(999, 77, $rStreams, []));
		$this->assertStringContainsString('itself an old ID', (string) StreamAliases::refuse(999, 5678, $rStreams, [5678 => 1]));
	}

	public function testPointingWritesChecksAndReloadsAndTheCronPutsTheIncludeBack(): void {
		$rDb = new TestDb();
		foreach (['streams', 'lines', 'lines_logs'] as $rTable) {
			$rDb->exec(InstallSchema::table($rTable));
		}
		foreach (array_filter(array_map('trim', explode(';', (string) file_get_contents(glob(dirname(__DIR__, 2) . '/src/Modules/source-health_*')[0] . '/database.sql')))) as $rStatement) {
			$rDb->exec($rStatement);
		}
		DatabaseFactory::set($rDb);
		try {
			$rNow = time();
			$rDb->query("INSERT INTO `streams` (`id`, `type`, `stream_display_name`) VALUES (5678, 1, 'Klan HD'), (900, 1, 'Other')");
			$rDb->query("INSERT INTO `lines` (`id`, `username`, `password`) VALUES (3, 'oldpartner', 'x')");
			for ($i = 0; $i < 5; $i++) {
				$rDb->query("INSERT INTO `lines_logs` (`stream_id`, `user_id`, `client_status`, `ip`, `date`) VALUES (1234, 3, 'NOT_IN_BOUQUET', '1.2.3.4', ?)", $rNow - $i * 300);
			}
			$rDb->query("INSERT INTO `lines_logs` (`stream_id`, `user_id`, `client_status`, `ip`, `date`) VALUES (900, 3, 'NOT_IN_BOUQUET', '1.2.3.4', ?)", $rNow);   // exists: a bouquet matter

			$rOrphans = StreamAliases::orphanRequests($rNow);
			$this->assertSame([[1234, 5, 1, ['oldpartner']]], array_map(static fn (array $o): array => [$o['stream_id'], $o['requests'], $o['lines'], $o['names']], $rOrphans));
			$this->assertStringContainsString('#1234', SourceAuditPage::render(['view' => 'aliases'], $rNow));

			// Point it: the rules and the include are written, nginx is checked, then reloaded.
			$this->assertSame(['ok' => true, 'error' => ''], StreamAliases::add(1234, 5678, 1, $rNow, $this->rDir));
			$this->assertStringContainsString('/1234(', (string) file_get_contents($this->rDir . '/stream_aliases.conf'));
			$this->assertStringContainsString('include stream_aliases.conf;', (string) file_get_contents($this->rDir . '/custom.conf'));
			$this->assertSame(['-t', '-s'], array_map(static fn (array $a): string => $a[1], $this->rCalls));
			$rPage = SourceAuditPage::render(['view' => 'aliases'], $rNow);
			$this->assertStringContainsString('#5678 Klan HD', $rPage);
			$this->assertStringContainsString('Deleted IDs still asked for', $rPage);

			// Nothing changed: no reload.
			$this->rCalls = [];
			$this->assertFalse(StreamAliases::heal($this->rDir));
			$this->assertSame([], $this->rCalls);

			// A panel update empties custom.conf: the cron puts the include back.
			file_put_contents($this->rDir . '/custom.conf', '');
			$this->assertTrue(StreamAliases::heal($this->rDir));
			$this->assertStringContainsString('include stream_aliases.conf;', (string) file_get_contents($this->rDir . '/custom.conf'));

			// nginx refuses: the files and the table are as they were.
			$rRules = (string) file_get_contents($this->rDir . '/stream_aliases.conf');
			StreamAliases::$rRunner = static fn (array $a): array => $a[1] === '-t' ? [1, 'nginx: [emerg] something'] : [0, ''];
			$r = StreamAliases::add(4321, 900, 1, $rNow, $this->rDir);
			$this->assertFalse($r['ok']);
			$this->assertStringContainsString('nginx refused', $r['error']);
			$this->assertSame($rRules, (string) file_get_contents($this->rDir . '/stream_aliases.conf'));
			$this->assertSame([1234 => 5678], StreamAliases::all());

			// An existing stream's ID is never taken over.
			$this->assertStringContainsString('still exists', StreamAliases::add(900, 5678, 1, $rNow, $this->rDir)['error']);

			// Pointing the new ID elsewhere later keeps no chain.
			StreamAliases::$rRunner = static fn (array $a): array => [0, ''];
			$rDb->query('DELETE FROM `streams` WHERE `id` = 5678');
			$this->assertTrue(StreamAliases::add(5678, 900, 1, $rNow, $this->rDir)['ok']);
			$this->assertSame([1234 => 900, 5678 => 900], StreamAliases::all());

			$this->assertTrue(StreamAliases::remove(1234, $this->rDir)['ok']);
			$this->assertStringNotContainsString('/1234(', (string) file_get_contents($this->rDir . '/stream_aliases.conf'));
		} finally {
			DatabaseFactory::reset();
		}
	}
}
