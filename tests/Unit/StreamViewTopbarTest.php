<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Util\Topbar;
use XcVm\Tests\Support\InstallSchema;

/**
 * stream_view shows a live stream, a movie, a created channel, a radio station
 * or an episode. Its topbar's actions follow the kind: a movie's page offered
 * "Edit Stream" (the live stream form) and "Manage Streams" after a movie was
 * added, where the legacy topbar offered "Edit Movie" and "Manage Movies".
 */
final class StreamViewTopbarTest extends TestCase {
	private mixed $rDbBefore = null;

	protected function setUp(): void {
		$this->rDbBefore = $GLOBALS['db'] ?? null;
		$GLOBALS['db'] = new stdClass();
		$GLOBALS['rUserInfo'] = ['id' => 1, 'member_group_id' => 1];
		$GLOBALS['rPermissions'] = ['is_admin' => 1, 'advanced' => []];
	}

	protected function tearDown(): void {
		unset($GLOBALS['rUserInfo'], $GLOBALS['rPermissions']);
		$GLOBALS['db'] = $this->rDbBefore;
		(new ReflectionProperty(Topbar::class, 'db'))->setValue(null, null);
	}

	/** @return array<string, ?string> label => url */
	private static function actions(int $rType, int $rSeries = 0): array {
		$rOut = [];
		foreach (Topbar::items('stream_view', ['rID' => 42, 'rStreamType' => $rType, 'rSeriesID' => $rSeries]) as $rItem) {
			$rOut[$rItem['label']] = $rItem['url'] ?? null;
		}
		return $rOut;
	}

	public function testEachKindGoesToItsOwnEditorAndList(): void {
		$this->assertSame(['Edit Stream' => 'stream?id=42', 'Manage Streams' => 'streams'], self::actions(1));
		// Group 1 sees all; another group sees only what it may open.
		$GLOBALS['rUserInfo'] = ['id' => 9, 'member_group_id' => 5];
		$GLOBALS['rPermissions'] = ['is_admin' => 1, 'advanced' => ['movies']];
		$this->assertSame(['Manage Movies' => 'movies'], self::actions(2));
		$GLOBALS['rUserInfo'] = ['id' => 1, 'member_group_id' => 1];
		$GLOBALS['rPermissions'] = ['is_admin' => 1, 'advanced' => []];
		$this->assertSame(['Edit Movie' => 'movie?id=42', 'Manage Movies' => 'movies'], self::actions(2));
		$this->assertSame(['Edit Channel' => 'created_channel?id=42', 'Manage Channels' => 'created_channels'], self::actions(3));
		$this->assertSame(['Edit Station' => 'radio?id=42', 'Manage Stations' => 'radios'], self::actions(4));
		$this->assertSame(['Edit Episode' => 'episode?id=42&sid=7', 'View Episodes' => 'episodes?series=7', 'Manage Series' => 'series'], self::actions(5, 7));
		$this->assertSame(['Edit Stream', 'Manage Streams'], array_column(Topbar::items('stream_view', ['rID' => 42]), 'label'), 'without a kind: as before');
		$this->assertSame('movie?id=42', Topbar::items('stream_view', ['rID' => '42&x="><b>', 'rStreamType' => 2])[0]['url'], 'the id is a number in the link');
	}

	public function testTheKindIsReadFromTheStream(): void {
		$rDb = new TestDb();
		$rDb->exec(InstallSchema::table('streams'));
		$rDb->exec(InstallSchema::table('streams_episodes'));
		$rDb->exec("INSERT INTO `streams` (`id`, `type`, `stream_display_name`) VALUES (10, 2, 'A film'), (11, 5, 'S01E01'), (12, 1, 'Live')");
		$rDb->exec('INSERT INTO `streams_episodes` (`series_id`, `stream_id`, `season_num`, `episode_num`) VALUES (7, 11, 1, 1)');
		(new ReflectionProperty(Topbar::class, 'db'))->setValue(null, $rDb);

		$this->assertSame([2, 0], Topbar::streamKind(10));
		$this->assertSame([5, 7], Topbar::streamKind(11));
		$this->assertSame([1, 0], Topbar::streamKind(12));
		$this->assertSame([1, 0], Topbar::streamKind(999), 'a stream that is not there: the live actions');
		$this->assertSame([1, 0], Topbar::streamKind(0));
	}
}
