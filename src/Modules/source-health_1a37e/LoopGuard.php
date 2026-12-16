<?php

namespace XcVm\Module\SourceHealth;

use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Stream\ConnectionTracker;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * Loops: a source whose server pulls the same stream from this panel.
 *
 * A provider that restreams this panel (through a restreamer line) and is
 * also one of its sources sends a stream back to where it came from: when
 * the stream fails over to that source, it plays itself, a few seconds
 * repeating on both servers until someone complains. The guard resolves the
 * host of every live source (and every host a probe was redirected to) and
 * compares it with the IPs restreamer lines pull from:
 *
 *   loop   the source's server pulls THIS stream from the panel: never a backup;
 *   feeds  the source's server pulls other streams from the panel: a provider
 *          that restreams this one, a loop as soon as it pulls this stream too.
 *
 * Exact IPs only: a provider that pulls from one address and serves from
 * another of its servers is not seen. Nothing is changed here; auto-rank,
 * auto-probe, Find sources and the pages read the result.
 */
final class LoopGuard {
	use DatabaseAware;

	/** How far back restreamer pulls count. */
	public const WINDOW_SEC = 7 * 86400;
	/** How often the hosts are resolved again: a provider's dynamic DNS can move. */
	public const CHECK_EVERY_SEC = 900;
	/** Most hosts resolved in one run. */
	public const MAX_HOSTS = 300;
	public const SETTING_LAST = 'loopguard_last_run';

	/** Resolve and save, at most every CHECK_EVERY_SEC. @return int|null findings saved, null when not due */
	public static function run(int $rNow, ?callable $rResolve = null): ?int {
		$rLast = (int) self::db()->fetchValue('SELECT `value` FROM `source_health_settings` WHERE `name` = ?', self::SETTING_LAST);
		if ($rNow - $rLast < self::CHECK_EVERY_SEC) {
			return null;
		}
		self::db()->query('INSERT INTO `source_health_settings` (`name`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)', self::SETTING_LAST, (string) $rNow);
		$rPulls = self::pulls($rNow - self::WINDOW_SEC);
		$rFindings = $rPulls['ips'] === [] ? [] : self::find(self::sources($rNow - self::WINDOW_SEC), $rPulls, $rResolve ?? self::resolver());
		self::db()->query('DELETE FROM `source_health_loops`');
		foreach ($rFindings as $f) {
			self::db()->query(
				'INSERT INTO `source_health_loops` (`stream_id`, `source_hash`, `kind`, `host`, `ip`, `line_id`, `line_name`, `checked_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
				$f['stream_id'], $f['hash'], $f['kind'], mb_substr($f['host'], 0, 190), $f['ip'], $f['line_id'], mb_substr($f['line_name'], 0, 64), $rNow
			);
		}
		return count($rFindings);
	}

	/**
	 * Which source of which stream leads back here. PURE but for $rResolve.
	 *
	 * @param list<array{stream_id:int, source:string, hosts:list<string>}> $rSources every host a source was seen on (its own first)
	 * @param array{ips: array<string, array{line_id:int, line_name:string}>, streams: array<int, array<string, true>>} $rPulls
	 * @param callable(string): list<string> $rResolve host => IPs
	 * @return list<array{stream_id:int, hash:string, kind:string, host:string, ip:string, line_id:int, line_name:string}>
	 */
	public static function find(array $rSources, array $rPulls, callable $rResolve): array {
		$rCache = [];
		$rOut = [];
		foreach ($rSources as $s) {
			$rBest = null;
			foreach ($s['hosts'] as $rHost) {
				$rHost = strtolower(trim($rHost));
				if ($rHost === '') {
					continue;
				}
				if (!isset($rCache[$rHost])) {
					$rCache[$rHost] = count($rCache) < self::MAX_HOSTS ? (filter_var($rHost, FILTER_VALIDATE_IP) ? [$rHost] : $rResolve($rHost)) : [];
				}
				foreach ($rCache[$rHost] as $rIP) {
					if (!isset($rPulls['ips'][$rIP])) {
						continue;
					}
					$rKind = isset($rPulls['streams'][$s['stream_id']][$rIP]) ? 'loop' : 'feeds';
					if ($rBest === null || ($rKind === 'loop' && $rBest['kind'] === 'feeds')) {
						$rBest = ['stream_id' => $s['stream_id'], 'hash' => SourceProber::key($s['source']), 'kind' => $rKind, 'host' => $rHost, 'ip' => $rIP] + $rPulls['ips'][$rIP];
					}
				}
			}
			if ($rBest !== null) {
				$rOut[] = $rBest;
			}
		}
		return $rOut;
	}

	/**
	 * Where restreamer lines pulled from in the window, and which streams from
	 * each address: ended sessions and the ones open now.
	 *
	 * @return array{ips: array<string, array{line_id:int, line_name:string}>, streams: array<int, array<string, true>>}
	 */
	public static function pulls(int $rFrom): array {
		$rLines = [];
		foreach (self::db()->fetchAll('SELECT `id`, `username` FROM `lines` WHERE `is_restreamer` = 1') ?: [] as $r) {
			$rLines[(int) $r['id']] = (string) $r['username'];
		}
		$rOut = ['ips' => [], 'streams' => []];
		if ($rLines === []) {
			return $rOut;
		}
		$rRows = self::db()->fetchAll(
			'SELECT DISTINCT `user_id`, `stream_id`, `user_ip` FROM `lines_activity` WHERE `date_end` >= ? AND `user_id` IN (' . implode(',', array_keys($rLines)) . ')', $rFrom
		) ?: [];
		foreach (self::live() as $r) {
			if (isset($rLines[$r['user_id']])) {
				$rRows[] = $r;
			}
		}
		foreach ($rRows as $r) {
			$rIP = trim((string) $r['user_ip']);
			if ($rIP === '' || !isset($rLines[(int) $r['user_id']])) {
				continue;
			}
			$rOut['ips'][$rIP] ??= ['line_id' => (int) $r['user_id'], 'line_name' => $rLines[(int) $r['user_id']]];
			$rOut['streams'][(int) $r['stream_id']][$rIP] = true;
		}
		return $rOut;
	}

	/** @return list<array{user_id:int, stream_id:int, user_ip:string}> the connections open now */
	private static function live(): array {
		if (SettingsManager::get('redis_handler')) {
			[, $rData] = ConnectionTracker::getConnections() + [[], []];
			$rRows = array_values(array_filter((array) $rData, 'is_array'));
		} else {
			$rRows = self::db()->fetchAll('SELECT `user_id`, `stream_id`, `user_ip` FROM `lines_live` WHERE `user_id` > 0') ?: [];
		}
		return array_map(static fn (array $r): array => ['user_id' => (int) ($r['user_id'] ?? 0), 'stream_id' => (int) ($r['stream_id'] ?? 0), 'user_ip' => (string) ($r['user_ip'] ?? '')], $rRows);
	}

	/**
	 * Every source of every live stream, with its own host and the hosts the
	 * probes were redirected to.
	 *
	 * @return list<array{stream_id:int, source:string, hosts:list<string>}>
	 */
	private static function sources(int $rFrom): array {
		$rRedirects = [];
		foreach (self::db()->fetchAll('SELECT `stream_id`, `source_hash`, `host` FROM `source_health_hosts` WHERE `last_seen` >= ?', $rFrom) ?: [] as $r) {
			$rRedirects[(int) $r['stream_id']][(string) $r['source_hash']][] = (string) $r['host'];
		}
		$rOut = [];
		foreach (SourceHealthRepository::liveStreams() as $s) {
			foreach ($s['sources'] as $rSource) {
				$rHost = (string) parse_url($rSource, PHP_URL_HOST);
				if ($rHost === '') {
					continue;
				}
				$rOut[] = ['stream_id' => (int) $s['id'], 'source' => $rSource, 'hosts' => array_values(array_unique([$rHost, ...($rRedirects[(int) $s['id']][SourceProber::key($rSource)] ?? [])]))];
			}
		}
		return $rOut;
	}

	/**
	 * For Find sources: would a provider host lead back here, for this stream
	 * ('loop') or for others ('feeds')? Resolves each host once.
	 *
	 * @return callable(int, string): string
	 */
	public static function checker(int $rNow, ?callable $rResolve = null): callable {
		try {
			$rPulls = self::pulls($rNow - self::WINDOW_SEC);
		} catch (\Throwable $e) {
			error_log('source-health: loop check: ' . $e->getMessage());
			return static fn (int $rStreamID, string $rHost): string => '';   // Find sources still works, unchecked
		}
		$rResolve ??= self::resolver();
		$rCache = [];
		return static function (int $rStreamID, string $rHost) use ($rPulls, $rResolve, &$rCache): string {
			if ($rPulls['ips'] === [] || $rHost === '') {
				return '';
			}
			$rHost = strtolower($rHost);
			$rCache[$rHost] ??= filter_var($rHost, FILTER_VALIDATE_IP) ? [$rHost] : $rResolve($rHost);
			$rKind = '';
			foreach ($rCache[$rHost] as $rIP) {
				if (isset($rPulls['streams'][$rStreamID][$rIP])) {
					return 'loop';
				}
				if (isset($rPulls['ips'][$rIP])) {
					$rKind = 'feeds';
				}
			}
			return $rKind;
		};
	}

	private static function resolver(): callable {
		return static fn (string $rHost): array => gethostbynamel($rHost) ?: [];
	}

	/**
	 * What the guard found, by stream and source hash.
	 *
	 * @return array<int, array<string, array{kind:string, host:string, ip:string, line_id:int, line_name:string, checked_at:int}>>
	 */
	public static function all(): array {
		$rOut = [];
		foreach (self::db()->fetchAll('SELECT * FROM `source_health_loops`') ?: [] as $r) {
			$rOut[(int) $r['stream_id']][(string) $r['source_hash']] = [
				'kind' => (string) $r['kind'], 'host' => (string) $r['host'], 'ip' => (string) $r['ip'],
				'line_id' => (int) $r['line_id'], 'line_name' => (string) $r['line_name'], 'checked_at' => (int) $r['checked_at'],
			];
		}
		return $rOut;
	}

	/**
	 * The Source Audit state of one stream with its loops in it: a loop reads
	 * as status 'loop', so every rule that keeps dead or down sources back
	 * keeps it back too. PURE.
	 *
	 * @param array<string, array<string, mixed>> $rAudit
	 * @param array<string, array<string, mixed>> $rLoops this stream's findings
	 * @return array<string, array<string, mixed>>
	 */
	public static function mark(array $rAudit, array $rLoops): array {
		foreach ($rLoops as $rHash => $l) {
			if ($l['kind'] === 'loop') {
				$rAudit[$rHash] = ['status' => 'loop'] + ($rAudit[$rHash] ?? []);
			}
		}
		return $rAudit;
	}

	/** One line for a page: what was found, in words. */
	public static function describe(array $l): string {
		if (isset($l['golive'])) {
			return 'loop found by golive: the provider replays the same pictures' . ($l['golive'] !== '' ? ' (' . $l['golive'] . ')' : '') . '; open since ' . date('Y-m-d H:i', (int) $l['checked_at']);
		}
		return $l['kind'] === 'loop'
			? 'loop: ' . $l['host'] . ' (' . $l['ip'] . ') pulls this very stream from this panel, through restreamer line ' . $l['line_name']
			: 'its server ' . $l['host'] . ' (' . $l['ip'] . ') pulls other streams from this panel, through restreamer line ' . $l['line_name'] . ': a loop as soon as it pulls this one';
	}
}
