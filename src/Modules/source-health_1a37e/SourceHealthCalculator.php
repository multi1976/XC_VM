<?php

namespace XcVm\Module\SourceHealth;

/**
 * Turns a stream's event log (`streams_logs`) into per-source health figures.
 *
 * PURE: no database, no clock, no globals — the repository hands it the rows and
 * the time, so every rule here is unit-testable.
 *
 * How the log is read, per server (each server runs its own copy of a stream, so
 * its events are a sequence of their own):
 *
 *   STREAM_START / STREAM_RESTART (S)  S became the running source. If another run
 *                                      was still open and nothing said why it ended
 *                                      (a daemon or server restart starts a new
 *                                      supervision with STREAM_START), that run just
 *                                      ends: it is not charged to its source.
 *   STREAM_FAILED (S)                  the open run ended in a failure (both the
 *                                      fanout daemon and the legacy monitor log it
 *                                      whenever the encoder dies on its own).
 *   STREAM_START_FAIL (S)              an attempt on S did not come up.
 *   PRIORITY_SWITCH / FORCE_SOURCE     a planned move away from the running source
 *   AUTO_RESTART                       (counted as "switched away", not a failure).
 *   AUDIO_LOSS / FPS_DROP_THRESHOLD /  a quality problem on the running source.
 *   FFMPEG_ERROR
 *   STREAM_STOP                        the operator stopped it: the run ends cleanly.
 *
 * Only events inside the window [from, now] are counted. The repository may pass
 * the last event BEFORE the window too (a run that was already going when the
 * window opened): its time on air is counted from `from`, its start is not.
 */
final class SourceHealthCalculator {
	/** Actions that open a run. */
	private const OPEN = ['STREAM_START', 'STREAM_RESTART'];
	/** Actions that move the stream off its running source on purpose. */
	private const PLANNED = ['PRIORITY_SWITCH', 'FORCE_SOURCE', 'AUTO_RESTART'];
	/** Actions that are a quality problem of the source that is running. */
	private const QUALITY = ['AUDIO_LOSS', 'FPS_DROP_THRESHOLD', 'FFMPEG_ERROR', GoliveSignals::ISSUE];

	/**
	 * @param list<string> $rSources the stream's sources, in the operator's order.
	 * @param list<array{server_id:int|string, action:string, source:?string, date:int|string}> $rEvents
	 *        sorted oldest first; may start with events from before $rFrom.
	 * @param int $rFrom window start (unix time).
	 * @param int $rNow  window end (unix time).
	 * @param array<int, string> $rRunning server id => source its encoder runs right now.
	 * @param array<string, array<string, mixed>> $rProbes md5(source) => probe results in the
	 *        window (ok, total, open_ms, last_at, last_ok, last_error): an independent test of
	 *        every source, on air or not, so backups the stream rarely uses are measured too.
	 * @return list<array<string, mixed>> one row per source, in the operator's order.
	 */
	public static function compute(array $rSources, array $rEvents, int $rFrom, int $rNow, array $rRunning = [], array $rProbes = []): array {
		$rStats = [];
		foreach (array_values($rSources) as $i => $rSource) {
			$rKey = trim((string) $rSource);
			if ($rKey === '' || isset($rStats[$rKey])) {
				continue; // blank or duplicate line in the source list
			}
			$rStats[$rKey] = self::blank($i, $rKey);
		}

		/** @var array<int, array{src:string, since:int}|null> $rOpen */
		$rOpen = [];
		/** @var array<int, int> $rLast last event time per server */
		$rLast = [];
		/** @var array<int, list<array{0:string, 1:int, 2:int, 3:bool, 4:bool}>> $rRuns per server: [source, since, end, ended by a failure, still live] */
		$rRuns = [];

		foreach ($rEvents as $rEvent) {
			$rServer = (int) $rEvent['server_id'];
			$rTime = (int) $rEvent['date'];
			$rAction = (string) $rEvent['action'];
			$rSrc = trim((string) ($rEvent['source'] ?? ''));
			$rInWindow = $rTime >= $rFrom;
			$rLast[$rServer] = max($rLast[$rServer] ?? 0, $rTime);
			$rRun = $rOpen[$rServer] ?? null;

			if (in_array($rAction, self::OPEN, true)) {
				if ($rRun !== null) {
					self::close($rStats, $rRun, $rTime, $rFrom, false);
					$rRuns[$rServer][] = [$rRun['src'], $rRun['since'], $rTime, false, false];
				}
				$rOpen[$rServer] = ['src' => $rSrc, 'since' => $rTime];
				if ($rInWindow && isset($rStats[$rSrc])) {
					$rStats[$rSrc]['starts']++;
					$rStats[$rSrc]['last_active'] = max($rStats[$rSrc]['last_active'], $rTime);
				}
				continue;
			}
			if (!$rInWindow && in_array($rAction, [GoliveSignals::ISSUE, GoliveSignals::BURST, GoliveSignals::HOLD, GoliveSignals::OUTAGE], true)) {
				continue; // a golive line stamped just before the window says nothing of which run was open
			}
			if (!$rInWindow) {
				// Only a run-opening event matters from before the window: it seeds the
				// run that was on air when the window opened. Anything else there
				// means no run was open.
				$rOpen[$rServer] = null;
				continue;
			}

			switch (true) {
				case $rAction === 'STREAM_FAILED' || $rAction === GoliveSignals::FAILED:
					$rFailed = $rSrc !== '' ? $rSrc : ($rRun['src'] ?? '');
					if ($rRun !== null) {
						self::close($rStats, $rRun, $rTime, $rFrom, false);
						$rRuns[$rServer][] = [$rRun['src'], $rRun['since'], $rTime, $rRun['src'] === $rFailed, false];
						// How long a run lasted before it dropped — only runs seen whole
						// (started inside the window), so a cut-off one does not read short.
						if ($rRun['src'] === $rFailed && $rRun['since'] >= $rFrom && isset($rStats[$rFailed])) {
							$rStats[$rFailed]['run_lengths'][] = $rTime - $rRun['since'];
						}
					}
					if (isset($rStats[$rFailed])) {
						$rStats[$rFailed]['failures']++;
						// A failure soon after the last one (on any server) is the same
						// outage still going on — the panel retrying a source that keeps
						// dropping — not a new one.
						if ($rAction === GoliveSignals::FAILED || $rStats[$rFailed]['last_drop'] === 0 || $rTime - $rStats[$rFailed]['last_drop'] > self::INCIDENT_GAP_SEC) {
							$rStats[$rFailed]['incidents']++;
							$rStats[$rFailed]['incident_times'][] = $rTime;
						}
						$rStats[$rFailed]['last_drop'] = $rTime;
						$rStats[$rFailed]['last_failure'] = max($rStats[$rFailed]['last_failure'], $rTime);
					}
					$rOpen[$rServer] = null;
					break;

				case $rAction === 'STREAM_START_FAIL':
					$rRuns[$rServer][] = [$rSrc, $rTime, $rTime, true, false]; // an attempt that never ran
					if (isset($rStats[$rSrc])) {
						$rStats[$rSrc]['start_fails']++;
						$rStats[$rSrc]['start_fail_times'][] = $rTime;
						$rStats[$rSrc]['last_failure'] = max($rStats[$rSrc]['last_failure'], $rTime);
					}
					break;

				case in_array($rAction, self::PLANNED, true):
					if ($rRun !== null && $rAction !== 'AUTO_RESTART' && isset($rStats[$rRun['src']])) {
						$rStats[$rRun['src']]['switched_away']++;
					}
					break;

				case in_array($rAction, self::QUALITY, true):
					$rBad = $rSrc !== '' ? $rSrc : ($rRun['src'] ?? '');
					if (isset($rStats[$rBad])) {
						$rStats[$rBad]['quality_issues']++;
					}
					break;

				case $rAction === GoliveSignals::BURST:   // golive: the source on air sends in bursts
					$rBad = $rSrc !== '' ? $rSrc : ($rRun['src'] ?? '');
					if (isset($rStats[$rBad])) {
						$rStats[$rBad]['quality_issues']++;
						$rStats[$rBad]['bursts']++;
					}
					break;

				case $rAction === GoliveSignals::HOLD:     // golive held the picture 10–30 s: a small issue, one an hour at most
				case $rAction === GoliveSignals::OUTAGE:   // 30 s or more without new pictures: an outage, though the run goes on
					$rBad = $rSrc !== '' ? $rSrc : ($rRun['src'] ?? '');
					if (!isset($rStats[$rBad])) {
						break;
					}
					$rStats[$rBad]['holds']++;
					$rStats[$rBad]['held_sec'] += (int) ($rEvent['held'] ?? 0);
					if ($rAction === GoliveSignals::OUTAGE) {
						$rStats[$rBad]['incidents']++;
						$rStats[$rBad]['incident_times'][] = $rTime;
						$rStats[$rBad]['last_failure'] = max($rStats[$rBad]['last_failure'], $rTime);
					} elseif (!isset($rStats[$rBad]['hold_hours'][intdiv($rTime, 3600)])) {
						$rStats[$rBad]['hold_hours'][intdiv($rTime, 3600)] = true;
						$rStats[$rBad]['quality_issues']++;
					}
					break;

				case $rAction === 'STREAM_STOP':
					if ($rRun !== null) {
						self::close($rStats, $rRun, $rTime, $rFrom, false);
						$rRuns[$rServer][] = [$rRun['src'], $rRun['since'], $rTime, false, false];
					}
					$rOpen[$rServer] = null;
					break;
			}
		}

		// Runs still open at the end: on air until now when that server really runs
		// that source now; otherwise the log lost its end, and the last event seen on
		// that server is the most that can honestly be claimed.
		foreach ($rOpen as $rServer => $rRun) {
			if ($rRun === null) {
				continue;
			}
			$rUntil = (($rRunning[$rServer] ?? null) === $rRun['src']) ? $rNow : ($rLast[$rServer] ?? $rRun['since']);
			self::close($rStats, $rRun, $rUntil, $rFrom, false);
			$rRuns[$rServer][] = [$rRun['src'], $rRun['since'], $rUntil, false, $rUntil === $rNow];
			if ($rUntil === $rNow && isset($rStats[$rRun['src']])) {
				$rStats[$rRun['src']]['running'] = true;
				$rStats[$rRun['src']]['last_active'] = $rNow;
			}
		}

		foreach ($rRuns as $rLine) {
			self::recoveries($rStats, $rLine, $rFrom);
		}

		$rWindow = max(1, $rNow - $rFrom);
		foreach ($rStats as $rKey => &$rRow) {
			$rRow['uptime_sec'] = min($rRow['uptime_sec'], $rWindow * max(1, count($rLast)));
			$rProbe = $rProbes[SourceProber::key((string) $rKey)] ?? null;
			$rRow['probe_ok'] = (int) ($rProbe['ok'] ?? 0);
			$rRow['probe_total'] = (int) ($rProbe['total'] ?? 0);
			$rRow['probe'] = $rProbe;
			[$rRow['score'], $rRow['confidence']] = self::score($rRow);
		}
		unset($rRow);

		return GoliveSignals::cap(array_values($rStats));
	}

	/** Failures closer together than this (on any server) are one incident. */
	public const INCIDENT_GAP_SEC = 900;
	/** Prior for the time between failures: one failure in this many hours. */
	public const MTBF_PRIOR_HOURS = 6.0;
	/** Time between failures at which stability reaches 1 − 1/e ≈ 0.63. */
	public const STABILITY_SCALE_HOURS = 6.0;

	/**
	 * Score 0–100 for one source, or null when nothing is known about it: the
	 * chance it comes up times the chance it stays up, cut by quality problems.
	 *
	 *   start     (starts + probes ok + 1)             one assumed success, so one
	 *             / (attempts + probes + 1)            missed start is not "0%"; a
	 *                                                  probe is a start attempt too
	 *   stability 1 − e^(−MTBF / 6h), where            MTBF 6 h ≈ 0.63, 24 h ≈ 0.98;
	 *             MTBF = (hours + 6) / (incidents + 1) the prior keeps a few clean
	 *                                                  minutes from reading as bad;
	 *                                                  incidents, not raw failures: a
	 *                                                  burst of 100 retries during one
	 *                                                  outage is one outage
	 *   quality   1 / (1 + issues / (hours + 1))
	 *
	 * Multiplied, not averaged: a source that starts every time but drops every
	 * few minutes is not half good.
	 *
	 * @param array<string, mixed> $rRow
	 * @return array{0: ?int, 1: string} [score, confidence: none|low|medium|high]
	 */
	public static function score(array $rRow): array {
		$rAttempts = (int) $rRow['starts'] + (int) $rRow['start_fails'] + (int) ($rRow['probe_total'] ?? 0);
		$rHours = ((int) $rRow['uptime_sec']) / 3600;
		if ($rAttempts === 0 && $rHours <= 0) {
			return [null, 'none'];
		}
		$rStart = ((int) $rRow['starts'] + (int) ($rRow['probe_ok'] ?? 0) + 1) / ($rAttempts + 1);
		$rMtbf = ($rHours + self::MTBF_PRIOR_HOURS) / ((int) ($rRow['incidents'] ?? $rRow['failures']) + 1);
		$rStability = 1 - exp(-$rMtbf / self::STABILITY_SCALE_HOURS);
		$rQuality = 1 / (1 + ((int) $rRow['quality_issues']) / ($rHours + 1));
		$rScore = (int) round(100 * $rStart * $rStability * $rQuality);

		if ($rHours >= 24 || $rAttempts >= 10) {
			$rConfidence = 'high';
		} elseif ($rHours >= 1 || $rAttempts >= 3) {
			$rConfidence = 'medium';
		} else {
			$rConfidence = 'low';
		}
		return [max(0, min(100, $rScore)), $rConfidence];
	}

	/**
	 * What the suggested order goes by: the score, discounted by how little it
	 * rests on. A score is partly assumption (the priors); a source tried a few
	 * times, or never on air for an hour, must not overtake one measured for
	 * days just because nothing bad has been seen of it yet.
	 *
	 * @param array<string, mixed> $rRow
	 */
	public static function rankValue(array $rRow): float {
		if ($rRow['score'] === null) {
			return -1.0;
		}
		$rWeight = ['high' => 1.0, 'medium' => 0.85, 'low' => 0.6][$rRow['confidence']] ?? 0.6;
		if ((int) $rRow['uptime_sec'] < 3600) {
			$rWeight *= 0.7; // how long it stays up is not measured yet: the prior stands in
		}
		return $rRow['score'] * $rWeight;
	}

	/**
	 * Source indexes best first by rankValue(), unknown last, ties keep the
	 * operator's order. A suggestion only — nothing here changes how streams run.
	 *
	 * @param list<array<string, mixed>> $rRows output of compute()
	 * @return list<int>
	 */
	public static function suggestedOrder(array $rRows): array {
		usort($rRows, static function (array $a, array $b): int {
			$rA = self::rankValue($a);
			$rB = self::rankValue($b);
			return abs($rA - $rB) < 0.001 ? $a['index'] <=> $b['index'] : $rB <=> $rA;
		});
		return array_map(static fn (array $r): int => (int) $r['index'], $rRows);
	}

	/** A run at least this long counts as the source holding again (seconds). */
	public const HOLD_SEC = 120;
	/** A run shorter than this did not hold: it dropped as soon as it started (seconds). */
	public const SHORT_RUN_SEC = 60;

	/**
	 * After a source that was holding drops: how long until it holds again
	 * (a run of HOLD_SEC or more), and how many attempts that took; or that
	 * the stream settled on another source instead (moved_away). This is the
	 * number a failover policy needs: how long to keep away from a source
	 * that has just dropped before trying it again.
	 *
	 * @param list<array{0:string, 1:int, 2:int, 3:bool, 4:bool}> $rLine one server's runs, oldest first
	 */
	private static function recoveries(array &$rStats, array $rLine, int $rFrom): void {
		usort($rLine, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
		$rOutage = null; // [source, dropped at, attempts]
		// moved: [seconds the source was given before the stream settled elsewhere, attempts on it]
		foreach ($rLine as [$rSrc, $rSince, $rEnd, $rFailed, $rLive]) {
			$rHeld = $rEnd - $rSince >= self::HOLD_SEC;
			if ($rOutage !== null) {
				if ($rHeld && $rSrc === $rOutage[0]) {
					$rStats[$rSrc]['recoveries'][] = [$rSince - $rOutage[1], $rOutage[2] + 1];
					$rOutage = null;
				} elseif ($rHeld) {
					$rStats[$rOutage[0]]['moved_away']++;
					$rStats[$rOutage[0]]['moved'][] = [max(0, $rSince - $rOutage[1]), $rOutage[2]];
					$rOutage = null;
				} elseif ($rSrc === $rOutage[0]) {
					$rOutage[2]++;
				}
			}
			if ($rFailed && !$rLive && $rHeld && $rSince >= $rFrom && isset($rStats[$rSrc])) {
				$rOutage = [$rSrc, $rEnd, 0];
			}
		}
	}

	/**
	 * Also used for the drops that ended on another source: [seconds given, attempts].
	 *
	 * @param list<array{0:int, 1:int}> $rRecoveries [seconds until it held again, attempts]
	 * @return array{count:int, median:int, p75:int, max:int, attempts:int}|null
	 */
	public static function recoveryStats(array $rRecoveries): ?array {
		if ($rRecoveries === []) {
			return null;
		}
		$rSec = array_column($rRecoveries, 0);
		$rTries = array_column($rRecoveries, 1);
		sort($rSec);
		sort($rTries);
		$n = count($rSec);
		$rAt = static fn (array $a, float $q): int => (int) $a[(int) min($n - 1, max(0, round($q * ($n - 1))))];
		return ['count' => $n, 'median' => $rAt($rSec, 0.5), 'p75' => $rAt($rSec, 0.75), 'max' => $rSec[$n - 1], 'attempts' => $rAt($rTries, 0.5)];
	}

	/** Buckets for run lengths: upper bound in seconds => label. */
	public const RUN_BUCKETS = [60 => '<1m', 300 => '1–5m', 1800 => '5–30m', 3600 => '30m–1h', 7200 => '1–2h', 14400 => '2–4h', PHP_INT_MAX => '>4h'];

	/**
	 * How long runs last before they drop. Runs that end at nearly the same
	 * length every time are not chance failures: a provider ending sessions on a
	 * timer (an auth token that expires, a per-session cap) looks like this,
	 * and the cure is a quick reconnect to the same source, not a switch.
	 *
	 * @param list<int> $rLengths seconds
	 * The figures (median, middle half, steady) are taken from the runs that
	 * held a minute or more: the ones that drop at once (`short`) are a source
	 * failing to come back, which recoveryStats() measures, and left in they
	 * would hide how long the source lasts once it is up.
	 *
	 * @return array{count:int, short:int, held:int, min:int, median:int, max:int, p25:int, p75:int, buckets:array<string,int>, steady:bool}|null
	 */
	public static function runLengths(array $rLengths): ?array {
		if ($rLengths === []) {
			return null;
		}
		sort($rLengths);
		$rAll = count($rLengths);
		$rHeld = array_values(array_filter($rLengths, static fn (int $l): bool => $l >= self::SHORT_RUN_SEC));
		$rBase = $rHeld !== [] ? $rHeld : $rLengths;
		$n = count($rBase);
		$rAt = static fn (float $q): int => $rBase[(int) min($n - 1, max(0, round($q * ($n - 1))))];
		$rBuckets = array_fill_keys(array_values(self::RUN_BUCKETS), 0);
		foreach ($rLengths as $rLength) {
			foreach (self::RUN_BUCKETS as $rUpper => $rLabel) {
				if ($rLength < $rUpper) {
					$rBuckets[$rLabel]++;
					break;
				}
			}
		}
		$rMedian = $rAt(0.5);
		// Steady: at least 5 runs, the middle half within ±10% of the median, and
		// at least 30 min long. Shorter runs that repeat are a source dropping
		// over and over through one bad spell (an incident), not a timer.
		$rSteady = count($rHeld) >= 5 && $rMedian >= 2 * self::INCIDENT_GAP_SEC && ($rAt(0.75) - $rAt(0.25)) <= 0.2 * $rMedian;
		return ['count' => $rAll, 'short' => $rAll - count($rHeld), 'held' => count($rHeld), 'min' => $rLengths[0], 'median' => $rMedian, 'max' => $rLengths[$rAll - 1], 'p25' => $rAt(0.25), 'p75' => $rAt(0.75), 'buckets' => $rBuckets, 'steady' => $rSteady];
	}

	/**
	 * Put the encoder's error lines (`streams_errors`) with the source they are
	 * about. The table has no source column, and its `date` is when the errors
	 * cron copied the line, not when it was written — every line of a cron run
	 * shares one time — so time alone cannot place a line while the panel walks
	 * a source list in seconds. In order:
	 *
	 *   1. By name: the line mentions a source's host ("lookup host.example: no
	 *      such host", "Input #0, mpegts, from 'http://host…'"). Several sources
	 *      on the same host are told apart by the channel id in the path.
	 *   2. By time, for lines that name no host: the line's own time stamp
	 *      ("2026/11/10 19:36:01 [remux] …", corrected for a time-zone offset
	 *      against the copy time), else the copy time; then the next event on
	 *      the same server within $rSlack/2 s (an error line comes just before
	 *      the STREAM_FAILED or STREAM_START_FAIL it explains), else the run on
	 *      air (the last event if it started a run, or any within $rSlack s).
	 *
	 * Launches are counted from the remuxer's input line ("Input #0, … from
	 * '<url>'"), which names the source, rather than from its banner.
	 *
	 * @param list<string> $rSources
	 * @param list<array{server_id:int|string, action:string, source:?string, date:int|string}> $rEvents
	 * @param list<array{server_id:int|string, date:int|string, error:string}> $rErrors
	 * @param array<string, list<string>> $rRedirects md5(source) => hosts a probe saw it redirect to;
	 *        a host two sources share, or that is another source's own host, is ambiguous and ignored
	 * @return array{by_source: array<int, list<array{0:string, 1:int, 2:int, 3:bool}>>, launches: array<int, int>, unattributed: int, by_name: int, by_time: int}
	 *         source index => [message, count, last time, every one placed by host], most frequent first (top 5)
	 */
	public static function errorsBySource(array $rSources, array $rEvents, array $rErrors, int $rSlack = 120, array $rRedirects = []): array {
		$rIndex = [];
		$rHosts = [];
		foreach (array_values($rSources) as $i => $rSource) {
			$rSource = trim((string) $rSource);
			$rIndex[$rSource] ??= $i;
			$rHost = strtolower((string) parse_url($rSource, PHP_URL_HOST));
			if ($rHost !== '') {
				$rHosts[$rHost][$i] = basename((string) parse_url($rSource, PHP_URL_PATH));
			}
		}
		$rVia = [];
		foreach (array_values($rSources) as $i => $rSource) {
			foreach ($rRedirects[SourceProber::key((string) $rSource)] ?? [] as $rHost) {
				$rHost = strtolower(trim((string) $rHost));
				if ($rHost !== '' && !isset($rHosts[$rHost])) {
					$rVia[$rHost][$i] = '';
				}
			}
		}
		foreach ($rVia as $rHost => $rOnHost) {
			if (count($rOnHost) === 1) {
				$rHosts[$rHost] = $rOnHost; // a token URL carries no channel id: only an unshared host can name a source
			}
		}
		$rTimeline = [];
		foreach ($rEvents as $rEvent) {
			$rSrc = trim((string) ($rEvent['source'] ?? ''));
			if (isset($rIndex[$rSrc])) {
				$rTimeline[(int) $rEvent['server_id']][] = [(int) $rEvent['date'], $rIndex[$rSrc], in_array($rEvent['action'], self::OPEN, true)];
			}
		}

		$rCounts = [];
		$rLaunches = [];
		$rUnattributed = $rByName = $rByTime = 0;
		foreach ($rErrors as $rError) {
			$rText = str_replace(['&lt;', '&gt;'], ['<', '>'], (string) $rError['error']);
			$rKind = self::errorKind($rText);
			$t = self::lineTime($rText, (int) $rError['date']);

			$rMatch = self::byName($rText, $rHosts);
			$rNamed = $rMatch !== null;
			if ($rMatch === null && preg_match('~^(Input #?\d+, )~', self::stripLogPrefix($rText))) {
				continue; // an input line for a source not (or no longer) in the list
			}
			if ($rMatch !== null) {
				$rByName++;
			} elseif ($rKind === 'error') {
				$rMatch = self::byTime($rTimeline[(int) $rError['server_id']] ?? [], $t, $rSlack);
				$rMatch === null ? $rUnattributed++ : $rByTime++;
			}
			if ($rMatch === null) {
				continue;
			}
			if ($rKind !== 'error') {
				if (preg_match('~^Input #?\d+, ~', self::stripLogPrefix($rText))) {
					$rLaunches[$rMatch] = ($rLaunches[$rMatch] ?? 0) + 1;
				}
				continue;
			}
			$rMessage = self::normalizeError($rText);
			$rCounts[$rMatch][$rMessage][0] = ($rCounts[$rMatch][$rMessage][0] ?? 0) + 1;
			$rCounts[$rMatch][$rMessage][1] = max($rCounts[$rMatch][$rMessage][1] ?? 0, $t);
			$rCounts[$rMatch][$rMessage][2] = ($rCounts[$rMatch][$rMessage][2] ?? 0) + ($rNamed ? 1 : 0);
		}
		$rOut = [];
		foreach ($rCounts as $i => $rMessages) {
			uasort($rMessages, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
			foreach (array_slice($rMessages, 0, 5, true) as $rMessage => [$rN, $rLast, $rNamedN]) {
				$rOut[$i][] = [(string) $rMessage, $rN, $rLast, $rNamedN === $rN];
			}
		}
		return ['by_source' => $rOut, 'launches' => $rLaunches, 'unattributed' => $rUnattributed, 'by_name' => $rByName, 'by_time' => $rByTime];
	}

	/**
	 * The source a line names by host, or null. Several sources on the host:
	 * the one whose channel id (last path segment) the line also carries.
	 *
	 * @param array<string, array<int, string>> $rHosts host => [source index => last path segment]
	 */
	private static function byName(string $rText, array $rHosts): ?int {
		$rLower = strtolower($rText);
		foreach ($rHosts as $rHost => $rOnHost) {
			if (!str_contains($rLower, $rHost)) {
				continue;
			}
			if (count($rOnHost) === 1) {
				return (int) array_key_first($rOnHost);
			}
			foreach ($rOnHost as $i => $rSegment) {
				if ($rSegment !== '' && str_contains($rText, '/' . $rSegment)) {
					return (int) $i;
				}
			}
			return null; // same host, cannot tell which: leave it to time
		}
		return null;
	}

	/** @param list<array{0:int, 1:int, 2:bool}> $rLine */
	private static function byTime(array $rLine, int $t, int $rSlack): ?int {
		$rBefore = $rAfter = null;
		foreach ($rLine as $rEvent) {
			if ($rEvent[0] < $t) {
				$rBefore = $rEvent;
			} else {
				$rAfter = $rEvent;
				break;
			}
		}
		if ($rAfter !== null && $rAfter[0] - $t <= intdiv($rSlack, 2)) {
			return $rAfter[1];
		}
		if ($rBefore !== null && ($rBefore[2] || $t - $rBefore[0] <= $rSlack)) {
			return $rBefore[1];
		}
		return null;
	}

	/**
	 * When a line was written: its own "Y/m/d H:i:s" stamp when it has one,
	 * else when the cron copied it. A stamp hours off the copy time is the
	 * writer's time zone differing from PHP's: the offset (a multiple of 15
	 * minutes) is taken out.
	 */
	public static function lineTime(string $rText, int $rCopied): int {
		if (!preg_match('~^\s*(\d{4}/\d{2}/\d{2} \d{2}:\d{2}:\d{2})~', $rText, $m)) {
			return $rCopied;
		}
		$rStamp = strtotime(str_replace('/', '-', $m[1]));
		if ($rStamp === false) {
			return $rCopied;
		}
		$rDiff = $rCopied - $rStamp;
		if ($rDiff < -120 || $rDiff > 1800) {
			$rStamp += (int) (round($rDiff / 900) * 900);
		}
		return $rStamp;
	}

	/**
	 * What an error-log line is. The log holds more than errors: every launch
	 * writes a banner (the fanout remuxer's "native remuxer, pid N", ffmpeg's
	 * version) and a description of the input and output ("Input #0, mpegts,
	 * from …", "Program 1", "Stream #0:0: Video: h264", "Output #0, hls, to …").
	 *
	 * @return string launch | info | error
	 */
	public static function errorKind(string $rLine): string {
		$rText = self::stripLogPrefix(str_replace(['&lt;', '&gt;'], ['<', '>'], $rLine));
		if (preg_match('~native remuxer, pid \d+|^ffmpeg version ~i', $rText)) {
			return 'launch';
		}
		$rInfo = '~^(Input|Output) #?\d+, |^Program \d+|^Stream #?\d+:\d+|^(Duration|Metadata|Stream mapping|Press \[q\]|built with|configuration|lib(av|sw|post)\w+)\b'
			. '|^(service_name|service_provider|encoder|handler_name|title|variant_bitrate)\s*:|^starting: |^stopped$|^ingest .* connected$~i';
		return preg_match($rInfo, $rText) ? 'info' : 'error';
	}

	/** "2026/11/10 19:36:01 [remux] text" → "text" */
	private static function stripLogPrefix(string $rLine): string {
		$rLine = trim($rLine);
		$rLine = (string) preg_replace('~^\d{4}/\d{2}/\d{2} \d{2}:\d{2}:\d{2}\s+~', '', $rLine);
		return trim((string) preg_replace('~^\[(remux|panel|ffmpeg)\]\s*~i', '', $rLine));
	}

	/** One error line as a message to group by: no URLs, addresses or changing numbers. */
	/**
	 * The panel keeps an error line in a varchar(500): a long redirect URL in
	 * it pushes the message past the end and the line is cut mid-word, at a
	 * different place each time ("timeout aw", "timeou"). A cut tail that is the
	 * start of one of these is completed, so the copies group together.
	 */
	private const KNOWN_TAILS = [
		'net/http: timeout awaiting response headers', 'net/http: request canceled while waiting for connection',
		'use of closed network connection', 'connection reset by peer', 'connection refused', 'i/o timeout',
		'no such host', 'context deadline exceeded', 'unexpected EOF', 'a web page, not a stream',
		'not an mpegts stream or a playlist', 'empty body', 'source ended',
	];
	/** Length at which streams_errors.error cuts a line. */
	private const ERROR_COLUMN = 500;

	/**
	 * What a message says about the source: 'gone' (will not come back by
	 * itself), 'temporary', 'join' (an H.264 decoder starting mid-GOP, before
	 * the first key frame: printed on almost every start, says nothing about
	 * the source unless it keeps coming between starts), or null.
	 */
	public static function reasonKind(string $rMessage): ?string {
		if (preg_match('~mmco: unref short|reference frames \(.*\) exceeds max|non-existing PPS|decode_slice_header error|no frame!|co located POCs unavailable|missing picture in access unit|top block unavailable for requested intra~i', $rMessage)) {
			return 'join';
		}
		if (preg_match("~doesn't exist|does not exist|not exist|no such host|expired|banned|blocked|disabled|suspended|not allowed|invalid (user|login|credentials|account)|unauthori[sz]ed|forbidden|http 40[13]\b|not in (your |the )?bouquet~i", $rMessage)) {
			return 'gone';
		}
		if (preg_match('~max(imum)? connections|connection limit|offline|not available|unavailable|try again|timeout|refused|reset by peer|source ended|source idle|empty body|http 5\d\d\b|closed network connection~i', $rMessage)) {
			return 'temporary';
		}
		return null;
	}

	private static function completeCut(string $rLine): string {
		foreach (self::KNOWN_TAILS as $rTail) {
			if (str_ends_with($rLine, $rTail)) {
				return $rLine; // ends on a whole message: not cut after all
			}
		}
		$rBest = null;
		$rBestLen = 0;
		foreach (self::KNOWN_TAILS as $rTail) {
			for ($l = strlen($rTail) - 1; $l >= 4 && $l > $rBestLen; $l--) {
				if (str_ends_with($rLine, substr($rTail, 0, $l))) {
					[$rBest, $rBestLen] = [$rTail, $l];
					break;
				}
			}
		}
		return $rBest === null ? $rLine . ' …' : substr($rLine, 0, -$rBestLen) . $rBest;
	}

	public static function normalizeError(string $rLine): string {
		$rLine = str_replace(['&lt;', '&gt;'], ['<', '>'], $rLine);
		if (mb_strlen($rLine) >= self::ERROR_COLUMN - 2) {
			$rLine = self::completeCut(rtrim($rLine));
		}
		$rLine = self::stripLogPrefix($rLine);
		$rLine = (string) preg_replace('~[a-z]+://[^\s"\']+~i', '(url)', $rLine);
		$rLine = (string) preg_replace('~\[[\w-]+ @ 0x[0-9a-f]+\]\s*~i', '', $rLine);
		$rLine = (string) preg_replace('~0x[0-9a-f]+~i', '', $rLine);
		$rLine = (string) preg_replace('~\b\d{1,3}(\.\d{1,3}){3}\b~', '(ip)', $rLine);
		// HTTP status codes say what went wrong (404, 403, 509): keep them, mask other numbers.
		$rLine = (string) preg_replace('~\b(returned|error|HTTP)\s+(\d{3})\b~i', '$1 §$2§', $rLine);
		$rLine = (string) preg_replace('~(?<!§)\b\d+(\.\d+)?\b(?!§)~', '#', $rLine);
		$rLine = str_replace('§', '', $rLine);
		$rLine = trim((string) preg_replace('~\s+~', ' ', $rLine));
		return mb_substr($rLine, 0, 160);
	}

	/** @return array<string, mixed> */
	private static function blank(int $rIndex, string $rSource): array {
		return [
			'index' => $rIndex, 'source' => $rSource,
			'starts' => 0, 'start_fails' => 0, 'failures' => 0, 'incidents' => 0, 'incident_times' => [], 'start_fail_times' => [], 'run_lengths' => [], 'recoveries' => [], 'moved_away' => 0, 'moved' => [], 'last_drop' => 0,
			'quality_issues' => 0, 'switched_away' => 0, 'bursts' => 0, 'holds' => 0, 'held_sec' => 0, 'hold_hours' => [],
			'uptime_sec' => 0, 'last_active' => 0, 'last_failure' => 0,
			'running' => false, 'score' => null, 'confidence' => 'none',
		];
	}

	/**
	 * End a run: add its time on air (clipped to the window) and, when nothing
	 * explained the end, charge a failure to its source.
	 *
	 * @param array<string, array<string, mixed>> $rStats
	 * @param array{src:string, since:int} $rRun
	 */
	private static function close(array &$rStats, array $rRun, int $rUntil, int $rFrom, bool $rFailure): void {
		if (!isset($rStats[$rRun['src']])) {
			return; // a source no longer in the list
		}
		$rStats[$rRun['src']]['uptime_sec'] += max(0, $rUntil - max($rRun['since'], $rFrom));
		if ($rFailure) {
			$rStats[$rRun['src']]['failures']++;
			$rStats[$rRun['src']]['last_failure'] = max($rStats[$rRun['src']]['last_failure'], $rUntil);
		}
	}
}
