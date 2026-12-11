<?php

namespace XcVm\Module\RestreamWatch;

use XcVm\Core\GeoIP\GeoIPService;
use XcVm\Domain\Line\LineService;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * Restream Watch's reads and writes. A protected line's addresses live in two
 * places: the line's own `allowed_ips` (what the core enforces, refusing any
 * other address with IP_BAN) and `restream_watch_ips` (what the module knows
 * of each address). Every run first takes the line's `allowed_ips` as the
 * truth (the administrator or a reseller may have edited it), then reads the
 * new IP_BAN refusals from `lines_logs` and decides with RestreamWatchRules.
 */
final class RestreamWatchService {
	use DatabaseAware;

	/** Refusals read per run at most. */
	public const BATCH = 20000;

	/** Days of connections the first list is made from. */
	public const PROPOSAL_DAYS = 7;

	/** @var (callable(string): array{isp: string, country: string})|null */
	private static $rGeo = null;

	/** @var (callable(int): void)|null */
	private static $rSignal = null;

	/** Tests: what tells the servers a line changed. */
	public static function useSignal(?callable $rSignal): void {
		self::$rSignal = $rSignal;
	}

	/** Tests: where an address's ISP and country come from. */
	public static function useGeo(?callable $rGeo): void {
		self::$rGeo = $rGeo;
	}

	/** @return array<string, int|string> */
	public static function config(): array {
		$rStored = [];
		foreach (self::db()->fetchAll('SELECT `name`, `value` FROM `restream_watch_settings`') ?: [] as $rRow) {
			$rStored[$rRow['name']] = $rRow['value'];
		}
		return RestreamWatchRules::config($rStored);
	}

	/** Store the settings (checked by RestreamWatchRules::config). */
	public static function saveConfig(array $rInput): array {
		$rConfig = RestreamWatchRules::config($rInput);
		foreach ($rConfig as $rName => $rValue) {
			self::db()->query('REPLACE INTO `restream_watch_settings` (`name`, `value`) VALUES (?, ?)', $rName, (string) $rValue);
		}
		return $rConfig;
	}

	/**
	 * Every restreamer line (not MAG or Enigma2) with its protection.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function lines(): array {
		$rLines = self::db()->fetchAll(
			'SELECT l.`id`, l.`username`, l.`member_id`, l.`max_connections`, l.`allowed_ips`, l.`admin_enabled`, l.`enabled`, l.`exp_date`, u.`username` AS `owner`, w.`enabled` AS `watch`, w.`enabled_at`
			FROM `lines` l LEFT JOIN `users` u ON u.`id` = l.`member_id` LEFT JOIN `restream_watch_lines` w ON w.`user_id` = l.`id`
			WHERE l.`is_restreamer` = 1 AND l.`is_mag` = 0 AND l.`is_e2` = 0 ORDER BY l.`username`'
		) ?: [];
		if ($rLines === []) {
			return [];
		}
		$rIDs = array_map(static fn (array $r): int => (int) $r['id'], $rLines);
		$rIn = implode(',', $rIDs);
		$rLive = [];
		foreach (self::db()->fetchAll('SELECT `user_id`, COUNT(*) AS `cons`, COUNT(DISTINCT `user_ip`) AS `ips` FROM `lines_live` WHERE `user_id` IN (' . $rIn . ') AND `hls_end` = 0 GROUP BY `user_id`') ?: [] as $rRow) {
			$rLive[(int) $rRow['user_id']] = $rRow;
		}
		$rOpen = [];
		foreach (self::db()->fetchAll("SELECT `user_id`, `state`, COUNT(*) AS `n` FROM `restream_watch_ips` WHERE `user_id` IN ($rIn) GROUP BY `user_id`, `state`") ?: [] as $rRow) {
			$rOpen[(int) $rRow['user_id']][$rRow['state']] = (int) $rRow['n'];
		}
		foreach ($rLines as &$rLine) {
			$rID = (int) $rLine['id'];
			$rLine['ips'] = RestreamWatchRules::decodeIPs($rLine['allowed_ips']);
			$rLine['watch'] = (int) ($rLine['watch'] ?? 0);
			$rLine['cons'] = (int) ($rLive[$rID]['cons'] ?? 0);
			$rLine['live_ips'] = (int) ($rLive[$rID]['ips'] ?? 0);
			$rLine['states'] = $rOpen[$rID] ?? [];
		}
		unset($rLine);
		return $rLines;
	}

	/** One restreamer line, or null. */
	public static function line(int $rUserID): ?array {
		foreach (self::lines() as $rLine) {
			if ((int) $rLine['id'] === $rUserID) {
				return $rLine;
			}
		}
		return null;
	}

	/** The addresses the module knows of a line, newest first. */
	public static function ips(int $rUserID): array {
		return self::db()->fetchAll('SELECT * FROM `restream_watch_ips` WHERE `user_id` = ? ORDER BY FIELD(`state`, \'pending\', \'blocked\', \'held\', \'allowed\', \'abandoned\', \'removed\', \'expired\'), `last_seen` DESC', $rUserID) ?: [];
	}

	/** The first list for a line: its addresses of the last days (RestreamWatchRules::proposal). */
	public static function proposal(int $rUserID, int $rNow): array {
		$rSessions = self::db()->fetchAll('SELECT `user_ip`, `date_start`, `date_end`, `user_agent`, `isp`, `geoip_country_code` FROM `lines_activity` WHERE `user_id` = ? AND `date_end` >= ?', $rUserID, $rNow - self::PROPOSAL_DAYS * 86400) ?: [];
		$rLive = array_map(static fn (array $r): string => (string) $r['user_ip'], self::db()->fetchAll('SELECT DISTINCT `user_ip` FROM `lines_live` WHERE `user_id` = ? AND `hls_end` = 0', $rUserID) ?: []);
		return RestreamWatchRules::proposal($rSessions, $rLive, $rNow);
	}

	/**
	 * Turn protection on: the line's allowed IPs become what it had plus the
	 * chosen addresses. What it had is kept to put back when protection is
	 * turned off.
	 *
	 * @param list<string> $rIPs
	 * @return string|null an error, or null
	 */
	public static function enable(int $rUserID, array $rIPs, int $rAdminID, int $rNow): ?string {
		$rLine = self::db()->fetchOne('SELECT `id`, `allowed_ips`, `is_restreamer` FROM `lines` WHERE `id` = ?', $rUserID);
		if (!$rLine || !(int) $rLine['is_restreamer']) {
			return 'Not a restreamer line.';
		}
		$rIPs = array_values(array_unique(array_filter(array_map('trim', $rIPs), [RestreamWatchRules::class, 'validIP'])));
		$rHad = RestreamWatchRules::decodeIPs($rLine['allowed_ips']);
		if ($rIPs === [] && $rHad === []) {
			return 'Choose at least one address: with none the line would stay open to every address.';
		}
		$rProposal = [];
		foreach (self::proposal($rUserID, $rNow) as $rRow) {
			$rProposal[$rRow['ip']] = $rRow;
		}
		self::db()->query('DELETE FROM `restream_watch_ips` WHERE `user_id` = ?', $rUserID);
		self::db()->query('REPLACE INTO `restream_watch_lines` (`user_id`, `enabled`, `enabled_at`, `enabled_by`, `original_ips`) VALUES (?, 1, ?, ?, ?)', $rUserID, $rNow, $rAdminID, json_encode($rHad));
		foreach ($rHad as $rIP) {
			self::putIP($rUserID, $rIP, RestreamWatchRules::ALLOWED, RestreamWatchRules::ADMIN, $rNow, $rNow, 0, '', $rAdminID);
		}
		foreach (array_diff($rIPs, $rHad) as $rIP) {
			$rSeen = $rProposal[$rIP] ?? null;
			self::putIP($rUserID, $rIP, RestreamWatchRules::ALLOWED, RestreamWatchRules::LEARNED, $rNow, (int) ($rSeen['last'] ?? $rNow), 0, (string) ($rSeen['user_agent'] ?? ''), $rAdminID);
		}
		self::writeAllowed($rUserID, array_values(array_unique(array_merge($rHad, $rIPs))));
		self::event($rUserID, 'enabled', 'info', array_values(array_unique(array_merge($rHad, $rIPs))), 'Protection turned on');
		return null;
	}

	/** Turn protection off: the line's allowed IPs go back to the administrator's own (those it had, and those added by hand since). */
	public static function disable(int $rUserID, int $rAdminID, int $rNow): void {
		self::sync($rUserID, $rNow);
		$rAdmin = array_map(static fn (array $r): string => (string) $r['ip'], self::db()->fetchAll('SELECT `ip` FROM `restream_watch_ips` WHERE `user_id` = ? AND `state` = ? AND `source` = ?', $rUserID, RestreamWatchRules::ALLOWED, RestreamWatchRules::ADMIN) ?: []);
		self::writeAllowed($rUserID, $rAdmin);
		self::db()->query('UPDATE `restream_watch_lines` SET `enabled` = 0 WHERE `user_id` = ?', $rUserID);
		self::db()->query('DELETE FROM `restream_watch_ips` WHERE `user_id` = ?', $rUserID);
		self::event($rUserID, 'disabled', 'info', $rAdmin, $rAdmin === [] ? 'Protection turned off: the line is open to every address again' : 'Protection turned off: the line keeps only the administrator\'s addresses');
		unset($rAdminID);
	}

	/** Turn protection off on every line (module uninstall). */
	public static function disableAll(int $rNow): void {
		foreach (self::db()->fetchAll('SELECT `user_id` FROM `restream_watch_lines` WHERE `enabled` = 1') ?: [] as $rRow) {
			self::disable((int) $rRow['user_id'], 0, $rNow);
		}
	}

	/** Let an address in (a blocked, held or new one), by the administrator. */
	public static function allow(int $rUserID, string $rIP, int $rAdminID, int $rNow): ?string {
		if (!RestreamWatchRules::validIP($rIP) || !self::watched($rUserID)) {
			return 'Not an address of a protected line.';
		}
		$rRow = self::db()->fetchOne('SELECT * FROM `restream_watch_ips` WHERE `user_id` = ? AND `ip` = ?', $rUserID, $rIP);
		if ($rRow) {
			self::db()->query('UPDATE `restream_watch_ips` SET `state` = ?, `decided_at` = ?, `decided_by` = ? WHERE `user_id` = ? AND `ip` = ?', RestreamWatchRules::ALLOWED, $rNow, $rAdminID, $rUserID, $rIP);
		} else {
			self::putIP($rUserID, $rIP, RestreamWatchRules::ALLOWED, RestreamWatchRules::ADMIN, $rNow, $rNow, 0, '', $rAdminID);
		}
		self::writeAllowed($rUserID, array_values(array_unique(array_merge(self::allowedNow($rUserID), [$rIP]))));
		self::event($rUserID, 'allowed', 'info', [$rIP], 'Let in by the administrator');
		return null;
	}

	/** Take an address off the line (the core refuses it from now on; it is not learned again by itself). */
	public static function remove(int $rUserID, string $rIP, int $rAdminID, int $rNow): ?string {
		if (!self::watched($rUserID)) {
			return 'Not a protected line.';
		}
		$rLeft = array_values(array_diff(self::allowedNow($rUserID), [$rIP]));
		if ($rLeft === []) {
			return 'This is the line\'s last address: turn protection off instead.';
		}
		self::db()->query('UPDATE `restream_watch_ips` SET `state` = ?, `decided_at` = ?, `decided_by` = ? WHERE `user_id` = ? AND `ip` = ?', RestreamWatchRules::REMOVED, $rNow, $rAdminID, $rUserID, $rIP);
		self::writeAllowed($rUserID, $rLeft);
		self::event($rUserID, 'removed', 'info', [$rIP], 'Taken off by the administrator');
		return null;
	}

	/**
	 * One run: every protected line's list checked against the line, the new
	 * refusals read, the rules applied, and once an hour the addresses'
	 * last use updated and the unused ones taken off.
	 *
	 * @return array{refusals: int, accepted: int, blocked: int, held: int, abandoned: int, expired: int}
	 */
	public static function run(int $rNow): array {
		$rOut = ['refusals' => 0, 'accepted' => 0, 'blocked' => 0, 'held' => 0, 'abandoned' => 0, 'expired' => 0];
		$rConfig = self::config();
		$rLines = [];
		foreach (self::db()->fetchAll('SELECT w.`user_id`, w.`enabled_at` FROM `restream_watch_lines` w JOIN `lines` l ON l.`id` = w.`user_id` WHERE w.`enabled` = 1') ?: [] as $rRow) {
			$rLines[(int) $rRow['user_id']] = $rRow;
		}
		$rCursor = self::cursor();
		if ($rLines === []) {
			// Nothing protected: refusals of today are no attempts at a line protected tomorrow.
			self::setCursor((int) self::db()->fetchValue('SELECT COALESCE(MAX(`id`), 0) FROM `lines_logs`'));
			return $rOut;
		}
		foreach (array_keys($rLines) as $rUserID) {
			self::sync($rUserID, $rNow);
		}
		$rOut['refusals'] = self::readRefusals($rLines, $rCursor, $rConfig);
		foreach ($rLines as $rUserID => $rLine) {
			$rIPs = [];
			foreach (self::db()->fetchAll('SELECT * FROM `restream_watch_ips` WHERE `user_id` = ?', $rUserID) ?: [] as $rRow) {
				$rIPs[(string) $rRow['ip']] = $rRow;
			}
			$rDo = RestreamWatchRules::decide(['enabled_at' => (int) $rLine['enabled_at']], $rIPs, $rNow, $rConfig);
			if ($rDo['accept'] !== []) {
				foreach ($rDo['accept'] as $rIP) {
					self::setState($rUserID, $rIP, RestreamWatchRules::ALLOWED, $rNow);
					self::event($rUserID, 'added', 'info', [$rIP], self::describe($rIPs[$rIP]) . ', ' . (int) $rIPs[$rIP]['attempts'] . ' attempts');
				}
				self::writeAllowed($rUserID, array_values(array_unique(array_merge(self::allowedNow($rUserID), $rDo['accept']))));
				$rOut['accepted'] += count($rDo['accept']);
			}
			if ($rDo['block'] !== []) {
				foreach ($rDo['block'] as $rIP) {
					self::setState($rUserID, $rIP, RestreamWatchRules::BLOCKED, $rNow);
				}
				self::event($rUserID, 'burst', 'red', $rDo['block'], implode('; ', array_map(static fn (string $rIP): string => $rIP . ' (' . self::describe($rIPs[$rIP]) . ')', $rDo['block'])));
				$rOut['blocked'] += count($rDo['block']);
			}
			foreach ($rDo['hold'] as $rIP) {
				self::setState($rUserID, $rIP, RestreamWatchRules::HELD, $rNow);
				self::event($rUserID, 'held', 'warn', [$rIP], 'Not a restream tool: ' . self::describe($rIPs[$rIP]));
				$rOut['held']++;
			}
			foreach ($rDo['abandon'] as $rIP) {
				self::setState($rUserID, $rIP, RestreamWatchRules::ABANDONED, $rNow);
				self::event($rUserID, 'abandoned', 'warn', [$rIP], 'Tried ' . (int) $rIPs[$rIP]['attempts'] . ' times and stopped: ' . self::describe($rIPs[$rIP]));
				$rOut['abandoned']++;
			}
		}
		if (self::lastUseCheck() <= $rNow - 3600) {
			$rOut['expired'] = self::expire(array_keys($rLines), $rNow, $rConfig);
		}
		return $rOut;
	}

	/**
	 * Notifications, newest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function events(int $rLimit = 200, ?int $rUserID = null): array {
		$rSql = 'SELECT e.*, l.`username` FROM `restream_watch_events` e LEFT JOIN `lines` l ON l.`id` = e.`user_id`';
		$rArgs = [];
		if ($rUserID !== null) {
			$rSql .= ' WHERE e.`user_id` = ?';
			$rArgs[] = $rUserID;
		}
		return self::db()->fetchAll($rSql . ' ORDER BY e.`id` DESC LIMIT ' . max(1, $rLimit), ...$rArgs) ?: [];
	}

	/**
	 * What needs the administrator, for Overview: unseen red and warning
	 * notifications of the last day.
	 *
	 * @return array{red: int, warn: int}
	 */
	public static function attention(int $rNow): array {
		$rOut = ['red' => 0, 'warn' => 0];
		foreach (self::db()->fetchAll('SELECT `level`, COUNT(*) AS `n` FROM `restream_watch_events` WHERE `seen` = 0 AND `time` >= ? AND `level` IN (\'red\', \'warn\') GROUP BY `level`', $rNow - 86400) ?: [] as $rRow) {
			$rOut[$rRow['level']] = (int) $rRow['n'];
		}
		return $rOut;
	}

	/** Mark every notification as seen. */
	public static function markSeen(): void {
		self::db()->query('UPDATE `restream_watch_events` SET `seen` = 1 WHERE `seen` = 0');
	}

	/** Drop notifications older than 90 days. */
	public static function prune(int $rNow): void {
		self::db()->query('DELETE FROM `restream_watch_events` WHERE `time` < ?', $rNow - 90 * 86400);
	}

	/** True when the line is protected. */
	public static function watched(int $rUserID): bool {
		return (bool) self::db()->fetchValue('SELECT `enabled` FROM `restream_watch_lines` WHERE `user_id` = ?', $rUserID);
	}

	/**
	 * The line's own list is the truth: an address in it the module did not
	 * know was put there by hand (allowed, by the administrator); an address
	 * the module had as allowed and the list no longer has was taken off by
	 * hand (removed, and not learned again).
	 */
	private static function sync(int $rUserID, int $rNow): void {
		$rList = RestreamWatchRules::decodeIPs((string) self::db()->fetchValue('SELECT `allowed_ips` FROM `lines` WHERE `id` = ?', $rUserID));
		$rKnown = [];
		foreach (self::db()->fetchAll('SELECT `ip`, `state` FROM `restream_watch_ips` WHERE `user_id` = ?', $rUserID) ?: [] as $rRow) {
			$rKnown[(string) $rRow['ip']] = (string) $rRow['state'];
		}
		foreach ($rList as $rIP) {
			if (!isset($rKnown[$rIP])) {
				self::putIP($rUserID, $rIP, RestreamWatchRules::ALLOWED, RestreamWatchRules::ADMIN, $rNow, $rNow, 0, '', null);
			} elseif ($rKnown[$rIP] !== RestreamWatchRules::ALLOWED) {
				self::db()->query('UPDATE `restream_watch_ips` SET `state` = ?, `source` = ?, `decided_at` = ? WHERE `user_id` = ? AND `ip` = ?', RestreamWatchRules::ALLOWED, RestreamWatchRules::ADMIN, $rNow, $rUserID, $rIP);
			}
		}
		foreach ($rKnown as $rIP => $rState) {
			if ($rState === RestreamWatchRules::ALLOWED && !in_array((string) $rIP, $rList, true)) {
				self::setState($rUserID, (string) $rIP, RestreamWatchRules::REMOVED, $rNow);
			}
		}
	}

	/** New IP_BAN refusals of protected lines since the cursor: one attempt each. */
	private static function readRefusals(array $rLines, int $rCursor, array $rConfig): int {
		$rRows = self::db()->fetchAll('SELECT `id`, `user_id`, `ip`, `user_agent`, `date` FROM `lines_logs` WHERE `id` > ? AND `client_status` = ? ORDER BY `id` LIMIT ' . self::BATCH, $rCursor, 'IP_BAN') ?: [];
		if ($rRows === []) {
			return 0;
		}
		self::setCursor((int) end($rRows)['id']);
		$rCount = 0;
		$rGrouped = [];
		foreach ($rRows as $rRow) {
			$rUserID = (int) $rRow['user_id'];
			$rIP = trim((string) $rRow['ip']);
			if (!isset($rLines[$rUserID]) || !RestreamWatchRules::validIP($rIP)) {
				continue;
			}
			$g = &$rGrouped[$rUserID][$rIP];
			$g ??= ['n' => 0, 'first' => PHP_INT_MAX, 'last' => 0, 'ua' => '', 'tool' => false];
			$g['n']++;
			$g['first'] = min($g['first'], (int) $rRow['date']);
			$g['last'] = max($g['last'], (int) $rRow['date']);
			$rUA = (string) $rRow['user_agent'];
			if ($g['ua'] === '' || (!$g['tool'] && RestreamWatchRules::isTool($rUA, $rConfig))) {
				$g['ua'] = $rUA;
				$g['tool'] = RestreamWatchRules::isTool($rUA, $rConfig);
			}
			unset($g);
			$rCount++;
		}
		foreach ($rGrouped as $rUserID => $rByIP) {
			foreach ($rByIP as $rIP => $g) {
				self::attempt((int) $rUserID, (string) $rIP, $g);
			}
		}
		return $rCount;
	}

	/** Count the attempts of one address; a new or abandoned one starts (again) as pending. */
	private static function attempt(int $rUserID, string $rIP, array $g): void {
		$rRow = self::db()->fetchOne('SELECT `state`, `tool` FROM `restream_watch_ips` WHERE `user_id` = ? AND `ip` = ?', $rUserID, $rIP);
		if (!$rRow) {
			self::putIP($rUserID, $rIP, RestreamWatchRules::PENDING, RestreamWatchRules::NEW, $g['first'], $g['last'], $g['n'], $g['ua'], null, $g['tool']);
			return;
		}
		if ($rRow['state'] === RestreamWatchRules::ABANDONED || $rRow['state'] === RestreamWatchRules::EXPIRED) {
			self::db()->query('UPDATE `restream_watch_ips` SET `state` = ?, `source` = ?, `first_seen` = ?, `last_seen` = ?, `attempts` = ?, `user_agent` = ?, `tool` = ?, `decided_at` = NULL, `decided_by` = NULL WHERE `user_id` = ? AND `ip` = ?', RestreamWatchRules::PENDING, RestreamWatchRules::NEW, $g['first'], $g['last'], $g['n'], substr($g['ua'], 0, 255), (int) $g['tool'], $rUserID, $rIP);
			return;
		}
		// Pending, blocked, held, removed: count; an allowed one was refused before the core saw the new list.
		$rTool = (int) $rRow['tool'] || $g['tool'];
		self::db()->query('UPDATE `restream_watch_ips` SET `attempts` = `attempts` + ?, `last_seen` = GREATEST(`last_seen`, ?), `tool` = ?' . ($g['tool'] && !(int) $rRow['tool'] ? ', `user_agent` = ?' : '') . ' WHERE `user_id` = ? AND `ip` = ?', ...array_merge([$g['n'], $g['last'], (int) $rTool], $g['tool'] && !(int) $rRow['tool'] ? [substr($g['ua'], 0, 255)] : [], [$rUserID, $rIP]));
	}

	/** Once an hour: the allowed addresses' last connection, and those unused for `expire_days` taken off (never the administrator's own). */
	private static function expire(array $rUserIDs, int $rNow, array $rConfig): int {
		self::db()->query('REPLACE INTO `restream_watch_settings` (`name`, `value`) VALUES (?, ?)', 'last_use_check', (string) $rNow);
		$rIn = implode(',', array_map('intval', $rUserIDs));
		foreach (self::db()->fetchAll("SELECT `user_id`, `user_ip`, MAX(`date_end`) AS `last` FROM `lines_activity` WHERE `user_id` IN ($rIn) AND `date_end` >= ? GROUP BY `user_id`, `user_ip`", $rNow - 2 * 86400) ?: [] as $rRow) {
			self::db()->query('UPDATE `restream_watch_ips` SET `last_seen` = GREATEST(`last_seen`, ?) WHERE `user_id` = ? AND `ip` = ? AND `state` = ?', (int) $rRow['last'], (int) $rRow['user_id'], (string) $rRow['user_ip'], RestreamWatchRules::ALLOWED);
		}
		foreach (self::db()->fetchAll("SELECT DISTINCT `user_id`, `user_ip` FROM `lines_live` WHERE `user_id` IN ($rIn)") ?: [] as $rRow) {
			self::db()->query('UPDATE `restream_watch_ips` SET `last_seen` = ? WHERE `user_id` = ? AND `ip` = ? AND `state` = ?', $rNow, (int) $rRow['user_id'], (string) $rRow['user_ip'], RestreamWatchRules::ALLOWED);
		}
		$rExpired = 0;
		$rBefore = $rNow - (int) $rConfig['expire_days'] * 86400;
		foreach ($rUserIDs as $rUserID) {
			$rOld = array_map(static fn (array $r): string => (string) $r['ip'], self::db()->fetchAll('SELECT `ip` FROM `restream_watch_ips` WHERE `user_id` = ? AND `state` = ? AND `source` <> ? AND `last_seen` < ?', $rUserID, RestreamWatchRules::ALLOWED, RestreamWatchRules::ADMIN, $rBefore) ?: []);
			$rLeft = array_values(array_diff(self::allowedNow((int) $rUserID), $rOld));
			if ($rOld === [] || $rLeft === []) {
				continue;
			}
			foreach ($rOld as $rIP) {
				self::setState((int) $rUserID, $rIP, RestreamWatchRules::EXPIRED, $rNow);
			}
			self::writeAllowed((int) $rUserID, $rLeft);
			self::event((int) $rUserID, 'expired', 'info', $rOld, 'Not used for ' . (int) $rConfig['expire_days'] . ' days');
			$rExpired += count($rOld);
		}
		self::prune($rNow);
		return $rExpired;
	}

	private static function lastUseCheck(): int {
		return (int) self::db()->fetchValue('SELECT `value` FROM `restream_watch_settings` WHERE `name` = ?', 'last_use_check');
	}

	/** The last `lines_logs` id read; on the first run the newest one, so old refusals are not taken as new. */
	private static function cursor(): int {
		$rValue = self::db()->fetchValue('SELECT `value` FROM `restream_watch_settings` WHERE `name` = ?', 'cursor');
		if ($rValue === false || $rValue === null) {
			$rMax = (int) self::db()->fetchValue('SELECT COALESCE(MAX(`id`), 0) FROM `lines_logs`');
			self::setCursor($rMax);
			return $rMax;
		}
		return (int) $rValue;
	}

	private static function setCursor(int $rID): void {
		self::db()->query('REPLACE INTO `restream_watch_settings` (`name`, `value`) VALUES (?, ?)', 'cursor', (string) $rID);
	}

	/** The line's allowed IPs as they stand. */
	private static function allowedNow(int $rUserID): array {
		return RestreamWatchRules::decodeIPs((string) self::db()->fetchValue('SELECT `allowed_ips` FROM `lines` WHERE `id` = ?', $rUserID));
	}

	/** Write the line's allowed IPs and tell the servers' line cache. */
	private static function writeAllowed(int $rUserID, array $rIPs): void {
		self::db()->query('UPDATE `lines` SET `allowed_ips` = ? WHERE `id` = ?', json_encode(array_values($rIPs)), $rUserID);
		try {
			self::$rSignal !== null ? (self::$rSignal)($rUserID) : LineService::updateLineSignal($rUserID);
		} catch (\Throwable $e) {
			error_log('restream-watch: line cache of ' . $rUserID . ': ' . $e->getMessage());
		}
	}

	private static function putIP(int $rUserID, string $rIP, string $rState, string $rSource, int $rFirst, int $rLast, int $rAttempts, string $rUA, ?int $rBy, bool $rTool = false): void {
		$rGeo = self::geo($rIP);
		self::db()->query(
			'REPLACE INTO `restream_watch_ips` (`user_id`, `ip`, `state`, `source`, `first_seen`, `last_seen`, `attempts`, `user_agent`, `tool`, `isp`, `country`, `decided_at`, `decided_by`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
			$rUserID, $rIP, $rState, $rSource, $rFirst, $rLast, $rAttempts, substr($rUA, 0, 255), (int) $rTool, substr($rGeo['isp'], 0, 190), substr($rGeo['country'], 0, 8), $rBy === null ? null : $rFirst, $rBy
		);
	}

	private static function setState(int $rUserID, string $rIP, string $rState, int $rNow): void {
		self::db()->query('UPDATE `restream_watch_ips` SET `state` = ?, `decided_at` = ?, `decided_by` = 0 WHERE `user_id` = ? AND `ip` = ?', $rState, $rNow, $rUserID, $rIP);
	}

	/** @param list<string> $rIPs */
	private static function event(int $rUserID, string $rKind, string $rLevel, array $rIPs, string $rDetail): void {
		self::db()->query('INSERT INTO `restream_watch_events` (`time`, `user_id`, `kind`, `level`, `ips`, `detail`) VALUES (?, ?, ?, ?, ?, ?)', time(), $rUserID, $rKind, $rLevel, implode(', ', $rIPs), $rDetail);
	}

	/** "ISP, CC, user agent" of an address row. */
	private static function describe(array $rRow): string {
		$rParts = array_filter([(string) $rRow['isp'], (string) $rRow['country'], html_entity_decode((string) $rRow['user_agent'], ENT_QUOTES)], static fn (string $v): bool => $v !== '');
		return $rParts === [] ? 'unknown' : implode(', ', $rParts);
	}

	/** @return array{isp: string, country: string} */
	private static function geo(string $rIP): array {
		if (self::$rGeo !== null) {
			return (self::$rGeo)($rIP);
		}
		try {
			$rISP = GeoIPService::getISP($rIP);
			$rInfo = GeoIPService::getIPInfo($rIP);
			return ['isp' => is_array($rISP) ? (string) ($rISP['isp'] ?? '') : '', 'country' => is_array($rInfo) ? (string) ($rInfo['country']['iso_code'] ?? '') : ''];
		} catch (\Throwable) {
			return ['isp' => '', 'country' => ''];
		}
	}
}
