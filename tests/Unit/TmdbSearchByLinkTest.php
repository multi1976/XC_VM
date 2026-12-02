<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Config\SettingsManager;
use XcVm\Infrastructure\Tmdb\TmdbApiService;

/**
 * Add/Edit Movie and Series: a TMDb link, an IMDb id or an IMDb link typed in
 * the title finds that one title, without a search by words (where a name
 * shared by many films, or a title TMDb keeps in its original language, made
 * the right one hard to find).
 */
final class TmdbSearchByLinkTest extends TestCase {
	private array $rSettings;
	private array $rCalls = [];

	protected function setUp(): void {
		TmdbApiService::requireLibrary();
		$this->rSettings = SettingsManager::getAll();
		SettingsManager::set(['tmdb_api_key' => 'k3y', 'parse_type' => 'guessit']);
		$this->rCalls = [];
	}

	protected function tearDown(): void {
		SettingsManager::set($this->rSettings);
		TmdbApiService::useFetcher(null);
	}

	/** @return array{tmdb:?int,imdb:?string,type:?string}|null */
	private static function ref(string $rTerm): ?array {
		return TmdbApiService::titleRef($rTerm);
	}

	public function testWhatCountsAsALinkOrAnId(): void {
		$this->assertSame(['tmdb' => 603, 'imdb' => null, 'type' => 'movie'], self::ref('https://www.themoviedb.org/movie/603-the-matrix'));
		$this->assertSame(['tmdb' => 1399, 'imdb' => null, 'type' => 'series'], self::ref(' https://themoviedb.org/tv/1399 '));
		$this->assertSame(['tmdb' => 489925, 'imdb' => null, 'type' => 'movie'], self::ref('https://www.themoviedb.org/movie/489925-ying?language=sq-AL'));
		$this->assertSame(['tmdb' => 603, 'imdb' => null, 'type' => 'movie'], self::ref('https://www.themoviedb.org/de-DE/movie/603/'));
		$this->assertSame(['tmdb' => null, 'imdb' => 'tt0133093', 'type' => null], self::ref('tt0133093'));
		$this->assertSame(['tmdb' => null, 'imdb' => 'tt6864046', 'type' => null], self::ref('https://www.imdb.com/title/tt6864046/?ref_=nv_sr_srsg_0'));
		$this->assertSame(['tmdb' => null, 'imdb' => 'tt0944947', 'type' => null], self::ref('https://m.imdb.com/fr/title/TT0944947'));

		foreach (['1917', 'The Matrix', 'tt12', 'https://evil.test/movie/603', 'https://www.themoviedb.org.evil.test/movie/603', 'https://www.imdb.com/name/nm0000206/', 'javascript:tt0133093', ''] as $rNot) {
			$this->assertNull(self::ref($rNot), $rNot);
		}
	}

	public function testATmdbLinkGivesThatTitleAndNoSearchByWords(): void {
		$rClient = new FakeTmdbClient([
			'getMovie' => function ($rID) { $this->rCalls[] = 'getMovie ' . $rID; return new Movie(['id' => $rID, 'title' => 'The Matrix', 'original_title' => 'The Matrix']); },
			'searchMovie' => function () { $this->rCalls[] = 'search'; return []; },
		]);
		$rOut = TmdbApiService::search('https://www.themoviedb.org/movie/603-the-matrix', 'movie', null, null, $rClient);
		$this->assertTrue($rOut['result']);
		$this->assertSame([603], array_column($rOut['data'], 'id'));
		$this->assertSame(['getMovie 603'], $this->rCalls);
	}

	public function testALinkOfTheOtherKindSaysSo(): void {
		$rClient = new FakeTmdbClient(['getTVShow' => function () { $this->rCalls[] = 'getTVShow'; return null; }]);
		$this->assertSame(['result' => false, 'error' => 'This is a TMDb movie link.'], TmdbApiService::search('https://www.themoviedb.org/movie/603', 'series', null, null, $rClient));
		$this->assertSame(['result' => false, 'error' => 'This is a TMDb series link.'], TmdbApiService::search('https://www.themoviedb.org/tv/1399', 'movie', null, null, $rClient));
		$this->assertSame([], $this->rCalls);
	}

	public function testAnImdbIdIsFoundThroughTmdb(): void {
		TmdbApiService::useFetcher(function (string $rUrl, array $rHeaders): ?string {
			$this->rCalls[] = $rUrl;
			return json_encode(['movie_results' => [['id' => 489925]], 'tv_results' => [['id' => 9]]]);
		});
		$rClient = new FakeTmdbClient([
			'getMovie' => fn ($rID) => new Movie(['id' => $rID, 'title' => 'Shadow', 'original_title' => '影', 'original_language' => 'zh']),
			'searchMovie' => function () { $this->rCalls[] = 'search'; return []; },
		]);
		$rOut = TmdbApiService::search('https://www.imdb.com/title/tt6864046/', 'movie', null, null, $rClient);
		$this->assertSame([489925], array_column($rOut['data'], 'id'));
		$this->assertSame(['https://api.themoviedb.org/3/find/tt6864046?external_source=imdb_id&api_key=k3y'], $this->rCalls);
	}

	public function testAnImdbIdOfASeriesInASeriesSearch(): void {
		TmdbApiService::useFetcher(fn () => json_encode(['movie_results' => [], 'tv_results' => [['id' => 1399]]]));
		$rClient = new FakeTmdbClient(['getTVShow' => fn ($rID) => new TVShow(['id' => $rID, 'name' => 'Game of Thrones'])]);
		$this->assertSame([1399], array_column(TmdbApiService::search('tt0944947', 'series', null, null, $rClient)['data'], 'id'));
	}

	public function testAnImdbIdTmdbDoesNotKnowOrCannotAnswer(): void {
		$rClient = new FakeTmdbClient(['searchMovie' => function () { $this->rCalls[] = 'search'; return []; }]);
		TmdbApiService::useFetcher(fn () => json_encode(['movie_results' => [], 'tv_results' => []]));
		$this->assertSame(['result' => false], TmdbApiService::search('tt0000001', 'movie', null, null, $rClient));
		TmdbApiService::useFetcher(fn () => null);
		$this->assertSame(['result' => false], TmdbApiService::search('tt0000001', 'movie', null, null, $rClient));
		TmdbApiService::useFetcher(fn () => '{"status_message":"Invalid API key"}');
		$this->assertSame(['result' => false], TmdbApiService::search('tt0000001', 'movie', null, null, $rClient));
		$this->assertSame([], $this->rCalls, 'an id is never searched as words');
	}

	public function testAReadTokenGoesAsABearerHeader(): void {
		SettingsManager::set(['tmdb_api_key' => 'eyJtoken']);
		$rSeen = [];
		TmdbApiService::useFetcher(function (string $rUrl, array $rHeaders) use (&$rSeen): ?string {
			$rSeen = [$rUrl, $rHeaders['Authorization'] ?? ''];
			return '{"movie_results":[]}';
		});
		TmdbApiService::search('tt0133093', 'movie', null, null, new FakeTmdbClient());
		$this->assertSame(['https://api.themoviedb.org/3/find/tt0133093?external_source=imdb_id', 'Bearer eyJtoken'], $rSeen);
	}
}
