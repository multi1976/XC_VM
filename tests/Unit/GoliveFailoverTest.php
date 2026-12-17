<?php

namespace XcVm\Module\SourceHealth {
	// The real class when Source Health is in this tree, else a stand-in.
	$rReal = glob(dirname(__DIR__, 2) . '/src/Modules/source-health_*/SourceProber.php')[0] ?? null;
	if ($rReal !== null && !class_exists(SourceProber::class, false)) {
		require_once $rReal;
	}
	if (!class_exists(SourceProber::class, false)) {
		/** The two methods golive uses from Source Health, as 0.10.0 defines them. */
		final class SourceProber {
			public static function normalize(string $rSource): string {
				return (string) preg_replace('~^golive(s?)://~i', 'http$1://', trim($rSource));
			}

			public static function key(string $rSource): string {
				return md5(self::normalize($rSource));
			}

			public static function accountKey(string $rUrl): ?string {
				$p = parse_url(self::normalize($rUrl));
				$rPath = explode('/', trim((string) ($p['path'] ?? ''), '/'));
				return empty($p['host']) ? null : $p['host'] . ':' . ($p['port'] ?? 80) . '/' . ($rPath[1] ?? '') . '/' . ($rPath[2] ?? '');
			}
		}
	}
}

namespace {
	use PHPUnit\Framework\TestCase;
	use XcVm\Module\Golive\GoliveFailover;
	use XcVm\Module\SourceHealth\SourceProber;

	/**
	 * golive 0.5's list of sources to switch to: only what Source Health lets
	 * through, the same format first, the better score first, and nothing at
	 * all when the starting source's format is not known.
	 */
	final class GoliveFailoverTest extends \PHPUnit\Framework\TestCase {
		private const NOW = 1_800_000_000;

		public static function setUpBeforeClass(): void {
			require_once dirname(__DIR__, 2) . '/src/Modules/golive_09902/GoliveDriver.php';
			require_once dirname(__DIR__, 2) . '/src/Modules/golive_09902/GoliveFailover.php';
			require_once dirname(__DIR__, 2) . '/src/Modules/golive_09902/GoliveStatusCronJob.php';
			require_once dirname(__DIR__, 2) . '/src/Modules/golive_09902/GoliveLoops.php';
		}

		private static function row(int $rPos, ?int $rScore, string $rV = 'h264', int $rW = 1920, int $rH = 1080, string $rA = 'aac', int $rExcluded = 0): array {
			return ['position' => $rPos, 'score' => $rScore, 'excluded' => $rExcluded, 'video_codec' => $rV, 'width' => $rW, 'height' => $rH, 'audio_codec' => $rA];
		}

		/** @param list<array{0:string,1:array}> $rRows source => score row */
		private static function plan(string $rUrl, array $rRows, array $rAccounts = []): ?array {
			$rScores = [];
			foreach ($rRows as [$rSource, $rRow]) {
				if ($rRow !== null) {
					$rScores[SourceProber::key($rSource)] = $rRow;
				}
			}
			return GoliveFailover::plan($rUrl, array_column($rRows, 0), $rScores, $rAccounts, self::NOW);
		}

		public function testSameFormatFirstThenAnotherSizeAndNeverAnotherCodec(): void {
			$rOut = self::plan('golive://a.example/live/u/p/1.ts', [
				['golive://a.example/live/u/p/1.ts', self::row(0, 70)],
				['golive://b.example/live/u/p/1.ts', self::row(1, 40, 'h264', 1280, 720)],      // HD, same codecs
				['golive://c.example/live/u/p/1.ts', self::row(2, 90, 'h264', 1920, 1080, 'ac3')], // AC3: a restart
				['http://d.example/live/u/p/1.ts', self::row(3, 50)],                              // Full HD AAC
				['golive://e.example/live/u/p/1.ts', self::row(4, 80, 'hevc')],                    // HEVC: a restart
				['golive://f.example/live/u/p/1.ts', self::row(5, 95, 'h264', 1920, 1080, 'aac', 1)], // kept out
				['rtmp://g.example/live/1', self::row(6, 99)],                                    // not for golive
			]);

			$this->assertSame('source 1', $rOut['label']);
			$this->assertSame([['http://d.example/live/u/p/1.ts', 'source 4'], ['http://b.example/live/u/p/1.ts', 'source 2']], array_map(static fn (array $c): array => [$c['url'], $c['label']], $rOut['sources']));
		}

		public function testTheBetterScoreFirstButCloseScoresKeepThePanelsOrder(): void {
			$rOut = self::plan('golive://a.example/live/u/p/1.ts', [
				['golive://a.example/live/u/p/1.ts', self::row(0, 70)],
				['golive://b.example/live/u/p/1.ts', self::row(1, 60)],
				['golive://c.example/live/u/p/1.ts', self::row(2, 65)],   // within 10 of b: the panel's order
				['golive://d.example/live/u/p/1.ts', self::row(3, 90)],   // clearly better: first
				['golive://e.example/live/u/p/1.ts', self::row(4, null)], // not scored yet: after the scored ones
			]);
			$this->assertSame(['source 4', 'source 2', 'source 3', 'source 5'], array_column($rOut['sources'], 'label'));
		}

		public function testNoListWithoutAKnownFormatForTheStartingSource(): void {
			$this->assertNull(self::plan('golive://a.example/live/u/p/1.ts', [
				['golive://a.example/live/u/p/1.ts', self::row(0, 70, '')],
				['golive://b.example/live/u/p/1.ts', self::row(1, 60)],
			]), 'golive cannot tell which sources play on');
			$this->assertNull(self::plan('golive://a.example/live/u/p/1.ts', [
				['golive://a.example/live/u/p/1.ts', null],
				['golive://b.example/live/u/p/1.ts', self::row(1, 60)],
			]), 'no row for the starting source');
			$this->assertNull(self::plan('golive://a.example/live/u/p/1.ts', [
				['golive://a.example/live/u/p/1.ts', self::row(0, 70)],
				['golive://b.example/live/u/p/1.ts', self::row(1, 60, 'hevc')],
			]), 'nothing in a format that plays on');
		}

		public function testAFullAccountIsSkippedExceptForTheConnectionGoliveLetsGo(): void {
			$rAcct = static fn (string $rUrl, int $rActive, int $rMax, int $rAgo = 60): array => [md5((string) SourceProber::accountKey($rUrl)) => ['api' => 1, 'max_conn' => $rMax, 'active_cons' => $rActive, 'checked_at' => self::NOW - $rAgo]];
			$rRows = [
				['golive://a.example/live/u/p/1.ts', self::row(0, 70)],
				['golive://a.example/live/u/p/2.ts', self::row(1, 60)], // same account as the one golive leaves
				['golive://b.example/live/x/y/1.ts', self::row(2, 60)], // another account, full
			];
			$rAccounts = $rAcct('golive://a.example/live/u/p/1.ts', 1, 1) + $rAcct('golive://b.example/live/x/y/1.ts', 2, 2);
			$this->assertSame(['source 2'], array_column(self::plan('golive://a.example/live/u/p/1.ts', $rRows, $rAccounts)['sources'], 'label'));

			$rStale = $rAcct('golive://a.example/live/u/p/1.ts', 1, 1) + $rAcct('golive://b.example/live/x/y/1.ts', 2, 2, 7200);
			$this->assertSame(['source 2', 'source 3'], array_column(self::plan('golive://a.example/live/u/p/1.ts', $rRows, $rStale)['sources'], 'label'), 'an old answer says nothing about now');
		}

		public function testASwitchIsLoggedOnceAndThePanelShowsTheSourceTheEnginePlays(): void {
			defined('SERVER_ID') || define('SERVER_ID', 1);
			$rDb = new \TestDb();
			foreach (['streams', 'streams_servers'] as $rTable) {
				$rDb->exec(\XcVm\Tests\Support\InstallSchema::table($rTable));
			}
			\XcVm\Infrastructure\Database\DatabaseFactory::set($rDb);
			$rDb->query('INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `stream_source`) VALUES (5, 1, ?, ?)', 'Ch', json_encode(['golive://a.example/1.ts', 'golive://b.example/1.ts', 'golive://c.example/1.ts']));
			$rDb->query('INSERT INTO `streams_servers` (`stream_id`, `server_id`, `current_source`) VALUES (5, 1, ?)', 'golive://a.example/1.ts');
			$rSeen = sys_get_temp_dir() . '/golive-seen-' . bin2hex(random_bytes(3));
			$rStatus = ['source' => 'source 3', 'switches' => 1, 'last' => ['at' => self::NOW, 'from' => 'source 1', 'to' => 'source 3', 'why' => 'HTTP 404']];

			$this->assertSame(1, \XcVm\Module\Golive\GoliveStatusCronJob::one(5, $rStatus, $rSeen));
			$this->assertSame(0, \XcVm\Module\Golive\GoliveStatusCronJob::one(5, $rStatus, $rSeen), 'the same switch is logged once');
			$this->assertSame('golive://c.example/1.ts', $rDb->pdo->query('SELECT `current_source` FROM `streams_servers` WHERE `stream_id` = 5')->fetchColumn());
			$this->assertSame('source 1 -> source 3 (HTTP 404)', \XcVm\Module\Golive\GoliveStatusCronJob::line($rStatus['last']));
			@unlink($rSeen);
		}

		public function testTheChannelGoesBackToSourceOneOnlyWhenNobodyWatches(): void {
			$C = \XcVm\Module\Golive\GoliveStatusCronJob::class;
			$rStatus = ['source' => 'source 2', 'switching' => true, 'last' => ['at' => self::NOW - 900]];
			$rLabels = ['source 1', 'source 2'];
			$rFine = ['excluded' => 0, 'status' => 'ok'];
			$this->assertTrue($C::shouldGoBack($rStatus, $rLabels, true, $rFine, 0, self::NOW));
			$this->assertFalse($C::shouldGoBack($rStatus, $rLabels, true, $rFine, 1, self::NOW), 'someone watches');
			$this->assertFalse($C::shouldGoBack($rStatus, $rLabels, true, $rFine, null, self::NOW), 'viewers not known');
			$this->assertFalse($C::shouldGoBack(['last' => ['at' => self::NOW - 60]] + $rStatus, $rLabels, true, $rFine, 0, self::NOW), 'just switched');
			$this->assertFalse($C::shouldGoBack(['source' => 'source 1'] + $rStatus, $rLabels, true, $rFine, 0, self::NOW), 'already there');
			$this->assertFalse($C::shouldGoBack(['switching' => false] + $rStatus, $rLabels, true, $rFine, 0, self::NOW), 'switching stopped (flapping)');
			$this->assertFalse($C::shouldGoBack($rStatus, ['source 2', 'source 3'], true, $rFine, 0, self::NOW), 'source 1 not in the list (another format)');
			$this->assertFalse($C::shouldGoBack($rStatus, $rLabels, false, $rFine, 0, self::NOW), 'not running');
			$this->assertFalse($C::shouldGoBack($rStatus, $rLabels, true, ['excluded' => 1, 'status' => 'ok'], 0, self::NOW), 'excluded');
			$this->assertFalse($C::shouldGoBack($rStatus, $rLabels, true, ['excluded' => 0, 'status' => 'loop'], 0, self::NOW), 'the audit finds a loop');
			$this->assertFalse($C::shouldGoBack($rStatus, $rLabels, true, null, 0, self::NOW), 'not scored');
			$this->assertFalse($C::shouldGoBack(['back_failed' => ['at' => self::NOW - 60, 'to' => 'source 1', 'why' => 'HTTP 403']] + $rStatus, $rLabels, true, $rFine, 0, self::NOW), 'the last way back failed a minute ago');
			$this->assertTrue($C::shouldGoBack(['back_failed' => ['at' => self::NOW - 900, 'to' => 'source 1', 'why' => 'HTTP 403']] + $rStatus, $rLabels, true, $rFine, 0, self::NOW), 'it failed long ago');
		}

		public function testALoopIsLoggedWhenItStartsAndWhenItIsOver(): void {
			$C = \XcVm\Module\Golive\GoliveStatusCronJob::class;
			$rOpen = ['since' => self::NOW, 'source' => 'source 1', 'msg' => '7 of 7 keyframes repeat in 60 s'];
			$this->assertSame(['SOURCE_LOOP' => 'source 1: 7 of 7 keyframes repeat in 60 s; no other source, stayed on it'], $C::loopLines($rOpen, false, false));
			$this->assertSame([], $C::loopLines($rOpen, true, false), 'an open loop is logged once');
			$this->assertSame(['SOURCE_LOOP_END' => 'source 1: new pictures again'], $C::loopLines($rOpen + ['ended' => self::NOW + 600], true, false));
			$rLeft = $rOpen + ['ended' => self::NOW + 1, 'switched_to' => 'source 3'];
			$this->assertSame(['SOURCE_LOOP' => 'source 1: 7 of 7 keyframes repeat in 60 s; switched to source 3', 'SOURCE_LOOP_END' => 'source 1: left for source 3'], $C::loopLines($rLeft, false, false), 'found and left within a minute: both lines at once');

			defined('SERVER_ID') || define('SERVER_ID', 1);
			$rDb = new \TestDb();
			$rDb->exec(str_replace('IF NOT EXISTS ', '', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Modules/golive_09902/migrations/0.7.1.sql')));
			\XcVm\Infrastructure\Database\DatabaseFactory::set($rDb);
			$this->assertSame(1, $C::loop(7, $rOpen, self::NOW + 60));
			$this->assertSame(0, $C::loop(7, $rOpen, self::NOW + 120), 'logged once');
			$this->assertSame(1, $C::loop(7, $rOpen + ['ended' => self::NOW + 600], self::NOW + 660));
			$this->assertSame(0, $C::loop(7, $rOpen + ['ended' => self::NOW + 600], self::NOW + 720));
			$this->assertSame(1, $C::loop(7, ['since' => self::NOW + 3600] + $rOpen, self::NOW + 3660), 'a new loop on the channel');
			$rRows = $rDb->pdo->query('SELECT `since`, `source`, `ended` FROM `golive_loops` WHERE `stream_id` = 7 ORDER BY `since`')->fetchAll(\PDO::FETCH_ASSOC);
			$this->assertSame([['since' => self::NOW, 'source' => 'source 1', 'ended' => self::NOW + 600], ['since' => self::NOW + 3600, 'source' => 'source 1', 'ended' => 0]], array_map(static fn ($r) => array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $r), $rRows));

			$C::closeStale(self::NOW + 3660 + 181); // the engine stopped reporting it: it ends when last seen
			$this->assertSame(self::NOW + 3660, (int) $rDb->pdo->query('SELECT `ended` FROM `golive_loops` WHERE `since` = ' . (self::NOW + 3600))->fetchColumn());

			$rDb->exec(\XcVm\Tests\Support\InstallSchema::table('streams'));
			$rDb->query('INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `stream_source`) VALUES (7, 1, ?, ?)', 'RTSH Sport', '[]');
			$C::loop(7, ['since' => self::NOW + 7200] + $rOpen, self::NOW + 7260);
			$rRecent = \XcVm\Module\Golive\GoliveLoops::recent(self::NOW + 7300, 3650);
			$this->assertSame([self::NOW + 7200, self::NOW + 3600], array_column($rRecent, 'since'), 'open loops first, then those ended within the window');
			$this->assertSame('RTSH Sport', $rRecent[0]['name']);
		}
	}
}
