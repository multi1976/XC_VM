<?php

namespace XcVm\Module\RestreamWatch;

/**
 * What happens to the new addresses of a protected restreamer line: pure
 * rules over the line's address rows, no database.
 *
 * A new address is refused by the core (it is not in the line's allowed IPs)
 * and every refusal is one attempt. A pending address is then:
 *  - abandoned when it stopped trying (no attempt for an hour): someone tried
 *    the line and gave up, which the administrator hears about;
 *  - held for the administrator when it is not a restream tool (a player, an
 *    app, a browser): a person tried the line, it is never added by itself;
 *  - blocked when it is the second (or later) new address within the hour:
 *    a line shared out, the partner's known servers carry on;
 *  - accepted when it kept trying, from a restream tool, for long enough
 *    (`attempts` refusals spread over at least `minutes`): a restreamer's
 *    panel retries by itself, while someone testing the line in a player
 *    usually gives up first and keeps it as a dead line.
 * In the first `learn_hours` after protection is turned on the burst rule
 * does not apply, so servers the first list missed are learned one by one.
 */
final class RestreamWatchRules {
	public const DEFAULTS = [
		'attempts' => 3,
		'minutes' => 3,
		'window_minutes' => 60,
		'abandon_minutes' => 60,
		'learn_hours' => 24,
		'expire_days' => 30,
		'tools' => 'Lavf, FFmpeg, libav, XC_VM, Xtream, xui, tvheadend, Threadfin, xTeVe, Dispatcharr, GStreamer, Go-http-client, curl, Wget, python, Java/',
		// the other lines (0.2): alerts only, nothing is ever refused
		'watch_others' => 1,
		'probe' => 1,
		'probe_ports' => '80, 8080, 25461, 8000, 8880, 2082, 2095',
		'probe_per_run' => 10,
		'resale_extra_ips' => 2,
		'resale_countries' => 2,
		'resale_window_minutes' => 60,
	];

	/** States of an address row. */
	public const ALLOWED = 'allowed';
	public const PENDING = 'pending';
	public const BLOCKED = 'blocked';
	public const HELD = 'held';
	public const ABANDONED = 'abandoned';
	public const REMOVED = 'removed';
	public const EXPIRED = 'expired';

	/** Sources: in the list the administrator had, learned from the last days, or new since. */
	public const ADMIN = 'admin';
	public const LEARNED = 'learned';
	public const NEW = 'new';

	/**
	 * The settings, every value checked; missing or bad ones take the default.
	 *
	 * @param array<string, mixed> $rStored
	 * @return array<string, int|string>
	 */
	public static function config(array $rStored): array {
		$rOut = self::DEFAULTS;
		foreach (['attempts' => [1, 100], 'minutes' => [0, 120], 'window_minutes' => [5, 1440], 'abandon_minutes' => [5, 1440], 'learn_hours' => [0, 168], 'expire_days' => [1, 365], 'watch_others' => [0, 1], 'probe' => [0, 1], 'probe_per_run' => [1, 50], 'resale_extra_ips' => [0, 50], 'resale_countries' => [2, 10], 'resale_window_minutes' => [10, 1440]] as $rKey => [$rMin, $rMax]) {
			if (isset($rStored[$rKey]) && is_numeric($rStored[$rKey])) {
				$rOut[$rKey] = max($rMin, min($rMax, (int) $rStored[$rKey]));
			}
		}
		if (isset($rStored['tools']) && trim((string) $rStored['tools']) !== '') {
			$rOut['tools'] = implode(', ', self::tools((string) $rStored['tools']));
		}
		if (isset($rStored['probe_ports'])) {
			$rPorts = self::ports((string) $rStored['probe_ports']);
			if ($rPorts !== []) {
				$rOut['probe_ports'] = implode(', ', $rPorts);
			}
		}
		return $rOut;
	}

	/** @return list<string> */
	public static function tools(string $rList): array {
		return array_values(array_unique(array_filter(array_map('trim', preg_split('/[,\n]+/', $rList) ?: []), static fn (string $t): bool => $t !== '')));
	}

	/** True when the user agent is one of the restream tools (case-insensitive substring). */
	public static function isTool(string $rUserAgent, array $rConfig): bool {
		$rUserAgent = html_entity_decode($rUserAgent, ENT_QUOTES);
		if ($rUserAgent === '') {
			return false;
		}
		foreach (self::tools((string) $rConfig['tools']) as $rTool) {
			if (stripos($rUserAgent, $rTool) !== false) {
				return true;
			}
		}
		return false;
	}

	/** @return list<int> the TCP ports in a list, at most 10 */
	public static function ports(string $rList): array {
		$rOut = [];
		foreach (preg_split('/[\s,]+/', $rList) ?: [] as $rPort) {
			if (ctype_digit($rPort) && (int) $rPort >= 1 && (int) $rPort <= 65535) {
				$rOut[] = (int) $rPort;
			}
		}
		return array_slice(array_values(array_unique($rOut)), 0, 10);
	}

	/**
	 * Resale (a normal line watched from too many places): more addresses than
	 * the line's connections plus `resale_extra_ips`, or `resale_countries` or
	 * more countries, within the window. Null when it is not.
	 *
	 * @param list<array{ip: string, country: string, last_seen: int}> $rSeen the line's addresses
	 * @return array{ips: list<string>, countries: list<string>}|null
	 */
	public static function resale(array $rSeen, int $rMaxConnections, int $rNow, array $rConfig): ?array {
		$rFrom = $rNow - (int) $rConfig['resale_window_minutes'] * 60;
		$rIPs = $rCountries = [];
		foreach ($rSeen as $rRow) {
			if ((int) $rRow['last_seen'] < $rFrom) {
				continue;
			}
			$rIPs[(string) $rRow['ip']] = true;
			if ((string) $rRow['country'] !== '') {
				$rCountries[strtoupper((string) $rRow['country'])] = true;
			}
		}
		$rTooMany = count($rIPs) > max(1, $rMaxConnections) + (int) $rConfig['resale_extra_ips'];
		$rAbroad = count($rCountries) >= (int) $rConfig['resale_countries'];
		if (!$rTooMany && !$rAbroad) {
			return null;
		}
		ksort($rCountries);
		return ['ips' => array_keys($rIPs), 'countries' => array_keys($rCountries)];
	}

	/**
	 * What answered at an address, from the body of `/player_api.php` (no
	 * account): an Xtream Codes style panel (XC_VM, XUI, Xtream UI...) answers
	 * with its `user_info` / `server_info` JSON even without a login. '' when
	 * the answer is not one.
	 */
	public static function panelAnswer(string $rBody): string {
		$rJson = json_decode($rBody, true);
		if (is_array($rJson) && (array_key_exists('user_info', $rJson) || array_key_exists('server_info', $rJson))) {
			return 'Xtream Codes API';
		}
		return '';
	}

	/** An address worth probing: public, not one of the panel's own servers. */
	public static function probeable(string $rIP, array $rOwn): bool {
		return filter_var($rIP, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false && !in_array($rIP, $rOwn, true);
	}

	/**
	 * The decisions for one line's pending addresses.
	 *
	 * @param array{enabled_at: int} $rLine
	 * @param array<string, array{state: string, source: string, first_seen: int, last_seen: int, attempts: int, tool: int|bool}> $rIPs keyed by address
	 * @return array{accept: list<string>, block: list<string>, hold: list<string>, abandon: list<string>}
	 */
	public static function decide(array $rLine, array $rIPs, int $rNow, array $rConfig): array {
		$rOut = ['accept' => [], 'block' => [], 'hold' => [], 'abandon' => []];
		$rLearning = $rNow < (int) $rLine['enabled_at'] + (int) $rConfig['learn_hours'] * 3600;
		$rWindowFrom = $rNow - (int) $rConfig['window_minutes'] * 60;
		$rNewcomers = 0;
		foreach ($rIPs as $rRow) {
			if ($rRow['source'] === self::NEW && (int) $rRow['first_seen'] >= $rWindowFrom && !in_array($rRow['state'], [self::REMOVED, self::EXPIRED], true)) {
				$rNewcomers++;
			}
		}
		foreach ($rIPs as $rIP => $rRow) {
			if ($rRow['state'] !== self::PENDING) {
				continue;
			}
			$rIP = (string) $rIP;
			if ($rNow - (int) $rRow['last_seen'] > (int) $rConfig['abandon_minutes'] * 60) {
				$rOut['abandon'][] = $rIP;
			} elseif (!$rRow['tool']) {
				$rOut['hold'][] = $rIP;
			} elseif (!$rLearning && $rNewcomers >= 2) {
				$rOut['block'][] = $rIP;
			} elseif ((int) $rRow['attempts'] >= (int) $rConfig['attempts'] && (int) $rRow['last_seen'] - (int) $rRow['first_seen'] >= (int) $rConfig['minutes'] * 60) {
				$rOut['accept'][] = $rIP;
			}
		}
		return $rOut;
	}

	/**
	 * The addresses to offer when protection is turned on, from the line's
	 * connections of the last days: one row per address with the hours it was
	 * connected, and `proposed` for those that carry the line (an hour or more,
	 * or connected now).
	 *
	 * @param list<array{user_ip: string, date_start: int, date_end: int, user_agent?: string, isp?: string, geoip_country_code?: string}> $rSessions
	 * @param list<string> $rLiveIPs
	 * @return list<array{ip: string, hours: float, last: int, sessions: int, user_agent: string, isp: string, country: string, live: bool, proposed: bool}>
	 */
	public static function proposal(array $rSessions, array $rLiveIPs, int $rNow): array {
		$rByIP = [];
		foreach ($rSessions as $rSession) {
			$rIP = (string) $rSession['user_ip'];
			if ($rIP === '') {
				continue;
			}
			$rRow = &$rByIP[$rIP];
			$rRow ??= ['ip' => $rIP, 'seconds' => 0, 'last' => 0, 'sessions' => 0, 'user_agent' => '', 'isp' => '', 'country' => '', 'live' => false];
			$rRow['seconds'] += max(0, (int) $rSession['date_end'] - (int) $rSession['date_start']);
			$rRow['sessions']++;
			if ((int) $rSession['date_end'] >= $rRow['last']) {
				$rRow['last'] = (int) $rSession['date_end'];
				$rRow['user_agent'] = (string) ($rSession['user_agent'] ?? '');
				$rRow['isp'] = (string) ($rSession['isp'] ?? '');
				$rRow['country'] = (string) ($rSession['geoip_country_code'] ?? '');
			}
			unset($rRow);
		}
		foreach ($rLiveIPs as $rIP) {
			$rByIP[$rIP] ??= ['ip' => $rIP, 'seconds' => 0, 'last' => $rNow, 'sessions' => 0, 'user_agent' => '', 'isp' => '', 'country' => '', 'live' => false];
			$rByIP[$rIP]['live'] = true;
			$rByIP[$rIP]['last'] = $rNow;
		}
		$rOut = [];
		foreach ($rByIP as $rRow) {
			$rHours = round($rRow['seconds'] / 3600, 1);
			unset($rRow['seconds']);
			$rOut[] = ['hours' => $rHours] + $rRow + ['proposed' => $rRow['live'] || $rHours >= 1.0];
		}
		usort($rOut, static fn (array $a, array $b): int => [$b['proposed'], $b['hours'], $b['last']] <=> [$a['proposed'], $a['hours'], $a['last']]);
		return $rOut;
	}

	/** The line's allowed IPs as stored (JSON list), trimmed, without empties or repeats. */
	public static function decodeIPs(?string $rJson): array {
		$rList = json_decode((string) $rJson, true);
		if (!is_array($rList)) {
			return [];
		}
		return array_values(array_unique(array_filter(array_map(static fn ($v): string => trim((string) $v), $rList), static fn (string $v): bool => $v !== '')));
	}

	/** True for an IPv4 or IPv6 address. */
	public static function validIP(string $rIP): bool {
		return filter_var($rIP, FILTER_VALIDATE_IP) !== false;
	}
}
