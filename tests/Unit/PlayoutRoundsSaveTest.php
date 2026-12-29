<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\Stream\ChannelService;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\InstallSchema;

/** Saving a playout channel with another number of rounds queues its list, and only then. */
final class PlayoutRoundsSaveTest extends TestCase {
	private TestDb $rDb;

	/** @var array<string, mixed> */
	private array $rBefore = [];

	protected function setUp(): void {
		$this->rDb = new TestDb();
		foreach (['streams', 'streams_servers', 'queue', 'epg', 'bouquets', 'signals'] as $rTable) {
			$this->rDb->exec(InstallSchema::table($rTable));
		}
		DatabaseFactory::set($this->rDb);
		foreach (['db', 'rUserInfo', 'rPermissions', 'rSettings', 'allSettings'] as $rName) {
			$this->rBefore[$rName] = $GLOBALS[$rName] ?? null;
		}
		$GLOBALS['db'] = $this->rDb;
		$GLOBALS['rUserInfo'] = ['id' => 1];
		$GLOBALS['rPermissions'] = ['is_admin' => 1, 'advanced' => [], 'all_reports' => []];
		$GLOBALS['rSettings'] = ['download_images' => 0] + (array) ($GLOBALS['rSettings'] ?? []);
		$this->rDb->query("INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `stream_source`, `transcode_profile_id`, `movie_properties`) VALUES (50, 3, 'Films', ?, -2, ?)", json_encode(['vod:1', 'vod:2', 'vod:3', 'vod:4']), json_encode(['type' => 2, 'bumpers' => 1]));
		$this->rDb->query("INSERT INTO `streams_servers` (`stream_id`, `server_id`, `cchannel_rsources`) VALUES (50, ?, ?)", SERVER_ID, json_encode(['vod:1', 'vod:2', 'vod:3', 'vod:4']));
	}

	protected function tearDown(): void {
		DatabaseFactory::reset();
		foreach ($this->rBefore as $rName => $rValue) {
			$GLOBALS[$rName] = $rValue;
		}
	}

	/** @return array{0:mixed,1:int,2:int} rounds stored, builds queued, films still prepared */
	private function save(array $rFields): array {
		$this->rDb->query('DELETE FROM `queue`');
		$rReturn = ChannelService::process($rFields + ['edit' => 50, 'stream_display_name' => 'Films', 'channel_type' => 2, 'transcode_profile_id' => -2, 'playout_cards' => 1, 'stream_icon' => '',
			'video_files' => json_encode(['vod:1', 'vod:2', 'vod:3', 'vod:4']), 'bouquets' => [], 'category_id' => [],
			'server_tree_data' => json_encode([['id' => 'source', 'parent' => '#'], ['id' => (string) SERVER_ID, 'parent' => 'source']])]);
		$this->assertSame(STATUS_SUCCESS, $rReturn['status']);
		$this->rDb->query('SELECT `movie_properties` FROM `streams` WHERE `id` = 50');
		$rProps = json_decode($this->rDb->get_raw_row()['movie_properties'], true);
		$this->rDb->query("SELECT COUNT(*) AS `n` FROM `queue` WHERE `type` = 'channel' AND `stream_id` = 50 AND `server_id` = ?", SERVER_ID);
		$rQueued = (int) $this->rDb->get_row()['n'];
		$this->rDb->query('SELECT `cchannel_rsources` FROM `streams_servers` WHERE `stream_id` = 50');
		return [$rProps['rounds'] ?? null, $rQueued, count(json_decode($this->rDb->get_raw_row()['cchannel_rsources'], true))];
	}

	public function testOnlyAChangeOfRoundsLaysTheListOutAgain(): void {
		$this->assertSame([1, 0, 4], $this->save(['playout_rounds' => '1']), 'an existing channel saved as it is');
		$this->assertSame([10, 1, 4], $this->save(['playout_rounds' => '10']));
		$this->assertSame([10, 0, 4], $this->save(['playout_rounds' => '10']));
		$this->assertSame([10, 0, 4], $this->save([]), 'an edit that does not send the field keeps it');
		$this->assertSame([20, 1, 4], $this->save(['playout_rounds' => '500']));
		$this->assertSame([1, 1, 4], $this->save(['playout_rounds' => '1']));
	}
}
