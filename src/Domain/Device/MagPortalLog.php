<?php

namespace XcVm\Domain\Device;

use XcVm\Core\Config\SettingsManager;
use XcVm\Core\GeoIP\GeoIPService;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * MAG Portal Log
 *
 * What happened at the MAG portal that matters for the panel's security, one
 * row per event in `mag_portal_log` (migration 903): a box that came in from
 * a network the device has not used lately, a device bound to its first
 * serial, a box refused and why, a MAC the panel does not have, a box that
 * changed its firmware or model, and an administrator or reseller who reset
 * a device's binding or changed its MAC or lock. The MAG Security module
 * reads these rows; core only writes them, so the portal never depends on
 * the module.
 *
 * Not every request: a box that keeps coming from its own networks writes
 * nothing. A MAC the panel does not have is kept only as a keyed digest, a
 * serial only by its last four characters, and nothing of the request's
 * query, cookies or tokens. Portal events are capped at CAP a minute per
 * address, past which the address is over every threshold that reads them
 * and a flood must not fill the table. Never throws: logging must not change
 * the portal's answer.
 *
 * ```text
 * FLOOD_TMP_PATH/magsec_<sha256(ip)>   "<minute> <count>", this minute's count
 * ```
 */
final class MagPortalLog {
	use DatabaseAware;

	/** Events a box causes at the portal. */
	public const PORTAL_EVENTS = ['login_ok', 'bind_sn', 'refused_sn', 'refused_lock', 'refused_type', 'refused_ua', 'unknown_mac', 'changed'];
	/** Events an administrator or reseller causes. */
	public const ADMIN_EVENTS = ['reset'];
	/** Rows a minute per address. */
	public const CAP = 60;
	/** Networks a device remembers; a box from one of them writes no login_ok. */
	public const NETS = 5;
	/** Days a row is kept, and the longer keep of the rare events that tell a device's history. */
	public const KEEP_DAYS = 30;
	public const KEEP_DAYS_LONG = 365;
	public const LONG_EVENTS = ['bind_sn', 'reset'];
	/** Rows one retention DELETE takes. */
	public const BATCH = 10000;

	/** Tests: another directory for the counts; null restores FLOOD_TMP_PATH. */
	private static ?string $rDir = null;
	/** Tests: ip => ['country' => ?, 'isp' => ?] instead of the GeoIP databases. */
	private static $rGeo = null;
	/** Tests: the writer, called with the row; null writes to `mag_portal_log` with the global $db. */
	private static $rWriter = null;

	public static function useDir(?string $rDir): void {
		self::$rDir = $rDir;
	}

	public static function useGeo(?callable $rGeo): void {
		self::$rGeo = $rGeo;
	}

	public static function useWriter(?callable $rWriter): void {
		self::$rWriter = $rWriter;
	}

	/**
	 * Record a portal event.
	 *
	 * @param array{sn?:?string, stb_type?:?string, ver?:?string, user_agent?:?string} $rBox What the box sent.
	 */
	public static function record(string $rEvent, ?int $rMagID, ?string $rMAC, ?string $rIP, array $rBox = [], string $rDetail = ''): void {
		if (!in_array($rEvent, self::PORTAL_EVENTS, true)) {
			return;
		}
		try {
			if (!is_string($rIP) || filter_var($rIP, FILTER_VALIDATE_IP) === false || !self::counted($rIP, time())) {
				return;
			}
			self::write(self::row($rEvent, $rMagID, $rMAC, $rIP, $rBox, $rDetail));
		} catch (\Throwable) {
			// The portal answers as before.
		}
	}

	/** Record what an administrator or reseller did to a device; not capped. */
	public static function recordAdmin(int $rMagID, string $rDetail): void {
		try {
			$rIP = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
			$rRow = self::row('reset', $rMagID, null, filter_var($rIP, FILTER_VALIDATE_IP) !== false ? $rIP : '', [], $rDetail . ' by ' . self::actor());
			self::write($rRow);
		} catch (\Throwable) {
			// The change is made as before.
		}
	}

	/**
	 * The row as it is stored.
	 *
	 * @return array<string, int|string|null>
	 */
	public static function row(string $rEvent, ?int $rMagID, ?string $rMAC, string $rIP, array $rBox, string $rDetail): array {
		$rGeo = $rIP !== '' ? self::geo($rIP) : [];
		return [
			'time' => time(),
			'event' => $rEvent,
			'mag_id' => $rMagID,
			'mac_hash' => is_string($rMAC) && trim($rMAC) !== '' ? self::macHash($rMAC) : '',
			'ip' => $rIP,
			'country' => self::cut((string) ($rGeo['country'] ?? ''), 2),
			'isp' => self::cut((string) ($rGeo['isp'] ?? ''), 64),
			'sn_tail' => self::snTail($rBox['sn'] ?? null),
			'stb_type' => self::cut((string) ($rBox['stb_type'] ?? ''), 20),
			'firmware' => self::cut((string) ($rBox['ver'] ?? ''), 64),
			'user_agent' => self::cut((string) ($rBox['user_agent'] ?? ''), 128),
			'detail' => self::cut($rDetail, 255),
			'server_id' => defined('SERVER_ID') ? (int) SERVER_ID : 0,
		];
	}

	/** A MAC as the module looks it up: a keyed digest of its upper-case form, never the MAC. */
	public static function macHash(string $rMAC): string {
		return substr(hash_hmac('sha256', strtoupper(trim($rMAC)), 'mag portal log|' . self::key()), 0, 32);
	}

	/** The last four characters of a serial: enough to tell serials apart, not to use one. */
	public static function snTail(mixed $rSN): string {
		$rSN = is_string($rSN) ? trim($rSN) : '';
		return $rSN === '' ? '' : self::cut(mb_substr($rSN, -4), 8);
	}

	/** The network an address is in: /24 for IPv4, /48 for IPv6; null for anything else. */
	public static function network(string $rIP): ?string {
		$rBin = @inet_pton($rIP);
		if ($rBin === false) {
			return null;
		}
		if (strlen($rBin) === 4) {
			return implode('.', array_slice(explode('.', inet_ntop($rBin)), 0, 3)) . '.0/24';
		}
		return inet_ntop(substr($rBin, 0, 6) . str_repeat("\0", 10)) . '/48';
	}

	/** True when $rNet is among the networks a device remembers. */
	public static function seen(string $rNets, string $rNet): bool {
		return in_array($rNet, self::nets($rNets), true);
	}

	/** The remembered networks with $rNet first, at most NETS. */
	public static function remember(string $rNets, string $rNet): string {
		$rList = array_values(array_diff(self::nets($rNets), [$rNet]));
		array_unshift($rList, $rNet);
		$rList = array_slice($rList, 0, self::NETS);
		// The column holds 255 characters: drop the oldest until the list fits.
		while (count($rList) > 1 && strlen(implode(',', $rList)) > 255) {
			array_pop($rList);
		}
		return implode(',', $rList);
	}

	/** @return list<string> */
	private static function nets(string $rNets): array {
		return array_values(array_filter(array_map('trim', explode(',', $rNets)), static fn(string $rNet): bool => $rNet !== ''));
	}

	/**
	 * What changed between the device as stored and what the box sent, for a `changed` row.
	 *
	 * @param array<string, mixed> $rBefore
	 * @param array<string, mixed> $rNow
	 */
	public static function changes(array $rBefore, array $rNow): string {
		$rOut = [];
		foreach (['stb_type', 'ver', 'hw_version'] as $rField) {
			$rOld = trim((string) ($rBefore[$rField] ?? ''));
			$rNew = trim((string) ($rNow[$rField] ?? ''));
			if ($rOld !== '' && $rNew !== '' && $rOld !== $rNew) {
				$rOut[] = $rField . ': ' . self::cut($rOld, 60) . ' -> ' . self::cut($rNew, 60);
			}
		}
		return implode('; ', $rOut);
	}

	/**
	 * Delete rows past their keep, BATCH at a time until none are left or
	 * $rUntil (microtime) passes; the next run goes on. Returns how many went.
	 */
	public static function prune(object $db, int $rNow, float $rUntil): int {
		$rLong = "'" . implode("','", self::LONG_EVENTS) . "'";
		$rGone = 0;
		foreach ([
			['`time` < ? AND `event` NOT IN (' . $rLong . ')', $rNow - self::KEEP_DAYS * 86400],
			['`time` < ?', $rNow - self::KEEP_DAYS_LONG * 86400],
		] as [$rWhere, $rBefore]) {
			do {
				if (!$db->query('DELETE FROM `mag_portal_log` WHERE ' . $rWhere . ' LIMIT ' . self::BATCH . ';', $rBefore)) {
					break;
				}
				$rRows = (int) $db->num_rows();
				$rGone += $rRows;
			} while ($rRows >= self::BATCH && microtime(true) < $rUntil);
		}
		return $rGone;
	}

	/** Count one for $rIP in its minute; false once the minute holds CAP. */
	public static function counted(string $rIP, int $rNow): bool {
		$rDir = self::$rDir ?? (defined('FLOOD_TMP_PATH') ? FLOOD_TMP_PATH : null);
		if ($rDir === null) {
			return false;
		}
		$rHandle = @fopen($rDir . 'magsec_' . hash('sha256', $rIP), 'c+');
		if ($rHandle === false) {
			return false;
		}
		try {
			flock($rHandle, LOCK_EX);
			[$rMinute, $rCount] = array_map('intval', explode(' ', trim((string) stream_get_contents($rHandle)) . ' 0'));
			$rNowMinute = intdiv($rNow, 60);
			$rCount = $rMinute === $rNowMinute ? $rCount + 1 : 1;
			if ($rCount <= self::CAP + 1) {
				ftruncate($rHandle, 0);
				rewind($rHandle);
				fwrite($rHandle, $rNowMinute . ' ' . $rCount);
			}
			return $rCount <= self::CAP;
		} finally {
			flock($rHandle, LOCK_UN);
			fclose($rHandle);
		}
	}

	/** @param array<string, int|string|null> $rRow */
	private static function write(array $rRow): void {
		if (self::$rWriter !== null) {
			(self::$rWriter)($rRow);
			return;
		}
		// The portal's own connection where there is one, as every other portal query.
		$db = is_object($GLOBALS['db'] ?? null) ? $GLOBALS['db'] : self::db();
		$db->query(
			'INSERT INTO `mag_portal_log` (`' . implode('`, `', array_keys($rRow)) . '`) VALUES (' . implode(', ', array_fill(0, count($rRow), '?')) . ');',
			...array_values($rRow),
		);
	}

	/** @return array{country?: string, isp?: string} */
	private static function geo(string $rIP): array {
		if (self::$rGeo !== null) {
			return (array) (self::$rGeo)($rIP);
		}
		$rOut = [];
		try {
			$rInfo = GeoIPService::getIPInfo($rIP);
			if (is_array($rInfo) && !empty($rInfo['country']['iso_code'])) {
				$rOut['country'] = (string) $rInfo['country']['iso_code'];
			}
			$rISP = GeoIPService::getISP($rIP);
			if (is_array($rISP) && !empty($rISP['isp'])) {
				$rOut['isp'] = (string) $rISP['isp'];
			}
		} catch (\Throwable) {
			// No GeoIP: the row keeps the address alone.
		}
		return $rOut;
	}

	private static function key(): string {
		global $rSettings;
		if (is_array($rSettings) && isset($rSettings['live_streaming_pass'])) {
			return (string) $rSettings['live_streaming_pass'];
		}
		return (string) (SettingsManager::getAll()['live_streaming_pass'] ?? '');
	}

	/** Who changed a device: the signed-in panel user's username. */
	private static function actor(): string {
		foreach (['rAdminUserInfo', 'rUserInfo'] as $rGlobal) {
			if (!empty($GLOBALS[$rGlobal]['username'])) {
				return self::cut((string) $GLOBALS[$rGlobal]['username'], 50);
			}
		}
		return 'system';
	}

	private static function cut(string $rValue, int $rMax): string {
		$rValue = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $rValue) ?? '';
		return mb_strlen($rValue) > $rMax ? mb_substr($rValue, 0, $rMax) : $rValue;
	}
}
