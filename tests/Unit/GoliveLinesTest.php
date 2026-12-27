<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Module\SourceHealth\GoliveLines;
use XcVm\Module\SourceHealth\GoliveSignals;
use XcVm\Module\SourceHealth\SourceHealthRepository;
use XcVm\Module\SourceHealth\SourceHealthTab;
use XcVm\Tests\Support\InstallSchema;

/** golive's lines kept apart from the streams' errors (Source Health 0.13.0), and the report loaded on demand. */
final class GoliveLinesTest extends TestCase {
	private const NOW = 1_798_000_000;
	private TestDb $rDb;

	protected function setUp(): void {
		$rDir = glob(dirname(__DIR__, 2) . '/src/Modules/source-health_*')[0] ?? '';
		if ($rDir === '') {
			self::markTestSkipped('The source-health module is not installed in this tree.');
		}
		foreach (['GoliveLines', 'GoliveSignals', 'SourceHealthRepository', 'SourceHealthTab'] as $rClass) {
			require_once $rDir . '/' . $rClass . '.php';
		}
		$this->rDb = new TestDb();
		$this->rDb->exec(InstallSchema::table('streams_errors'));
		$this->rDb->exec((string) file_get_contents($rDir . '/database.sql'));
		DatabaseFactory::set($this->rDb);
	}

	protected function tearDown(): void {
		DatabaseFactory::reset();
	}

	private function line(string $rText, int $rAgo, int $rStream = 7, ?int $rID = null): void {
		$this->rDb->query('INSERT INTO `streams_errors` (`id`, `stream_id`, `server_id`, `date`, `error`) VALUES (?, ?, 1, ?, ?)', $rID, $rStream, self::NOW - $rAgo, $rText);
	}

	/** @return list<string> */
	private function texts(int $rStream = 7): array {
		return array_map(static fn (array $r): string => SourceHealthRepository::raw((string) $r['error']), GoliveSignals::errors($rStream, self::NOW - 7 * 86400));
	}

	public function testReadsTheSameBeforeAndAfterTheLinesAreKeptApart(): void {
		$this->line('[golive] old', 9 * 86400);
		$this->line('[golive] a <b>', 500);
		$this->line('[mpegts @ 0x1] AAC bitstream not in ADTS format', 400);
		$this->line('[golive] other stream', 350, 8);
		$this->line('[golive] c', 300);
		$rBefore = $this->texts();
		$this->assertSame(['[golive] a <b>', '[golive] c'], $rBefore, 'searched the old way until the first pass is done');

		GoliveLines::sync(self::NOW);

		$this->assertSame($rBefore, $this->texts());
		$this->assertSame(['[golive] other stream'], $this->texts(8));
		$this->line('[golive] d', 10);
		$this->assertSame(['[golive] a <b>', '[golive] c', '[golive] d'], $this->texts(), 'a line newer than the last run is not missed');
		GoliveLines::sync(self::NOW);
		GoliveLines::sync(self::NOW);
		$this->assertSame(['[golive] a <b>', '[golive] c', '[golive] d'], $this->texts(), 'nor counted twice');
	}

	public function testAFirstPassOverABigLogGoesOnInTheNextRuns(): void {
		for ($i = 0; $i < 30; $i++) {
			$this->line($i % 10 === 0 ? '[golive] ' . $i : 'noise', 1000 - $i);
		}
		$rRuns = 0;
		do {
			GoliveLines::sync(self::NOW, 0.0, 1);
			$this->assertSame(['[golive] 0', '[golive] 10', '[golive] 20'], $this->texts(), 'complete at every step');
			$rRuns++;
			// each run reads the overlap again: move it out of the way, as a table bigger than it would
			$rSeen = (int) SourceHealthRepository::setting('golive_lines_seen');
			SourceHealthRepository::setSetting('golive_lines_seen', (string) ($rSeen + GoliveLines::OVERLAP));
			if ($rSeen + GoliveLines::OVERLAP > 30) {
				$this->rDb->query('ALTER TABLE `streams_errors` AUTO_INCREMENT = ' . ($rSeen + GoliveLines::OVERLAP + 1));
				$this->line('noise', 1, 9, $rSeen + GoliveLines::OVERLAP);
			}
		} while (SourceHealthRepository::setting('golive_lines_ready') !== '1' && $rRuns < 60);
		$this->assertGreaterThan(1, $rRuns);
	}

	public function testALogThatWasEmptiedIsReadFromItsStart(): void {
		for ($i = 1; $i <= 5; $i++) {
			$this->line('[golive] before ' . $i, 100, 7, 5000 + $i);
		}
		GoliveLines::sync(self::NOW);
		$this->rDb->exec('TRUNCATE `streams_errors`');
		$this->line('[golive] after', 5);
		GoliveLines::sync(self::NOW);
		$this->assertContains('[golive] after', $this->texts());
		$this->assertCount(6, $this->texts());
	}

	public function testALineWrittenLateUnderALowerIdIsStillFound(): void {
		$this->line('[golive] a', 100, 7, 10);
		$this->line('noise', 90, 7, 12);
		GoliveLines::sync(self::NOW);
		$this->line('[golive] late', 90, 7, 11);
		GoliveLines::sync(self::NOW);
		$this->assertSame(['[golive] a', '[golive] late'], $this->texts());
	}

	public function testTheEditPageCarriesNoReportUntilTheTabIsOpened(): void {
		$rHtml = SourceHealthTab::placeholder(['id' => 7, 'stream_source' => '["http://a.test/1.ts"]'], 'edit');
		$this->assertStringContainsString('source_health_tab', $rHtml);
		$this->assertStringContainsString('#tab-module-source-health', $rHtml);
		$this->assertStringNotContainsString('Incident timeline', $rHtml);
		$this->assertStringContainsString('once the stream has been saved', SourceHealthTab::placeholder(null, 'add'));
	}
}
