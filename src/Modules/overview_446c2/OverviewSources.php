<?php

namespace XcVm\Module\Overview;

use XcVm\Core\Cache\FileCache;
use XcVm\Core\Config\SettingsManager;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * How the sources of the live channels behaved in the last 24 hours, one row
 * per channel that had trouble, each with what to do about it.
 *
 * Read from the stream log: golive's switches (SOURCE_SWITCH, "source 1 ->
 * source 2 (why)") say which source failed and why, the panel's own failures
 * how often viewers saw the channel go off air. The log also gives how long
 * each source played, and that decides the advice: "never failed" means little
 * for a backup that golive leaves again after ten minutes.
 *
 * The log names a source by its place in the list, so what was logged before
 * the list changed says nothing about the present one. Nothing in the panel
 * tells when that was (an edit keeps the row's `updated`), so the lists seen
 * are remembered here, and a channel counts from when a new one was seen.
 */
final class OverviewSources {
	use DatabaseAware;

	private const WINDOW = 86400;

	/** A source that failed this often is weak; a channel off air this often is a red row. */
	public const WEAK = 3;
	/** Failures the first source would have had in the time a backup played, before the backup is called better. */
	public const PROVEN = 2.0;

	private const ACTIONS = ['SOURCE_SWITCH', 'STREAM_START', 'STREAM_RESTART', 'STREAM_STOP', 'STREAM_FAILED', 'STREAM_START_FAIL'];

	/** @return array{rows:list<array<string,mixed>>,quiet:int}|null null when the panel does not keep the stream log */
	public static function collect(int $rNow): ?array {
		if (!SettingsManager::get('save_restart_logs')) {
			return null;
		}
		$rRead = (new FileCache(CACHE_TMP_PATH))->remember('overview_sources', 50, static fn (): array => self::read($rNow));
		return is_array($rRead) ? $rRead : null;
	}

	/** @return array{rows:list<array<string,mixed>>,quiet:int} */
	private static function read(int $rNow): array {
		$rChannels = [];
		foreach (self::rows('SELECT `id`, `stream_display_name`, `stream_source` FROM `streams` WHERE `type` = 1 AND `direct_source` = 0') as $r) {
			$rSources = json_decode((string) $r['stream_source'], true);
			$rChannels[(int) $r['id']] = ['name' => (string) $r['stream_display_name'], 'sources' => array_values(array_map('strval', is_array($rSources) ? $rSources : [])), 'servers' => [], 'events' => []];
		}
		foreach (self::rows('SELECT `stream_id`, `server_id`, `pid`, `current_source` FROM `streams_servers`') as $r) {
			if (isset($rChannels[(int) $r['stream_id']])) {
				$rPlace = array_search((string) $r['current_source'], $rChannels[(int) $r['stream_id']]['sources'], true);
				$rChannels[(int) $r['stream_id']]['servers'][(int) $r['server_id']] = (int) $r['pid'] > 0 ? ($rPlace === false ? 0 : $rPlace + 1) : null;
			}
		}
		$rIn = implode(',', array_map(static fn (string $a): string => "'" . $a . "'", self::ACTIONS));
		foreach (self::rows('SELECT `stream_id`, `server_id`, `action`, `source`, `date` FROM `streams_logs` WHERE `date` >= ? AND `action` IN (' . $rIn . ') ORDER BY `date`, `id` LIMIT 100000', $rNow - self::WINDOW) as $r) {
			if (isset($rChannels[(int) $r['stream_id']])) {
				$rChannels[(int) $r['stream_id']]['events'][(int) $r['server_id']][] = ['action' => (string) $r['action'], 'line' => (string) $r['source'], 'at' => (int) $r['date']];
			}
		}
		return self::report($rChannels, self::changedAt($rChannels, $rNow), $rNow);
	}

	/** Rows as stored: the cleaned ones turn the log's "->" into "-&gt;". @return list<array<string, mixed>> */
	private static function rows(string $rQuery, mixed ...$rArgs): array {
		$db = self::db();
		$db->query($rQuery, ...$rArgs);
		return $db->get_raw_rows() ?: [];
	}

	/**
	 * When each channel's present source list was first seen, 0 for the lists
	 * found the first time this looked.
	 *
	 * @param array<int, array{sources:list<string>}> $rChannels
	 * @return array<int, int>
	 */
	private static function changedAt(array $rChannels, int $rNow): array {
		$rCache = new FileCache(CACHE_TMP_PATH);
		$rSeen = $rCache->get('overview_source_lists');
		[$rNext, $rOut] = self::remember(array_map(static fn (array $c): string => md5(json_encode($c['sources'])), $rChannels), is_array($rSeen) ? $rSeen : null, $rNow);
		if ($rNext !== $rSeen) {
			$rCache->set('overview_source_lists', $rNext);
		}
		return $rOut;
	}

	/**
	 * @param array<int, string> $rHashes the lists now
	 * @param array<int, array{0:string,1:int}>|null $rSeen what was remembered, null the first time
	 * @return array{0:array<int, array{0:string,1:int}>,1:array<int, int>} to remember, and since when each counts. Pure.
	 */
	public static function remember(array $rHashes, ?array $rSeen, int $rNow): array {
		$rNext = $rSince = [];
		foreach ($rHashes as $rId => $rHash) {
			$rOld = $rSeen[$rId] ?? null;
			$rSince[$rId] = match (true) {
				$rOld !== null && $rOld[0] === $rHash => (int) $rOld[1],
				$rSeen === null => 0,
				default => $rNow,
			};
			$rNext[$rId] = [$rHash, $rSince[$rId]];
		}
		return [$rNext, $rSince];
	}

	/**
	 * Pure: the rows, worst first, and how many golive channels ran without a failure.
	 *
	 * @param array<int, array{name:string,sources:list<string>,servers:array<int,?int>,events:array<int,list<array{action:string,line:string,at:int}>>}> $rChannels servers: the source playing there, 0 when not known, null when stopped
	 * @param array<int, int> $rSince
	 * @return array{rows:list<array<string,mixed>>,quiet:int}
	 */
	public static function report(array $rChannels, array $rSince, int $rNow): array {
		$rRows = [];
		$rQuiet = 0;
		foreach ($rChannels as $rId => $rChannel) {
			$rFrom = max($rNow - self::WINDOW, $rSince[$rId] ?? 0, self::shorterSince($rChannel['events'], count($rChannel['sources'])));
			$rSum = ['fails' => [], 'seconds' => [], 'off' => 0];
			foreach ($rChannel['servers'] + array_fill_keys(array_keys($rChannel['events']), null) as $rServer => $rPlaying) {
				$rEvents = array_values(array_filter($rChannel['events'][$rServer] ?? [], static fn (array $e): bool => $e['at'] >= $rFrom));
				$rOne = self::timeline($rEvents, $rPlaying, $rFrom, $rNow);
				$rSum['off'] += $rOne['off'];
				foreach ($rOne['seconds'] as $n => $s) {
					$rSum['seconds'][$n] = ($rSum['seconds'][$n] ?? 0) + $s;
				}
				foreach ($rOne['fails'] as $n => $rWhys) {
					foreach ($rWhys as $rWhy => $c) {
						$rSum['fails'][$n][$rWhy] = ($rSum['fails'][$n][$rWhy] ?? 0) + $c;
					}
				}
			}
			$rGolive = array_filter($rChannel['sources'], static fn (string $s): bool => preg_match('~^\s*golives?://~i', $s) === 1);
			// one failure of an ffmpeg channel is the restart list's business
			if ($rSum['fails'] === [] && $rSum['off'] < ($rGolive !== [] ? 1 : self::WEAK)) {
				$rQuiet += (int) ($rGolive !== [] && ($rSum['seconds'] !== [] || array_filter($rChannel['servers'], 'is_int') !== []));
				continue;
			}
			ksort($rSum['fails']);
			$rWhat = [];
			foreach ($rSum['fails'] as $n => $rWhys) {
				arsort($rWhys);
				$c = array_sum($rWhys);
				$rWhat[] = 'Source ' . $n . ' failed ' . self::times($c) . ' (' . implode(', ', array_map(static fn (string $w, int $k): string => count($rWhys) > 1 ? $w . ' ' . $k : $w, array_keys(array_slice($rWhys, 0, 3)), array_slice($rWhys, 0, 3))) . ')';
			}
			[$rLevel, $rAdvice] = self::advice($rChannel['sources'], $rSum);
			$rRows[] = [
				'id' => $rId, 'name' => $rChannel['name'] !== '' ? $rChannel['name'] : 'Channel ' . $rId,
				'level' => $rLevel, 'what' => $rWhat, 'off' => $rSum['off'], 'advice' => $rAdvice,
				'since' => $rFrom > $rNow - self::WINDOW ? $rFrom : 0,
				'failures' => $rSum['off'] * 10 + array_sum(array_map('array_sum', $rSum['fails'])),
			];
		}
		$rOrder = ['high' => 0, 'medium' => 1, 'ok' => 2];
		usort($rRows, static fn (array $a, array $b): int => [$rOrder[$a['level']], -$a['failures'], $a['name']] <=> [$rOrder[$b['level']], -$b['failures'], $b['name']]);
		return ['rows' => $rRows, 'quiet' => $rQuiet];
	}

	/**
	 * The moment after the last switch that names a source the list no longer
	 * has: what came before was another list. 0 when there is none. Pure.
	 *
	 * @param array<int, list<array{action:string,line:string,at:int}>> $rServers
	 */
	public static function shorterSince(array $rServers, int $rCount): int {
		$rAt = 0;
		foreach ($rServers as $rEvents) {
			foreach ($rEvents as $rEvent) {
				if ($rEvent['action'] === 'SOURCE_SWITCH' && preg_match('/^source (\d+) -> source (\d+) /', $rEvent['line'], $m) && max((int) $m[1], (int) $m[2]) > $rCount) {
					$rAt = max($rAt, $rEvent['at'] + 1);
				}
			}
		}
		return $rAt;
	}

	/**
	 * What the log of one channel on one server adds up to. Pure.
	 *
	 * @param list<array{action:string,line:string,at:int}> $rEvents oldest first
	 * @param int|null $rPlaying the source playing now, 0 not known, null stopped
	 * @return array{fails:array<int,array<string,int>>,seconds:array<int,int>,off:int}
	 */
	public static function timeline(array $rEvents, ?int $rPlaying, int $rFrom, int $rNow): array {
		$rFails = $rSeconds = [];
		$rOff = 0;
		$rSource = 0; // not known until the log or the panel names it
		$rAt = $rFrom;
		$rOn = $rEvents === [] ? $rPlaying !== null : $rEvents[0]['action'] !== 'STREAM_START';
		$rPlayed = static function (int $n, int $rUntil) use (&$rSeconds, &$rAt, &$rOn): void {
			if ($rOn && $n > 0 && $rUntil > $rAt) {
				$rSeconds[$n] = ($rSeconds[$n] ?? 0) + $rUntil - $rAt;
			}
			$rAt = $rUntil;
		};
		foreach ($rEvents as $rEvent) {
			if ($rEvent['action'] === 'SOURCE_SWITCH') {
				if (!preg_match('/^source (\d+) -> source (\d+) \((.*)\)$/s', $rEvent['line'], $m)) {
					continue;
				}
				$rPlayed((int) $m[1], $rEvent['at']);
				if (!str_starts_with($m[3], 'back to ')) {
					$rWhy = self::why($m[3]);
					$rFails[(int) $m[1]][$rWhy] = ($rFails[(int) $m[1]][$rWhy] ?? 0) + 1;
				}
				[$rSource, $rOn] = [(int) $m[2], true];
				continue;
			}
			$rPlayed($rSource, $rEvent['at']);
			$rSource = 0;
			$rOn = $rEvent['action'] !== 'STREAM_STOP';
			$rOff += (int) in_array($rEvent['action'], ['STREAM_FAILED', 'STREAM_START_FAIL'], true);
		}
		if ($rPlaying !== null) {
			$rPlayed($rSource > 0 ? $rSource : $rPlaying, $rNow);
		}
		ksort($rSeconds);
		return ['fails' => $rFails, 'seconds' => $rSeconds, 'off' => $rOff];
	}

	/** golive's reason in a word or two; never its own text, which may carry an address. */
	public static function why(string $rText): string {
		return match (true) {
			preg_match('/\bHTTP (\d{3})\b/', $rText, $m) === 1 => 'HTTP ' . $m[1],
			str_contains($rText, 'looping') => 'looping',
			str_contains($rText, 'no data') => 'no data',
			str_contains($rText, 'timeout') || str_contains($rText, 'deadline') => 'timeout',
			str_contains($rText, 'refused') || str_contains($rText, 'reset') || str_contains($rText, 'no such host') || str_contains($rText, 'unreachable') => 'no connection',
			default => 'lost',
		};
	}

	/**
	 * @param list<string> $rSources
	 * @param array{fails:array<int,array<string,int>>,seconds:array<int,int>,off:int} $rSum
	 * @return array{0:string,1:string} level (high, medium, ok) and what to do
	 */
	public static function advice(array $rSources, array $rSum): array {
		$rCount = count($rSources);
		$rFails = array_map('array_sum', $rSum['fails']);
		$rGolive = array_keys(array_filter($rSources, static fn (string $s): bool => preg_match('~^\s*golives?://~i', $s) === 1));
		$rLevel = $rSum['off'] >= self::WEAK ? 'high' : 'medium';

		if (($rFails[1] ?? 0) >= self::WEAK) {
			$rRate = $rFails[1] / max(60, $rSum['seconds'][1] ?? 0);
			$rBest = null;
			foreach ($rSum['seconds'] as $n => $rTime) {
				$rWould = $rRate * $rTime; // how often source 1 would have failed meanwhile
				$rHas = $rFails[$n] ?? 0;
				if ($n === 1 || $n > $rCount || $rHas >= self::WEAK || ($rHas > 0 && $rHas * 4 > $rWould)) {
					continue;
				}
				if ($rBest === null || $rTime > $rBest['time']) {
					$rBest = ['n' => $n, 'time' => $rTime, 'fails' => $rHas, 'proven' => $rWould - $rHas >= self::PROVEN];
				}
			}
			if ($rBest !== null) {
				$rPlayed = self::length($rBest['time']);
				return [$rLevel, match (true) {
					$rBest['fails'] > 0 => 'Put source ' . $rBest['n'] . ' first: it failed ' . self::times($rBest['fails']) . ' in ' . $rPlayed . '.',
					$rBest['proven'] => 'Put source ' . $rBest['n'] . ' first: it played ' . $rPlayed . ' without a failure.',
					default => 'Try source ' . $rBest['n'] . ' first: no failure yet, but it played only ' . $rPlayed . '.',
				}];
			}
			$rUntried = array_values(array_filter(range(1, max(1, $rCount)), static fn (int $n): bool => !isset($rFails[$n]) && !isset($rSum['seconds'][$n])));
			if ($rCount === 1) {
				return ['high', 'It has one source: add a backup.'];
			}
			return ['high', 'Find a new source' . ($rUntried !== [] ? '. Source ' . implode(', ', $rUntried) . (count($rUntried) === 1 ? ' was' : ' were') . ' never tried.' : ': every one of them fails.')];
		}
		if ($rSum['off'] >= self::WEAK) {
			$rTs = array_filter($rSources, static fn (string $s): bool => preg_match('~^\s*https?://~i', $s) === 1 && preg_match('~\.m3u8([?#]|$)~i', trim($s)) !== 1);
			return ['high', match (true) {
				$rCount < 2 => 'It has one source: add a backup.',
				$rGolive === [] && count($rTs) > 1 => 'Move its sources to golive://, which switches without going off air.',
				count($rGolive) === 1 => 'Only source ' . ($rGolive[0] + 1) . ' is golive://, so golive has nothing to switch to.',
				default => 'Check its sources: none of them kept it on air.',
			}];
		}
		$rWeak = array_keys(array_filter($rFails, static fn (int $c): bool => $c >= self::WEAK));
		if ($rWeak !== []) {
			return ['medium', 'Replace source ' . implode(' and ', $rWeak) . ': a weak backup.'];
		}
		return ['ok', $rSum['off'] === 0 ? 'Nothing to do: golive covered it.' : 'Nothing yet.'];
	}

	private static function times(int $n): string {
		return $n === 1 ? 'once' : $n . ' times';
	}

	private static function length(int $rSeconds): string {
		return $rSeconds < 5400 ? max(1, (int) round($rSeconds / 60)) . ' min' : round($rSeconds / 3600, $rSeconds < 36000 ? 1 : 0) . ' h';
	}
}
