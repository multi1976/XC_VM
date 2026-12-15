<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Module\RestreamWatch\RestreamWatchOthers as O;
use XcVm\Module\RestreamWatch\RestreamWatchPage;
use XcVm\Module\RestreamWatch\RestreamWatchRules as R;
use XcVm\Module\RestreamWatch\RestreamWatchService as S;
use XcVm\Tests\Support\InstallSchema;

/**
 * Restream Watch: which new address of a protected restreamer line is added,
 * blocked, held for the administrator or taken as given up, and the line's
 * allowed IPs that follow.
 */
final class RestreamWatchTest extends TestCase {
	private const NOW = 1_800_000_000;
	private const LAVF = 'Lavf/60.16.100';
	private const VLC = 'VLC/3.0.20 LibVLC/3.0.20';
	private const LINE = 900;

	private static string $rDir;

	public static function setUpBeforeClass(): void {
		$rDir = glob(dirname(__DIR__, 2) . '/src/Modules/restream-watch_*')[0] ?? null;
		if ($rDir === null) {
			self::markTestSkipped('The restream-watch module is not in this tree.');
		}
		self::$rDir = $rDir;
		foreach (['RestreamWatchRules', 'RestreamWatchService', 'RestreamWatchPage', 'RestreamWatchOthers'] as $rClass) {
			require_once $rDir . '/' . $rClass . '.php';
		}
	}

	private static function config(array $rMore = []): array {
		return R::config($rMore);
	}

	private static function ip(string $rState, string $rSource, int $rFirstAgo, int $rLastAgo, int $rAttempts, bool $rTool): array {
		return ['state' => $rState, 'source' => $rSource, 'first_seen' => self::NOW - $rFirstAgo, 'last_seen' => self::NOW - $rLastAgo, 'attempts' => $rAttempts, 'tool' => $rTool];
	}

	private const OLD_LINE = ['enabled_at' => self::NOW - 7 * 86400];

	public function testANewServerThatKeepsTryingFromARestreamToolIsAdded(): void {
		$rIPs = [
			'192.0.2.1' => self::ip(R::ALLOWED, R::LEARNED, 86400 * 5, 60, 0, true),
			'198.51.100.7' => self::ip(R::PENDING, R::NEW, 240, 10, 12, true),
		];
		$this->assertSame(['198.51.100.7'], R::decide(self::OLD_LINE, $rIPs, self::NOW, self::config())['accept']);
	}

	public function testANewAddressThatHasNotTriedLongEnoughWaits(): void {
		$rIPs = ['198.51.100.7' => self::ip(R::PENDING, R::NEW, 90, 10, 9, true)];
		$rDo = R::decide(self::OLD_LINE, $rIPs, self::NOW, self::config());
		$this->assertSame([[], [], [], []], [$rDo['accept'], $rDo['block'], $rDo['hold'], $rDo['abandon']], 'many refusals in 80 seconds are a person clicking, not a panel that keeps trying');
	}

	public function testAPlayerIsHeldForTheAdministratorHoweverLongItTries(): void {
		$rIPs = ['203.0.113.50' => self::ip(R::PENDING, R::NEW, 900, 10, 40, false)];
		$this->assertSame(['203.0.113.50'], R::decide(self::OLD_LINE, $rIPs, self::NOW, self::config())['hold']);
	}

	public function testTwoNewAddressesWithinTheHourAreBothBlocked(): void {
		$rIPs = [
			'192.0.2.1' => self::ip(R::ALLOWED, R::LEARNED, 86400 * 5, 60, 0, true),
			'198.51.100.7' => self::ip(R::PENDING, R::NEW, 600, 10, 20, true),
			'198.51.100.8' => self::ip(R::PENDING, R::NEW, 300, 10, 20, true),
		];
		$rDo = R::decide(self::OLD_LINE, $rIPs, self::NOW, self::config());
		$this->assertSame(['198.51.100.7', '198.51.100.8'], $rDo['block']);
		$this->assertSame([], $rDo['accept']);
	}

	public function testAnAddressAddedEarlierInTheHourMakesTheNextOneABurst(): void {
		$rIPs = [
			'198.51.100.7' => self::ip(R::ALLOWED, R::NEW, 1800, 10, 5, true),
			'198.51.100.8' => self::ip(R::PENDING, R::NEW, 300, 10, 20, true),
		];
		$this->assertSame(['198.51.100.8'], R::decide(self::OLD_LINE, $rIPs, self::NOW, self::config())['block']);
	}

	public function testInTheFirstHoursServersTheListMissedAreLearnedOneByOne(): void {
		$rIPs = [
			'198.51.100.7' => self::ip(R::PENDING, R::NEW, 600, 10, 20, true),
			'198.51.100.8' => self::ip(R::PENDING, R::NEW, 300, 10, 20, true),
		];
		$rDo = R::decide(['enabled_at' => self::NOW - 3600], $rIPs, self::NOW, self::config());
		$this->assertSame(['198.51.100.7', '198.51.100.8'], $rDo['accept']);
	}

	public function testAnAddressThatStoppedTryingGaveUp(): void {
		$rIPs = ['203.0.113.50' => self::ip(R::PENDING, R::NEW, 7300, 3700, 2, false)];
		$this->assertSame(['203.0.113.50'], R::decide(self::OLD_LINE, $rIPs, self::NOW, self::config())['abandon']);
	}

	public function testToolsAreMatchedByPartOfTheNameAndTheSettingsAreChecked(): void {
		$rConfig = self::config(['attempts' => '0', 'minutes' => 'x', 'tools' => "Lavf,\n mycustom "]);
		$this->assertSame(1, $rConfig['attempts']);
		$this->assertSame(R::DEFAULTS['minutes'], $rConfig['minutes']);
		$this->assertTrue(R::isTool(self::LAVF, $rConfig));
		$this->assertTrue(R::isTool('MyCustom-Restreamer 2', $rConfig));
		$this->assertFalse(R::isTool(self::VLC, $rConfig));
		$this->assertFalse(R::isTool('', $rConfig));
	}

	public function testTheFirstListIsTheAddressesThatCarryTheLine(): void {
		$rSessions = [
			['user_ip' => '192.0.2.1', 'date_start' => self::NOW - 86400 * 3, 'date_end' => self::NOW - 86400 * 2, 'user_agent' => self::LAVF, 'isp' => 'Hetzner', 'geoip_country_code' => 'DE'],
			['user_ip' => '203.0.113.50', 'date_start' => self::NOW - 7200, 'date_end' => self::NOW - 6000, 'user_agent' => self::VLC],
		];
		$rOut = R::proposal($rSessions, ['192.0.2.9'], self::NOW);
		$this->assertSame(['192.0.2.1', '192.0.2.9', '203.0.113.50'], array_column($rOut, 'ip'));
		$this->assertSame([true, true, false], array_column($rOut, 'proposed'), '24 hours and connected-now are chosen; 20 minutes in VLC is not');
		$this->assertSame(24.0, $rOut[0]['hours']);
	}

	/** A database with one restreamer line that two servers use. */
	private function database(): TestDb {
		defined('SERVER_ID') || define('SERVER_ID', 1);
		$rDb = new TestDb();
		foreach (['lines', 'users', 'lines_live', 'lines_activity', 'lines_logs', 'servers'] as $rTable) {
			$rDb->exec(InstallSchema::table($rTable));
		}
		foreach (array_filter(array_map('trim', explode(";\n", (string) file_get_contents(self::$rDir . '/database.sql')))) as $rStatement) {
			$rDb->exec($rStatement);
		}
		DatabaseFactory::set($rDb);
		S::useSignal(static function (int $rUserID): void {
		});
		S::useGeo(static fn (string $rIP): array => ['isp' => str_starts_with($rIP, '198.') ? 'Contabo' : 'Hetzner', 'country' => 'DE']);
		$rDb->query('INSERT INTO `users` (`id`, `username`, `password`, `member_group_id`) VALUES (2, ?, ?, 2)', 'reseller1', 'x');
		$rDb->query('INSERT INTO `lines` (`id`, `member_id`, `username`, `password`, `exp_date`, `enabled`, `admin_enabled`, `is_restreamer`, `max_connections`, `allowed_ips`, `bouquet`, `allowed_outputs`) VALUES (?, 2, ?, ?, ?, 1, 1, 1, 100, ?, ?, ?)', self::LINE, 'partner', 'secret', time() + 86400, '[]', '[]', '[1]');
		foreach (['192.0.2.1', '192.0.2.2'] as $rIP) {
			$rDb->query('INSERT INTO `lines_activity` (`user_id`, `stream_id`, `user_ip`, `user_agent`, `date_start`, `date_end`, `isp`) VALUES (?, 1, ?, ?, ?, ?, ?)', self::LINE, $rIP, self::LAVF, time() - 86400 * 2, time() - 3600, 'Hetzner');
		}
		return $rDb;
	}

	private static function refuse(TestDb $rDb, string $rIP, string $rUA, int $rAgo): void {
		$rDb->query('INSERT INTO `lines_logs` (`stream_id`, `user_id`, `client_status`, `user_agent`, `ip`, `date`) VALUES (1, ?, ?, ?, ?, ?)', self::LINE, 'IP_BAN', $rUA, $rIP, time() - $rAgo);
	}

	private static function allowed(TestDb $rDb): array {
		return R::decodeIPs((string) $rDb->fetchValue('SELECT `allowed_ips` FROM `lines` WHERE `id` = ?', self::LINE));
	}

	private static function state(TestDb $rDb, string $rIP): string {
		return (string) $rDb->fetchValue('SELECT `state` FROM `restream_watch_ips` WHERE `user_id` = ? AND `ip` = ?', self::LINE, $rIP);
	}

	public function testProtectionLearnsOneServerBlocksASharedBurstAndGivesTheLineBack(): void {
		$rDb = $this->database();
		$rNow = time();
		S::run($rNow);
		$this->assertSame(['192.0.2.1', '192.0.2.2'], array_column(array_filter(S::proposal(self::LINE, $rNow), static fn (array $r): bool => $r['proposed']), 'ip'));
		$this->assertNull(S::enable(self::LINE, ['192.0.2.1', '192.0.2.2'], 1, $rNow - 3 * 86400));
		$this->assertSame(['192.0.2.1', '192.0.2.2'], self::allowed($rDb));

		// A third server of the partner keeps trying from ffmpeg: added.
		foreach ([300, 200, 100, 20] as $rAgo) {
			self::refuse($rDb, '198.51.100.7', self::LAVF, $rAgo);
		}
		self::refuse($rDb, '203.0.113.50', self::VLC, 30);
		$rOut = S::run($rNow);
		$this->assertSame([5, 1, 1, 0], [$rOut['refusals'], $rOut['blocked'], $rOut['held'], $rOut['abandoned']]);
		$this->assertSame(0, $rOut['accepted'], 'a player tried within the same hour: two new addresses, so the server is not added either');
		$this->assertSame(['blocked', 'held'], [self::state($rDb, '198.51.100.7'), self::state($rDb, '203.0.113.50')]);
		$this->assertSame(['192.0.2.1', '192.0.2.2'], self::allowed($rDb), 'the known servers carry on');
		$this->assertSame(1, S::attention($rNow)['red']);

		// The administrator lets the server in; someone edits the line by hand.
		$this->assertNull(S::allow(self::LINE, '198.51.100.7', 1, $rNow));
		$this->assertSame(['192.0.2.1', '192.0.2.2', '198.51.100.7'], self::allowed($rDb));
		$rDb->query('UPDATE `lines` SET `allowed_ips` = ? WHERE `id` = ?', json_encode(['192.0.2.1', '198.51.100.7', '192.0.2.99']), self::LINE);
		S::run($rNow);
		$this->assertSame(['removed', 'allowed'], [self::state($rDb, '192.0.2.2'), self::state($rDb, '192.0.2.99')], 'the line\'s own list is the truth');
		self::refuse($rDb, '192.0.2.2', self::LAVF, 5);
		S::run($rNow);
		$this->assertSame('removed', self::state($rDb, '192.0.2.2'), 'an address taken off by hand is not learned again');

		$rHtml = RestreamWatchPage::line(self::LINE, $rNow, true) . RestreamWatchPage::lines(S::lines(), S::attention($rNow));
		$this->assertStringContainsString('New addresses blocked', $rHtml);
		$this->assertStringContainsString('Contabo, DE, Lavf/60.16.100', $rHtml);
		$this->assertStringContainsString('Turn protection off', $rHtml);

		S::disable(self::LINE, 1, $rNow);
		$this->assertSame(['192.0.2.99'], self::allowed($rDb), 'off: the line keeps only what was set by hand');
		$this->assertFalse(S::watched(self::LINE));
	}

	public function testOneNewServerAloneIsAddedAndAnUnusedOneIsTakenOff(): void {
		$rDb = $this->database();
		$rNow = time();
		S::run($rNow);
		S::enable(self::LINE, ['192.0.2.1', '192.0.2.2'], 1, $rNow - 40 * 86400);
		$rDb->query('UPDATE `restream_watch_ips` SET `last_seen` = ? WHERE `ip` = ?', $rNow - 35 * 86400, '192.0.2.2');
		$rDb->query('UPDATE `lines_activity` SET `date_end` = ? WHERE `user_ip` = ?', $rNow - 35 * 86400, '192.0.2.2');
		foreach ([400, 250, 100] as $rAgo) {
			self::refuse($rDb, '198.51.100.7', self::LAVF, $rAgo);
		}
		$rOut = S::run($rNow);
		$this->assertSame([1, 1], [$rOut['accepted'], $rOut['expired']]);
		$this->assertSame(['192.0.2.1', '198.51.100.7'], self::allowed($rDb));
		$this->assertSame(['expired', 'added'], array_slice(array_column(S::events(10, self::LINE), 'kind'), 0, 2));
	}

	public function testProtectionNeedsAnAddress(): void {
		$this->database();
		$this->assertNotNull(S::enable(self::LINE, ['not-an-ip'], 1, time()));
	}

	public function testResaleIsTooManyAddressesOrSeveralCountriesWithinTheWindow(): void {
		$rConfig = self::config();
		$rRow = static fn (string $rIP, string $rCC, int $rAgo): array => ['ip' => $rIP, 'country' => $rCC, 'last_seen' => self::NOW - $rAgo];
		$this->assertNull(R::resale([$rRow('203.0.113.1', 'AL', 60), $rRow('203.0.113.2', 'AL', 120), $rRow('203.0.113.3', 'AL', 600)], 1, self::NOW, $rConfig), 'a phone moving between Wi-Fi and 4G: 3 addresses on 1 connection is within the margin');
		$rFour = [$rRow('203.0.113.1', 'AL', 60), $rRow('203.0.113.2', 'AL', 60), $rRow('203.0.113.3', 'AL', 60), $rRow('203.0.113.4', 'AL', 60)];
		$this->assertSame(['ips' => ['203.0.113.1', '203.0.113.2', '203.0.113.3', '203.0.113.4'], 'countries' => ['AL']], R::resale($rFour, 1, self::NOW, $rConfig));
		$this->assertNull(R::resale($rFour, 2, self::NOW, $rConfig), 'two connections: four addresses are within the margin');
		$this->assertSame(['AL', 'IT'], R::resale([$rRow('203.0.113.1', 'AL', 60), $rRow('198.51.100.1', 'it', 300)], 1, self::NOW, $rConfig)['countries']);
		$this->assertNull(R::resale([$rRow('203.0.113.1', 'AL', 60), $rRow('198.51.100.1', 'IT', 7200)], 1, self::NOW, $rConfig), 'outside the window');
	}

	public function testAPanelIsKnownByItsXtreamAnswer(): void {
		$this->assertSame('Xtream Codes API', R::panelAnswer('{"user_info":{"auth":0}}'));
		$this->assertSame('Xtream Codes API', R::panelAnswer('{"server_info":{"url":"x"},"user_info":{}}'));
		$this->assertSame('', R::panelAnswer('<html>It works!</html>'));
		$this->assertSame('', R::panelAnswer('{"status":"ok"}'));
		$this->assertSame([80, 8080, 25461], R::ports('80, 8080 25461, 0, 70000, x, 80'));
		$this->assertTrue(R::probeable('8.8.8.8', []));
		$this->assertFalse(R::probeable('8.8.8.8', ['8.8.8.8']), 'one of the panel\'s own servers');
		$this->assertFalse(R::probeable('192.168.1.5', []));
		$this->assertSame(self::config()['probe_ports'], R::config(['probe_ports' => 'nothing'])['probe_ports'], 'a list with no port keeps the default');
	}

	public function testTheProbeFindsAPanelAndNothingElse(): void {
		$rRouter = tempnam(sys_get_temp_dir(), 'rw') . '.php';
		file_put_contents($rRouter, '<?php header("Content-Type: application/json"); echo json_encode(["user_info" => ["auth" => 0], "server_info" => ["url" => "x"]]);');
		$rPort = 20000 + random_int(0, 20000);
		$rProc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $rPort, $rRouter], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $rPipes);
		try {
			for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $rPort) === false; $i++) {
				usleep(100000);
			}
			$rOut = O::probe(['127.0.0.1'], [1, $rPort]);
			$this->assertSame(['127.0.0.1' => ['port' => $rPort, 'what' => 'Xtream Codes API']], $rOut);
			$this->assertSame([], O::probe(['127.0.0.1'], [1]), 'nothing listening');
		} finally {
			proc_terminate($rProc);
			@unlink($rRouter);
		}
	}

	public function testTheOtherLinesGiveAlertsOnly(): void {
		$rDb = $this->database();
		$rNow = time();
		$rDb->query('INSERT INTO `lines` (`id`, `member_id`, `username`, `password`, `exp_date`, `enabled`, `admin_enabled`, `is_restreamer`, `max_connections`, `allowed_ips`, `bouquet`, `allowed_outputs`) VALUES (901, 2, ?, ?, ?, 1, 1, 0, 1, ?, ?, ?)', 'client1', 'x', $rNow + 86400, '[]', '[]', '[1]');
		$rDb->query('INSERT INTO `servers` (`id`, `server_name`, `server_ip`, `is_main`) VALUES (1, ?, ?, 1)', 'main', '9.9.9.9');
		$rLive = [
			['user_id' => 901, 'user_ip' => '8.8.4.4', 'user_agent' => 'VLC/3.0.20', 'geoip_country_code' => 'AL', 'isp' => 'ALBtelecom'],
			['user_id' => 901, 'user_ip' => '1.1.1.1', 'user_agent' => 'Lavf/60.16.100', 'geoip_country_code' => 'IT', 'isp' => 'Contabo'],
			['user_id' => 901, 'user_ip' => '9.9.9.9', 'user_agent' => 'okhttp', 'geoip_country_code' => 'DE', 'isp' => 'Hetzner'],
			['user_id' => self::LINE, 'user_ip' => '1.0.0.1', 'user_agent' => 'Lavf/60.16.100', 'geoip_country_code' => 'FR', 'isp' => 'OVH'],
		];
		O::useLive(static fn (): array => $rLive);
		$rAsked = [];
		O::useProbe(static function (array $rIPs, array $rPorts) use (&$rAsked): array {
			$rAsked = $rIPs;
			return ['1.1.1.1' => ['port' => 8080, 'what' => 'Xtream Codes API']];
		});
		try {
			$rOut = O::run($rNow, self::config());
			$this->assertSame(['seen' => 3, 'probed' => 2, 'tool' => 1, 'resale' => 1, 'hidden' => 1], $rOut, 'the restreamer line is not looked at; the panel\'s own server is not asked');
			$this->assertEqualsCanonicalizing(['8.8.4.4', '1.1.1.1'], $rAsked);
			$rEvents = S::events(10, 901);
			$this->assertEqualsCanonicalizing(['hidden', 'resale', 'tool'], array_column($rEvents, 'kind'));
			$rByKind = array_column($rEvents, null, 'kind');
			$this->assertSame('red', $rByKind['hidden']['level']);
			$this->assertStringContainsString('port 8080', $rByKind['hidden']['detail']);
			$this->assertStringContainsString('3 addresses (the line has 1 connection) in 3 countries (AL, DE, IT)', $rByKind['resale']['detail']);
			$this->assertSame(['seen' => 3, 'probed' => 0, 'tool' => 0, 'resale' => 0, 'hidden' => 0], O::run($rNow + 60, self::config()), 'each alert once; the addresses are asked once a day');
			$this->assertSame('[]', (string) $rDb->fetchValue('SELECT `allowed_ips` FROM `lines` WHERE `id` = 901'), 'nothing is refused');
			$this->assertSame(['seen' => 0, 'probed' => 0, 'tool' => 0, 'resale' => 0, 'hidden' => 0], O::run($rNow, self::config(['watch_others' => 0])));
			$rHtml = RestreamWatchPage::events(S::events(), true, true);
			$this->assertStringContainsString('Hidden restreamer', $rHtml);
			$this->assertStringContainsString('./line?id=901', $rHtml);
		} finally {
			O::useLive(null);
			O::useProbe(null);
		}
	}
}
