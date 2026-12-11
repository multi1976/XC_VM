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
		foreach (['attempts' => [1, 100], 'minutes' => [0, 120], 'window_minutes' => [5, 1440], 'abandon_minutes' => [5, 1440], 'learn_hours' => [0, 168], 'expire_days' => [1, 365]] as $rKey => [$rMin, $rMax]) {
			if (isset($rStored[$rKey]) && is_numeric($rStored[$rKey])) {
				$rOut[$rKey] = max($rMin, min($rMax, (int) $rStored[$rKey]));
			}
		}
		if (isset($rStored['tools']) && trim((string) $rStored['tools']) !== '') {
			$rOut['tools'] = implode(', ', self::tools((string) $rStored['tools']));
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
