<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Module\MagSecurity\MagSecurityAnalyzer;
use XcVm\Module\MagSecurity\MagSecurityPage;
use XcVm\Tests\Support\InstallSchema;

/**
 * MAG Security: when a refused box means a MAC someone else has, when an
 * address scans, which devices are open, and what the page shows of them.
 */
final class MagSecurityTest extends TestCase {
	private const NOW = 1_800_000_000;
	private const HOME = ['ip' => '203.0.113.9', 'country' => 'AL', 'isp' => 'Vodafone Albania'];
	private const AWAY = ['ip' => '198.51.100.20', 'country' => 'IT', 'isp' => 'Telecom Italia'];

	public static function setUpBeforeClass(): void {
		$rDir = glob(dirname(__DIR__, 2) . '/src/Modules/mag-security_*')[0] ?? null;
		if ($rDir === null) {
			self::markTestSkipped('The mag-security module is not in this tree.');
		}
		foreach (['MagSecurityRepository', 'MagSecurityAnalyzer', 'MagSecurityPage'] as $rClass) {
			require_once $rDir . '/' . $rClass . '.php';
		}
	}

	/** A `mag_portal_log` row. */
	private static function event(string $rEvent, int $rAgo, array $rFrom, array $rMore = []): array {
		return $rMore + ['time' => self::NOW - $rAgo, 'event' => $rEvent, 'mag_id' => 7, 'mac_hash' => '', 'sn_tail' => '', 'stb_type' => 'MAG250', 'firmware' => '', 'detail' => ''] + $rFrom;
	}

	private static function device(array $rMore = []): array {
		return $rMore + ['mag_id' => 7, 'user_id' => 900, 'mac' => '00:1A:79:00:00:07', 'ip' => self::HOME['ip'], 'sn' => 'SN000007', 'device_id' => 'ABC', 'lock_device' => 0, 'last_active' => self::NOW - 600, 'enabled' => 1];
	}

	public function testAnotherSerialFromAnotherCountryWhileTheCustomerWatchesIsAStolenMac(): void {
		$rEvents = [
			self::event('login_ok', 3600 * 5, self::HOME),
			self::event('refused_sn', 3600, self::AWAY, ['sn_tail' => '0099']),
		];
		$f = MagSecurityAnalyzer::device(self::device(), $rEvents, [], self::NOW);

		$this->assertSame('stolen', $f['level']);
		$this->assertStringContainsString('IT, Telecom Italia', $f['why']);
		$this->assertStringContainsString('AL, Vodafone Albania', $f['why']);
		$this->assertSame(['0099'], $f['sn_tails']);
	}

	public function testARefusalFromTheCustomersOwnHomeIsNotAStolenMac(): void {
		$rEvents = [
			self::event('login_ok', 3600 * 5, self::HOME),
			self::event('refused_sn', 3600, self::HOME + ['ip' => '203.0.113.10'], ['sn_tail' => '1234']),
		];
		$this->assertSame('ok', MagSecurityAnalyzer::device(self::device(), $rEvents, [], self::NOW)['level'], 'a new box at home is the customer\'s');
	}

	public function testARefusalElsewhereWhenTheCustomerHasNotUsedTheBoxForDaysIsNotStolenButCounts(): void {
		$rEvents = [self::event('refused_sn', 3600, self::AWAY), self::event('refused_sn', 1800, self::AWAY), self::event('refused_lock', 900, self::AWAY)];
		$f = MagSecurityAnalyzer::device(self::device(['last_active' => self::NOW - 10 * 86400]), $rEvents, [], self::NOW);

		$this->assertSame('suspicious', $f['level'], 'three refusals in 24 hours');
		$this->assertSame(3, $f['refusals']);
		$this->assertSame(['refused_sn' => 2, 'refused_lock' => 1], $f['reasons']);
	}

	public function testAWatchingCustomerMakesARefusalElsewhereStolenEvenWithoutAPortalLogin(): void {
		$f = MagSecurityAnalyzer::device(self::device(['last_active' => self::NOW - 10 * 86400]), [self::event('refused_lock', 600, self::AWAY, ['detail' => 'device_id changed'])], [self::HOME], self::NOW);

		$this->assertSame('stolen', $f['level']);
		$this->assertStringContainsString('device_id changed', $f['why']);
		$this->assertTrue($f['online']);
	}

	public function testABoxRefusedForItsTypeIsNotAClaimOnTheMac(): void {
		$f = MagSecurityAnalyzer::device(self::device(), [self::event('login_ok', 7200, self::HOME), self::event('refused_type', 600, self::AWAY)], [], self::NOW);
		$this->assertSame('ok', $f['level'], 'a box or firmware the panel does not allow says nothing about who has the MAC');
	}

	public function testWithoutGeoIpAnotherNetworkIsElsewhere(): void {
		$rHome = ['country' => '', 'isp' => '', 'net' => '203.0.113.0/24'];
		$this->assertTrue(MagSecurityAnalyzer::elsewhere(['ip' => '198.51.100.20', 'country' => '', 'isp' => ''], $rHome));
		$this->assertFalse(MagSecurityAnalyzer::elsewhere(['ip' => '203.0.113.77', 'country' => '', 'isp' => ''], $rHome));
	}

	public function testABoxTakingTheDeviceFromElsewhereAfterAResetIsFlagged(): void {
		$rEvents = [
			self::event('login_ok', 86400 * 3, self::HOME),
			self::event('reset', 86400, ['ip' => '192.0.2.10', 'country' => '', 'isp' => ''], ['detail' => 'binding reset by reseller1']),
			self::event('bind_sn', 3600, self::AWAY),
		];
		$f = MagSecurityAnalyzer::device(self::device(['last_active' => self::NOW - 3600]), $rEvents, [], self::NOW);
		$this->assertSame('replaced', $f['level']);
		$this->assertStringContainsString('IT, Telecom Italia', $f['why']);

		$rHomeAgain = [$rEvents[0], $rEvents[1], self::event('bind_sn', 3600, self::HOME + ['ip' => '203.0.113.50'])];
		$this->assertSame('ok', MagSecurityAnalyzer::device(self::device(), $rHomeAgain, [], self::NOW)['level'], 'the customer\'s new box at home');
	}

	public function testExposedAndForgottenDevices(): void {
		$this->assertSame('no device lock', MagSecurityAnalyzer::exposed(self::device()));
		$this->assertSame('', MagSecurityAnalyzer::exposed(self::device(['lock_device' => 1])));
		$this->assertStringStartsWith('never used', MagSecurityAnalyzer::exposed(self::device(['sn' => '', 'last_active' => 0, 'device_id' => ''])));
		$this->assertTrue(MagSecurityAnalyzer::forgotten(self::device(['last_active' => self::NOW - 90 * 86400]), self::NOW));
		$this->assertFalse(MagSecurityAnalyzer::forgotten(self::device(['last_active' => self::NOW - 90 * 86400, 'enabled' => 0]), self::NOW), 'a line that is off is not left open');
	}

	public function testScannersAndAddressesWithAList(): void {
		$rEvents = [];
		for ($i = 0; $i < MagSecurityAnalyzer::SCANNER_MACS_HOUR; $i++) {
			$rEvents[] = self::event('unknown_mac', 3000 - $i * 10, ['ip' => '192.0.2.66', 'country' => 'NL', 'isp' => 'Hosting BV'], ['mag_id' => null, 'mac_hash' => 'h' . $i]);
		}
		foreach ([7, 8, 9] as $rID) {
			$rEvents[] = self::event('refused_sn', 1000 - $rID, ['ip' => '192.0.2.77', 'country' => 'NL', 'isp' => 'Hosting BV'], ['mag_id' => $rID]);
		}
		$rEvents[] = self::event('unknown_mac', 500, self::HOME, ['mag_id' => null, 'mac_hash' => 'typo']);
		usort($rEvents, static fn (array $a, array $b): int => $a['time'] <=> $b['time']);

		$rOut = MagSecurityAnalyzer::scanners($rEvents, ['192.0.2.66' => true], self::NOW);

		$this->assertSame(['192.0.2.77', '192.0.2.66'], array_keys($rOut), 'an address with a list of the panel\'s MACs first; one mistyped MAC is no scanner');
		$this->assertSame(['list', 3, [7, 8, 9]], [$rOut['192.0.2.77']['level'], $rOut['192.0.2.77']['hits'], $rOut['192.0.2.77']['devices']]);
		$this->assertSame(['scanner', MagSecurityAnalyzer::SCANNER_MACS_HOUR, true], [$rOut['192.0.2.66']['level'], $rOut['192.0.2.66']['worst_hour'], $rOut['192.0.2.66']['blocked']]);
	}

	public function testThePageShowsWhatTheLogSays(): void {
		defined('SERVER_ID') || define('SERVER_ID', 1);
		$rDb = new TestDb();
		foreach (['mag_devices', 'lines', 'lines_live', 'users', 'blocked_ips'] as $rTable) {
			$rDb->exec(InstallSchema::table($rTable));
		}
		foreach (array_filter(array_map('trim', explode(";\n", InstallSchema::migration('903_add_mag_portal_log')))) as $rStatement) {
			$rDb->exec($rStatement);
		}
		DatabaseFactory::set($rDb);
		$rDb->query('INSERT INTO `users` (`id`, `username`, `password`, `member_group_id`) VALUES (2, ?, ?, 2)', 'reseller1', 'x');
		$rDb->query('INSERT INTO `lines` (`id`, `member_id`, `username`, `password`, `exp_date`, `enabled`, `admin_enabled`, `is_mag`, `bouquet`, `allowed_outputs`) VALUES (900, 2, ?, ?, ?, 1, 1, 1, ?, ?)', 'line900', 'secret', time() + 86400, '[]', '[1]');
		$rDb->query('INSERT INTO `mag_devices` (`mag_id`, `user_id`, `mac`, `ip`, `sn`, `device_id`, `lock_device`, `last_active`, `stb_type`) VALUES (7, 900, ?, ?, ?, ?, 0, ?, ?)', '00:1A:79:00:00:07', self::HOME['ip'], 'SN000007', 'ABC', time() - 600, 'MAG250');
		$rNow = time();
		foreach ([['login_ok', 7200, self::HOME, ''], ['refused_sn', 600, self::AWAY, '0099']] as [$rEvent, $rAgo, $rFrom, $rSn]) {
			$rDb->query('INSERT INTO `mag_portal_log` (`time`, `event`, `mag_id`, `ip`, `country`, `isp`, `sn_tail`, `stb_type`) VALUES (?, ?, 7, ?, ?, ?, ?, ?)', $rNow - $rAgo, $rEvent, $rFrom['ip'], $rFrom['country'], $rFrom['isp'], $rSn, 'MAG250');
		}

		$rTried = MagSecurityPage::render(['view' => 'tried'], $rNow);
		$this->assertStringContainsString('00:1A:79:00:00:07', $rTried);
		$this->assertStringContainsString('Stolen MAC', $rTried);
		$this->assertStringContainsString('…0099', $rTried);
		$this->assertStringContainsString('reseller1', $rTried);

		$this->assertStringContainsString('no device lock', MagSecurityPage::render(['view' => 'devices', 'filter' => 'exposed'], $rNow));
		$rDevice = MagSecurityPage::render(['view' => 'device', 'id' => 7], $rNow);
		$this->assertStringContainsString('Refused: another serial', $rDevice);
		$this->assertStringContainsString('./mag?id=7', $rDevice);
		$this->assertStringContainsString('MACs tried by other boxes', MagSecurityPage::render([], $rNow));

		$rDb->exec('DROP TABLE `mag_portal_log`');
		$this->assertStringContainsString('db:migrate', MagSecurityPage::render([], $rNow), 'before migration 903 the page says what to run');
	}
}
