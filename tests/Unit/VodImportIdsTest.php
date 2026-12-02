<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Events\EventDispatcher;
use XcVm\Core\Events\Vod\VodImportResultEvent;
use XcVm\Domain\Vod\VodItemImporter;
use XcVm\Infrastructure\Tmdb\TmdbApiService;
use XcVm\Tests\Support\InstallSchema;

/**
 * VOD import by id: a TMDb or IMDb id in the name (a library named for
 * Plex/Jellyfin) names the record, a movie of an Xtream provider brings the
 * provider's TMDb id (taken when its title fits), and every import says in
 * its Notes and its result how the record was found.
 */
final class VodImportIdsTest extends TestCase {
	private TestDb $db;
	private array $settingsBefore;
	private $globalDbBefore;
	/** @var VodImportResultEvent[] */
	private array $results = [];
	/** @var list<string> */
	private array $asked = [];

	protected function setUp(): void {
		defined('SERVER_ID') || define('SERVER_ID', 1);
		TmdbApiService::requireLibrary();
		$this->db = new TestDb();
		$this->db->exec(InstallSchema::table('streams'));
		$this->db->exec(InstallSchema::table('streams_servers'));
		VodItemImporter::setDb($this->db);
		$this->globalDbBefore = $GLOBALS['db'] ?? null;
		$GLOBALS['db'] = $this->db;
		$this->settingsBefore = SettingsManager::getAll();
		SettingsManager::set(['tmdb_api_key' => 'k3y', 'tmdb_language' => '', 'parse_type' => 'ptn', 'fallback_parser' => 0, 'percentage_match' => 80, 'download_images' => 0]);
		EventDispatcher::listen(VodImportResultEvent::class, function (VodImportResultEvent $e): void {
			$this->results[] = $e;
		});
		array_map('unlink', glob(WATCH_TMP_PATH . 'provider_tmdb_*') ?: []);
		array_map('unlink', glob(WATCH_TMP_PATH . 'movie_*.cache') ?: []);
	}

	protected function tearDown(): void {
		EventDispatcher::unlisten(VodImportResultEvent::class);
		SettingsManager::set($this->settingsBefore);
		$GLOBALS['db'] = $this->globalDbBefore;
		VodItemImporter::useProviderFetcher(null);
		TmdbApiService::useFetcher(null);
		array_map('unlink', glob(WATCH_TMP_PATH . 'provider_tmdb_*') ?: []);
		array_map('unlink', glob(WATCH_TMP_PATH . 'movie_*.cache') ?: []);
	}

	private function thread(string $rTitle, string $rFile): array {
		return [
			'import' => true, 'type' => 'movie', 'title' => $rTitle, 'file' => $rFile, 'subtitles' => [], 'servers' => [SERVER_ID],
			'fb_category_id' => [7], 'fb_bouquets' => [], 'disable_tmdb' => false, 'ignore_no_match' => false, 'bouquets' => [], 'category_id' => [],
			'language' => '', 'watch_categories' => [1 => [], 2 => []], 'read_native' => 0, 'movie_symlink' => 0, 'remove_subtitles' => 0,
			'direct_source' => 0, 'direct_proxy' => 0, 'auto_encode' => false, 'auto_upgrade' => false, 'fallback_title' => false,
			'ffprobe_input' => false, 'transcode_profile_id' => null, 'target_container' => 'mp4', 'max_genres' => 0, 'duplicate_tmdb' => true,
		];
	}

	/** @param array<int, array{0:string,1:string}> $rMovies id => [title, release date] */
	private function tmdb(array $rMovies, array $rSearch = []): FakeTmdbClient {
		$rMovie = fn ($rID) => isset($rMovies[(int) $rID]) ? new Movie(['id' => (int) $rID, 'title' => $rMovies[(int) $rID][0], 'original_title' => $rMovies[(int) $rID][0], 'release_date' => $rMovies[(int) $rID][1], 'credits' => ['cast' => [], 'crew' => []], 'genres' => [], 'poster_path' => '', 'backdrop_path' => '', 'trailers' => [], 'overview' => '', 'vote_average' => 7.5, 'runtime' => 100, 'production_countries' => []]) : new Movie([]);
		return new FakeTmdbClient([
			'getMovie' => function ($rID) use ($rMovie) { $this->asked[] = 'getMovie ' . $rID; return $rMovie($rID); },
			'searchMovie' => function ($rTerm) use ($rSearch) { $this->asked[] = 'search ' . $rTerm; return $rSearch; },
		]);
	}

	private function notes(): string {
		$this->db->query('SELECT `notes`, `tmdb_id` FROM `streams` WHERE `id` = ?;', $this->results[0]->streamId);
		return (string) $this->db->get_row()['notes'];
	}

	public function testIdTagsInAName(): void {
		$this->assertSame(['tmdb' => 489925, 'imdb' => null], VodItemImporter::idTags('Shadow (2018) {tmdb-489925}'));
		$this->assertSame(['tmdb' => 489925, 'imdb' => null], VodItemImporter::idTags('Shadow [tmdbid=489925] 1080p'));
		$this->assertSame(['tmdb' => null, 'imdb' => 'tt6864046'], VodItemImporter::idTags('Shadow (2018) {imdb-tt6864046}'));
		$this->assertSame(['tmdb' => 1399, 'imdb' => 'tt0944947'], VodItemImporter::idTags('Game of Thrones [imdbid-TT0944947] [tmdbid-1399]'));
		$this->assertSame(['tmdb' => null, 'imdb' => null], VodItemImporter::idTags('1917 (2019)'));
		$this->assertSame(['tmdb' => null, 'imdb' => null], VodItemImporter::idTags('tmdb 603 The Matrix'));
		$this->assertSame('Shadow (2018)', VodItemImporter::stripIdTags('Shadow (2018) {tmdb-489925} [imdbid-tt6864046]'));
		$this->assertSame(['Show - S01E01', 'Season 01', 'Show (2011) {tmdb-1399}'], VodItemImporter::idTagPlaces(['import' => false], '/media/Show (2011) {tmdb-1399}/Season 01/Show - S01E01.mkv'));
	}

	public function testATmdbIdInTheNameNamesTheMovie(): void {
		$this->expectOutputRegex('/Matched by the id in the name: TMDb 489925.*Success!/s');
		VodItemImporter::run($this->thread('Shadow (2018) {tmdb-489925}', 'http://plain.test/files/shadow.mp4'), 60, $this->tmdb([489925 => ['Ying', '2018-09-30']]));

		$this->assertSame(VodImportResultEvent::STATUS_IMPORTED, $this->results[0]->status);
		$this->assertSame(['tag', null, 489925], [$this->results[0]->matchBy, $this->results[0]->matchScore, $this->results[0]->tmdbId]);
		$this->assertSame('TMDb match: id in the name #489925', $this->notes());
		$this->assertNotContains('search Shadow', $this->asked, 'no search by name');
	}

	public function testAnImdbIdInTheNameGoesThroughTmdbsFind(): void {
		$this->expectOutputRegex('/Success!/');
		TmdbApiService::useFetcher(fn () => json_encode(['movie_results' => [['id' => 489925]]]));
		VodItemImporter::run($this->thread('Shadow {imdb-tt6864046}', 'http://plain.test/files/shadow.mp4'), 60, $this->tmdb([489925 => ['Ying', '2018-09-30']]));
		$this->assertSame(['tag', 489925], [$this->results[0]->matchBy, $this->results[0]->tmdbId]);
	}

	public function testAProvidersTmdbIdIsTakenWhenItsTitleFits(): void {
		$this->expectOutputRegex("/Matched by the provider's TMDb id: 603 \\(100%\\).*Success!/s");
		VodItemImporter::useProviderFetcher(function (string $rUrl): ?string {
			$this->asked[] = $rUrl;
			return json_encode(['info' => ['tmdb_id' => '603', 'name' => 'The Matrix']]);
		});
		VodItemImporter::run($this->thread('EN - The Matrix (1999)', 'http://prov.test:8080/movie/us%2Ber/p4ss/123.mp4'), 60, $this->tmdb([603 => ['The Matrix', '1999-03-30']]));

		$this->assertSame(['provider', 100, 603], [$this->results[0]->matchBy, $this->results[0]->matchScore, $this->results[0]->tmdbId]);
		$this->assertSame('TMDb match: provider id #603, title 100%', $this->notes());
		$this->assertContains('http://prov.test:8080/player_api.php?username=us%2Ber&password=p4ss&action=get_vod_info&vod_id=123', $this->asked);
		$this->assertFalse((bool) array_filter($this->asked, fn ($a) => str_starts_with($a, 'search ')), 'no search by name');
	}

	public function testAProvidersWrongIdFallsBackToTheName(): void {
		$this->expectOutputRegex("/does not fit the title.*Success!/s");
		VodItemImporter::useProviderFetcher(fn () => json_encode(['info' => ['tmdb_id' => 999]]));
		$rSearch = [new Movie(['id' => 603, 'title' => 'The Matrix', 'original_title' => 'The Matrix', 'release_date' => '1999-03-30'])];
		VodItemImporter::run($this->thread('The Matrix (1999)', 'http://prov.test/movie/u/p/123.mkv'), 60, $this->tmdb([999 => ['Some Other Film', '2005-01-01'], 603 => ['The Matrix', '1999-03-30']], $rSearch));

		$this->assertSame(['name', 100, 603], [$this->results[0]->matchBy, $this->results[0]->matchScore, $this->results[0]->tmdbId]);
		$this->assertSame('TMDb match: by name 100% #603', $this->notes());
	}

	public function testTheProviderIsAskedOnceAWeekPerMovie(): void {
		$rCalls = 0;
		VodItemImporter::useProviderFetcher(function () use (&$rCalls): ?string { $rCalls++; return '{"info":{"tmdb":"603"}}'; });
		$this->assertSame(603, VodItemImporter::providerTmdbId('https://prov.test/movie/u/p/123.mp4'));
		$this->assertSame(603, VodItemImporter::providerTmdbId('https://prov.test/movie/u/p/123.mp4'));
		$this->assertSame(1, $rCalls);
		$this->assertNull(VodItemImporter::providerTmdbId('https://prov.test/series/u/p/123.mp4'), 'an episode URL names no movie');
		$this->assertNull(VodItemImporter::providerTmdbId('/media/movies/123.mp4'));

		VodItemImporter::useProviderFetcher(fn () => '{"info":{"kinopoisk_url":"https://www.themoviedb.org/movie/550"}}');
		$this->assertSame(550, VodItemImporter::providerTmdbId('http://prov.test/movie/u/p/124.mp4'));
		VodItemImporter::useProviderFetcher(fn () => null);
		$this->assertNull(VodItemImporter::providerTmdbId('http://prov.test/movie/u/p/125.mp4'));
	}

	public function testAProvidersLanguageTagIsLeftOutOfTheTitleCheck(): void {
		$rMatrix = new Movie(['id' => 603, 'title' => 'The Matrix', 'original_title' => 'The Matrix']);
		foreach (['EN - The Matrix', '|EN| The Matrix', '[IT] The Matrix', 'The Matrix'] as $rName) {
			$this->assertSame(100.0, VodItemImporter::titleScore($rMatrix, $rName, true), $rName);
		}
		$this->assertLessThan(80, VodItemImporter::titleScore($rMatrix, 'The Matrix Reloaded', true));
	}

	public function testANameMatchSaysHowSureItIs(): void {
		$this->expectOutputRegex('/Success!/');
		$rSearch = [new Movie(['id' => 603, 'title' => 'The Matrix', 'original_title' => 'The Matrix', 'release_date' => '1999-03-30'])];
		VodItemImporter::run($this->thread('The Matrix (1999)', 'http://plain.test/files/m.mp4'), 60, $this->tmdb([603 => ['The Matrix', '1999-03-30']], $rSearch));
		$this->assertSame(['name', 100, 603], [$this->results[0]->matchBy, $this->results[0]->matchScore, $this->results[0]->tmdbId]);
	}

	public function testNoMatchIsSaidToo(): void {
		$this->expectOutputRegex('/No match!/');
		VodItemImporter::run($this->thread('Nothing Like It (2030)', 'http://plain.test/files/x.mp4'), 60, $this->tmdb([]));
		$this->assertSame([VodImportResultEvent::STATUS_NO_MATCH, 'none'], [$this->results[0]->status, $this->results[0]->matchBy]);
	}
}
