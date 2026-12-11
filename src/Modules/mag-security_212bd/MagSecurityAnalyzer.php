<?php

namespace XcVm\Module\MagSecurity;

use XcVm\Domain\Device\MagPortalLog;

/**
 * What the MAG portal log says about a device and about an address. Pure:
 * rows in, findings out, so the rules can be read and tested on their own.
 *
 * The rules start from a simple idea: a box refused from the device's own
 * home is usually the customer (a new box, a firmware update, a reset); the
 * same refusal from another country, ISP or network while the customer's box
 * is in use has no other explanation than a MAC that someone else has.
 *
 * The thresholds are a starting point, to be tuned on what the server shows.
 */
final class MagSecurityAnalyzer {
	/** Refusals of one device in 24 hours, from anywhere, that make it suspicious. */
	public const SUSPICIOUS_REFUSALS = 3;
	/** Distinct MACs one address tries in an hour that make it a scanner. */
	public const SCANNER_MACS_HOUR = 20;
	/** Devices of the panel one address is refused for in 24 hours: it holds a list of the panel's MACs. */
	public const LIST_HITS_DAY = 3;
	/** Days without the device being used that make it forgotten. */
	public const FORGOTTEN_DAYS = 60;
	/** Hours around a refusal in which the customer's box counts as in use. */
	public const ACTIVE_HOURS = 24;

	public const REFUSED = ['refused_sn', 'refused_lock', 'refused_type', 'refused_ua'];
	/** Refusals that only a box claiming the device's MAC can earn. */
	public const IDENTITY_REFUSED = ['refused_sn', 'refused_lock'];
	public const ACCEPTED = ['bind_sn', 'login_ok', 'changed'];

	/**
	 * One device: its findings over the window.
	 *
	 * @param array<string, mixed>       $rDevice `mag_devices` with `enabled` (the line is on)
	 * @param list<array<string, mixed>> $rEvents its `mag_portal_log` rows, oldest first
	 * @param list<array<string, mixed>> $rLive   its line's connections now (ip, country, isp)
	 * @return array{level: string, why: string, refusals: int, from_ips: int, from_places: list<string>, sn_tails: list<string>, boxes: list<string>, reasons: array<string, int>, first: int, last: int, home: array{ip: string, country: string, isp: string, net: ?string, at: int}, new_nets: int, exposed: string, forgotten: bool, online: bool}
	 */
	public static function device(array $rDevice, array $rEvents, array $rLive, int $rNow): array {
		$rHome = self::home($rDevice, $rEvents, $rLive);
		$rLastUse = max((int) ($rDevice['last_active'] ?? 0), $rHome['at']);
		$rOnline = $rLive !== [];
		$rRefusals = array_values(array_filter($rEvents, static fn (array $e): bool => in_array($e['event'], self::REFUSED, true)));
		$rDay = array_filter($rRefusals, static fn (array $e): bool => (int) $e['time'] >= $rNow - 86400);

		$rStolen = null;
		foreach ($rRefusals as $e) {
			if (!in_array($e['event'], self::IDENTITY_REFUSED, true) || !self::elsewhere($e, $rHome)) {
				continue;
			}
			$rAt = (int) $e['time'];
			// The customer's box in use around it: it came in within ACTIVE_HOURS, or it is watching now.
			if ($rOnline || abs($rLastUse - $rAt) <= self::ACTIVE_HOURS * 3600 || self::acceptedNear($rEvents, $rAt)) {
				$rStolen = $e;
			}
		}
		$rReplaced = self::replaced($rEvents);

		[$rLevel, $rWhy] = match (true) {
			$rStolen !== null => ['stolen', sprintf('refused (%s) from %s while the customer\'s box in %s was in use', self::reason($rStolen), self::place($rStolen), self::place($rHome))],
			count($rDay) >= self::SUSPICIOUS_REFUSALS => ['suspicious', count($rDay) . ' refusals in 24 hours'],
			$rReplaced !== null => ['replaced', $rReplaced],
			default => ['ok', ''],
		};

		$rReasons = [];
		$rPlaces = [];
		foreach ($rRefusals as $e) {
			$rReasons[$e['event']] = ($rReasons[$e['event']] ?? 0) + 1;
			$rPlaces[self::place($e)] = true;
		}
		return [
			'level' => $rLevel,
			'why' => $rWhy,
			'refusals' => count($rRefusals),
			'from_ips' => count(array_unique(array_column($rRefusals, 'ip'))),
			'from_places' => array_keys($rPlaces),
			'sn_tails' => array_values(array_unique(array_filter(array_column($rRefusals, 'sn_tail'), 'strlen'))),
			'boxes' => array_values(array_unique(array_filter(array_column($rRefusals, 'stb_type'), 'strlen'))),
			'reasons' => $rReasons,
			'first' => $rRefusals ? (int) $rRefusals[0]['time'] : 0,
			'last' => $rRefusals ? (int) end($rRefusals)['time'] : 0,
			'home' => $rHome,
			'new_nets' => count(array_filter($rEvents, static fn (array $e): bool => $e['event'] === 'login_ok')),
			'exposed' => self::exposed($rDevice),
			'forgotten' => self::forgotten($rDevice, $rNow),
			'online' => $rOnline,
		];
	}

	/**
	 * Where the customer's box is: the latest box the portal accepted, else
	 * the line's connection now, else the address the device last came from.
	 *
	 * @return array{ip: string, country: string, isp: string, net: ?string, at: int}
	 */
	public static function home(array $rDevice, array $rEvents, array $rLive): array {
		for ($i = count($rEvents) - 1; $i >= 0; $i--) {
			if (in_array($rEvents[$i]['event'], self::ACCEPTED, true)) {
				$e = $rEvents[$i];
				return ['ip' => (string) $e['ip'], 'country' => (string) $e['country'], 'isp' => (string) $e['isp'], 'net' => MagPortalLog::network((string) $e['ip']), 'at' => (int) $e['time']];
			}
		}
		if ($rLive !== []) {
			$c = $rLive[0];
			return ['ip' => (string) $c['ip'], 'country' => (string) ($c['country'] ?? ''), 'isp' => (string) ($c['isp'] ?? ''), 'net' => MagPortalLog::network((string) $c['ip']), 'at' => 0];
		}
		$rIP = (string) ($rDevice['ip'] ?? '');
		return ['ip' => $rIP, 'country' => '', 'isp' => '', 'net' => $rIP !== '' ? MagPortalLog::network($rIP) : null, 'at' => 0];
	}

	/**
	 * True when a row came from somewhere other than home: another country,
	 * another ISP, or, when GeoIP said nothing, another network.
	 *
	 * @param array<string, mixed>                                  $e
	 * @param array{country: string, isp: string, net: ?string} $rHome
	 */
	public static function elsewhere(array $e, array $rHome): bool {
		$rCountry = (string) ($e['country'] ?? '');
		if ($rCountry !== '' && $rHome['country'] !== '' && $rCountry !== $rHome['country']) {
			return true;
		}
		$rISP = (string) ($e['isp'] ?? '');
		if ($rISP !== '' && $rHome['isp'] !== '') {
			return strcasecmp($rISP, $rHome['isp']) !== 0;
		}
		$rNet = MagPortalLog::network((string) ($e['ip'] ?? ''));
		return $rNet !== null && $rHome['net'] !== null && $rNet !== $rHome['net'];
	}

	/**
	 * After a reset, the box that took the device came from somewhere other
	 * than the box before it: perhaps the customer's new box, perhaps not.
	 */
	public static function replaced(array $rEvents): ?string {
		$rBefore = null;
		$rReset = false;
		foreach ($rEvents as $e) {
			if ($e['event'] === 'reset') {
				$rReset = true;
				continue;
			}
			if ($e['event'] === 'bind_sn' && $rReset && $rBefore !== null) {
				$rHome = ['country' => (string) $rBefore['country'], 'isp' => (string) $rBefore['isp'], 'net' => MagPortalLog::network((string) $rBefore['ip'])];
				if (self::elsewhere($e, $rHome)) {
					return sprintf('after a reset the device was taken from %s; before it was in %s', self::place($e), self::place($rBefore));
				}
			}
			if (in_array($e['event'], self::ACCEPTED, true)) {
				$rBefore = $e;
				$rReset = false;
			}
		}
		return null;
	}

	/** Why a device is open to a box with its MAC: no device lock, or never used yet. */
	public static function exposed(array $rDevice): string {
		if ((string) ($rDevice['sn'] ?? '') === '' && (int) ($rDevice['last_active'] ?? 0) === 0) {
			return 'never used: the first box with its MAC takes it';
		}
		if ((int) ($rDevice['lock_device'] ?? 0) === 0 && (string) ($rDevice['device_id'] ?? '') !== '') {
			return 'no device lock';
		}
		return '';
	}

	public static function forgotten(array $rDevice, int $rNow): bool {
		$rLast = (int) ($rDevice['last_active'] ?? 0);
		return !empty($rDevice['enabled']) && $rLast > 0 && $rLast < $rNow - self::FORGOTTEN_DAYS * 86400;
	}

	/**
	 * Addresses that try MACs: per address, what it tried over the window.
	 *
	 * @param list<array<string, mixed>> $rEvents `mag_portal_log` rows, oldest first
	 * @param array<string, true>        $rBlocked blocked addresses
	 * @return array<string, array{level: string, why: string, unknown: int, macs: int, hits: int, devices: list<int>, worst_hour: int, country: string, isp: string, first: int, last: int, blocked: bool}>
	 */
	public static function scanners(array $rEvents, array $rBlocked, int $rNow): array {
		$rBy = [];
		foreach ($rEvents as $e) {
			$rIP = (string) $e['ip'];
			if ($rIP === '' || !in_array($e['event'], array_merge(['unknown_mac'], self::REFUSED), true)) {
				continue;
			}
			$r = &$rBy[$rIP];
			$r ??= ['unknown' => 0, 'macs' => [], 'hours' => [], 'devices' => [], 'devices_day' => [], 'country' => '', 'isp' => '', 'first' => (int) $e['time'], 'last' => 0];
			$rKey = $e['event'] === 'unknown_mac' ? 'u:' . $e['mac_hash'] : 'd:' . (int) $e['mag_id'];
			$r['macs'][$rKey] = true;
			$r['hours'][intdiv((int) $e['time'], 3600)][$rKey] = true;
			if ($e['event'] === 'unknown_mac') {
				$r['unknown']++;
			} else {
				$r['devices'][(int) $e['mag_id']] = true;
				if ((int) $e['time'] >= $rNow - 86400) {
					$r['devices_day'][(int) $e['mag_id']] = true;
				}
			}
			$r['country'] = (string) $e['country'] ?: $r['country'];
			$r['isp'] = (string) $e['isp'] ?: $r['isp'];
			$r['last'] = (int) $e['time'];
			unset($r);
		}
		$rOut = [];
		foreach ($rBy as $rIP => $r) {
			$rWorst = max(array_map('count', $r['hours']));
			$rHits = count($r['devices_day']);
			[$rLevel, $rWhy] = match (true) {
				$rHits >= self::LIST_HITS_DAY => ['list', $rHits . ' of the panel\'s devices tried in 24 hours: it has a list of MACs'],
				$rWorst >= self::SCANNER_MACS_HOUR => ['scanner', $rWorst . ' MACs tried in one hour'],
				default => ['ok', ''],
			};
			if ($rLevel === 'ok' && count($r['macs']) < 2) {
				continue; // one MAC from one address is a box, not a scanner
			}
			$rOut[(string) $rIP] = [
				'level' => $rLevel, 'why' => $rWhy, 'unknown' => $r['unknown'], 'macs' => count($r['macs']), 'hits' => count($r['devices']),
				'devices' => array_keys($r['devices']), 'worst_hour' => $rWorst, 'country' => $r['country'], 'isp' => $r['isp'],
				'first' => $r['first'], 'last' => $r['last'], 'blocked' => isset($rBlocked[(string) $rIP]),
			];
		}
		uasort($rOut, static fn (array $a, array $b): int => [self::rank($b['level']), $b['hits'], $b['macs']] <=> [self::rank($a['level']), $a['hits'], $a['macs']]);
		return $rOut;
	}

	public static function rank(string $rLevel): int {
		return ['stolen' => 4, 'list' => 4, 'scanner' => 3, 'suspicious' => 2, 'replaced' => 1][$rLevel] ?? 0;
	}

	/** "AL, Vodafone" or the address when GeoIP said nothing. */
	public static function place(array $e): string {
		$rParts = array_filter([(string) ($e['country'] ?? ''), (string) ($e['isp'] ?? '')], 'strlen');
		return $rParts ? implode(', ', $rParts) : ((string) ($e['ip'] ?? '') ?: 'an unknown place');
	}

	private static function reason(array $e): string {
		return match ($e['event']) {
			'refused_sn' => 'another serial',
			'refused_lock' => (string) ($e['detail'] ?? '') ?: 'device lock',
			default => (string) $e['event'],
		};
	}

	/** True when the portal accepted the device's box within ACTIVE_HOURS of $rAt. */
	private static function acceptedNear(array $rEvents, int $rAt): bool {
		foreach ($rEvents as $e) {
			if (in_array($e['event'], self::ACCEPTED, true) && abs((int) $e['time'] - $rAt) <= self::ACTIVE_HOURS * 3600) {
				return true;
			}
		}
		return false;
	}
}
