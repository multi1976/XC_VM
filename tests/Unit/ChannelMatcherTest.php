<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Cli\CronJobs\EpgCronJob;
use XcVm\Domain\Epg\EPG;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\InstallSchema;

/**
 * The channel-matcher module: names compared (NameMatch), EPG proposed,
 * applied and undone (EpgMatcher); and what the EPG cron now keeps for it:
 * each EPG channel's icon and a preview of what every channel airs.
 */
final class ChannelMatcherTest extends TestCase {
	private string $rDir = '';
	private ?TestDb $rDb = null;

	protected function setUp(): void {
		$this->rDir = glob(dirname(__DIR__, 2) . '/src/Modules/channel-matcher_*')[0] ?? '';
		if ($this->rDir === '') {
			self::markTestSkipped('The channel-matcher module is not in this tree.');
		}
		foreach (['NameMatch', 'EpgMatcher', 'LogoMatcher', 'LogoTab', 'ChannelMatcherPage'] as $rClass) {
			require_once $this->rDir . '/' . $rClass . '.php';
		}
	}

	protected function tearDown(): void {
		DatabaseFactory::reset();
	}

	private function db(): TestDb {
		$this->rDb = new TestDb();
		foreach (['epg', 'epg_channels', 'streams', 'streams_categories', 'providers', 'providers_streams'] as $rTable) {
			$this->rDb->exec(InstallSchema::table($rTable));
		}
		$this->rDb->exec((string) file_get_contents($this->rDir . '/database.sql'));
		$this->rDb->query("INSERT INTO `epg` (`id`, `epg_name`, `epg_file`) VALUES (1, 'Albania', 'http://epg.test/al.xml'), (2, 'Merged', ''), (3, 'Europe', 'http://epg.test/eu.xml')");
		$rChannel = 'INSERT INTO `epg_channels` (`epg_id`, `channel_id`, `name`, `langs`, `icon`) VALUES (?, ?, ?, ?, ?)';
		foreach ([
			[1, 'TopChannel.al', 'Top Channel', '["sq"]', 'https://epg.test/top.png'], [1, 'rtsh1.al', 'RTSH 1', '["sq"]', ''], [1, 'rtsh2.al', 'RTSH 2', '["sq"]', 'https://epg.test/rtsh2.png'],
			[1, 'klan.al', 'Klan', '["sq"]', null], [1, 'klankosova.al', 'Klan Kosova', '["sq"]', null], [3, 'euronews.eu', 'Euronews', '["en"]', null],
		] as $rRow) {
			$this->rDb->query($rChannel, ...$rRow);
		}
		$this->rDb->query("INSERT INTO `streams_categories` (`id`, `category_type`, `category_name`) VALUES (12, 'live', 'Albania'), (13, 'live', 'News')");
		$rStream = 'INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `category_id`, `epg_id`, `channel_id`, `epg_lang`, `epg_bindings`) VALUES (?, 1, ?, ?, ?, ?, ?, ?)';
		$this->rDb->query($rStream, 1, 'AL: Top Channel HD', '[12]', null, null, null, null);
		$this->rDb->query($rStream, 2, '|AL| RTSH 2 FHD', '[12]', null, null, null, null);
		$this->rDb->query($rStream, 3, 'Klan Kosova', '[12]', 1, 'klan.al', 'sq', null);
		$this->rDb->query($rStream, 4, 'Euronews Albania', '[13]', null, null, null, null);
		$this->rDb->query($rStream, 5, 'AL: Vizion Plus', '[12]', null, null, null, '[{"source":1,"channel":"x","lang":""}]');
		$this->rDb->query("INSERT INTO `providers` (`id`, `name`) VALUES (4, 'Alpha')");
		$rProvider = "INSERT INTO `providers_streams` (`provider_id`, `stream_display_name`, `stream_icon`, `type`) VALUES (4, ?, ?, ?)";
		$this->rDb->query($rProvider, 'AL | TOP CHANNEL FHD', 'http://alpha.test/logos/top.png', 'live');
		$this->rDb->query($rProvider, 'AL | RTSH 1', 'http://alpha.test/logos/rtsh1.png', 'live');
		$this->rDb->query($rProvider, 'Top Gun', 'http://alpha.test/logos/topgun.png', 'movie');
		$this->rDb->query($rProvider, 'Klan Kosova', 'javascript:alert(1)', 'live');
		DatabaseFactory::set($this->rDb);
		return $this->rDb;
	}

	public function testNamesLoseTheirTagsAndNumbersMustAgree(): void {
		$rM = \XcVm\Module\ChannelMatcher\NameMatch::class;

		$this->assertSame(['top', 'channel'], $rM::words('AL: Top Channel HD'));
		$this->assertSame(['rtsh', '1'], $rM::words('|AL| RTSH1 FHD'));
		$this->assertSame(['cufo'], $rM::words('Çufo [HD]'));
		$this->assertSame(['vizion', 'plus'], $rM::words('Vizion+'));
		$this->assertSame(['kanal', '1', '+1'], $rM::words('Kanal 1 +1'));
		$this->assertSame(['top', 'channel'], $rM::idWords('TopChannel.al'));
		$this->assertSame(100.0, $rM::score('AL: Top Channel HD', 'Top Channel'));
		$this->assertLessThan(50, $rM::score('RTSH 2', 'RTSH 1'));
		$this->assertLessThan(50, $rM::score('Kanal 1', 'Kanal 1 +1'));
		$this->assertLessThan(70, $rM::score('ARD', 'ZDF'));
	}

	public function testProposalsRankTheSourcesChannelsAndTickOnlyTheSureOnes(): void {
		$this->db();
		$rMatcher = \XcVm\Module\ChannelMatcher\EpgMatcher::class;

		$this->assertSame([1 => 'Albania', 3 => 'Europe'], $rMatcher::sources(), 'a merged guide is not a source to match');

		$rRows = array_column($rMatcher::propose(12, 1, false), null, 'id');
		$this->assertSame([2, 1, 5], array_keys($rRows), 'without EPG only; by name without its tags');
		$this->assertSame(['TopChannel.al', 100.0], [$rRows[1]['matches'][0]['channel_id'], $rRows[1]['matches'][0]['score']]);
		$this->assertTrue($rRows[1]['pick']);
		$this->assertSame('rtsh2.al', $rRows[2]['matches'][0]['channel_id'], 'RTSH 2, not RTSH 1');
		$this->assertTrue($rRows[5]['locked'], 'an EPG selection is Edit Stream\'s');
		$this->assertFalse($rRows[5]['pick']);

		$rAll = array_column($rMatcher::propose(12, 1, true), null, 'id');
		$this->assertSame(['epg_id' => 1, 'channel_id' => 'klan.al', 'name' => 'Klan'], $rAll[3]['current']);
		$this->assertSame('klankosova.al', $rAll[3]['matches'][0]['channel_id']);
		$this->assertTrue($rAll[3]['pick'], 'a better match than the one it has');

		$rNews = $rMatcher::propose(13, 0, false);
		$this->assertSame('euronews.eu', $rNews[0]['matches'][0]['channel_id']);
		$this->assertFalse($rNews[0]['pick'], 'Euronews for "Euronews Albania": to check, not ticked');
		$this->assertSame([], $rMatcher::propose(12, 2, false), 'not a source to match');
	}

	public function testApplyStoresTheKeptRowsAndUndoPutsThemBack(): void {
		$rDb = $this->db();
		$rMatcher = \XcVm\Module\ChannelMatcher\EpgMatcher::class;

		$rResult = $rMatcher::apply([[1, 1, 'TopChannel.al'], [3, 1, 'klankosova.al'], [2, 1, 'nope.al'], [5, 1, 'klan.al']], 9, 1000);
		$this->assertSame(2, $rResult['applied']);
		$this->assertSame([2, 5], $rResult['refused'], 'a channel the source lacks; a stream with an EPG selection');

		$rDb->query('SELECT `id`, `epg_id`, `channel_id`, `epg_lang` FROM `streams` WHERE `id` IN (1, 3) ORDER BY `id`');
		$this->assertSame([['1', '1', 'TopChannel.al', 'sq'], ['3', '1', 'klankosova.al', 'sq']], array_map(static fn (array $r): array => array_map('strval', array_values($r)), $rDb->get_rows()));
		$this->assertSame(2, $rMatcher::lastBatch()['count']);

		$this->assertSame(2, $rMatcher::undoLast());
		$rDb->query('SELECT `id`, `epg_id`, `channel_id`, `epg_lang` FROM `streams` WHERE `id` IN (1, 3) ORDER BY `id`');
		$this->assertSame([[1, null, null, null], [3, 1, 'klan.al', 'sq']], array_map(static fn (array $r): array => [(int) $r['id'], $r['epg_id'] === null ? null : (int) $r['epg_id'], $r['channel_id'], $r['epg_lang']], $rDb->get_rows()));
		$this->assertNull($rMatcher::lastBatch());
		$this->assertSame(0, $rMatcher::undoLast());
	}

	public function testSearchFindsAChannelByNameOrId(): void {
		$this->db();
		$rMatcher = \XcVm\Module\ChannelMatcher\EpgMatcher::class;

		$this->assertSame(['rtsh1.al', 'rtsh2.al'], array_column($rMatcher::search('rtsh', 1), 'channel_id'));
		$this->assertSame(['euronews.eu'], array_column($rMatcher::search('euro', 0), 'channel_id'));
		$this->assertSame([], $rMatcher::search('x', 1), 'two letters at least');
		$this->assertSame([], $rMatcher::search('rtsh', 2));
	}

	public function testTheCronKeepsIconsAndAPreviewTheMatcherReads(): void {
		if (!defined('TMP_PATH')) {
			define('TMP_PATH', sys_get_temp_dir() . '/xcvm-cm-' . getmypid() . '/');
		}
		@mkdir(TMP_PATH, 0777, true);
		$rNow = time();
		$rTime = static fn (int $t): string => gmdate('YmdHis', $t) . ' +0000';
		$rXml = '<?xml version="1.0" encoding="UTF-8"?><tv>'
			. '<channel id="TopChannel.al"><display-name>Top Channel</display-name><icon src="https://logos.test/top.png"/></channel>'
			. '<channel id="rtsh1.al"><display-name>RTSH 1</display-name><icon src="javascript:alert(1)"/></channel>'
			. '<programme start="' . $rTime($rNow - 600) . '" stop="' . $rTime($rNow + 600) . '" channel="TopChannel.al"><title lang="sq">Lajmet</title></programme>'
			. '<programme start="' . $rTime($rNow + 600) . '" stop="' . $rTime($rNow + 3600) . '" channel="TopChannel.al"><title lang="sq">Film</title></programme>'
			. '<programme start="' . $rTime($rNow + 90000) . '" stop="' . $rTime($rNow + 93600) . '" channel="TopChannel.al"><title>Too far</title></programme>'
			. '</tv>';
		file_put_contents(TMP_PATH . md5('test-epg-source') . '.xml', $rXml);

		ob_start();
		$rEpg = new EPG('test-epg-source', true);
		$rData = $rEpg->getData($rNow - 3600, $rNow + 36000);
		ob_end_clean();

		$this->assertSame('https://logos.test/top.png', $rData['TopChannel.al']['icon']);
		$this->assertSame('', $rData['rtsh1.al']['icon'], 'only http(s) icons');
		$this->assertSame(['Lajmet', 'Film'], array_column($rEpg->rPreview['TopChannel.al'], 2), 'the window only');

		EpgCronJob::writePreview(1, $rEpg->rPreview, 60);
		$rAiring = \XcVm\Module\ChannelMatcher\EpgMatcher::airing([[1, 'TopChannel.al'], [1, 'rtsh1.al'], [9, 'x']], $rNow + 3600 + 300);
		$this->assertSame('Lajmet', $rAiring['1|TopChannel.al']['now'], 'an offset of 60 minutes');
		$this->assertStringEndsWith(' Film', $rAiring['1|TopChannel.al']['next']);
		$this->assertArrayNotHasKey('1|rtsh1.al', $rAiring);
		@unlink(TMP_PATH . md5('test-epg-source') . '.xml');
		@unlink(TMP_PATH . 'epg_preview/1.json');
	}

	public function testLogosComeFromTheProvidersAndTheEpgByName(): void {
		$this->db();
		$rLogos = \XcVm\Module\ChannelMatcher\LogoMatcher::class;

		$this->assertSame(['http://alpha.test/logos/top.png', 'https://epg.test/top.png'], array_column($rLogos::candidates('AL: Top Channel'), 'url'));
		$this->assertSame(['Provider Alpha', 'EPG Albania'], array_column($rLogos::candidates('AL: Top Channel'), 'source'));
		$this->assertSame(['http://alpha.test/logos/rtsh1.png'], array_column($rLogos::candidates('RTSH 1 HD'), 'url'), 'RTSH 2\'s logo is not RTSH 1\'s');
		$this->assertSame([], $rLogos::candidates('Klan Kosova'), 'only http(s) logos');

		$rRows = array_column($rLogos::propose(12, false), null, 'id');
		$this->assertSame([3, 2, 1, 5], array_keys($rRows), 'channels without a logo, by name');
		$this->assertSame('https://epg.test/rtsh2.png', $rRows[2]['candidates'][0]['url']);
	}

	public function testALogoTakenIsKeptOnThePanelOrAsALinkAndCanBeUndone(): void {
		$rDb = $this->db();
		$rLogos = \XcVm\Module\ChannelMatcher\LogoMatcher::class;
		$rDb->query("UPDATE `streams` SET `stream_icon` = 'http://old.test/2.png' WHERE `id` = 2");
		$rDownload = static fn (string $rURL): ?string => $rURL === 'http://alpha.test/logos/top.png' ? 's:1:/images/abc.png' : $rURL;

		$rResult = $rLogos::apply([[1, 'http://alpha.test/logos/top.png'], [2, 'https://epg.test/rtsh2.png'], [3, 'http://evil.test/x.png'], [99, 'https://epg.test/top.png']], 9, 1000, $rDownload);
		$this->assertSame(['applied' => 2, 'links' => 1, 'refused' => [3, 99]], $rResult, 'an address no provider or EPG source has is refused');
		$rDb->query('SELECT `id`, `stream_icon` FROM `streams` WHERE `id` IN (1, 2) ORDER BY `id`');
		$this->assertSame([1 => 's:1:/images/abc.png', 2 => 'https://epg.test/rtsh2.png'], array_column($rDb->get_rows(), 'stream_icon', 'id'));

		$this->assertSame(['count' => 2], array_intersect_key($rLogos::lastBatch(), ['count' => 0]));
		$this->assertNull(\XcVm\Module\ChannelMatcher\EpgMatcher::lastBatch(), 'an EPG undo does not undo logos');
		$this->assertSame(2, $rLogos::undoLast());
		$rDb->query('SELECT `id`, `stream_icon` FROM `streams` WHERE `id` IN (1, 2) ORDER BY `id`');
		$this->assertSame([1 => null, 2 => 'http://old.test/2.png'], array_column($rDb->get_rows(), 'stream_icon', 'id'));
	}

	public function testThePageRendersAndItsScriptParses(): void {
		$rHtml = \XcVm\Module\ChannelMatcher\ChannelMatcherPage::render([
			'categories' => [['id' => 12, 'name' => 'Albania <&>']],
			'sources' => [1 => 'EPG "AL"'],
			'last' => ['batch' => 'abc', 'at' => 1700000000, 'count' => 4],
			'last_logo' => null,
		]) . \XcVm\Module\ChannelMatcher\LogoTab::render(['stream_display_name' => 'Top "Channel"'], 'edit');
		$this->assertStringContainsString('value="Top &quot;Channel&quot;"', $rHtml);
		$this->assertStringContainsString('Albania &lt;&amp;&gt;', $rHtml);
		$this->assertStringContainsString('EPG &quot;AL&quot;', $rHtml);
		$this->assertStringContainsString('Undo the last apply (4 channels', $rHtml);
		preg_match_all('#<script>(.*?)</script>#s', $rHtml, $rScripts);
		$rFile = tempnam(sys_get_temp_dir(), 'cm-js-');
		file_put_contents((string) $rFile, implode("\n;\n", $rScripts[1]));
		exec('node --check ' . escapeshellarg((string) $rFile) . ' 2>&1', $rOut, $rExit);
		@unlink((string) $rFile);
		if ($rExit === 127) {
			self::markTestSkipped('Node.js is not installed.');
		}
		$this->assertSame(0, $rExit, implode("\n", $rOut));
	}
}
