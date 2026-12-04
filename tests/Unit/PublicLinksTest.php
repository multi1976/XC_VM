<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Util\ImageUtils;
use XcVm\Core\Util\PublicLinks;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\InstallSchema;

/**
 * EPG token links and the images address (Core\Util\PublicLinks), and the
 * Public Links module's settings, token rotation and icon copy.
 */
final class PublicLinksTest extends TestCase {
	private TestDb $rDb;
	private array $rSettingsBefore;

	protected function setUp(): void {
		$this->rDb = new TestDb();
		foreach (['lines', 'line_epg_tokens', 'streams', 'settings'] as $rTable) {
			$this->rDb->exec(InstallSchema::table($rTable));
		}
		$this->rDb->query("INSERT INTO `lines` (`id`, `username`, `password`) VALUES (7, 'ana', 'secret7'), (8, 'ben', 'secret8')");
		DatabaseFactory::set($this->rDb);
		$this->rSettingsBefore = SettingsManager::getAll();
		$this->settings(false, '', '');
	}

	protected function tearDown(): void {
		SettingsManager::set($this->rSettingsBefore);
		DatabaseFactory::reset();
	}

	private function settings(bool $rTokens, string $rEpgBase, string $rImagesBase): void {
		SettingsManager::set(array_merge($this->rSettingsBefore, ['epg_token_links' => $rTokens ? 1 : 0, 'epg_base_url' => $rEpgBase, 'images_base_url' => $rImagesBase]));
	}

	private function module(): void {
		$rDir = glob(dirname(__DIR__, 2) . '/src/Modules/public-links_*')[0] ?? '';
		if ($rDir === '') {
			self::markTestSkipped('The public-links module is not in this tree.');
		}
		require_once $rDir . '/PublicLinksAdmin.php';
	}

	public function testOffTheCoreKeepsItsOwnLinks(): void {
		$this->assertNull(PublicLinks::epgUrl(['id' => 7], 'http://1.2.3.4:8080/'));
		$this->assertNull(PublicLinks::lineForEpgToken(str_repeat('a', 32)));
		$this->assertNull(PublicLinks::imagesBase());
		$this->assertSame(0, (int) $this->rowCount('line_epg_tokens'));
	}

	public function testALineGetsOneTokenThatOpensItsEpgOnly(): void {
		$this->settings(true, 'https://epg.example.com', '');

		$rUrl = PublicLinks::epgUrl(['id' => 7, 'username' => 'ana', 'password' => 'secret7'], 'http://1.2.3.4:8080/');

		$this->assertMatchesRegularExpression('#^https://epg\.example\.com/epg\.php\?t=[A-Za-z0-9_-]{32}$#', (string) $rUrl);
		$this->assertStringNotContainsString('ana', (string) $rUrl);
		$this->assertStringNotContainsString('secret7', (string) $rUrl);
		$this->assertStringNotContainsString('1.2.3.4', (string) $rUrl);
		$this->assertSame($rUrl, PublicLinks::epgUrl(['id' => 7]), 'the same link every time');
		$rToken = substr((string) $rUrl, -32);
		$this->assertSame(7, PublicLinks::lineForEpgToken($rToken));
		$this->assertNotSame($rUrl, PublicLinks::epgUrl(['id' => 8]));
	}

	public function testWithoutAnEpgAddressTheLinkTakesThePlaylistsDomain(): void {
		$this->settings(true, '', '');

		$this->assertMatchesRegularExpression('#^http://1\.2\.3\.4:8080/epg\.php\?t=#', (string) PublicLinks::epgUrl(['id' => 7], 'http://1.2.3.4:8080/'));
		$this->assertNull(PublicLinks::epgUrl(['id' => 7]), 'no address at all: the core\'s own link');
		$this->assertNull(PublicLinks::epgUrl(['username' => 'ana']), 'no line id');
	}

	public function testATokenOpensNothingOnceLinksAreOffOrItIsMalformed(): void {
		$this->settings(true, 'https://epg.example.com', '');
		$rToken = substr((string) PublicLinks::epgUrl(['id' => 7]), -32);

		$this->assertNull(PublicLinks::lineForEpgToken(strtolower($rToken) === $rToken ? strtoupper($rToken) : strtolower($rToken)), 'tokens are case-sensitive');
		$this->assertNull(PublicLinks::lineForEpgToken("' OR 1=1 -- aaaaaaaaaaaaaaaaaaaa"));
		$this->assertNull(PublicLinks::lineForEpgToken(''));
		$this->settings(false, 'https://epg.example.com', '');
		$this->assertNull(PublicLinks::lineForEpgToken($rToken));
	}

	public function testAddressesAreHostsAndPathsOnly(): void {
		$this->assertSame('https://epg.example.com/', PublicLinks::normalizeBase(' https://epg.example.com '));
		$this->assertSame('http://10.0.0.5:8080/xc/', PublicLinks::normalizeBase('HTTP://10.0.0.5:8080/xc//'));
		foreach (['', 'epg.example.com', 'ftp://a.test/', 'javascript:alert(1)', 'https://user:pw@a.test/', 'https://a.test/?x=1', 'https://a.test/#f',
			'https://a.test/x y', 'https://a.test/../etc', 'https://a"b.test/', 'https://a.test/<x>'] as $rBad) {
			$this->assertNull(PublicLinks::normalizeBase($rBad), $rBad);
		}
	}

	public function testOneAddressServesEveryKeptImage(): void {
		$this->settings(false, '', 'https://img.example.com/media');

		$this->assertSame('https://img.example.com/media/images/abc.png', ImageUtils::validateURL('s:1:/images/abc.png'));
		$this->assertSame('https://img.example.com/media/images/abc.png', ImageUtils::validateURL('s:3:/images/abc.png'));
		$this->assertSame('http://other.test/logo.png', ImageUtils::validateURL('http://other.test/logo.png'), 'an icon on another host keeps its address');
	}

	public function testTheModuleRefusesAnAddressAndSavesTheRest(): void {
		$this->module();
		$this->rDb->query('INSERT INTO `settings` (`id`) VALUES (1)');

		$this->assertSame(['ok' => false, 'field' => 'images_base_url'], \XcVm\Module\PublicLinks\PublicLinksAdmin::save(true, 'https://epg.example.com', 'https://u:p@img.test/'));
		$this->assertSame(['ok' => true], \XcVm\Module\PublicLinks\PublicLinksAdmin::save(true, 'https://epg.example.com/', ''));

		$this->rDb->query('SELECT `epg_token_links`, `epg_base_url`, `images_base_url` FROM `settings`');
		$this->assertSame(['epg_token_links' => 1, 'epg_base_url' => 'https://epg.example.com/', 'images_base_url' => ''], array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $this->rDb->get_row()));
		$this->assertTrue(PublicLinks::settings()['epg_tokens']);
	}

	public function testRotatingEndsTheOldLink(): void {
		$this->module();
		$this->settings(true, 'https://epg.example.com', '');
		$rOld = substr((string) PublicLinks::epgUrl(['id' => 7]), -32);
		PublicLinks::epgUrl(['id' => 8]);

		$this->assertNull(\XcVm\Module\PublicLinks\PublicLinksAdmin::rotate('nobody'));
		$this->assertSame(1, \XcVm\Module\PublicLinks\PublicLinksAdmin::rotate('ana'));
		$this->assertNull(PublicLinks::lineForEpgToken($rOld));
		$rNew = substr((string) PublicLinks::epgUrl(['id' => 7]), -32);
		$this->assertNotSame($rOld, $rNew);
		$this->assertSame(7, PublicLinks::lineForEpgToken($rNew));

		$this->assertSame(2, \XcVm\Module\PublicLinks\PublicLinksAdmin::rotate(null));
		$this->assertSame(0, (int) $this->rowCount('line_epg_tokens'));
	}

	public function testIconsFromOtherHostsAreKeptOnThePanelWhereTheyCanBe(): void {
		$this->module();
		$rInsert = 'INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `stream_icon`) VALUES (?, ?, ?, ?)';
		$this->rDb->query($rInsert, 1, 1, 'One', 'http://logos.test/one.png');
		$this->rDb->query($rInsert, 2, 1, 'Two', 'http://gone.test/two.png');
		$this->rDb->query($rInsert, 3, 1, 'Three', 's:1:/images/three.png');
		$this->rDb->query($rInsert, 4, 2, 'A movie', 'http://logos.test/movie.png');
		$this->rDb->query($rInsert, 5, 4, 'Radio', 'http://logos.test/one.png');
		$this->rDb->query($rInsert, 6, 1, 'No icon', '');

		$rStats = \XcVm\Module\PublicLinks\PublicLinksAdmin::iconStats([1 => 'MAIN']);
		$this->assertSame(['total' => 5, 'empty' => 1, 'local' => ['MAIN' => 1], 'external' => 3, 'hosts' => ['logos.test' => 2, 'gone.test' => 1]], $rStats);

		$rAsked = [];
		$rFetch = static function (array $rIcons) use (&$rAsked): array {
			$rAsked = array_merge($rAsked, $rIcons);
			return ['http://logos.test/one.png' => 's:1:/images/one.png', 'http://gone.test/two.png' => 'http://gone.test/two.png'];
		};
		$rFirst = \XcVm\Module\PublicLinks\PublicLinksAdmin::copyIcons(0, 2, $rFetch);
		$this->assertSame(['next' => 2, 'seen' => 2, 'copied' => 1, 'kept' => [['id' => 2, 'name' => 'Two', 'icon' => 'http://gone.test/two.png']]], $rFirst);
		$rSecond = \XcVm\Module\PublicLinks\PublicLinksAdmin::copyIcons(2, 2, $rFetch);
		$this->assertSame(5, $rSecond['next']);
		$this->assertSame(['next' => null, 'seen' => 0, 'copied' => 0, 'kept' => []], \XcVm\Module\PublicLinks\PublicLinksAdmin::copyIcons(5, 2, $rFetch));
		$this->assertSame(['http://logos.test/one.png', 'http://gone.test/two.png', 'http://logos.test/one.png'], $rAsked, 'the movie is not a channel');

		$this->rDb->query('SELECT `id`, `stream_icon` FROM `streams` ORDER BY `id`');
		$this->assertSame([1 => 's:1:/images/one.png', 2 => 'http://gone.test/two.png', 3 => 's:1:/images/three.png', 4 => 'http://logos.test/movie.png', 5 => 's:1:/images/one.png', 6 => ''], array_column($this->rDb->get_rows(), 'stream_icon', 'id'));
	}

	public function testThePageEscapesWhatItShows(): void {
		$this->module();
		require_once dirname((string) (new \ReflectionClass(\XcVm\Module\PublicLinks\PublicLinksAdmin::class))->getFileName()) . '/PublicLinksPage.php';

		$rHtml = \XcVm\Module\PublicLinks\PublicLinksPage::render([
			'settings' => ['epg_tokens' => true, 'epg_base' => 'https://epg.example.com/', 'images_base' => ''],
			'tokens' => ['tokens' => 3, 'lines' => 10],
			'icons' => ['total' => 5, 'empty' => 1, 'local' => ['<b>MAIN</b>' => 1, 'LB' => 2], 'external' => 2, 'hosts' => ['x"><script>.test' => 2]],
		]);

		$this->assertStringContainsString('value="https://epg.example.com/"', $rHtml);
		$this->assertStringContainsString('id="pl-epg-tokens" checked', $rHtml);
		$this->assertStringContainsString('3 of 10 lines have a token', $rHtml);
		$this->assertStringContainsString('&lt;b&gt;MAIN&lt;/b&gt;', $rHtml);
		$this->assertStringNotContainsString('x"><script>', $rHtml);
		$this->assertStringContainsString('more than one server', $rHtml, 'icons on two servers: the warning');
	}

	private function rowCount(string $rTable): string {
		$this->rDb->query('SELECT COUNT(*) AS `n` FROM `' . $rTable . '`');
		return (string) $this->rDb->get_row()['n'];
	}
}
