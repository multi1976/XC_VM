<?php

namespace XcVm\Infrastructure\Tmdb;

use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Vod\TMDbService;
use XcVm\Domain\Vod\VodItemImporter;

/**
 * TmdbApiService
 *
 * Сервис для работы с \TMDB API.
 * (Назван TmdbApiService, а не TmdbService, чтобы не конфликтовать с доменным
 *  TMDbService — имена классов в PHP регистронезависимы.)
 *
 * Ответственность:
 *   - Создание экземпляра \TMDB с правильной локализацией
 *   - Поиск фильмов/сериалов по названию или \TMDB ID
 *   - Получение детальной информации (getMovie, getTVShow, getSeason)
 *   - Трейлеры сериалов
 *
 * Зависимости:
 *   - includes/libs/tmdb.php (класс \TMDB)
 *   - includes/libs/tmdb_release.php (parserelease)
 *   - includes/admin.php (getSeriesTrailer)
 *
 * @package XC_VM_Infrastructure_Tmdb
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class TmdbApiService {
	/**
	 * Создать экземпляр \TMDB API-клиента
	 *
	 * @param string      $apiKey   \TMDB API key
	 * @param string|null $language Язык запроса (приоритет: явный → настройка → default)
	 */
	public static function createClient(string $apiKey, ?string $language = null): \TMDB {
		self::requireLibrary();

		if ($language !== null && $language !== '') {
			return new \TMDB($apiKey, $language);
		}

		$settingsLang = SettingsManager::getString('tmdb_language');
		if ($settingsLang !== '') {
			return new \TMDB($apiKey, $settingsLang);
		}

		return new \TMDB($apiKey);
	}

	/**
	 * Поиск по \TMDB (фильмы, сериалы, эпизоды)
	 *
	 * Поддерживает поиск:
	 *   - По числовому ID (прямой getMovie/getTVShow/getSeason)
	 *   - По текстовому запросу (searchMovie/searchTVShow)
	 *
	 * @param string      $term     Поисковый запрос или \TMDB ID
	 * @param string      $type     Тип: movie|series|episode
	 * @param string|null $language Язык запроса
	 * @param int|null    $season   Номер сезона (для episode)
	 * @return array ['result' => bool, 'data' => array|null]
	 */
	public static function search(string $term, string $type, ?string $language = null, ?int $season = null, ?object $rTMDB = null): array {
		$apiKey = SettingsManager::getString('tmdb_api_key');
		if ($apiKey === '') {
			return ['result' => false];
		}

		self::requireLibrary();
		// $rTMDB: a client of the caller's, for tests.
		$rTMDB ??= self::createClient($apiKey, $language);
		$rByID = [];

		// A TMDb link, an IMDb id or an IMDb link names one title: no search by words.
		$rRef = self::titleRef($term);
		if ($rRef !== null && in_array($type, ['movie', 'series'], true)) {
			if ($rRef['type'] !== null && $rRef['type'] !== $type) {
				return ['result' => false, 'error' => $rRef['type'] === 'movie' ? 'This is a TMDb movie link.' : 'This is a TMDb series link.'];
			}
			$rIDs = $rRef['tmdb'] !== null ? [$rRef['tmdb']] : self::findImdb((string) $rRef['imdb'], $type, $apiKey);
			$rRows = [];
			foreach ($rIDs as $rID) {
				foreach (self::fetchByID($rTMDB, (string) $rID, $type, null) ?? [] as $rRow) {
					if (is_array($rRow) && !empty($rRow['id'])) {
						$rRows[] = $rRow;
					}
				}
			}
			return $rRows !== [] ? ['result' => true, 'data' => $rRows] : ['result' => false];
		}

		// Прямой поиск по числовому \TMDB ID
		if (is_numeric($term) && in_array($type, ['movie', 'series', 'episode'])) {
			$rResult = self::fetchByID($rTMDB, $term, $type, $season);
			if (is_array($rResult)) {
				if ($type === 'episode') {
					return ['result' => true, 'data' => $rResult];
				}
				// A movie or a series may be named by a number ("1917", "300"): the
				// record of that id comes first, and the titles that match after it.
				$rByID = array_values(array_filter($rResult, static fn($rRow): bool => is_array($rRow) && isset($rRow['id'])));
			}
		}

		// Текстовый поиск
		$rRelease = VodItemImporter::parserelease($term, (string) SettingsManager::get('parse_type'));
		$searchTerm = $rRelease['title'] ?? $term;
		$rJSON = [];

		if ($type === 'movie') {
			foreach ($rTMDB->searchMovie($searchTerm) as $rResult) {
				$rJSON[] = json_decode($rResult->getJSON(), true);
			}
		} elseif ($type === 'series') {
			foreach ($rTMDB->searchTVShow($searchTerm) as $rResult) {
				$rJSON[] = json_decode($rResult->getJSON(), true);
			}
		}

		$rSeen = array_column($rByID, 'id');
		foreach ($rJSON as $rRow) {
			if (!in_array($rRow['id'] ?? null, $rSeen)) {
				$rByID[] = $rRow;
			}
		}

		if (count($rByID) > 0) {
			return ['result' => true, 'data' => $rByID];
		}

		return ['result' => false];
	}

	/**
	 * A search term that names one title: a TMDb link (themoviedb.org/movie/603,
	 * /tv/1399, with or without a language path or a slug), an IMDb id (tt0133093)
	 * or an IMDb link. Null for anything else, a bare number included (that one
	 * is both an id and a title, see search()).
	 *
	 * @return array{tmdb:?int,imdb:?string,type:?string}|null type is the link's own (movie|series), null for IMDb
	 */
	public static function titleRef(string $rTerm): ?array {
		$rTerm = trim($rTerm);
		if (preg_match('~^https?://(?:www\.)?themoviedb\.org/(?:[a-z]{2}(?:-[A-Za-z]{2})?/)?(movie|tv)/(\d{1,10})(?:[-/?#].*)?$~i', $rTerm, $m)) {
			return ['tmdb' => (int) $m[2], 'imdb' => null, 'type' => strtolower($m[1]) === 'tv' ? 'series' : 'movie'];
		}
		if (preg_match('~^(?:https?://(?:www\.|m\.)?imdb\.com/(?:[a-z]{2}/)?title/)?(tt\d{7,10})(?:[/?#].*)?$~i', $rTerm, $m)) {
			return ['tmdb' => null, 'imdb' => strtolower($m[1]), 'type' => null];
		}
		return null;
	}

	/** @var (callable(string, array<string, string>): ?string)|null test seam: url, headers => body */
	private static $rFetcher = null;

	/** @param (callable(string, array<string, string>): ?string)|null $rFetcher */
	public static function useFetcher(?callable $rFetcher): void {
		self::$rFetcher = $rFetcher;
	}

	/**
	 * The TMDb ids of an IMDb id, with the panel's key: for the VOD import of a
	 * name tagged {imdb-tt…}. Empty without a key or an answer.
	 *
	 * @param 'movie'|'series' $rType
	 * @return list<int>
	 */
	public static function imdbToTmdb(string $rImdb, string $rType): array {
		$rKey = SettingsManager::getString('tmdb_api_key');
		if ($rKey === '' || !preg_match('/^tt\d{7,10}$/i', $rImdb)) {
			return [];
		}
		return self::findImdb(strtolower($rImdb), $rType, $rKey);
	}

	/**
	 * The TMDb ids of an IMDb id (TMDb's find endpoint): a movie's for a movie
	 * search, a series' for a series search. The PHP client has no find, so one
	 * HTTPS GET of our own.
	 *
	 * @return list<int>
	 */
	private static function findImdb(string $rImdb, string $rType, string $rKey): array {
		$rBearer = str_starts_with($rKey, 'eyJ');
		$rUrl = 'https://api.themoviedb.org/3/find/' . rawurlencode($rImdb) . '?external_source=imdb_id' . ($rBearer ? '' : '&api_key=' . rawurlencode($rKey));
		$rHeaders = ['Accept' => 'application/json'] + ($rBearer ? ['Authorization' => 'Bearer ' . $rKey] : []);
		if (self::$rFetcher !== null) {
			$rBody = (self::$rFetcher)($rUrl, $rHeaders);
		} else {
			$ch = curl_init($rUrl);
			curl_setopt_array($ch, [
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CONNECTTIMEOUT => 4,
				CURLOPT_TIMEOUT => 8,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
				CURLOPT_HTTPHEADER => array_map(static fn (string $k, string $v): string => $k . ': ' . $v, array_keys($rHeaders), $rHeaders),
			]);
			$rBody = curl_exec($ch);
			$rCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
			curl_close($ch);
			if ($rCode !== 200) {
				$rBody = null;
			}
		}
		$rData = is_string($rBody) ? json_decode($rBody, true) : null;
		$rList = is_array($rData) ? ($rData[$rType === 'series' ? 'tv_results' : 'movie_results'] ?? []) : [];
		$rIDs = [];
		foreach (is_array($rList) ? $rList : [] as $rItem) {
			if (is_array($rItem) && (int) ($rItem['id'] ?? 0) > 0) {
				$rIDs[] = (int) $rItem['id'];
			}
		}
		return array_values(array_unique($rIDs));
	}

	/**
	 * Получить детальную информацию о фильме/сериале по \TMDB ID
	 *
	 * @param int         $id       \TMDB ID
	 * @param string      $type     Тип: movie|series
	 * @param string|null $language Язык запроса
	 * @return array ['result' => bool, 'data' => array|null]
	 */
	public static function getDetails(int $id, string $type, ?string $language = null): array {
		$apiKey = SettingsManager::getString('tmdb_api_key');
		if ($apiKey === '') {
			return ['result' => false];
		}

		self::requireLibrary();
		$rTMDB = self::createClient($apiKey, $language);
		$rResult = null;

		if ($type === 'movie') {
			$rMovie = $rTMDB->getMovie($id);
			$rResult = json_decode($rMovie->getJSON(), true);
			$rResult['trailer'] = $rMovie->getTrailer();
		} elseif ($type === 'series') {
			$rSeries = $rTMDB->getTVShow($id);
			$rResult = json_decode($rSeries->getJSON(), true);
			$settingsLang = SettingsManager::getString('tmdb_language');
			$rResult['trailer'] = TMDbService::getSeriesTrailer($id, ($language ?: $settingsLang));
		}

		if (!$rResult) {
			return ['result' => false];
		}

		return ['result' => true, 'data' => $rResult];
	}

	/**
	 * Получить данные по числовому ID
	 *
	 * @param \TMDB     $tmdb   Экземпляр \TMDB
	 * @param string   $id     \TMDB ID
	 * @param string   $type   Тип: movie|series|episode
	 * @param int|null $season Номер сезона
	 */
	private static function fetchByID(object $tmdb, string $id, string $type, ?int $season): ?array {
		if ($type === 'movie') {
			return [json_decode($tmdb->getMovie((int) $id)->getJSON(), true)];
		}

		if ($type === 'series') {
			return [json_decode($tmdb->getTVShow((int) $id)->getJSON(), true)];
		}

		if ($type === 'episode' && $season !== null) {
			$rResult = json_decode($tmdb->getSeason((int) $id, $season)->getJSON(), true);
			if (isset($rResult['tvshow_id']) && $rResult['tvshow_id'] == 0) {
				return null;
			}
			return $rResult;
		}

		return null;
	}

	/**
	 * Подключить библиотеку \TMDB (один раз).
	 *
	 * Загружает клиент и парсер релизов (parserelease). Единственная точка,
	 * знающая путь до вендоренной библиотеки — весь остальной код обязан
	 * идти через этот метод, а не require'ить путь вручную.
	 */
	public static function requireLibrary(): void {
		static $loaded = false;
		if (!$loaded) {
			// class_exists-защита: сторонние модули могут возить собственную
			// копию библиотеки — повторное объявление \TMDB/\Release фатально.
			if (!class_exists('TMDB', false)) {
				require_once __DIR__ . '/lib/TmdbClient.php';
			}
			if (!class_exists('Release', false)) {
				require_once __DIR__ . '/lib/Release.php';
			}
			$loaded = true;
		}
	}
}
