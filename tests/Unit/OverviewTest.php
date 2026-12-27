<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Config\SettingsManager;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Module\Overview\OverviewData;
use XcVm\Module\Overview\OverviewLibrary;
use XcVm\Module\Overview\OverviewPage;
use XcVm\Tests\Support\InstallSchema;

/**
 * Overview dashboard: the slow answer (lines by expiry, channels by state,
 * restarts, providers near their limit, connections by country, the notices
 * built from them) read from a real schema, and the pure helpers.
 */
final class OverviewTest extends TestCase {
	private const NOW = 1_780_000_000;

	private TestDb $rDb;
	private array $rBefore = [];

	public static function setUpBeforeClass(): void {
		$rDir = glob(dirname(__DIR__, 2) . '/src/Modules/overview_*')[0] ?? null;
		if ($rDir === null) {
			self::markTestSkipped('The overview module is not in this tree.');
		}
		require_once $rDir . '/OverviewData.php';
		require_once $rDir . '/OverviewPage.php';
		require_once $rDir . '/OverviewLibrary.php';
		if (!defined('CACHE_TMP_PATH')) {
			$rCache = sys_get_temp_dir() . '/overview-test-cache-' . getmypid() . '/';
			@mkdir($rCache, 0777, true);
			define('CACHE_TMP_PATH', $rCache);
		}
	}

	protected function setUp(): void {
		defined('SERVER_ID') || define('SERVER_ID', 1);
		$this->rDb = new TestDb();
		foreach (['lines', 'lines_live', 'lines_activity', 'streams', 'streams_servers', 'servers', 'streams_logs', 'providers', 'streams_episodes', 'streams_series'] as $rTable) {
			$this->rDb->exec(InstallSchema::table($rTable));
		}
		$this->rBefore = ['settings' => SettingsManager::getAll(), 'db' => $GLOBALS['db'] ?? null];
		SettingsManager::set(['redis_handler' => 0, 'save_restart_logs' => 1, 'save_closed_connection' => 0]);
		$GLOBALS['db'] = $this->rDb;
		DatabaseFactory::set($this->rDb);
		(new ReflectionProperty(OverviewData::class, 'db'))->setValue(null, $this->rDb);
		(new ReflectionProperty(OverviewLibrary::class, 'db'))->setValue(null, $this->rDb);
		array_map('unlink', glob(CACHE_TMP_PATH . 'overview_*') ?: []);
	}

	protected function tearDown(): void {
		SettingsManager::set($this->rBefore['settings']);
		$GLOBALS['db'] = $this->rBefore['db'];
		(new ReflectionProperty(OverviewData::class, 'db'))->setValue(null, null);
		(new ReflectionProperty(OverviewLibrary::class, 'db'))->setValue(null, null);
		OverviewLibrary::useFetcher(null);
		array_map('unlink', glob(CACHE_TMP_PATH . 'overview_*') ?: []);
	}

	public function testLinesAreCountedByWhenTheyExpire(): void {
		$n = self::NOW;
		$rToday = (int) strtotime('tomorrow', $n) - 1;
		$this->rDb->exec("INSERT INTO `lines` (`username`, `exp_date`, `enabled`, `admin_enabled`, `is_trial`) VALUES
			('never', NULL, 1, 1, 0), ('today', {$rToday}, 1, 1, 0), ('in3d', " . ($n + 3 * 86400) . ", 1, 1, 1),
			('in20d', " . ($n + 20 * 86400) . ", 1, 1, 0), ('in90d', " . ($n + 90 * 86400) . ", 1, 1, 0),
			('expired', " . ($n - 60) . ", 1, 1, 0), ('disabled', NULL, 0, 1, 0), ('banned', NULL, 1, 0, 0)");

		$rData = OverviewData::collect($n);

		$this->assertSame(['active' => 5, 'week' => 2, 'month' => 1, 'safe' => 2, 'today' => 1, 'trials' => 1], $rData['lines']);
		$this->assertContains(['level' => 'medium', 'text' => '1 line expires today', 'url' => 'lines'], $rData['notices']);
	}

	public function testChannelsByStateAndTheDownNoticeNamesThem(): void {
		$this->rDb->exec("INSERT INTO `servers` (`id`, `server_name`, `server_type`, `enabled`) VALUES (1, 'Main', 0, 1)");
		$this->rDb->exec("INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `direct_source`) VALUES (1, 1, 'Sport HD', 0), (2, 1, 'News', 0), (3, 1, 'Movies', 0), (4, 1, 'Idle', 0), (5, 2, 'A film', 0)");
		$this->rDb->exec('INSERT INTO `streams_servers` (`stream_id`, `server_id`, `pid`, `monitor_pid`, `stream_status`) VALUES
			(1, 1, 100, 99, 0), (2, 1, NULL, 98, 1), (3, 1, 0, 97, 1), (4, 1, NULL, NULL, 0), (5, 1, 200, 99, 0)');

		$rData = OverviewData::collect(self::NOW);

		$this->assertSame(['total' => 4, 'online' => 1, 'down' => 2, 'idle' => 1], $rData['streams']);
		$this->assertSame(['level' => 'high', 'text' => '2 channels are down: Movies, News', 'url' => 'streams'], $rData['notices'][0]);
	}

	public function testRestartsOfTheLastDayAndANoticePastTheThreshold(): void {
		$this->rDb->exec("INSERT INTO `streams` (`id`, `type`, `stream_display_name`) VALUES (7, 1, 'Sport HD'), (8, 1, 'News')");
		$rRows = [];
		for ($i = 0; $i < 7; $i++) {
			$rRows[] = "(7, 1, 'STREAM_RESTART', " . (self::NOW - 600 * $i) . ')';
		}
		$rRows[] = "(8, 1, 'STREAM_FAILED', " . (self::NOW - 100) . ')';
		$rRows[] = "(8, 1, 'STREAM_START', " . (self::NOW - 90) . ')';
		$rRows[] = "(8, 1, 'STREAM_RESTART', " . (self::NOW - 2 * 86400) . ')';
		$this->rDb->exec('INSERT INTO `streams_logs` (`stream_id`, `server_id`, `action`, `date`) VALUES ' . implode(',', $rRows));

		$rData = OverviewData::collect(self::NOW);

		$this->assertSame(['total' => 8, 'top' => [['id' => 7, 'name' => 'Sport HD', 'count' => 7], ['id' => 8, 'name' => 'News', 'count' => 1]]], $rData['restarts']);
		$this->assertContains(['level' => 'medium', 'text' => 'Sport HD restarted 7 times in 24 h', 'url' => 'stream?id=7'], $rData['notices']);
	}

	public function testRestartsAreNullWithoutTheLog(): void {
		SettingsManager::set(['save_restart_logs' => 0]);
		$rData = OverviewData::collect(self::NOW);
		$this->assertNull($rData['restarts']);
		$this->assertFalse($rData['logging']);
	}

	public function testCountriesNowFromOpenConnections(): void {
		$this->rDb->exec("INSERT INTO `lines_live` (`user_id`, `stream_id`, `server_id`, `geoip_country_code`, `hls_end`, `uuid`) VALUES
			(1, 1, 1, 'AL', 0, 'a'), (2, 1, 1, 'AL', 0, 'b'), (3, 1, 1, 'IT', 0, 'c'), (4, 1, 1, 'IT', 1, 'd'), (5, 1, 1, NULL, 0, 'e')");

		$rData = OverviewData::collect(self::NOW);

		$this->assertSame(3 + 1, $rData['countries']['now']['total']);
		$this->assertSame(['AL', 'IT', ''], array_column($rData['countries']['now']['rows'], 'code'));
		$this->assertSame('Unknown', $rData['countries']['now']['rows'][2]['name']);
		$this->assertNull($rData['countries']['week']);
		$this->assertFalse($rData['countries']['week_on']);
	}

	public function testProvidersNearTheirLimitFullestFirst(): void {
		$rRows = [
			['id' => 1, 'name' => 'half', 'ip' => 'a', 'data' => json_encode(['max_connections' => 10, 'active_connections' => 5])],
			['id' => 2, 'name' => '', 'ip' => 'b.example', 'data' => json_encode(['max_connections' => 100, 'active_connections' => 96])],
			['id' => 3, 'name' => 'full', 'ip' => 'c', 'data' => json_encode(['max_connections' => 2, 'active_connections' => 2])],
			['id' => 4, 'name' => 'unknown', 'ip' => 'd', 'data' => 'not json'],
		];
		$this->assertSame([
			['id' => 3, 'name' => 'full', 'host' => 'c', 'active' => 2, 'max' => 2],
			['id' => 2, 'name' => 'b.example', 'host' => 'b.example', 'active' => 96, 'max' => 100],
		], OverviewData::providerLoad($rRows));
	}

	public function testSourceHealthAccountsFullNowNearNowOrFullInTheLastDay(): void {
		$rRow = static fn (string $rHost, int $rActive, int $rMax, ?int $rPeak = null, ?int $rPeakAt = null, int $rChecked = self::NOW - 60): array => ['host' => $rHost, 'checked_at' => $rChecked, 'max_conn' => $rMax, 'active_cons' => $rActive, 'peak_active' => $rPeak, 'peak_at' => $rPeakAt];
		$rRows = [
			$rRow('quiet.example', 1, 4, 2, self::NOW - 3600),
			$rRow('peaked.example', 1, 2, 2, self::NOW - 7200),
			$rRow('old-peak.example', 1, 2, 2, self::NOW - 2 * 86400),
			$rRow('full.example:8080', 2, 2, 2, self::NOW - 60),
			$rRow('near.example', 9, 10, 10, self::NOW - 600),
			$rRow('stale.example', 2, 2, null, null, self::NOW - 7200),
			$rRow('provider.example', 3, 3, 3, self::NOW - 60),
		];
		$rOut = OverviewData::accountLoad($rRows, [['host' => 'provider.example']], self::NOW);

		$this->assertSame(['full.example', 'near.example', 'peaked.example'], array_column($rOut, 'host'), 'full now, near now, then full in the last day; a stale answer, an old peak and a Stream Provider already named are left out');
		$this->assertSame([true, true, false], array_column($rOut, 'now'));

		$rNotices = OverviewData::notices(0, [], [], [], 0, $rOut);
		$rTexts = array_column($rNotices, 'text');
		$this->assertSame('Provider account full.example is full: 2 of 2 connections', $rTexts[0]);
		$this->assertSame('Provider account near.example at 9 of 10 connections', $rTexts[1]);
		$this->assertStringStartsWith('Provider account peaked.example reached its limit (2 of 2) at ' . date('H:i', self::NOW - 7200), $rTexts[2]);
		$this->assertSame(['high', 'medium', 'medium'], array_column($rNotices, 'level'));
		$this->assertSame(['source_audit?view=accounts'], array_values(array_unique(array_column($rNotices, 'url'))));
		$this->assertSame([], OverviewData::accountLoad([], [], self::NOW));
	}

	public function testNoticesPutTheUrgentFirst(): void {
		$rOut = OverviewData::notices(5, [['id' => 1, 'name' => 'A', 'server' => 'm'], ['id' => 2, 'name' => 'B', 'server' => 'm']], [['id' => 9, 'name' => 'Loop', 'count' => 25], ['id' => 10, 'name' => 'Calm', 'count' => 2]], [['id' => 1, 'name' => 'p', 'active' => 9, 'max' => 10]], 0);
		$this->assertSame([
			['level' => 'high', 'text' => '5 channels are down: A, B and 3 more', 'url' => 'streams'],
			['level' => 'high', 'text' => 'Loop restarted 25 times in 24 h', 'url' => 'stream?id=9'],
			['level' => 'medium', 'text' => 'Provider p at 9 of 10 connections', 'url' => 'providers'],
		], $rOut);
	}

	public function testALoopingSourceIsANoticeOncePerChannel(): void {
		$at = static fn (int $t): string => date('H:i', $t);
		$rLoops = [
			['stream_id' => 3210, 'name' => 'RTSH Sport', 'since' => self::NOW - 600, 'source' => 'source 1', 'msg' => '7 of 7', 'switched_to' => '', 'ended' => 0],
			['stream_id' => 4801, 'name' => 'Euro Film', 'since' => self::NOW - 3600, 'source' => 'source 1', 'msg' => '8 of 9', 'switched_to' => 'source 3', 'ended' => self::NOW - 3599],
			['stream_id' => 3210, 'name' => 'RTSH Sport', 'since' => self::NOW - 7200, 'source' => 'source 1', 'msg' => '6 of 7', 'switched_to' => '', 'ended' => self::NOW - 6000],
			['stream_id' => 22, 'name' => '', 'since' => self::NOW - 9000, 'source' => 'source 2', 'msg' => '9 of 9', 'switched_to' => '', 'ended' => self::NOW - 8000],
		];
		$this->assertSame([
			['level' => 'high', 'text' => 'RTSH Sport: source 1 is replaying the same pictures since ' . $at(self::NOW - 600) . ', no other source to switch to', 'url' => 'stream?id=3210'],
			['level' => 'medium', 'text' => 'Euro Film: source 1 was replaying the same pictures at ' . $at(self::NOW - 3600) . ', golive switched to source 3', 'url' => 'stream?id=4801'],
			['level' => 'medium', 'text' => 'Channel 22: source 2 replayed the same pictures from ' . $at(self::NOW - 9000) . ' to ' . $at(self::NOW - 8000), 'url' => 'stream?id=22'],
		], OverviewData::loopNotices($rLoops));
		$rOut = OverviewData::notices(0, [], [], [], 1, [], $rLoops);
		$this->assertSame(['high', 'medium', 'medium', 'medium'], array_column($rOut, 'level'));
		$this->assertStringStartsWith('RTSH Sport: source 1 is replaying', $rOut[0]['text']);
		$this->assertSame([], OverviewData::loopNotices([]));
	}

	public function testChannelsMixingGoliveAndHttpSourcesAreNamed(): void {
		$rRow = static fn (int $rId, array $rSources, string $rName = ''): array => ['id' => (string) $rId, 'name' => $rName, 'sources' => json_encode($rSources)];
		$rOut = OverviewData::mixedNotices([
			$rRow(2091, ['golive://a/1', 'golive://b/1', 'http://c/1', 'golives://d/1'], 'Sport'),
			$rRow(4537, ['http://a/1', 'golive://b/1', 'https://c/1']),
			$rRow(1, ['http://a/1?x=\"golive']),
			$rRow(2, ['golive://a/1', 'rtmp://b/1']),
			$rRow(5, ['golive://a/1', 'https://b/1.m3u8?token=x']),
		]);
		$this->assertSame([
			['level' => 'medium', 'text' => 'Sport: source 3 is http(s)://, the others golive://: on it the channel falls back to ffmpeg', 'url' => 'stream?id=2091'],
			['level' => 'medium', 'text' => 'Channel 4537: source 1, 3 are http(s)://, the others golive://: it starts with ffmpeg', 'url' => 'stream?id=4537'],
		], $rOut);
		$rMany = OverviewData::mixedNotices(array_map(static fn (int $i): array => $rRow($i, ['golive://a/1', 'http://b/1']), range(1, 8)));
		$this->assertCount(OverviewData::MIXED_NAMED + 1, $rMany);
		$this->assertStringStartsWith('3 more channels', end($rMany)['text']);
		$this->assertCount(2, OverviewData::notices(0, [], [], [], 0, [], [], [$rRow(1, ['golive://a/1', 'http://b/1']), $rRow(3, ['http://b/1', 'golive://a/1'])]));
	}

	public function testSystemChecksSplitWhatIsWrongFromWhatIsFine(): void {
		$rOut = OverviewData::system([
			['state' => 'ok', 'title' => 'Servers', 'detail' => '3 of 3 online'],
			['state' => 'warn', 'title' => 'Disk space', 'detail' => 'tmp 91 % used'],
			['state' => 'off', 'title' => 'Cluster API', 'detail' => 'Switched off'],
			['state' => 'fail', 'title' => 'Live delivery', 'detail' => 'down: debian'],
		]);
		$this->assertSame(['ok' => 2, 'total' => 4, 'items' => [
			['state' => 'fail', 'title' => 'Live delivery', 'detail' => 'down: debian'],
			['state' => 'warn', 'title' => 'Disk space', 'detail' => 'tmp 91 % used'],
		]], $rOut);
	}

	public function testDeletedStreamFilesHeldOpenAreCountedOnce(): void {
		$rBase = sys_get_temp_dir() . '/ov-held-' . getmypid();
		$rStreams = $rBase . '/streams/';
		@mkdir($rStreams, 0777, true);
		foreach ([100, 101] as $rPid) {
			@mkdir($rBase . '/proc/' . $rPid . '/fd', 0777, true);
		}
		file_put_contents($rStreams . '12.errors (deleted)', str_repeat('x', 300));
		file_put_contents($rStreams . '7_.m3u8 (deleted)', str_repeat('x', 50));
		file_put_contents($rStreams . '9.errors', str_repeat('x', 999));
		file_put_contents($rBase . '/other (deleted)', str_repeat('x', 999));
		symlink($rStreams . '12.errors (deleted)', $rBase . '/proc/100/fd/3');
		symlink($rStreams . '12.errors (deleted)', $rBase . '/proc/101/fd/2');
		symlink($rStreams . '7_.m3u8 (deleted)', $rBase . '/proc/101/fd/5');
		symlink($rStreams . '9.errors', $rBase . '/proc/100/fd/4');
		symlink($rBase . '/other (deleted)', $rBase . '/proc/100/fd/6');
		try {
			$this->assertSame(['bytes' => 350, 'files' => 2, 'streams' => [7, 12]], OverviewData::heldFiles($rStreams, $rBase . '/proc'));
		} finally {
			exec('rm -rf ' . escapeshellarg($rBase));
		}
	}

	public function testTmpfsCheckWarnsPastTheLimitAndFailsPastAQuarter(): void {
		$this->assertSame('ok', OverviewData::tmpfsCheck(['bytes' => 1000, 'files' => 1, 'streams' => [3]], 8 << 30)['state']);
		$rWarn = OverviewData::tmpfsCheck(['bytes' => 1 << 30, 'files' => 2, 'streams' => [4, 9]], 8 << 30);
		$this->assertSame([
			'state' => 'warn',
			'title' => 'Streams tmpfs: 1 GB held in RAM by deleted files (13 % of the tmpfs)',
			'detail' => '2 deleted files are still open (streams 4, 9). Restarting those streams frees the memory.',
		], $rWarn);
		$this->assertSame('fail', OverviewData::tmpfsCheck(['bytes' => 2 << 30, 'files' => 1, 'streams' => []], 8 << 30)['state']);
		$this->assertStringContainsString('and 2 more', OverviewData::tmpfsCheck(['bytes' => 300 << 20, 'files' => 10, 'streams' => range(1, 10)], 0)['detail']);
	}

	public function testCountriesPastSixAreSummedAsOther(): void {
		$rOut = OverviewData::topCountries(['AL' => 10, 'IT' => 5, 'DE' => 4, 'GB' => 3, 'GR' => 2, 'CH' => 1, 'US' => 1, 'XX' => 0], ['AL' => 'Albania', 'IT' => 'Italy']);
		$this->assertSame(26, $rOut['total']);
		$this->assertSame(['Albania', 'Italy', 'DE', 'GB', 'GR', 'Other'], array_column($rOut['rows'], 'name'));
		$this->assertSame([100, 50, 40, 30, 20, 20], array_column($rOut['rows'], 'pct'));
	}

	public function testServerListPutsMainFirstAndSkipsDisabled(): void {
		$rOut = OverviewPage::serverList([
			3 => ['id' => 3, 'server_name' => 'debian', 'server_type' => 0, 'enabled' => 1, 'order' => 2],
			1 => ['id' => 1, 'server_name' => 'Main Server', 'server_type' => 0, 'enabled' => 1, 'order' => 9],
			2 => ['id' => 2, 'server_name' => '1gbgarantuar', 'server_type' => 0, 'enabled' => 1, 'order' => 1],
			4 => ['id' => 4, 'server_name' => 'proxy', 'server_type' => 1, 'enabled' => 1, 'order' => 3],
			5 => ['id' => 5, 'server_name' => 'old', 'server_type' => 0, 'enabled' => 0, 'order' => 0],
		], 1);
		$this->assertSame([
			['id' => 1, 'name' => 'Main Server', 'role' => 'Main server'],
			['id' => 2, 'name' => '1gbgarantuar', 'role' => 'Load balancer'],
			['id' => 3, 'name' => 'debian', 'role' => 'Load balancer'],
			['id' => 4, 'name' => 'proxy', 'role' => 'Proxy'],
		], $rOut);
	}

	public function testHeaderButtonsFollowPermissionsAndPairManageWithAdd(): void {
		$rAll = ['manage_streams' => true, 'add_stream' => true, 'manage_lines' => true, 'add_line' => true, 'source_audit' => true, 'restart' => true];
		preg_match_all('/>(Manage streams|Add stream|Manage lines|Add line|Source audit|Restart down streams)</', OverviewPage::render(['user' => 'a', 'servers' => [], 'can' => $rAll]), $rMatch);
		$this->assertSame(['Manage streams', 'Add stream', 'Manage lines', 'Add line', 'Source audit', 'Restart down streams'], $rMatch[1]);
		$rHtml = OverviewPage::render(['user' => 'a', 'servers' => [], 'can' => ['add_line' => true]]);
		$this->assertStringNotContainsString('Manage lines', $rHtml);
		$this->assertStringNotContainsString('Manage streams', $rHtml);
	}

	public function testThePageEscapesTheUserNameInItsConfig(): void {
		$rHtml = OverviewPage::render(['user' => '</script><b>x', 'servers' => [], 'can' => ['restart' => true]]);
		$this->assertStringNotContainsString('</script><b>', $rHtml);
		$this->assertStringContainsString('id="ov-restart"', $rHtml);
		$this->assertStringNotContainsString('href="./line"', $rHtml);
	}

	public function testHoursWatchedCountOnlyTheWeekAndEpisodesGoToTheirSeries(): void {
		$n = self::NOW;
		$w = $n - OverviewLibrary::WEEK;
		$this->rDb->exec("INSERT INTO `streams` (`id`, `type`, `stream_display_name`) VALUES (1, 1, 'Sport HD'), (2, 3, 'Made'), (3, 2, 'Film A'), (4, 2, 'Film B'), (5, 5, 'S01E01'), (6, 5, 'S01E02'), (7, 4, 'Radio')");
		$this->rDb->exec("INSERT INTO `streams_series` (`id`, `title`) VALUES (9, 'Show')");
		$this->rDb->exec('INSERT INTO `streams_episodes` (`series_id`, `stream_id`, `season_num`, `episode_num`) VALUES (9, 5, 1, 1), (9, 6, 1, 2)');
		$this->rDb->exec("INSERT INTO `lines_activity` (`user_id`, `stream_id`, `server_id`, `date_start`, `date_end`) VALUES
			(1, 1, 1, " . ($n - 7200) . ", " . ($n - 3600) . "),
			(2, 1, 1, " . ($w - 3600) . ", " . ($w + 1800) . "),
			(1, 2, 1, " . ($n - 900) . ", " . ($n - 600) . "),
			(1, 7, 1, " . ($n - 9000) . ", " . ($n - 10) . "),
			(1, 3, 1, " . ($n - 5400) . ", " . $n . "),
			(1, 4, 1, " . ($w - 9000) . ", " . ($w - 10) . "),
			(1, 5, 1, " . ($n - 3600) . ", " . ($n - 1800) . "),
			(2, 6, 1, " . ($n - 1800) . ", " . $n . ")");

		$this->assertSame([
			['id' => 1, 'name' => 'Sport HD', 'hours' => 1.5, 'viewers' => 2],
			['id' => 2, 'name' => 'Made', 'hours' => 0.1, 'viewers' => 1],
		], OverviewLibrary::watched($n, 'channels'));
		$this->assertSame([['id' => 3, 'name' => 'Film A', 'hours' => 1.5, 'viewers' => 1]], OverviewLibrary::watched($n, 'movies'));
		$this->assertSame([['id' => 9, 'name' => 'Show', 'hours' => 1.0, 'viewers' => 2]], OverviewLibrary::watched($n, 'series'));
	}

	public function testLibraryWeekNeedsClosedConnectionsAndChannelsNowDoesNot(): void {
		$this->rDb->exec("INSERT INTO `streams` (`id`, `type`, `stream_display_name`) VALUES (1, 1, 'Sport HD'), (2, 1, 'News'), (3, 2, 'A film')");
		$this->rDb->exec("INSERT INTO `lines_live` (`user_id`, `stream_id`, `server_id`, `hls_end`, `uuid`) VALUES (1, 2, 1, 0, 'a'), (2, 2, 1, 0, 'b'), (3, 1, 1, 0, 'c'), (4, 1, 1, 1, 'd'), (5, 3, 1, 0, 'e')");

		$rData = OverviewLibrary::collect(self::NOW);

		$this->assertFalse($rData['week_on']);
		$this->assertNull($rData['week']);
		$this->assertSame([['id' => 2, 'name' => 'News', 'viewers' => 2], ['id' => 1, 'name' => 'Sport HD', 'viewers' => 1]], $rData['channels_now']);
		$this->assertSame(['ok' => false, 'error' => 'No TMDb API key in Settings.', 'at' => 0, 'movies' => [], 'series' => []], $rData['trending']);
	}

	public function testTrendingIsMarkedAgainstTheLibraryAndKeptWhenTmdbFails(): void {
		SettingsManager::set(['tmdb_api_key' => 'k3y', 'tmdb_language' => 'en']);
		$this->rDb->exec("INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `tmdb_id`) VALUES (40, 2, 'Owned film', 101), (41, 1, 'A channel', 102)");
		$this->rDb->exec("INSERT INTO `streams_series` (`id`, `title`, `tmdb_id`) VALUES (50, 'Owned show', 201)");
		$rCalls = [];
		OverviewLibrary::useFetcher(static function (string $rUrl, array $rHeaders) use (&$rCalls): ?string {
			$rCalls[] = $rUrl;
			return str_contains($rUrl, '/movie/')
				? json_encode(['results' => [['id' => 101, 'title' => 'Film One', 'release_date' => '2026-11-20', 'vote_average' => 7.84], ['id' => 102, 'title' => 'Film Two', 'release_date' => '', 'vote_average' => 6], ['id' => 0, 'title' => 'bad']]])
				: json_encode(['results' => [['id' => 201, 'name' => 'Show One', 'first_air_date' => '2025-01-02', 'vote_average' => 8.1]]]);
		});

		$rFirst = OverviewLibrary::trending(self::NOW);

		$this->assertTrue($rFirst['ok']);
		$this->assertSame(self::NOW, $rFirst['at']);
		$this->assertSame([[101, 40], [102, 0]], array_map(static fn (array $r): array => [$r['tmdb_id'], $r['owned']], $rFirst['movies']));
		$this->assertSame(['tmdb_id' => 101, 'title' => 'Film One', 'year' => '2026', 'rating' => 7.8, 'url' => 'https://www.themoviedb.org/movie/101', 'owned' => 40], $rFirst['movies'][0]);
		$this->assertSame(50, $rFirst['series'][0]['owned']);
		$this->assertStringContainsString('api_key=k3y', $rCalls[0]);
		$this->assertStringStartsWith('https://api.themoviedb.org/3/trending/movie/week?language=en', $rCalls[0]);

		// Within 6 hours: from the cache, no call.
		OverviewLibrary::trending(self::NOW + 3600);
		$this->assertCount(2, $rCalls);

		// After 6 hours TMDb fails: the last good lists stay, with the error, and the next try waits 30 minutes.
		OverviewLibrary::useFetcher(static function () use (&$rCalls): ?string { $rCalls[] = 'fail'; return null; });
		$rFailed = OverviewLibrary::trending(self::NOW + OverviewLibrary::TRENDING_TTL);
		$this->assertFalse($rFailed['ok']);
		$this->assertSame(self::NOW, $rFailed['at']);
		$this->assertCount(2, $rFailed['movies']);
		OverviewLibrary::trending(self::NOW + OverviewLibrary::TRENDING_TTL + 600);
		$this->assertCount(3, $rCalls);
		OverviewLibrary::trending(self::NOW + OverviewLibrary::TRENDING_TTL + OverviewLibrary::TRENDING_RETRY);
		$this->assertCount(4, $rCalls);
	}

	public function testAReadTokenGoesAsABearerHeaderNotInTheUrl(): void {
		SettingsManager::set(['tmdb_api_key' => 'eyJtoken', 'tmdb_language' => '']);
		$rSeen = [];
		OverviewLibrary::useFetcher(static function (string $rUrl, array $rHeaders) use (&$rSeen): ?string {
			$rSeen[] = [$rUrl, $rHeaders['Authorization'] ?? ''];
			return '{"results":[]}';
		});
		OverviewLibrary::trending(self::NOW);
		$this->assertSame(['https://api.themoviedb.org/3/trending/movie/week?language=en-US', 'Bearer eyJtoken'], $rSeen[0]);
	}

	public function testATmdbAnswerThatIsNotAListIsAFailure(): void {
		$this->assertNull(OverviewLibrary::parseTrending('{"status_message":"Invalid API key"}', 'movie'));
		$this->assertNull(OverviewLibrary::parseTrending('<html>', 'tv'));
		$this->assertSame([], OverviewLibrary::parseTrending('{"results":[]}', 'tv'));
	}
}
