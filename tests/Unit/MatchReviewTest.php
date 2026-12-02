<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\Vod\VodItemImporter;
use XcVm\Module\MatchReview\MatchReview;
use XcVm\Module\MatchReview\MatchReviewController;
use XcVm\Tests\Support\InstallSchema;

/**
 * TMDb match review: the import's Notes line read back, what is to check,
 * and the page.
 */
final class MatchReviewTest extends TestCase {
	public static function setUpBeforeClass(): void {
		$rDir = glob(dirname(__DIR__, 2) . '/src/Modules/match-review_*')[0] ?? null;
		if ($rDir === null) {
			self::markTestSkipped('The match-review module is not in this tree.');
		}
		require_once $rDir . '/MatchReview.php';
		require_once $rDir . '/MatchReviewController.php';
	}

	protected function tearDown(): void {
		(new ReflectionProperty(MatchReview::class, 'db'))->setValue(null, null);
	}

	public function testItReadsTheLinesTheImportWrites(): void {
		foreach ([
			['tag', null, 489925],
			['provider', 100, 603],
			['name', 78, 603],
			['metadata', 92, 7],
			['none', null, null],
		] as [$rBy, $rScore, $rTmdb]) {
			$this->assertSame(['by' => $rBy, 'score' => $rScore, 'tmdb' => $rTmdb], MatchReview::parse(VodItemImporter::matchNote($rBy, $rScore === null ? null : (float) $rScore, $rTmdb)), $rBy);
		}
		$this->assertSame(['by' => 'name', 'score' => 100, 'tmdb' => 1399], MatchReview::parse("Episode number matched by TMDb title: \"Le Divan\" (100%)\nTMDb match: by name 100% #1399"), 'the last line counts');
		$this->assertNull(MatchReview::parse('my own note'));
		$this->assertNull(MatchReview::parse(''));
	}

	public function testWhatIsToCheck(): void {
		$this->assertTrue(MatchReview::needsReview(['by' => 'none', 'score' => null, 'tmdb' => null], 90));
		$this->assertFalse(MatchReview::needsReview(['by' => 'tag', 'score' => null, 'tmdb' => 1], 100));
		$this->assertTrue(MatchReview::needsReview(['by' => 'name', 'score' => 85, 'tmdb' => 1], 90));
		$this->assertFalse(MatchReview::needsReview(['by' => 'name', 'score' => 90, 'tmdb' => 1], 90));
		$this->assertTrue(MatchReview::needsReview(['by' => 'provider', 'score' => 99, 'tmdb' => 1], 100));
	}

	public function testTheListAndItsCounts(): void {
		$rDb = new TestDb();
		$rDb->exec(InstallSchema::table('streams'));
		$rDb->exec(InstallSchema::table('streams_series'));
		$rDb->exec("INSERT INTO `streams_series` (`id`, `title`) VALUES (5, 'Les Psys')");
		$rDb->exec("INSERT INTO `streams` (`id`, `type`, `stream_display_name`, `notes`, `added`, `series_no`) VALUES
			(1, 2, 'Shadow', 'TMDb match: id in the name #489925', 100, 0),
			(2, 2, 'The Matrix', 'TMDb match: by name 100% #603', 200, 0),
			(3, 2, 'Heat', 'TMDb match: by name 72% #949', 300, 0),
			(4, 2, 'Nowhere', 'TMDb match: none', 400, 0),
			(5, 5, 'Les Psys - S01E02', 'TMDb match: by name 81% #1399', 500, 5),
			(6, 2, 'Old import', 'imported by hand', 50, 0),
			(7, 1, 'A channel', 'TMDb match: none', 600, 0)");
		(new ReflectionProperty(MatchReview::class, 'db'))->setValue(null, $rDb);

		$rAll = MatchReview::list('all', true, 90);
		$this->assertSame([5, 4, 3], array_column($rAll['rows'], 'id'), 'to check, newest first; channels and items without the line left out');
		$this->assertSame(['tag' => 1, 'provider' => 0, 'name' => 3, 'metadata' => 0, 'none' => 1, 'review' => 3], $rAll['counts']);
		$this->assertSame(5, $rAll['total']);
		$this->assertSame(['episode', 'Les Psys', 5], [$rAll['rows'][0]['kind'], $rAll['rows'][0]['series'], $rAll['rows'][0]['series_id']]);

		$this->assertSame([4, 3, 2, 1], array_column(MatchReview::list('movie', false, 90)['rows'], 'id'));
		$this->assertSame([5], array_column(MatchReview::list('episode', true, 90)['rows'], 'id'));
		$this->assertSame([], array_column(MatchReview::list('episode', true, 80)['rows'], 'id'), 'under 80%: the episode at 81% is fine');
	}

	public function testThePageEscapesTitlesAndLinksEachItem(): void {
		$rHtml = MatchReviewController::render(['rows' => [
			['id' => 3, 'kind' => 'movie', 'name' => '<b>Heat</b>', 'series' => '', 'series_id' => 0, 'added' => 0, 'review' => true, 'by' => 'name', 'score' => 72, 'tmdb' => 949],
			['id' => 5, 'kind' => 'episode', 'name' => 'S01E02', 'series' => 'Les Psys', 'series_id' => 5, 'added' => 0, 'review' => true, 'by' => 'none', 'score' => null, 'tmdb' => null],
		], 'counts' => ['tag' => 0, 'provider' => 0, 'name' => 1, 'metadata' => 0, 'none' => 1, 'review' => 2], 'total' => 2, 'more' => false], 'all', 90, false, true, true, false);
		$this->assertStringNotContainsString('<b>Heat</b>', $rHtml);
		$this->assertStringContainsString('&lt;b&gt;Heat&lt;/b&gt;', $rHtml);
		$this->assertStringContainsString('href="./movie?id=3"', $rHtml);
		$this->assertStringNotContainsString('./episode?id=5', $rHtml, 'no edit link without the permission');
		$this->assertStringContainsString('https://www.themoviedb.org/movie/949', $rHtml);
	}
}
