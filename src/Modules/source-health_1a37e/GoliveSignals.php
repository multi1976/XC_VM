<?php

namespace XcVm\Module\SourceHealth;

use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * What golive sees of its sources, which a short probe does not: the request
 * of 13 and 16 December 2026.
 *
 * On a golive channel the panel sees one long run: golive reconnects, switches
 * source, holds the picture through a gap, all inside one process. Source
 * Health then credits the source the panel started with for the whole time,
 * and a source that closes every few minutes, sends in bursts or replays the
 * same pictures keeps a score of 100. This reads golive's own records and
 * turns them into the events the calculator already knows:
 *
 *  - SOURCE_SWITCH "source N -> source M (why)" (stream log): the run of N
 *    ends and one of M starts; a failure of N unless golive went back to
 *    source 1 on purpose ("back to source 1, nobody watching"). Each such
 *    failure is an incident of its own: the panel's retries of one outage are
 *    merged, but golive does not retry, it leaves;
 *  - SOURCE_LOOP "source N: …" (stream log): a quality issue of N; a loop
 *    still open (table golive_loops) makes N count as off, like a loop found
 *    by LoopGuard;
 *  - "[golive]" lines of the stream's errors, set against the source golive
 *    was on at the time (the line's own time stamp): a failed reconnect (the
 *    provider closing the connection, HTTP 407 every few minutes) is a
 *    quality issue; "it sends in bursts" is one too, and from BURST_MIN of
 *    them in the window the source's score is held at BURST_CAP at most;
 *  - a held picture (0.12.0, the request of 17 December 2026) counts by how
 *    long the picture was missing: the wait before golive held it ("no data
 *    from the source for 8s") plus how long it held ("source back after N s
 *    of held picture"). Under HOLD_MINOR_SEC the player's buffer covers it
 *    and it is not counted (golive 0.8.0 held after 2 s and wrote hundreds of
 *    these a day for a source that worked); up to HOLD_OUTAGE_SEC it is a
 *    small issue, at most one an hour (the calculator's HOLD), so a source
 *    with many short holds does not fall below one that stays away for
 *    minutes; from HOLD_OUTAGE_SEC it is an outage, an incident like a drop.
 *
 * "source N" is the N-th source of the stream's list, as the panel lists it
 * now. Without golive (no table, no such lines) nothing changes.
 */
final class GoliveSignals {
	use DatabaseAware;

	/** Lines of a golive source that sends in bursts, in the window, from which its score is capped. */
	public const BURST_MIN = 3;
	public const BURST_CAP = 15;

	/** Events the calculator reads for a golive line of the errors. */
	public const ISSUE = 'GOLIVE_ISSUE';
	/** golive left the source: a failure that is always an incident of its own (golive switches at once; nothing to merge). */
	public const FAILED = 'GOLIVE_FAILED';
	public const BURST = 'GOLIVE_BURST';
	/** A held picture of HOLD_MINOR_SEC..HOLD_OUTAGE_SEC: a small issue, at most one an hour per source. */
	public const HOLD = 'GOLIVE_HOLD';
	/** A held picture from HOLD_OUTAGE_SEC: an incident; the run goes on (golive held it, the channel did not drop). */
	public const OUTAGE = 'GOLIVE_OUTAGE';

	/** Seconds without new pictures the player's buffer covers: not counted. */
	public const HOLD_MINOR_SEC = 10;
	/** Seconds without new pictures from which a hold counts as an outage. */
	public const HOLD_OUTAGE_SEC = 30;
	/** golive's wait before it holds, when the line saying so is missing (0.8.1 and later start at 8 s). */
	private const HOLD_WAIT_SEC = 8;

	/**
	 * The stream's events with golive's records turned into the calculator's. PURE.
	 *
	 * @param list<array{server_id:int|string, action:string, source:?string, date:int|string}> $rEvents in time order
	 * @param list<string> $rSources the stream's list, as the panel lists it now
	 * @param list<array{server_id:int|string, date:int|string, error:string}> $rErrors the stream's errors in the window
	 * @return list<array{server_id:int, action:string, source:string, date:int}>
	 */
	public static function translate(array $rEvents, array $rSources, array $rErrors = []): array {
		$rAt = static fn (string $rLabel): string => preg_match('/^source (\d+)$/', trim($rLabel), $m) === 1 ? trim((string) ($rSources[(int) $m[1] - 1] ?? '')) : '';
		$rOut = [];
		foreach ($rEvents as $e) {
			$rDate = (int) $e['date'];
			$rServer = (int) $e['server_id'];
			$rAction = (string) $e['action'];
			$rText = (string) ($e['source'] ?? '');
			if ($rAction === 'SOURCE_SWITCH' && preg_match('/^(source \d+) -> (source \d+) \((.*)\)$/', $rText, $m) === 1) {
				$rFrom = $rAt($m[1]);
				$rTo = $rAt($m[2]);
				if ($rFrom !== '' && !str_starts_with($m[3], 'back to ')) {
					$rOut[] = ['server_id' => $rServer, 'action' => self::FAILED, 'source' => $rFrom, 'date' => $rDate];
				}
				if ($rTo !== '') {
					$rOut[] = ['server_id' => $rServer, 'action' => 'STREAM_START', 'source' => $rTo, 'date' => $rDate];
				}
				continue;
			}
			if ($rAction === 'SOURCE_LOOP' && preg_match('/^(source \d+):/', $rText, $m) === 1) {
				$rOut[] = ['server_id' => $rServer, 'action' => 'AUDIO_LOSS', 'source' => $rAt($m[1]), 'date' => $rDate];   // a quality issue of that source
				continue;
			}
			$rOut[] = ['server_id' => $rServer, 'action' => $rAction, 'source' => $rText, 'date' => $rDate];
		}
		$rWait = [];   // per server: how long golive waited before the hold now going on
		foreach ($rErrors as $r) {
			$rLine = (string) $r['error'];
			$rServer = (int) $r['server_id'];
			$rDate = SourceHealthCalculator::lineTime($rLine, (int) $r['date']);
			if (str_contains($rLine, '[golive]') && preg_match('/no data from the source for ([\dms.]+): holding the last picture/', $rLine, $m) === 1) {
				$rWait[$rServer] = self::seconds($m[1]);
				continue;
			}
			if (str_contains($rLine, '[golive]') && preg_match('/source back after (\d+) s of held picture/', $rLine, $m) === 1) {
				$rGap = ($rWait[$rServer] ?? self::HOLD_WAIT_SEC) + (int) $m[1];
				unset($rWait[$rServer]);
				$rKind = str_contains($rLine, 'it sends in bursts') ? self::BURST : self::holdKind($rGap);
				if ($rKind !== null) {
					$rOut[] = ['server_id' => $rServer, 'action' => $rKind, 'source' => '', 'date' => $rDate, 'held' => $rGap];   // the source on air then
				}
				continue;
			}
			$rKind = self::kind($rLine);
			if ($rKind !== null) {
				$rOut[] = ['server_id' => $rServer, 'action' => $rKind, 'source' => '', 'date' => $rDate];
			}
		}
		usort($rOut, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);   // stable: a switch keeps its failure before its start
		return $rOut;
	}

	/** What a line of the errors says of golive's source, or null; a held picture is weighed by translate(). PURE. */
	public static function kind(string $rLine): ?string {
		if (!str_contains($rLine, '[golive]')) {
			return null;
		}
		return match (true) {
			str_contains($rLine, 'it sends in bursts')                                  => self::BURST,
			(bool) preg_match('/reconnect failed: source answered HTTP 4\d\d/', $rLine) => self::ISSUE,
			default                                                                     => null,
		};
	}

	/** What a hold of $rGap seconds without new pictures counts as, or null. PURE. */
	public static function holdKind(int $rGap): ?string {
		return match (true) {
			$rGap < self::HOLD_MINOR_SEC  => null,
			$rGap < self::HOLD_OUTAGE_SEC => self::HOLD,
			default                       => self::OUTAGE,
		};
	}

	/** Seconds of a Go duration as golive writes it ("8s", "2s", "1m30s"). PURE. */
	private static function seconds(string $rDuration): int {
		$rSec = 0.0;
		if (preg_match_all('/([\d.]+)(ms|m|s)/', $rDuration, $m, PREG_SET_ORDER) > 0) {
			foreach ($m as [, $n, $u]) {
				$rSec += (float) $n * ['ms' => 0.001, 's' => 1, 'm' => 60][$u];
			}
		}
		return (int) round($rSec);
	}

	/** The cap a source that sends in bursts gets, applied to computed rows. PURE. @param list<array<string, mixed>> $rRows */
	public static function cap(array $rRows): array {
		foreach ($rRows as &$r) {
			if ((int) ($r['bursts'] ?? 0) >= self::BURST_MIN && $r['score'] !== null && $r['score'] > self::BURST_CAP) {
				$r['score_before_cap'] = $r['score'];
				$r['score'] = self::BURST_CAP;
			}
		}
		unset($r);
		return $rRows;
	}

	/** @return list<array{server_id:int, date:int, error:string}> golive's lines of the stream since $rFrom */
	public static function errors(int $rStreamID, int $rFrom): array {
		try {
			return self::db()->fetchAll("SELECT `server_id`, `date`, `error` FROM `streams_errors` WHERE `stream_id` = ? AND `date` >= ? AND `error` LIKE '%[golive]%' ORDER BY `date`, `id` LIMIT 20000", $rStreamID, $rFrom) ?: [];
		} catch (\Throwable) {
			return [];
		}
	}

	/**
	 * The loops golive has open, by stream and source key, in the shape of
	 * LoopGuard::all() so every rule that keeps a loop back keeps these back.
	 *
	 * @return array<int, array<string, array{kind:string, host:string, ip:string, line_id:int, line_name:string, checked_at:int, golive:string}>>
	 */
	public static function openLoops(): array {
		try {
			$rRows = self::db()->fetchAll('SELECT l.`stream_id`, l.`since`, l.`source`, l.`msg`, s.`stream_source` FROM `golive_loops` l JOIN `streams` s ON s.`id` = l.`stream_id` WHERE l.`ended` = 0') ?: [];
		} catch (\Throwable) {
			return [];   // golive is not installed, or older than 0.7.1
		}
		$rOut = [];
		foreach ($rRows as $r) {
			$rSources = json_decode(SourceHealthRepository::raw((string) $r['stream_source']), true);
			if (!is_array($rSources) || preg_match('/^source (\d+)$/', (string) $r['source'], $m) !== 1 || !is_string($rSources[(int) $m[1] - 1] ?? null)) {
				continue;
			}
			$rOut[(int) $r['stream_id']][SourceProber::key($rSources[(int) $m[1] - 1])] = [
				'kind' => 'loop', 'host' => (string) parse_url(SourceProber::normalize($rSources[(int) $m[1] - 1]), PHP_URL_HOST), 'ip' => '', 'line_id' => 0, 'line_name' => '',
				'checked_at' => (int) $r['since'], 'golive' => (string) $r['msg'],
			];
		}
		return $rOut;
	}

	/** LoopGuard's loops and golive's open ones together. @return array<int, array<string, array<string, mixed>>> */
	public static function loops(): array {
		$rAll = LoopGuard::all();
		foreach (self::openLoops() as $rStreamID => $rList) {
			$rAll[$rStreamID] = $rList + ($rAll[$rStreamID] ?? []);
		}
		return $rAll;
	}
}
