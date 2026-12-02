<?php

namespace XcVm\Module\Overview;

use XcVm\Core\Cache\FileCache;
use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Stream\ConnectionTracker;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * The Library section of the Overview page (`api?action=overview_library`,
 * polled every 10 minutes): what is watched and what the world is watching.
 *
 * - Channels with the most viewers now (open connections) and the most hours
 *   watched in 7 days (lines_activity).
 * - Movies and series with the most hours watched in 7 days; episodes count
 *   towards their series.
 * - This week's trending movies and series on TMDb, each marked as in the
 *   library or not by its TMDb id.
 *
 * Hours watched need "Save closed connections" (lines_activity). TMDb is read
 * by the server with the panel's own key, at most every 6 hours (30 minutes
 * after a failure, keeping the last good lists); the admin's browser never
 * talks to TMDb.
 */
final class OverviewLibrary {
	use DatabaseAware;

	public const TOP = 8;
	public const TRENDING = 10;
	public const WEEK = 7 * 86400;
	/** Live types counted as channels: live and created live. */
	public const CHANNEL_TYPES = [1, 3];
	public const MOVIE_TYPE = 2;
	public const EPISODE_TYPE = 5;
	public const TRENDING_TTL = 21600;
	public const TRENDING_RETRY = 1800;
	public const WEEK_TTL = 600;

	/** @var (callable(string, array<string, string>): ?string)|null test seam: url, headers => body, null on failure */
	private static $rFetcher = null;

	/** @return array<string, mixed> */
	public static function collect(int $rNow): array {
		$rWeekOn = (bool) SettingsManager::get('save_closed_connection');
		$rWeek = null;
		if ($rWeekOn) {
			$rWeek = self::part(static fn (): array => self::cache()->remember('overview_library_week', self::WEEK_TTL, static fn (): array => [
				'channels' => self::watched($rNow, 'channels'),
				'movies' => self::watched($rNow, 'movies'),
				'series' => self::watched($rNow, 'series'),
			]));
		}
		return [
			'time' => $rNow,
			'week_on' => $rWeekOn,
			'channels_now' => self::part(static fn (): array => self::channelsNow()),
			'week' => $rWeek,
			'trending' => self::part(static fn (): array => self::trending($rNow)),
		];
	}

	/**
	 * Channels with the most open connections right now.
	 *
	 * @return list<array{id:int,name:string,viewers:int}>
	 */
	private static function channelsNow(): array {
		$rCounts = [];
		if (SettingsManager::get('redis_handler')) {
			[, $rData] = ConnectionTracker::getConnections();
			foreach ($rData as $rConn) {
				if (is_array($rConn) && empty($rConn['hls_end']) && !empty($rConn['stream_id'])) {
					$rID = (int) $rConn['stream_id'];
					$rCounts[$rID] = ($rCounts[$rID] ?? 0) + 1;
				}
			}
		} else {
			$db = self::db();
			$db->query('SELECT `stream_id`, COUNT(*) AS `count` FROM `lines_live` WHERE `hls_end` = 0 GROUP BY `stream_id`;');
			foreach ($db->get_raw_rows() ?: [] as $r) {
				$rCounts[(int) $r['stream_id']] = (int) $r['count'];
			}
		}
		if ($rCounts === []) {
			return [];
		}
		$db = self::db();
		$db->query('SELECT `id`, `stream_display_name` FROM `streams` WHERE `id` IN (' . implode(',', array_map('intval', array_keys($rCounts))) . ') AND `type` IN (' . implode(',', self::CHANNEL_TYPES) . ');');
		$rOut = [];
		foreach ($db->get_raw_rows() ?: [] as $r) {
			$rOut[] = ['id' => (int) $r['id'], 'name' => (string) ($r['stream_display_name'] ?? '#' . $r['id']), 'viewers' => $rCounts[(int) $r['id']]];
		}
		usort($rOut, static fn (array $a, array $b): int => [$b['viewers'], $a['name']] <=> [$a['viewers'], $b['name']]);
		return array_slice($rOut, 0, self::TOP);
	}

	/**
	 * Most hours watched in the last 7 days: only the part of each connection
	 * that falls inside the window counts.
	 *
	 * @param 'channels'|'movies'|'series' $rKind
	 * @return list<array{id:int,name:string,hours:float,viewers:int}>
	 */
	public static function watched(int $rNow, string $rKind): array {
		$rSince = $rNow - self::WEEK;
		$rSecs = 'SUM(GREATEST(0, LEAST(`a`.`date_end`, ' . $rNow . ') - GREATEST(`a`.`date_start`, ' . $rSince . ')))';
		$rViewers = 'COUNT(DISTINCT `a`.`user_id`)';
		if ($rKind === 'series') {
			$rSql = 'SELECT `ss`.`id`, `ss`.`title` AS `name`, ' . $rSecs . ' AS `secs`, ' . $rViewers . ' AS `viewers` FROM `lines_activity` `a`'
				. ' JOIN `streams_episodes` `e` ON `e`.`stream_id` = `a`.`stream_id` JOIN `streams_series` `ss` ON `ss`.`id` = `e`.`series_id`'
				. ' WHERE `a`.`date_end` >= ? GROUP BY `ss`.`id`, `ss`.`title`';
		} else {
			$rTypes = $rKind === 'movies' ? [self::MOVIE_TYPE] : self::CHANNEL_TYPES;
			$rSql = 'SELECT `s`.`id`, `s`.`stream_display_name` AS `name`, ' . $rSecs . ' AS `secs`, ' . $rViewers . ' AS `viewers` FROM `lines_activity` `a`'
				. ' JOIN `streams` `s` ON `s`.`id` = `a`.`stream_id`'
				. ' WHERE `a`.`date_end` >= ? AND `s`.`type` IN (' . implode(',', $rTypes) . ') GROUP BY `s`.`id`, `s`.`stream_display_name`';
		}
		$db = self::db();
		$db->query($rSql . ' HAVING `secs` > 0 ORDER BY `secs` DESC, `name` ASC LIMIT ' . self::TOP . ';', $rSince);
		return array_map(static fn (array $r): array => [
			'id' => (int) $r['id'],
			'name' => (string) ($r['name'] ?? '#' . $r['id']),
			'hours' => round((int) $r['secs'] / 3600, 1),
			'viewers' => (int) $r['viewers'],
		], $db->get_raw_rows() ?: []);
	}

	/**
	 * This week's trending movies and series, each marked as in the library
	 * (with its panel id) or not. The lists are cached; the marks are not, so
	 * a title imported a minute ago shows as owned.
	 *
	 * @return array{ok:bool,error:string,at:int,movies:list<array<string,mixed>>,series:list<array<string,mixed>>}
	 */
	public static function trending(int $rNow): array {
		$rKey = trim(SettingsManager::getString('tmdb_api_key'));
		if ($rKey === '') {
			return ['ok' => false, 'error' => 'No TMDb API key in Settings.', 'at' => 0, 'movies' => [], 'series' => []];
		}
		$rLang = trim(SettingsManager::getString('tmdb_language')) ?: 'en-US';
		$rCacheKey = 'overview_tmdb_trending_' . preg_replace('/[^A-Za-z0-9_-]/', '', $rLang) . '_' . substr(md5($rKey), 0, 8);
		$rCache = self::cache();
		$rLists = $rCache->get($rCacheKey);
		$rAge = is_array($rLists) ? $rNow - (int) ($rLists['at'] ?? 0) : PHP_INT_MAX;
		if (!is_array($rLists) || $rAge >= (!empty($rLists['ok']) ? self::TRENDING_TTL : self::TRENDING_RETRY)) {
			$rFresh = self::fetchTrending($rKey, $rLang);
			if ($rFresh === null) {
				// Keep the last good lists, if any; try again in TRENDING_RETRY.
				$rLists = ['ok' => false, 'error' => 'TMDb could not be reached; trying again in 30 minutes.', 'at' => $rNow, 'good_at' => (int) ($rLists['good_at'] ?? 0), 'movies' => $rLists['movies'] ?? [], 'series' => $rLists['series'] ?? []];
			} else {
				$rLists = ['ok' => true, 'error' => '', 'at' => $rNow, 'good_at' => $rNow] + $rFresh;
			}
			$rCache->set($rCacheKey, $rLists);
		}
		return [
			'ok' => (bool) $rLists['ok'],
			'error' => (string) $rLists['error'],
			'at' => (int) ($rLists['good_at'] ?? 0),
			'movies' => self::markOwned($rLists['movies'] ?? [], 'movies'),
			'series' => self::markOwned($rLists['series'] ?? [], 'series'),
		];
	}

	/**
	 * The two trending lists from TMDb, or null when either could not be read.
	 *
	 * @return array{movies:list<array<string,mixed>>,series:list<array<string,mixed>>}|null
	 */
	private static function fetchTrending(string $rKey, string $rLang): ?array {
		$rOut = [];
		foreach (['movies' => 'movie', 'series' => 'tv'] as $rList => $rType) {
			$rBody = self::get('https://api.themoviedb.org/3/trending/' . $rType . '/week', $rKey, $rLang);
			$rItems = $rBody === null ? null : self::parseTrending($rBody, $rType);
			if ($rItems === null) {
				return null;
			}
			$rOut[$rList] = $rItems;
		}
		return $rOut;
	}

	/**
	 * TMDb's answer reduced to what the page shows; null when it is not a list.
	 *
	 * @return list<array{tmdb_id:int,title:string,year:string,rating:float,url:string}>|null
	 */
	public static function parseTrending(string $rBody, string $rType): ?array {
		$rData = json_decode($rBody, true);
		if (!is_array($rData) || !isset($rData['results']) || !is_array($rData['results'])) {
			return null;
		}
		$rOut = [];
		foreach ($rData['results'] as $rItem) {
			$rID = (int) ($rItem['id'] ?? 0);
			$rTitle = trim((string) ($rItem[$rType === 'movie' ? 'title' : 'name'] ?? ''));
			if ($rID <= 0 || $rTitle === '') {
				continue;
			}
			$rDate = (string) ($rItem[$rType === 'movie' ? 'release_date' : 'first_air_date'] ?? '');
			$rOut[] = [
				'tmdb_id' => $rID,
				'title' => mb_substr($rTitle, 0, 120),
				'year' => preg_match('/^(\d{4})/', $rDate, $m) ? $m[1] : '',
				'rating' => round((float) ($rItem['vote_average'] ?? 0), 1),
				'url' => 'https://www.themoviedb.org/' . $rType . '/' . $rID,
			];
			if (count($rOut) >= self::TRENDING) {
				break;
			}
		}
		return $rOut;
	}

	/**
	 * Marks each trending title with the panel id of the movie or series that
	 * has its TMDb id (0 when the library does not have it).
	 *
	 * @param list<array<string,mixed>> $rItems
	 * @param 'movies'|'series' $rKind
	 * @return list<array<string,mixed>>
	 */
	private static function markOwned(array $rItems, string $rKind): array {
		$rIDs = array_values(array_filter(array_map(static fn (array $i): int => (int) ($i['tmdb_id'] ?? 0), $rItems)));
		$rOwned = [];
		if ($rIDs !== []) {
			$db = self::db();
			$rIn = implode(',', $rIDs);
			if ($rKind === 'movies') {
				$db->query('SELECT `id`, `tmdb_id` FROM `streams` WHERE `type` = ' . self::MOVIE_TYPE . ' AND `tmdb_id` IN (' . $rIn . ') ORDER BY `id` ASC;');
			} else {
				$db->query('SELECT `id`, `tmdb_id` FROM `streams_series` WHERE `tmdb_id` IN (' . $rIn . ') ORDER BY `id` ASC;');
			}
			foreach ($db->get_raw_rows() ?: [] as $r) {
				$rOwned[(int) $r['tmdb_id']] ??= (int) $r['id'];
			}
		}
		foreach ($rItems as &$rItem) {
			$rItem['owned'] = $rOwned[(int) ($rItem['tmdb_id'] ?? 0)] ?? 0;
		}
		unset($rItem);
		return $rItems;
	}

	/** One GET to TMDb: the v3 key as api_key, a v4 read token as a Bearer header. */
	private static function get(string $rUrl, string $rKey, string $rLang): ?string {
		$rBearer = str_starts_with($rKey, 'eyJ');
		$rUrl .= '?language=' . rawurlencode($rLang) . ($rBearer ? '' : '&api_key=' . rawurlencode($rKey));
		$rHeaders = ['Accept' => 'application/json'];
		if ($rBearer) {
			$rHeaders['Authorization'] = 'Bearer ' . $rKey;
		}
		if (self::$rFetcher !== null) {
			return (self::$rFetcher)($rUrl, $rHeaders);
		}
		$ch = curl_init($rUrl);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 4,
			CURLOPT_TIMEOUT => 8,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_HTTPHEADER => array_map(static fn (string $k, string $v): string => $k . ': ' . $v, array_keys($rHeaders), $rHeaders),
			CURLOPT_USERAGENT => 'XC_VM Overview',
		]);
		$rBody = curl_exec($ch);
		$rCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);
		if (!is_string($rBody) || $rCode !== 200) {
			error_log('overview: TMDb trending answered HTTP ' . $rCode);
			return null;
		}
		return $rBody;
	}

	/** @param (callable(string, array<string, string>): ?string)|null $rFetcher */
	public static function useFetcher(?callable $rFetcher): void {
		self::$rFetcher = $rFetcher;
	}

	private static function cache(): FileCache {
		return new FileCache(CACHE_TMP_PATH);
	}

	/**
	 * @template T
	 * @param callable(): T $rRead
	 * @return T|null
	 */
	private static function part(callable $rRead): mixed {
		try {
			return $rRead();
		} catch (\Throwable $e) {
			error_log('overview library: ' . $e->getMessage());
			return null;
		}
	}
}
