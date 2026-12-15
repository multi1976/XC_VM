<?php

namespace XcVm\Module\RestreamWatch;

use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Stream\ConnectionTracker;
use XcVm\Infrastructure\Database\DatabaseAware;
use XcVm\Infrastructure\Redis\RedisManager;

/**
 * Restream Watch 0.2: the other lines (not restreamer lines). Alerts only:
 * nothing here ever refuses a connection or changes a line.
 *
 * Every minute the open connections are noted per line and address
 * (`restream_watch_seen`, kept a day; it works with or without Redis and
 * without "save closed connections"). From them:
 *  - a restream tool's user agent on a normal line (a panel or ffmpeg pulling
 *    it): a warning, once per line and address a week;
 *  - resale: a line watched from more addresses than its connections plus a
 *    margin, or from several countries, within the window: a warning, once per
 *    line a day;
 *  - hidden restreamers: the addresses are probed once a day (a few known
 *    ports, `/player_api.php` without an account; an Xtream-style panel
 *    answers with its JSON even then). A line watched from an address that
 *    runs one: red, once per line and address a week.
 */
final class RestreamWatchOthers {
	use DatabaseAware;

	/** Seconds an address's probe answer is kept before it is probed again. */
	public const PROBE_EVERY = 86400;

	/** @var (callable(): list<array<string, mixed>>)|null */
	private static $rLive = null;

	/** @var (callable(list<string>, list<int>): array<string, array{port: int, what: string}>)|null */
	private static $rProbe = null;

	/** Tests: the open connections. */
	public static function useLive(?callable $rLive): void {
		self::$rLive = $rLive;
	}

	/** Tests: what answers at the addresses. */
	public static function useProbe(?callable $rProbe): void {
		self::$rProbe = $rProbe;
	}

	/** @return array{seen: int, probed: int, tool: int, resale: int, hidden: int} */
	public static function run(int $rNow, array $rConfig): array {
		$rOut = ['seen' => 0, 'probed' => 0, 'tool' => 0, 'resale' => 0, 'hidden' => 0];
		if (!(int) $rConfig['watch_others']) {
			return $rOut;
		}
		$db = self::db();
		$rRestreamers = array_flip(array_map('intval', array_column($db->fetchAll('SELECT `id` FROM `lines` WHERE `is_restreamer` = 1') ?: [], 'id')));
		$rToolNow = [];
		foreach (self::live() as $rCon) {
			$rUserID = (int) ($rCon['user_id'] ?? 0);
			$rIP = trim((string) ($rCon['user_ip'] ?? ''));
			if ($rUserID <= 0 || isset($rRestreamers[$rUserID]) || !RestreamWatchRules::validIP($rIP)) {
				continue;
			}
			$rUA = html_entity_decode((string) ($rCon['user_agent'] ?? ''), ENT_QUOTES);
			$db->query(
				'INSERT INTO `restream_watch_seen` (`user_id`, `ip`, `first_seen`, `last_seen`, `country`, `isp`, `user_agent`) VALUES (?, ?, ?, ?, ?, ?, ?)'
				. ' ON DUPLICATE KEY UPDATE `last_seen` = VALUES(`last_seen`), `country` = VALUES(`country`), `isp` = VALUES(`isp`), `user_agent` = VALUES(`user_agent`)',
				$rUserID, $rIP, $rNow, $rNow, substr((string) ($rCon['geoip_country_code'] ?? ''), 0, 8), substr((string) ($rCon['isp'] ?? ''), 0, 190), substr($rUA, 0, 255)
			);
			$rOut['seen']++;
			if (RestreamWatchRules::isTool($rUA, $rConfig)) {
				$rToolNow[$rUserID . '|' . $rIP] = [$rUserID, $rIP, $rUA, (string) ($rCon['isp'] ?? ''), (string) ($rCon['geoip_country_code'] ?? '')];
			}
		}
		$db->query('DELETE FROM `restream_watch_seen` WHERE `last_seen` < ?', $rNow - 86400);

		foreach ($rToolNow as [$rUserID, $rIP, $rUA, $rISP, $rCountry]) {
			if (self::once($rUserID, 'tool', $rIP, 7 * 86400, $rNow, 'warn', 'A restream tool on a normal line: ' . self::where($rISP, $rCountry, $rUA))) {
				$rOut['tool']++;
			}
		}

		$rFrom = $rNow - (int) $rConfig['resale_window_minutes'] * 60;
		$rByLine = [];
		foreach ($db->fetchAll('SELECT s.`user_id`, s.`ip`, s.`country`, s.`last_seen`, l.`max_connections` FROM `restream_watch_seen` s JOIN `lines` l ON l.`id` = s.`user_id` WHERE s.`last_seen` >= ?', $rFrom) ?: [] as $rRow) {
			$rByLine[(int) $rRow['user_id']]['max'] = (int) $rRow['max_connections'];
			$rByLine[(int) $rRow['user_id']]['seen'][] = $rRow;
		}
		foreach ($rByLine as $rUserID => $rLine) {
			$rFound = RestreamWatchRules::resale($rLine['seen'], $rLine['max'], $rNow, $rConfig);
			if ($rFound === null) {
				continue;
			}
			$rDetail = 'Watched from ' . count($rFound['ips']) . ' addresses (the line has ' . max(1, $rLine['max']) . ' connection' . ($rLine['max'] === 1 ? '' : 's') . ')'
				. ($rFound['countries'] !== [] ? ' in ' . count($rFound['countries']) . ' countr' . (count($rFound['countries']) === 1 ? 'y' : 'ies') . ' (' . implode(', ', $rFound['countries']) . ')' : '')
				. ' within ' . (int) $rConfig['resale_window_minutes'] . ' minutes';
			if (self::once($rUserID, 'resale', implode(', ', array_slice($rFound['ips'], 0, 20)), 86400, $rNow, 'warn', $rDetail, false)) {
				$rOut['resale']++;
			}
		}

		if ((int) $rConfig['probe']) {
			$rOut['probed'] = self::probeDue($rNow, $rConfig);
		}
		foreach ($db->fetchAll('SELECT s.`user_id`, s.`ip`, s.`isp`, s.`country`, s.`user_agent`, h.`port`, h.`what` FROM `restream_watch_seen` s JOIN `restream_watch_hosts` h ON h.`ip` = s.`ip` AND h.`found` = 1') ?: [] as $rRow) {
			$rDetail = 'Watched from an address that runs a streaming panel (' . $rRow['what'] . ' on port ' . (int) $rRow['port'] . '): ' . self::where((string) $rRow['isp'], (string) $rRow['country'], (string) $rRow['user_agent']);
			if (self::once((int) $rRow['user_id'], 'hidden', (string) $rRow['ip'], 7 * 86400, $rNow, 'red', $rDetail)) {
				$rOut['hidden']++;
			}
		}
		return $rOut;
	}

	/** Probe the addresses seen today that were not probed in PROBE_EVERY, a few per run. */
	private static function probeDue(int $rNow, array $rConfig): int {
		$db = self::db();
		$rOwn = [];
		foreach ($db->fetchAll('SELECT `server_ip`, `private_ip` FROM `servers`') ?: [] as $rRow) {
			$rOwn[] = trim((string) $rRow['server_ip']);
			$rOwn[] = trim((string) $rRow['private_ip']);
		}
		$rIPs = [];
		foreach ($db->fetchAll('SELECT DISTINCT s.`ip` FROM `restream_watch_seen` s LEFT JOIN `restream_watch_hosts` h ON h.`ip` = s.`ip` WHERE h.`ip` IS NULL OR h.`checked_at` < ? ORDER BY s.`ip` LIMIT 500', $rNow - self::PROBE_EVERY) ?: [] as $rRow) {
			if (RestreamWatchRules::probeable((string) $rRow['ip'], $rOwn)) {
				$rIPs[] = (string) $rRow['ip'];
			}
			if (count($rIPs) >= (int) $rConfig['probe_per_run']) {
				break;
			}
		}
		if ($rIPs === []) {
			return 0;
		}
		$rPorts = RestreamWatchRules::ports((string) $rConfig['probe_ports']);
		$rFound = self::$rProbe !== null ? (self::$rProbe)($rIPs, $rPorts) : self::probe($rIPs, $rPorts);
		foreach ($rIPs as $rIP) {
			$rHit = $rFound[$rIP] ?? null;
			$db->query('REPLACE INTO `restream_watch_hosts` (`ip`, `checked_at`, `found`, `port`, `what`) VALUES (?, ?, ?, ?, ?)', $rIP, $rNow, $rHit !== null ? 1 : 0, (int) ($rHit['port'] ?? 0), substr((string) ($rHit['what'] ?? ''), 0, 64));
		}
		return count($rIPs);
	}

	/**
	 * Ask every address on every port for `/player_api.php`, all at once, a few
	 * seconds at most; the first port that answers like a panel counts.
	 *
	 * @param list<string> $rIPs
	 * @param list<int> $rPorts
	 * @return array<string, array{port: int, what: string}>
	 */
	public static function probe(array $rIPs, array $rPorts): array {
		$rMulti = curl_multi_init();
		$rHandles = [];
		foreach ($rIPs as $rIP) {
			$rHost = str_contains($rIP, ':') ? '[' . $rIP . ']' : $rIP;
			foreach ($rPorts as $rPort) {
				$ch = curl_init('http://' . $rHost . ':' . $rPort . '/player_api.php');
				curl_setopt_array($ch, [
					CURLOPT_RETURNTRANSFER => false,
					CURLOPT_CONNECTTIMEOUT => 2,
					CURLOPT_TIMEOUT => 4,
					CURLOPT_FOLLOWLOCATION => false,
					CURLOPT_USERAGENT => 'Mozilla/5.0',
					CURLOPT_NOSIGNAL => true,
				]);
				$rHandles[] = [$ch, $rIP, $rPort];
				curl_multi_add_handle($rMulti, $ch);
			}
		}
		$rBodies = [];
		foreach ($rHandles as $i => [$ch]) {
			$rBodies[$i] = '';
			curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($ch, string $rChunk) use (&$rBodies, $i): int {
				if (strlen($rBodies[$i]) > 65536) {
					return 0; // enough to tell
				}
				$rBodies[$i] .= $rChunk;
				return strlen($rChunk);
			});
		}
		do {
			$rStatus = curl_multi_exec($rMulti, $rRunning);
			if ($rRunning > 0) {
				curl_multi_select($rMulti, 0.5);
			}
		} while ($rRunning > 0 && $rStatus === CURLM_OK);
		$rOut = [];
		foreach ($rHandles as $i => [$ch, $rIP, $rPort]) {
			if (!isset($rOut[$rIP]) && ($rWhat = RestreamWatchRules::panelAnswer($rBodies[$i])) !== '') {
				$rOut[$rIP] = ['port' => $rPort, 'what' => $rWhat];
			}
			curl_multi_remove_handle($rMulti, $ch);
			curl_close($ch);
		}
		curl_multi_close($rMulti);
		return $rOut;
	}

	/** The open connections of every line, from Redis or from `lines_live`. */
	private static function live(): array {
		if (self::$rLive !== null) {
			return (self::$rLive)();
		}
		if (SettingsManager::get('redis_handler') && RedisManager::instance() instanceof \Redis) {
			return array_values(array_filter((array) (ConnectionTracker::getConnections()[1] ?? []), 'is_array'));
		}
		return self::db()->fetchAll('SELECT `user_id`, `user_ip`, `user_agent`, `geoip_country_code`, `isp` FROM `lines_live` WHERE `hls_end` = 0') ?: [];
	}

	/**
	 * A notification, unless the same one (line, kind and, with $rSameIPs,
	 * addresses) was given within $rEvery. Returns whether it was given.
	 */
	private static function once(int $rUserID, string $rKind, string $rIPs, int $rEvery, int $rNow, string $rLevel, string $rDetail, bool $rSameIPs = true): bool {
		$rSql = 'SELECT COUNT(*) FROM `restream_watch_events` WHERE `user_id` = ? AND `kind` = ? AND `time` >= ?';
		$rArgs = [$rUserID, $rKind, $rNow - $rEvery];
		if ($rSameIPs) {
			$rSql .= ' AND `ips` = ?';
			$rArgs[] = $rIPs;
		}
		if ((int) self::db()->fetchValue($rSql, ...$rArgs) > 0) {
			return false;
		}
		self::db()->query('INSERT INTO `restream_watch_events` (`time`, `user_id`, `kind`, `level`, `ips`, `detail`) VALUES (?, ?, ?, ?, ?, ?)', $rNow, $rUserID, $rKind, $rLevel, $rIPs, $rDetail);
		return true;
	}

	private static function where(string $rISP, string $rCountry, string $rUA): string {
		$rParts = array_filter([$rISP, $rCountry, html_entity_decode($rUA, ENT_QUOTES)], static fn (string $v): bool => $v !== '');
		return $rParts === [] ? 'unknown' : implode(', ', $rParts);
	}
}
