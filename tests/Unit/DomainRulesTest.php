<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Core\Config\SettingsManager;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Streaming\Delivery\StreamRedirector;
use XcVm\Streaming\Routing\DomainRules;
use XcVm\Tests\Support\InstallSchema;

/**
 * Domain rules (Streaming\Routing\DomainRules): the viewer's country, then
 * the channel's category, pick the domain; the server's own hostname in it
 * is what the redirect uses. And the Public Links page that edits them.
 */
final class DomainRulesTest extends TestCase {
	private array $rSettingsBefore;

	private const RULES = ['country' => ['DE' => 'de-domain.com', 'FR' => 'fr-domain.com'], 'category' => [12 => 'al-domain.com']];

	protected function setUp(): void {
		$this->rSettingsBefore = SettingsManager::getAll();
	}

	protected function tearDown(): void {
		SettingsManager::set($this->rSettingsBefore);
		DatabaseFactory::reset();
	}

	/** @return array<int, array<string, mixed>> */
	private static function servers(): array {
		$rServer = static fn (int $rID, string $rName, string $rIP, string $rDomains): array => [
			'id' => $rID, 'server_name' => $rName, 'server_ip' => $rIP, 'enabled' => 1, 'server_type' => 0, 'is_main' => $rID === 1 ? 1 : 0,
			'domain_name' => $rDomains, 'domains' => ['urls' => array_values(array_filter(explode(',', $rDomains)))], 'random_ip' => 0,
			'server_protocol' => 'http', 'http_broadcast_port' => 8080, 'https_broadcast_port' => 443,
			'http_url' => 'http://' . $rIP . ':8080/', 'https_url' => 'https://' . $rIP . ':443/',
		];
		return [
			1 => $rServer(1, 'MAIN', '10.0.0.1', 'panel.example.com'),
			2 => $rServer(2, 'LB-DE', '10.0.0.2', 'lb-de.example.com,lb-de.de-domain.com,lb-de.al-domain.com'),
			3 => $rServer(3, 'LB-TR', '10.0.0.3', 'lb-tr.al-domain.com'),
		];
	}

	public function testTheCountryComesFirstThenTheCategory(): void {
		$this->assertSame(['domain' => 'de-domain.com', 'by' => 'country:DE'], DomainRules::domainFor('de', '[12]', self::RULES), 'a German viewer of an Albanian channel');
		$this->assertSame(['domain' => 'al-domain.com', 'by' => 'category:12'], DomainRules::domainFor('IT', '[5,12]', self::RULES), 'an Italian viewer: the category');
		$this->assertNull(DomainRules::domainFor('IT', '[5]', self::RULES));
		$this->assertNull(DomainRules::domainFor('', null, self::RULES));
		$this->assertSame(['domain' => 'al-domain.com', 'by' => 'category:12'], DomainRules::domainFor(null, [12], self::RULES));
	}

	public function testTheServersOwnHostnameInTheDomainIsUsedOrNone(): void {
		$rServers = self::servers();

		$this->assertSame('lb-de.de-domain.com', DomainRules::host($rServers[2], 'DE', '[12]', null, self::RULES));
		$this->assertNull(DomainRules::host($rServers[3], 'DE', '[12]', null, self::RULES), 'LB-TR has no name in de-domain.com: its own address');
		$this->assertSame('lb-tr.al-domain.com', DomainRules::host($rServers[3], 'IT', '[12]', null, self::RULES));
		$this->assertNull(DomainRules::host($rServers[2], 'IT', '[5]', null, self::RULES), 'no rule');
		$this->assertNull(DomainRules::hostOn(['domain_name' => 'x.notde-domain.com'], 'de-domain.com'), 'a domain ending in the name is another domain');
		$this->assertSame('de-domain.com', DomainRules::hostOn(['domain_name' => 'de-domain.com'], 'de-domain.com'));
		$this->assertSame('77.de-domain.com', DomainRules::host(['domain_name' => 'wildcard.de-domain.com'], 'DE', null, 77, self::RULES));
	}

	public function testTheRedirectUsesTheRulesHostnameAndKeepsItsPortAndProxyPath(): void {
		SettingsManager::set(array_merge($this->rSettingsBefore, ['domain_rules' => json_encode(self::RULES)]));
		$rSettings = ['keep_protocol' => 0];
		$rServers = self::servers();

		$this->assertSame('http://lb-de.de-domain.com:8080', StreamRedirector::getStreamingURL($rSettings, $rServers, 2, null, false, 9, ['country' => 'DE', 'categories' => '[12]']));
		$this->assertSame('http://lb-tr.al-domain.com:8080', StreamRedirector::getStreamingURL($rSettings, $rServers, 3, null, false, 9, ['country' => 'IT', 'categories' => '[12]']));
		$this->assertSame('http://10.0.0.3:8080', StreamRedirector::getStreamingURL($rSettings, $rServers, 3, null, false, 9, ['country' => 'DE', 'categories' => '[12]']), 'no hostname in the domain: as without rules');
		$this->assertSame('http://10.0.0.2:8080', StreamRedirector::getStreamingURL($rSettings, $rServers, 2, null, false, 9), 'no route given: as before');

		SettingsManager::set(array_merge($this->rSettingsBefore, ['domain_rules' => '']));
		$this->assertSame('http://10.0.0.2:8080', StreamRedirector::getStreamingURL($rSettings, $rServers, 2, null, false, 9, ['country' => 'DE', 'categories' => '[12]']), 'no rules: as before');
	}

	public function testStoredRulesKeepOnlyWellFormedEntries(): void {
		$this->assertSame(['country' => ['DE' => 'de-domain.com'], 'category' => [12 => 'al-domain.com']], DomainRules::parse(json_encode([
			'country' => ['de' => 'HTTPS://De-Domain.com/', 'Germany' => 'x.com', 'FR' => 'not a domain'],
			'category' => ['12' => 'al-domain.com', '0' => 'z.com', 'x' => 'y.com'],
		])));
		$this->assertSame(['country' => [], 'category' => []], DomainRules::parse('not json'));
		foreach (['', 'localhost', '1.2.3.4', 'a..com', '-a.com', 'a.com/x', 'a b.com', 'a.com:8080'] as $rBad) {
			$this->assertNull(DomainRules::normalizeDomain($rBad), $rBad);
		}
		$this->assertSame('lb.de-domain.com', DomainRules::normalizeDomain(' https://LB.De-Domain.com/ '));
	}

	public function testThePageSavesChecksAndShowsWhereAViewerGoes(): void {
		$rDir = glob(dirname(__DIR__, 2) . '/src/Modules/public-links_*')[0] ?? '';
		if ($rDir === '') {
			self::markTestSkipped('The public-links module is not in this tree.');
		}
		require_once $rDir . '/PublicLinksAdmin.php';
		require_once $rDir . '/PublicLinksPage.php';
		$rDb = new TestDb();
		foreach (['settings', 'streams', 'streams_servers', 'streams_categories'] as $rTable) {
			$rDb->exec(InstallSchema::table($rTable));
		}
		$rDb->query('INSERT INTO `settings` (`id`) VALUES (1)');
		$rDb->query("INSERT INTO `streams_categories` (`id`, `category_type`, `category_name`) VALUES (12, 'live', 'Albania'), (5, 'live', 'Italia')");
		$rDb->query("INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `category_id`) VALUES (40, 1, 'Top Channel', '[12]')");
		$rDb->query('INSERT INTO `streams_servers` (`stream_id`, `server_id`) VALUES (40, 2), (40, 3)');
		DatabaseFactory::set($rDb);
		$rAdmin = \XcVm\Module\PublicLinks\PublicLinksAdmin::class;

		$this->assertSame(['ok' => false, 'bad' => ['country:1', 'category:0']], $rAdmin::saveDomainRules([['de', 'de-domain.com'], ['Germany', 'x.com'], ['', '']], [[99, 'al-domain.com'], [12, 'al-domain.com']]));
		$this->assertSame(['ok' => true], $rAdmin::saveDomainRules([['de', 'https://de-domain.com/']], [[12, 'al-domain.com'], [0, '']]));
		$rDb->query('SELECT `domain_rules` FROM `settings`');
		$this->assertSame(['country' => ['DE' => 'de-domain.com'], 'category' => [12 => 'al-domain.com']], DomainRules::parse($rDb->get_row()['domain_rules']));
		$this->assertSame(['country' => ['DE' => 'de-domain.com'], 'category' => [12 => 'al-domain.com']], DomainRules::rules(), 'in force at once');

		$rServers = self::servers();
		$rCoverage = $rAdmin::coverage(DomainRules::rules(), $rServers);
		$this->assertSame([
			'al-domain.com' => [1 => null, 2 => 'lb-de.al-domain.com', 3 => 'lb-tr.al-domain.com'],
			'de-domain.com' => [1 => null, 2 => 'lb-de.de-domain.com', 3 => null],
		], $rCoverage);

		$rRoute = $rAdmin::testRoute('DE', 40, $rServers);
		$this->assertSame(['domain' => 'de-domain.com', 'by' => 'country:DE'], $rRoute['rule']);
		$this->assertSame([['id' => 2, 'name' => 'LB-DE', 'host' => 'lb-de.de-domain.com'], ['id' => 3, 'name' => 'LB-TR', 'host' => null]], $rRoute['servers']);
		$this->assertSame('lb-tr.al-domain.com', $rAdmin::testRoute('IT', 40, $rServers)['servers'][1]['host']);
		$this->assertNull($rAdmin::testRoute('DE', 999, $rServers));

		$rDns = $rAdmin::checkDns($rCoverage, $rServers, static fn (string $h): array|false => ['lb-de.al-domain.com' => ['10.0.0.2'], 'lb-tr.al-domain.com' => ['10.0.0.9'], 'lb-de.de-domain.com' => false][$h] ?? false);
		$this->assertSame([true, false, false], array_column($rDns, 'ok'));
		$this->assertSame(['10.0.0.9'], $rDns[1]['found']);

		$rHtml = \XcVm\Module\PublicLinks\PublicLinksPage::render([
			'settings' => ['epg_tokens' => false, 'epg_base' => '', 'images_base' => ''],
			'tokens' => ['tokens' => 0, 'lines' => 0],
			'icons' => ['total' => 0, 'empty' => 0, 'local' => [], 'external' => 0, 'hosts' => []],
			'rules' => DomainRules::rules(), 'categories' => $rAdmin::categoryList(),
			'servers' => [1 => 'MAIN', 2 => 'LB-DE', 3 => '<LB-TR>'], 'coverage' => $rCoverage,
		]);
		$this->assertStringContainsString('<option value="12">Albania</option>', $rHtml);
		$this->assertStringContainsString('<code>lb-de.de-domain.com</code>', $rHtml);
		$this->assertStringContainsString('&lt;LB-TR&gt;', $rHtml);
		$this->assertStringContainsString('"DE":"de-domain.com"', $rHtml);
	}
}
