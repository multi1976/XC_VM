<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\Device\MagPortalLog;
use XcVm\Domain\Device\MagService;
use XcVm\Tests\Support\InstallSchema;

/**
 * MagPortalLog — what happened at the MAG portal that matters for security:
 * a keyed digest instead of an unknown MAC, the last four characters of a
 * serial, at most CAP rows a minute per address, the networks a device
 * remembers, and a retention that keeps bindings and resets for a year.
 */
final class MagPortalLogTest extends TestCase {
	private string $rDir;
	/** @var list<array<string, mixed>> */
	private array $rRows = [];

	protected function setUp(): void {
		$this->rDir = sys_get_temp_dir() . '/xcvm-magsec-' . bin2hex(random_bytes(4)) . '/';
		mkdir($this->rDir, 0777, true);
		MagPortalLog::useDir($this->rDir);
		MagPortalLog::useGeo(static fn(string $rIP): array => ['country' => 'AL', 'isp' => 'Test ISP']);
		MagPortalLog::useWriter(function (array $rRow): void {
			$this->rRows[] = $rRow;
		});
		$GLOBALS['rSettings'] = ['live_streaming_pass' => 'magsec-test'];
	}

	protected function tearDown(): void {
		MagPortalLog::useDir(null);
		MagPortalLog::useGeo(null);
		MagPortalLog::useWriter(null);
		unset($GLOBALS['rSettings'], $GLOBALS['rAdminUserInfo'], $_SERVER['REMOTE_ADDR']);
		exec('rm -rf ' . escapeshellarg($this->rDir));
	}

	public function testARefusalKeepsWhatTheBoxSentButNotTheSerialOrTheMac(): void {
		MagPortalLog::record('refused_sn', 7, null, '203.0.113.9', ['sn' => '062018N012345', 'stb_type' => 'MAG250', 'ver' => 'ImageVersion: 218', 'user_agent' => 'Mozilla/5.0 (QtEmbedded; MAG250)'], 'serial is not the bound one');

		$this->assertCount(1, $this->rRows);
		$rRow = $this->rRows[0];
		$this->assertSame('refused_sn', $rRow['event']);
		$this->assertSame(7, $rRow['mag_id']);
		$this->assertSame('', $rRow['mac_hash']);
		$this->assertSame('2345', $rRow['sn_tail'], 'only the last four characters of the serial are kept');
		$this->assertSame(['MAG250', 'ImageVersion: 218', 'AL', 'Test ISP'], [$rRow['stb_type'], $rRow['firmware'], $rRow['country'], $rRow['isp']]);
		$this->assertSame('serial is not the bound one', $rRow['detail']);
	}

	public function testAnUnknownMacIsKeptOnlyAsAKeyedDigest(): void {
		MagPortalLog::record('unknown_mac', null, '00:1a:79:ff:ff:ff', '203.0.113.9');

		$rHash = $this->rRows[0]['mac_hash'];
		$this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $rHash);
		$this->assertSame($rHash, MagPortalLog::macHash('00:1A:79:FF:FF:FF'), 'the case of the MAC changes its digest');
		$this->assertNotSame(substr(hash('sha256', '00:1A:79:FF:FF:FF'), 0, 32), $rHash, 'a plain digest of a MAC is a dictionary away from the MAC');
		$this->assertStringNotContainsString('1A:79', json_encode($this->rRows));
	}

	public function testUnknownEventsAndAddressesAreLeftAlone(): void {
		MagPortalLog::record('reset', 7, null, '203.0.113.9');
		MagPortalLog::record('nonsense', 7, null, '203.0.113.9');
		MagPortalLog::record('login_ok', 7, null, 'not-an-ip');
		MagPortalLog::record('login_ok', 7, null, null);

		$this->assertSame([], $this->rRows);
	}

	public function testAnAddressWritesAtMostCapRowsAMinute(): void {
		for ($i = 0; $i < MagPortalLog::CAP + 25; $i++) {
			MagPortalLog::record('unknown_mac', null, sprintf('00:1A:79:00:%02X:%02X', intdiv($i, 256), $i % 256), '198.51.100.4');
		}
		MagPortalLog::record('unknown_mac', null, '00:1A:79:AA:AA:AA', '198.51.100.5');

		$this->assertCount(MagPortalLog::CAP + 1, $this->rRows);
		$this->assertSame('198.51.100.5', end($this->rRows)['ip'], 'another address is counted apart');
		$this->assertTrue(MagPortalLog::counted('198.51.100.4', time() + 60), 'the next minute starts again');
	}

	public function testAWriterThatFailsDoesNotReachThePortal(): void {
		MagPortalLog::useWriter(static function (): void {
			throw new RuntimeException('database gone');
		});
		MagPortalLog::record('login_ok', 7, null, '203.0.113.9');
		MagPortalLog::recordAdmin(7, 'binding reset');
		$this->addToAssertionCount(1);
	}

	public function testAnAdministratorsChangeNamesWhoMadeIt(): void {
		$GLOBALS['rAdminUserInfo'] = ['username' => 'altin'];
		$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
		MagPortalLog::recordAdmin(7, 'binding reset');

		$this->assertSame(['reset', 7, 'binding reset by altin', '192.0.2.10'], [$this->rRows[0]['event'], $this->rRows[0]['mag_id'], $this->rRows[0]['detail'], $this->rRows[0]['ip']]);
	}

	public function testNetworksAreTheSlash24AndTheSlash48(): void {
		$this->assertSame('203.0.113.0/24', MagPortalLog::network('203.0.113.9'));
		$this->assertSame('2001:db8:aa::/48', MagPortalLog::network('2001:db8:aa:1::7'));
		$this->assertNull(MagPortalLog::network(''));
		$this->assertNull(MagPortalLog::network('example.org'));
	}

	public function testADeviceRemembersItsLatestNetworks(): void {
		$rNets = '';
		foreach (['10.0.1.0/24', '10.0.2.0/24', '10.0.3.0/24', '10.0.4.0/24', '10.0.5.0/24', '10.0.6.0/24'] as $rNet) {
			$rNets = MagPortalLog::remember($rNets, $rNet);
		}
		$this->assertSame('10.0.6.0/24,10.0.5.0/24,10.0.4.0/24,10.0.3.0/24,10.0.2.0/24', $rNets);
		$this->assertFalse(MagPortalLog::seen($rNets, '10.0.1.0/24'), 'the oldest network is forgotten');

		$rNets = MagPortalLog::remember($rNets, '10.0.3.0/24');
		$this->assertStringStartsWith('10.0.3.0/24,10.0.6.0/24', $rNets, 'a network used again moves to the front');
		$this->assertCount(5, explode(',', $rNets));
		$this->assertLessThanOrEqual(255, strlen(MagPortalLog::remember(str_repeat('2001:db8:aaaa:bbbb:cccc:dddd::/48,', 5), 'ffff:ffff:ffff::/48')));
	}

	public function testChangesNameOnlyFieldsThatWereKnownAndDiffer(): void {
		$this->assertSame('', MagPortalLog::changes(['stb_type' => '', 'ver' => null], ['stb_type' => 'MAG250', 'ver' => '218']), 'a first value is no change');
		$this->assertSame('ver: 218 -> 220', MagPortalLog::changes(['stb_type' => 'MAG250', 'ver' => '218', 'hw_version' => '1.7'], ['stb_type' => 'MAG250', 'ver' => '220', 'hw_version' => '1.7']));
		$this->assertSame('stb_type: MAG250 -> MAG322; hw_version: 1.7 -> 2.0', MagPortalLog::changes(['stb_type' => 'MAG250', 'hw_version' => '1.7'], ['stb_type' => 'MAG322', 'hw_version' => '2.0']));
	}

	public function testPruneKeepsBindingsAndResetsForAYear(): void {
		$rDb = new TestDb();
		foreach (array_filter(array_map('trim', explode(";\n", InstallSchema::migration('903_add_mag_portal_log')))) as $rStatement) {
			if (str_starts_with($rStatement, 'CREATE')) {
				$rDb->exec($rStatement);
			}
		}
		$rNow = time();
		foreach ([['login_ok', 40], ['refused_sn', 40], ['refused_sn', 5], ['bind_sn', 40], ['reset', 40], ['reset', 400]] as [$rEvent, $rDays]) {
			$rDb->query('INSERT INTO `mag_portal_log` (`time`, `event`) VALUES (?, ?)', $rNow - $rDays * 86400, $rEvent);
		}

		$rGone = MagPortalLog::prune(new class($rDb->pdo) {
			private int $rRows = 0;

			public function __construct(private PDO $rPdo) {
			}

			public function query(string $rQuery, ...$rArgs): bool {
				$rStatement = $this->rPdo->prepare($rQuery);
				$rOk = $rStatement->execute($rArgs);
				$this->rRows = $rStatement->rowCount();
				return $rOk;
			}

			public function num_rows(): int {
				return $this->rRows;
			}
		}, $rNow, microtime(true) + 5);

		$this->assertSame(3, $rGone);
		$rLeft = $rDb->pdo->query('SELECT `event`, `time` FROM `mag_portal_log` ORDER BY `id`')->fetchAll(PDO::FETCH_NUM);
		$this->assertSame(['refused_sn', 'bind_sn', 'reset'], array_column($rLeft, 0));
	}

	public function testAResetOfADeviceIsLoggedWithWhoMadeIt(): void {
		defined('SERVER_ID') || define('SERVER_ID', 1);
		$rDb = new TestDb();
		$rDb->exec(InstallSchema::table('mag_devices'));
		$rDb->query('INSERT INTO `mag_devices` (`mag_id`, `user_id`, `mac`, `sn`) VALUES (7, 900, ?, ?)', '00:1A:79:00:00:07', 'SN7');
		MagService::setDb($rDb);
		$GLOBALS['rAdminUserInfo'] = ['username' => 'altin'];

		$this->assertTrue(MagService::resetSTB(7));

		$this->assertSame([['reset', 7, 'binding reset by altin']], array_map(static fn(array $rRow): array => [$rRow['event'], $rRow['mag_id'], $rRow['detail']], $this->rRows));
	}
}
