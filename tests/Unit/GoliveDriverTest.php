<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Cluster\NodeRole;
use XcVm\Core\Module\SourceDriverRegistry;
use XcVm\Domain\Stream\StreamProcess;
use XcVm\Domain\Stream\StreamSource;
use XcVm\Module\Golive\GoliveClockCommand;
use XcVm\Module\Golive\GoliveDriver;
use XcVm\Module\Golive\GoliveFailover;
use XcVm\Module\Golive\GoliveStatusCronJob;

/**
 * The golive module's source driver: discovery from its real module.json,
 * the URL mapping, the argv core accepts (core's own driverArgv checks), the
 * private fetch-option file and the reachability check against a real HTTP
 * server.
 */
final class GoliveDriverTest extends TestCase {
	private const MODULE = 'golive_09902';
	private static ?string $root = null;
	private $server = null;

	public static function setUpBeforeClass(): void {
		// run alone, nothing else has defined the install paths yet
		foreach (['STREAMS_PATH' => '/xcvm-golive-streams/', 'TMP_PATH' => '/xcvm-golive-tmp/', 'CREATED_PATH' => '/xcvm-golive-created/'] as $rConst => $rDir) {
			if (!defined($rConst)) {
				define($rConst, sys_get_temp_dir() . $rDir);
			}
		}
		@mkdir(STREAMS_PATH, 0777, true);
		@mkdir(CREATED_PATH, 0777, true);
		// a modules root holding only the real golive module
		self::$root = sys_get_temp_dir() . '/golive-mods-' . bin2hex(random_bytes(4));
		mkdir(self::$root);
		symlink(dirname(__DIR__, 2) . '/src/Modules/' . self::MODULE, self::$root . '/' . self::MODULE);
	}

	public static function tearDownAfterClass(): void {
		SourceDriverRegistry::reset();
		exec('rm -rf ' . escapeshellarg((string) self::$root));
	}

	protected function setUp(): void {
		NodeRole::useMainBuild(true);
	}

	protected function tearDown(): void {
		NodeRole::useMainBuild(null);
		if (is_resource($this->server)) {
			proc_terminate($this->server);
			proc_close($this->server);
		}
	}

	public function testDiscoveredFromItsManifest(): void {
		SourceDriverRegistry::discover(self::$root);
		$this->assertInstanceOf(GoliveDriver::class, SourceDriverRegistry::for('golive://prov.example/live/u/p/1.ts'));
		$this->assertInstanceOf(GoliveDriver::class, SourceDriverRegistry::for('GOLIVES://prov.example/1.ts'));
		$this->assertNull(SourceDriverRegistry::for('http://prov.example/1.ts'), 'plain http stays on ffmpeg');
		$this->assertContains('xcvm-golive', SourceDriverRegistry::binaries());
	}

	public function testUpstreamMapping(): void {
		$this->assertSame('http://prov.example:8080/live/u/p/1.ts?x=1', GoliveDriver::upstream('golive://prov.example:8080/live/u/p/1.ts?x=1'));
		$this->assertSame('https://cdn.example/a.ts', GoliveDriver::upstream('golives://cdn.example/a.ts'));
		$this->assertNull(GoliveDriver::upstream('http://prov.example/1.ts'));
		$this->assertNull(GoliveDriver::upstream('golive:///nohost'));
		$this->assertNull(GoliveDriver::upstream("golive://prov.example/a b.ts"));
	}

	public function testArgvPassesCoreChecksAndKeepsFetchOptionsOutOfIt(): void {
		$ctx = $this->ctx(77, ['user_agent' => 'Secret-UA', 'headers' => "X-Token: s3cr3t\r\n", 'proxy' => 'http://10.0.0.1:3128']);
		$m = new ReflectionMethod(StreamProcess::class, 'driverArgv');
		$argv = $m->invoke(null, new GoliveDriver(), $ctx);

		$this->assertSame(GoliveDriver::binaryPath(), $argv[0]);
		$this->assertStringNotContainsString('prov.example', implode(' ', $argv), 'the source URL (provider account) stays out of argv');
		$this->assertSame('2', $argv[array_search('--hls-init-time', $argv, true) + 1], 'fast first segments, as core gives ffmpeg');
		$this->assertContains($ctx['hls']['dir'] . '77_.m3u8', $argv);
		$this->assertNotContains('--ingest', $argv, 'no ingest without fanout');
		$this->assertStringNotContainsString('s3cr3t', implode(' ', $argv));
		$this->assertStringNotContainsString('Secret-UA', implode(' ', $argv));

		$cfg = GoliveDriver::configPath(77);
		$this->assertSame('0600', substr(sprintf('%o', fileperms($cfg)), -4));
		$rCfg = json_decode(file_get_contents($cfg), true);
		$this->assertSame('http://prov.example/live/u/p/77.ts', $rCfg['source']);
		$this->assertSame(['user_agent' => 'Secret-UA', 'headers' => "X-Token: s3cr3t\r\n", 'proxy' => 'http://10.0.0.1:3128'], $rCfg['fetch']);
		$this->assertSame('auto', $rCfg['clock_repair'], 'clock repair: auto unless the channel is set otherwise');

		$ctx['ingest'] = '/tmp/ingest.sock';
		$argv = $m->invoke(null, new GoliveDriver(), $ctx);
		$this->assertSame('/tmp/ingest.sock', $argv[array_search('--ingest', $argv, true) + 1]);
	}

	public function testPlayoutPlaysTheItemsTheBuildPrepared(): void {
		SourceDriverRegistry::discover(self::$root);
		$this->assertInstanceOf(GoliveDriver::class, SourceDriverRegistry::for('playout://91/1800000000'));
		$rCard = CREATED_PATH . '91_b_x.ts';
		$rFilm = CREATED_PATH . '91_aa.ts';
		file_put_contents($rCard, 'x');
		file_put_contents($rFilm, 'x');
		file_put_contents(CREATED_PATH . '91_.info', json_encode([
			['path' => $rCard, 'kind' => 'bumper', 'seconds' => 8, 'start' => 0, 'finish' => 8],
			['path' => $rFilm, 'kind' => 'film', 'title' => 'Shrek', 'seconds' => 90, 'start' => 8, 'finish' => 98],
			['path' => CREATED_PATH . '91_gone.ts', 'kind' => 'film', 'title' => 'Gone', 'seconds' => 90, 'start' => 98, 'finish' => 188],
		]));
		$rCtx = $this->ctx(91);
		$rCtx['url'] = 'playout://91/1800000000';
		$m = new ReflectionMethod(StreamProcess::class, 'driverArgv');
		$argv = $m->invoke(null, new GoliveDriver(), $rCtx);
		$this->assertSame(GoliveDriver::binaryPath(), $argv[0]);
		$rCfgPath = $argv[array_search('--playout', $argv, true) + 1];
		$this->assertNotContains('--config', $argv);
		$this->assertContains($rCtx['hls']['dir'] . '91_.m3u8', $argv);
		$rCfg = json_decode(file_get_contents($rCfgPath), true);
		$this->assertSame(1800000000, $rCfg['epoch']);
		$this->assertSame([['path' => $rCard, 'title' => ''], ['path' => $rFilm, 'title' => 'Shrek']], $rCfg['items'], 'a missing file is left out; a card has no title');
		if (is_executable(GoliveDriver::binaryPath())) {
			$this->assertTrue((new GoliveDriver())->available(91, 'playout://91/1800000000'));
		}
		$this->assertFalse((new GoliveDriver())->available(92, 'playout://92/1800000000'), 'nothing prepared');

		// the VOD cron moves a finished build's .info into the server row: the row is read then
		$rRaw = file_get_contents(CREATED_PATH . '91_.info');
		unlink(CREATED_PATH . '91_.info');
		StreamSource::useLoader(static fn (string $rKind, int $rId) => $rKind === 'server' && $rId === 91 ? ['cc_info' => $rRaw] : null);
		try {
			$this->assertSame([['path' => $rCard, 'title' => ''], ['path' => $rFilm, 'title' => 'Shrek']], GoliveDriver::playoutItems(91));
		} finally {
			StreamSource::useLoader(null);
		}

		// not while a build runs: its files are being rewritten
		file_put_contents(CREATED_PATH . '91_.create', (string) getmypid());
		$this->assertFalse(GoliveDriver::building(91), 'a pid that is not the channel\'s builder does not count');
		unlink(CREATED_PATH . '91_.create');
	}

	/** A load balancer (0.9): the channel's rows come from the node's own copy, never from MAIN's database. */
	public function testRunsOnALoadBalancerWithoutMainsDatabase(): void {
		NodeRole::useMainBuild(false);
		SourceDriverRegistry::reset();
		SourceDriverRegistry::discover(self::$root);
		$rSources = ['golive://backup.example/2.ts', 'golive://prov.example/live/u/p/77.ts'];
		$this->assertTrue(SourceDriverRegistry::supportsLoadBalancer($rSources[1]));
		$this->assertNull(SourceDriverRegistry::for('playout://91/1800000000'), 'a created channel stays on concat there');

		$rAsked = [];
		StreamSource::useLoader(static function (string $rKind, int $rId) use ($rSources, &$rAsked) {
			$rAsked[] = $rKind;
			return match ($rKind) {
				'server' => $rId === 77 ? ['on_demand' => 1] : null,
				'source' => ['stream_source' => json_encode($rSources)],
				default  => null,
			};
		});
		try {
			$argv = (new GoliveDriver())->buildArgv($this->ctx(77));
			$this->assertSame(GoliveDriver::binaryPath(), $argv[0]);
			$rCfg = json_decode(file_get_contents(GoliveDriver::configPath(77)), true);
			$this->assertSame('source 2', $rCfg['label'], 'the panel\'s number of the source, from the node\'s copy');
			$this->assertSame('auto', $rCfg['clock_repair']);
			$this->assertArrayNotHasKey('failover', $rCfg);
			$this->assertNull(GoliveFailover::forStream(77, $rSources[1], time()));
			$this->assertSame('auto', GoliveClockCommand::mode(77));
			$this->assertTrue((new GoliveDriver())->available(77, $rSources[1]), 'on demand: no probe before the viewer\'s start');
			$this->assertSame([], array_diff($rAsked, ['server', 'source']));

			// a channel that left the node: its config holds the provider account
			$rGone = GoliveDriver::configPath(78);
			copy(GoliveDriver::configPath(77), $rGone);
			$rNow = time();
			$this->assertSame(0, GoliveStatusCronJob::cleanNode($rNow), 'not at once');
			touch($rGone, $rNow - GoliveStatusCronJob::NODE_KEEP);
			touch(GoliveDriver::configPath(77), $rNow - GoliveStatusCronJob::NODE_KEEP);
			$this->assertSame(1, GoliveStatusCronJob::cleanNode($rNow));
			$this->assertFileDoesNotExist($rGone);
			$this->assertFileExists(GoliveDriver::configPath(77), 'still assigned here');
		} finally {
			StreamSource::useLoader(null);
		}
	}

	public function testPutsBackTheExecutableBitAnArchiveDropped(): void {
		chmod(GoliveDriver::binaryPath(), 0644);
		try {
			(new GoliveDriver())->buildArgv($this->ctx(77));
			clearstatcache();
			$this->assertTrue(is_executable(GoliveDriver::binaryPath()));
		} finally {
			chmod(GoliveDriver::binaryPath(), 0755);
		}
	}

	public function testACreatedChannelTakesTheEngineOnlyThroughPlayout(): void {
		SourceDriverRegistry::discover(self::$root);
		$m = new ReflectionMethod(StreamProcess::class, 'sourceDriverFor');
		$rCreated = ['type_key' => 'created_live', 'transcode_profile_id' => -2];
		$this->assertInstanceOf(GoliveDriver::class, $m->invoke(null, $rCreated, [], 'playout://5/1800000000'));
		$this->assertIsString($m->invoke(null, $rCreated, [], 'golive://prov.example/1.ts'), 'any other driver source stays refused on a created channel');
		$this->assertSame('RTMP (FLV) output is enabled', $m->invoke(null, $rCreated + ['rtmp_output' => 1], [], 'playout://5/1800000000'));
	}

	public function testEngineBinaryIsShippedAndRuns(): void {
		$this->assertTrue(is_executable(GoliveDriver::binaryPath()), 'bin/xcvm-golive must be committed executable');
		exec(escapeshellarg(GoliveDriver::binaryPath()) . ' --version', $out, $rc);
		$this->assertSame(0, $rc);
		$this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $out[0] ?? '');
	}

	public function testAvailableReadsTheFirstPacketsOnly(): void {
		$port = $this->startServer();
		$d = new GoliveDriver();
		$this->assertTrue($d->available(1, "golive://127.0.0.1:$port/live.ts"));
		$this->assertFalse($d->available(1, "golive://127.0.0.1:$port/notts"), '200 but not MPEG-TS');
		$this->assertFalse($d->available(1, "golive://127.0.0.1:$port/forbidden"), 'HTTP 403');
		$this->assertFalse($d->available(1, 'golive://127.0.0.1:1/live.ts'), 'nothing listening');
	}

	public function testAvailableRetriesAMomentaryRefusal(): void {
		$port = $this->startServer();
		$this->assertTrue((new GoliveDriver())->available(1, "golive://127.0.0.1:$port/flaky.ts"), 'refused once, then answers');
	}

	public function testAvailableSendsTheLastFetchOptions(): void {
		$port = $this->startServer();
		(new GoliveDriver())->buildArgv($this->ctx(55, ['user_agent' => 'Needed-UA']));
		$this->assertTrue((new GoliveDriver())->available(55, "golive://127.0.0.1:$port/ua-only.ts"));
		@unlink(GoliveDriver::configPath(55));
		$this->assertFalse((new GoliveDriver())->available(55, "golive://127.0.0.1:$port/ua-only.ts"));
	}

	private function ctx(int $id, array $fetch = []): array {
		return [
			'stream_id' => $id, 'url' => "golive://prov.example/live/u/p/$id.ts", 'label' => '0', 'fetch' => $fetch,
			'hls' => ['dir' => STREAMS_PATH, 'playlist' => $id . '_.m3u8', 'segment_pattern' => $id . '_%d.ts', 'seg_time' => 10, 'list_size' => 6, 'delete_threshold' => 4],
			'ingest' => null, 'progress_path' => STREAMS_PATH . $id . '_.progress', 'errors_path' => STREAMS_PATH . $id . '.errors', 'supervised' => false,
		];
	}

	/** A PHP built-in server: an endless-looking TS, a non-TS 200, a 403 and a UA-gated TS. */
	private function startServer(): int {
		$dir = sys_get_temp_dir() . '/golive-srv-' . bin2hex(random_bytes(4));
		mkdir($dir);
		file_put_contents($dir . '/router.php', <<<'PHP'
<?php
$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$pkt = "\x47\x00\x00\x10" . str_repeat("\xff", 184);
$flaky = sys_get_temp_dir() . '/golive-flaky-' . $_SERVER['SERVER_PORT'];
if ($p === '/flaky.ts' && !file_exists($flaky)) {
	touch($flaky);
	http_response_code(503);
} elseif ($p === '/live.ts' || $p === '/flaky.ts' || ($p === '/ua-only.ts' && ($_SERVER['HTTP_USER_AGENT'] ?? '') === 'Needed-UA')) {
	header('Content-Type: video/mp2t');
	echo str_repeat($pkt, 400);
} elseif ($p === '/notts') {
	echo str_repeat('<html>', 500);
} else {
	http_response_code(403);
}
PHP);
		$sock = stream_socket_server('tcp://127.0.0.1:0');
		$port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
		fclose($sock);
		$this->server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $dir . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
		for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
			usleep(100000);
		}
		return $port;
	}

	public function testTheClockRepairOfAChannelIsKeptAndAutoIsTheDefault(): void {
		$rDb = new TestDb();
		$rDb->exec((string) file_get_contents(glob(dirname(__DIR__, 2) . '/src/Modules/golive_*/database.sql')[0]));
		\XcVm\Infrastructure\Database\DatabaseFactory::set($rDb);
		$this->assertSame('auto', \XcVm\Module\Golive\GoliveClockCommand::mode(12));
		\XcVm\Module\Golive\GoliveClockCommand::set(12, 'off');
		$this->assertSame('off', \XcVm\Module\Golive\GoliveClockCommand::mode(12));
		\XcVm\Module\Golive\GoliveClockCommand::set(12, 'auto');
		$this->assertSame(0, (int) $rDb->fetchValue('SELECT COUNT(*) FROM `golive_options`'), 'auto is the absence of a row');
	}

	public function testAnOnDemandStartIsNotProbedFirst(): void {
		defined('SERVER_ID') || define('SERVER_ID', 1);
		$rDb = new TestDb();
		$rDb->exec(\XcVm\Tests\Support\InstallSchema::table('streams_servers'));
		\XcVm\Infrastructure\Database\DatabaseFactory::set($rDb);
		$rDb->query('INSERT INTO `streams_servers` (`stream_id`, `server_id`, `on_demand`) VALUES (77, ?, 1), (78, ?, 0)', SERVER_ID, SERVER_ID);
		$d = new GoliveDriver();
		$this->assertTrue($d->available(77, 'golive://127.0.0.1:1/live.ts'), 'on demand: the engine checks the source itself, no second connection first');
		$this->assertFalse($d->available(78, 'golive://127.0.0.1:1/live.ts'), 'always on: still probed');
	}

	public function testTheStreamLogNeverShowsTheProviderAccount(): void {
		$C = \XcVm\Domain\Stream\StreamProcess::class;
		$this->assertSame('golives://bandookk.example:443/…', $C::sourceForLog('golives://bandookk.example:443/worldtvPetrus/4Qvkjjnp3X/24703.ts'));
		$this->assertSame('golive://1sn.example/…', $C::sourceForLog(' golive://1sn.example/live/user/pass/1.ts?token=x '));
		$this->assertSame('(source)', $C::sourceForLog('not a url'));
	}
}
