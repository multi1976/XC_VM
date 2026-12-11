<?php

namespace XcVm\Module\MagSecurity;

use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Stream\ConnectionTracker;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * The reads MAG Security makes: the core's `mag_portal_log` (migration 903),
 * the devices, their lines and owners, the connections now and the blocked
 * addresses. It writes nothing.
 */
final class MagSecurityRepository {
	use DatabaseAware;

	/** Rows of the log one page reads at most. */
	public const MAX_EVENTS = 200000;

	/** True when the core's log exists (migration 903 has run). */
	public static function ready(): bool {
		return (bool) self::db()->fetchAll("SHOW TABLES LIKE 'mag_portal_log'");
	}

	/**
	 * The log since $rFrom, oldest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function events(int $rFrom, ?int $rMagID = null): array {
		$rSql = 'SELECT `id`, `time`, `event`, `mag_id`, `mac_hash`, `ip`, `country`, `isp`, `sn_tail`, `stb_type`, `firmware`, `user_agent`, `detail`, `server_id` FROM `mag_portal_log` WHERE `time` >= ?';
		$rArgs = [$rFrom];
		if ($rMagID !== null) {
			$rSql .= ' AND `mag_id` = ?';
			$rArgs[] = $rMagID;
		}
		$rRows = self::db()->fetchAll($rSql . ' ORDER BY `id` DESC LIMIT ' . self::MAX_EVENTS, ...$rArgs) ?: [];
		return array_reverse($rRows);
	}

	/**
	 * Every device with its line: what the page lists and judges.
	 *
	 * @return array<int, array<string, mixed>> by mag_id
	 */
	public static function devices(?int $rMagID = null): array {
		$rSql = 'SELECT d.`mag_id`, d.`user_id`, d.`mac`, d.`ip`, d.`stb_type`, d.`ver`, d.`image_version`, d.`hw_version`, d.`sn`, d.`device_id`, d.`lock_device`, d.`lock_user_agent`, d.`last_active`, d.`created`,'
			. ' l.`username`, l.`member_id`, l.`exp_date`, l.`is_trial`, (l.`enabled` = 1 AND l.`admin_enabled` = 1) AS `enabled`'
			. ' FROM `mag_devices` d LEFT JOIN `lines` l ON l.`id` = d.`user_id`';
		$rArgs = [];
		if ($rMagID !== null) {
			$rSql .= ' WHERE d.`mag_id` = ?';
			$rArgs[] = $rMagID;
		}
		$rOut = [];
		foreach (self::db()->fetchAll($rSql, ...$rArgs) ?: [] as $rRow) {
			$rOut[(int) $rRow['mag_id']] = $rRow;
		}
		return $rOut;
	}

	/**
	 * The connections now, by line.
	 *
	 * @return array<int, list<array{ip: string, country: string, isp: string}>>
	 */
	public static function live(): array {
		if (SettingsManager::get('redis_handler')) {
			[, $rData] = ConnectionTracker::getConnections() + [[], []];
			$rRows = array_values(array_filter((array) $rData, 'is_array'));
		} else {
			$rRows = self::db()->fetchAll('SELECT `user_id`, `user_ip`, `geoip_country_code`, `isp`, `hls_end` FROM `lines_live` WHERE `user_id` > 0 AND (`hls_end` = 0 OR `hls_end` IS NULL)') ?: [];
		}
		$rOut = [];
		foreach ($rRows as $rRow) {
			if ((int) ($rRow['user_id'] ?? 0) <= 0 || !empty($rRow['hls_end'])) {
				continue;
			}
			$rOut[(int) $rRow['user_id']][] = ['ip' => (string) ($rRow['user_ip'] ?? ''), 'country' => strtoupper((string) ($rRow['geoip_country_code'] ?? '')), 'isp' => (string) ($rRow['isp'] ?? '')];
		}
		return $rOut;
	}

	/** @return array<int, string> owner id => username */
	public static function owners(array $rIDs): array {
		$rIDs = array_values(array_filter(array_unique(array_map('intval', $rIDs))));
		if ($rIDs === []) {
			return [];
		}
		$rOut = [];
		foreach (self::db()->fetchAll('SELECT `id`, `username` FROM `users` WHERE `id` IN (' . implode(',', $rIDs) . ')') ?: [] as $rRow) {
			$rOut[(int) $rRow['id']] = (string) $rRow['username'];
		}
		return $rOut;
	}

	/** @return array<string, true> blocked addresses */
	public static function blocked(): array {
		$rOut = [];
		foreach (self::db()->fetchAll('SELECT `ip` FROM `blocked_ips`') ?: [] as $rRow) {
			$rOut[(string) $rRow['ip']] = true;
		}
		return $rOut;
	}
}
