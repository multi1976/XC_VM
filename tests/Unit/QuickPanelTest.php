<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Config\ConstantsInitializer;
use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Bouquet\BouquetService;
use XcVm\Domain\Device\MagService;
use XcVm\Domain\Line\LineService;
use XcVm\Domain\Stream\ConnectionTracker;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Module\QuickPanel\QuickPanelPage;
use XcVm\Module\QuickPanel\QuickPanelService;
use XcVm\Tests\Support\InstallSchema;

/**
 * Quick Panel (phone page): what a line search finds and shows, a new line
 * made from a package through the core's own LineService::process, an
 * extension through LineService::massEdit, and the streams listed as down.
 */
final class QuickPanelTest extends TestCase {
	private const NOW = 1_780_000_000;

	private TestDb $rDb;
	private array $rBefore = [];

	public static function setUpBeforeClass(): void {
		$rDir = glob(dirname(__DIR__, 2) . '/src/Modules/quick-panel_*')[0] ?? null;
		if ($rDir === null) {
			self::markTestSkipped('The quick-panel module is not in this tree.');
		}
		require_once $rDir . '/QuickPanelService.php';
		require_once $rDir . '/QuickPanelPage.php';
	}

	protected function setUp(): void {
		foreach (ConstantsInitializer::statuses() + ['SERVER_ID' => 1] as $rName => $rValue) {
			defined($rName) || define($rName, $rValue);
		}
		$this->rDb = new TestDb();
		foreach (['users', 'users_groups', 'lines', 'lines_live', 'bouquets', 'signals', 'users_packages', 'streams', 'streams_servers', 'servers'] as $rTable) {
			$this->rDb->exec(InstallSchema::table($rTable));
		}
		$this->rDb->exec(InstallSchema::migration('024_add_custom_data_to_lines'));
		$this->rDb->exec("INSERT INTO `users_groups` (`group_id`, `group_name`, `is_admin`, `is_reseller`, `allowed_pages`) VALUES (1, 'Administrators', 1, 0, '[]')");
		$this->rDb->exec("INSERT INTO `users` (`id`, `username`, `member_group_id`, `status`, `timezone`) VALUES (1, 'admin', 1, 1, '')");
		$this->rDb->exec("INSERT INTO `bouquets` (`id`, `bouquet_name`, `bouquet_order`) VALUES (1, 'Shqip', 1), (2, 'Sport', 2), (3, 'Film', 3)");

		$this->rBefore = ['rServers' => $GLOBALS['rServers'] ?? null, 'settings' => SettingsManager::getAll()];
		$GLOBALS['rServers'] = [1 => ['is_main' => 1]];
		SettingsManager::set(['enable_cache' => 0, 'redis_handler' => 0, 'cluster_kill_on_line_disable' => 1]);
		$GLOBALS['db'] = $this->rDb;
		DatabaseFactory::set($this->rDb);
		foreach ([BouquetService::class, LineService::class, ConnectionTracker::class, MagService::class] as $rClass) {
			$rOwn = new ReflectionProperty($rClass, 'db');
			$this->rBefore[$rClass] = $rOwn->getValue();
			$rOwn->setValue(null, $this->rDb);
		}
		$GLOBALS['rUserInfo'] = ['id' => 1, 'member_group_id' => 1];
		$GLOBALS['rAdminUserInfo'] = $GLOBALS['rUserInfo'];
		$GLOBALS['rPermissions'] = ['is_admin' => 1, 'advanced' => []];
	}

	protected function tearDown(): void {
		foreach ([BouquetService::class, LineService::class, ConnectionTracker::class, MagService::class] as $rClass) {
			(new ReflectionProperty($rClass, 'db'))->setValue(null, $this->rBefore[$rClass]);
		}
		DatabaseFactory::reset();
		SettingsManager::set($this->rBefore['settings']);
		$GLOBALS['rServers'] = $this->rBefore['rServers'];
		unset($GLOBALS['db'], $GLOBALS['rUserInfo'], $GLOBALS['rAdminUserInfo'], $GLOBALS['rPermissions']);
	}

	private function line(int $rID, string $rUser, ?int $rExp, array $rExtra = []): void {
		$rRow = $rExtra + ['id' => $rID, 'member_id' => 1, 'username' => $rUser, 'password' => 'p' . $rID, 'exp_date' => $rExp, 'enabled' => 1, 'admin_enabled' => 1,
			'bouquet' => '[1]', 'allowed_outputs' => '[1]', 'max_connections' => 2, 'is_mag' => 0, 'is_e2' => 0, 'created_at' => self::NOW - 86400, 'last_activity' => self::NOW - $rID];
		$this->rDb->query('INSERT INTO `lines` (`' . implode('`, `', array_keys($rRow)) . '`) VALUES (' . implode(', ', array_fill(0, count($rRow), '?')) . ')', ...array_values($rRow));
	}

	public function testStatusOfALine(): void {
		$this->assertSame('active', QuickPanelService::status(['exp_date' => self::NOW + 10], self::NOW));
		$this->assertSame('active', QuickPanelService::status(['exp_date' => null], self::NOW), 'no expiry');
		$this->assertSame('expired', QuickPanelService::status(['exp_date' => self::NOW], self::NOW));
		$this->assertSame('disabled', QuickPanelService::status(['exp_date' => self::NOW - 5, 'enabled' => 0], self::NOW));
		$this->assertSame('banned', QuickPanelService::status(['exp_date' => self::NOW + 5, 'enabled' => 0, 'admin_enabled' => 0], self::NOW));
	}

	public function testSearchFindsByUsernameNoteOrContactExactFirstAndSkipsBoxes(): void {
		$this->line(1, 'arben_tv', self::NOW + 20 * 86400, ['admin_notes' => 'Arben, Durrës']);
		$this->line(2, 'arben', self::NOW - 86400);
		$this->line(3, 'mira', self::NOW + 86400, ['contact' => '+355 69 arben']);
		$this->line(4, 'arben_mag', self::NOW + 86400, ['is_mag' => 1]);
		$this->line(5, 'a%b_c', self::NOW + 86400);
		$this->rDb->exec('INSERT INTO `lines_live` (`user_id`, `stream_id`, `hls_end`) VALUES (1, 9, 0), (1, 9, 1)');

		$rFound = QuickPanelService::search('arben', self::NOW);
		$this->assertSame(['arben', 'arben_tv', 'mira'], array_column($rFound, 'username'), 'exact username first, then by last activity; no MAG');
		$this->assertSame('expired', $rFound[0]['status']);
		$this->assertSame(-1, $rFound[0]['days_left']);
		$this->assertSame(1, $rFound[1]['connections'], 'only open connections');
		$this->assertSame(20, $rFound[1]['days_left']);
		$this->assertSame(['a%b_c'], array_column(QuickPanelService::search('%b_', self::NOW), 'username'), 'LIKE wildcards are literal');
		$this->assertSame([], QuickPanelService::search('  ', self::NOW));
	}

	public function testLineCardShowsWhoIsWatchingAndKeepsTextRaw(): void {
		$this->line(7, 'besa', self::NOW + 3 * 86400, ['admin_notes' => 'Besa <Tiranë> & co']);
		$this->rDb->exec("INSERT INTO `streams` (`id`, `type`, `stream_display_name`) VALUES (9, 1, 'RTSH 1 HD')");
		$this->rDb->exec("INSERT INTO `lines_live` (`user_id`, `stream_id`, `user_ip`, `geoip_country_code`, `user_agent`, `date_start`, `hls_end`) VALUES (7, 9, '10.1.1.1', 'AL', 'TiviMate/5.0', " . (self::NOW - 600) . ', 0)');
		$rLine = QuickPanelService::line(7, self::NOW);
		$this->assertSame('Besa <Tiranë> & co', $rLine['note'], 'raw: the page escapes it');
		$this->assertSame('p7', $rLine['password']);
		$this->assertSame([['channel' => 'RTSH 1 HD', 'ip' => '10.1.1.1', 'country' => 'AL', 'player' => 'TiviMate/5.0', 'since' => self::NOW - 600]], $rLine['live']);
		$this->assertNull(QuickPanelService::line(999, self::NOW));
	}

	public function testANewLineFromAPackageGoesThroughTheCoreLineService(): void {
		$this->rDb->exec("INSERT INTO `users_packages` (`id`, `package_name`, `is_official`, `is_line`, `official_duration`, `official_duration_in`, `bouquets`, `output_formats`, `max_connections`, `is_isplock`, `groups`, `addon_packages`)
			VALUES (4, '1 muaj, 2 lidhje', 1, 1, 1, 'months', '[1,3]', '[1,2]', 2, 1, '[1]', '[]'), (5, 'Mag', 1, 0, 1, 'months', '[1]', '[1]', 1, 0, '[1]', '[]'), (6, 'Trial', 0, 1, 1, 'days', '[1]', '[1]', 1, 0, '[1]', '[]')");
		$this->assertSame(['1 muaj, 2 lidhje'], array_column(QuickPanelService::packages(), 'name'), 'official line packages only');
		$this->assertNull(QuickPanelService::lineDataFromPackage(5, '', '', '', '', self::NOW), 'not a line package');

		$rData = QuickPanelService::lineDataFromPackage(4, 'klienti1', '', 'Shënim', '+355 69 111', time());
		$rResult = LineService::process($rData);
		$this->assertSame(STATUS_SUCCESS, $rResult['status'], json_encode($rResult));
		$this->rDb->query('SELECT * FROM `lines` WHERE `id` = ?', $rResult['data']['insert_id']);
		$rRow = $this->rDb->get_raw_row();
		$this->assertSame('klienti1', $rRow['username']);
		$this->assertSame(10, strlen($rRow['password']), 'generated by the core');
		$this->assertSame('[1,3]', $rRow['bouquet']);
		$this->assertSame('[1,2]', $rRow['allowed_outputs']);
		$this->assertSame(2, (int) $rRow['max_connections']);
		$this->assertSame(4, (int) $rRow['package_id']);
		$this->assertSame(1, (int) $rRow['is_isplock']);
		$this->assertSame(1, (int) $rRow['member_id'], 'owned by the admin who made it');
		$this->assertSame('Shënim', $rRow['admin_notes']);
		$this->assertEqualsWithDelta(strtotime('+1 months'), (int) $rRow['exp_date'], 5);

		$rAgain = LineService::process(QuickPanelService::lineDataFromPackage(4, 'klienti1', '', '', '', time()));
		$this->assertSame(STATUS_EXISTS_USERNAME, $rAgain['status']);
	}

	public function testExtendFromExpiryOrFromNowThroughMassEdit(): void {
		$this->assertSame((int) strtotime('+3 months', self::NOW + 86400), QuickPanelService::extendedExpiry(self::NOW + 86400, 3, self::NOW), 'from a future expiry');
		$this->assertSame((int) strtotime('+1 months', self::NOW), QuickPanelService::extendedExpiry(self::NOW - 999, 1, self::NOW), 'from now once expired');
		$this->assertNull(QuickPanelService::extendedExpiry(null, 1, self::NOW), 'never expires');
		$this->assertNull(QuickPanelService::extendedExpiry(self::NOW, 2, self::NOW), 'only 1, 3, 6, 12');

		$this->line(11, 'drita', self::NOW + 86400);
		$this->line(12, 'pa_skadim', null);
		$rNow = time();
		$this->rDb->exec('UPDATE `lines` SET `exp_date` = ' . ($rNow + 86400) . ' WHERE `id` = 11');
		$rResult = QuickPanelService::extend(11, 12, $rNow);
		$this->assertTrue($rResult['ok']);
		$this->rDb->query('SELECT `exp_date` FROM `lines` WHERE `id` = 11');
		$this->assertSame((int) strtotime('+12 months', $rNow + 86400), (int) $this->rDb->get_raw_row()['exp_date']);
		$this->assertFalse(QuickPanelService::extend(12, 1, $rNow)['ok']);
		$this->assertFalse(QuickPanelService::extend(404, 1, $rNow)['ok']);
	}

	public function testDownStreamsAreThoseWithoutAProducerThatAreNotStopped(): void {
		$this->rDb->exec("INSERT INTO `servers` (`id`, `server_name`) VALUES (1, 'Main Server')");
		$this->rDb->exec("INSERT INTO `streams` (`id`, `type`, `stream_display_name`) VALUES (1, 1, 'Up'), (2, 1, 'Down'), (3, 1, 'Stopped'), (4, 2, 'A movie')");
		$this->rDb->exec('INSERT INTO `streams_servers` (`stream_id`, `server_id`, `pid`, `monitor_pid`, `stream_status`) VALUES (1, 1, 100, NULL, 0), (2, 1, NULL, NULL, 1), (3, 1, NULL, NULL, 0), (4, 1, NULL, NULL, 1)');
		$this->assertSame([['stream_id' => 2, 'server_id' => 1, 'name' => 'Down', 'server' => 'Main Server']], QuickPanelService::downStreams());
	}

	public function testThePageCarriesItsTokenSafely(): void {
		$rHtml = QuickPanelPage::render(['token' => 'abc', 'site_url' => 'http://x/</script><b>', 'can' => ['add' => true, 'edit' => false, 'live' => true, 'streams' => true, 'restart' => false]]);
		$this->assertStringContainsString('"token":"abc"', $rHtml);
		$this->assertStringNotContainsString('</script><b>', $rHtml, 'config is JSON-escaped inside the script');
		$this->assertStringContainsString('name="viewport"', $rHtml);
	}
}
