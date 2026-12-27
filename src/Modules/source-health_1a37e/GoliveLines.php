<?php

namespace XcVm\Module\SourceHealth;

use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * golive's own lines of the streams' errors, kept in a table of their own
 * (0.13.0).
 *
 * `streams_errors` can only be searched for "[golive]" by reading every line
 * of the stream. A stream whose encoder repeats one message writes millions of
 * them a week (27 December 2026: 3.2 million for one channel, 14 s a search),
 * and the report and Auto-Rank both searched it each time. The cron now reads
 * each line once, by id, and keeps the few that are golive's.
 *
 * Until the first pass has caught up with the table, readers search the old
 * way, so no score is worked out from half of the lines.
 */
final class GoliveLines {
	use DatabaseAware;

	/** Kept a little longer than the longest window read (SourceHealthTab::WINDOW_SEC). */
	public const KEEP_SEC = 8 * 86400;
	/** Ids read again on every run: a line can be written under an id lower than one already seen. */
	public const OVERLAP = 2000;
	/** Ids read per query, and how long a run may take: the first pass over a big table goes on in the next runs. */
	public const CHUNK = 50000;
	public const BUDGET_SEC = 20;
	public const LIMIT = 20000;

	/** @return int lines read as golive's in this run */
	public static function sync(int $rNow, float $rBudget = self::BUDGET_SEC, int $rChunk = self::CHUNK): int {
		$rEnd = microtime(true) + $rBudget;
		$rMax = (int) self::db()->fetchValue('SELECT MAX(`id`) FROM `streams_errors`');
		$rSeen = (int) SourceHealthRepository::setting('golive_lines_seen');
		if ($rMax < $rSeen) {
			$rSeen = 0; // the log was emptied: ids start over
		}
		if ($rSeen === 0) {
			$rFirst = (int) self::db()->fetchValue('SELECT `id` FROM `streams_errors` WHERE `date` >= ? ORDER BY `date`, `id` LIMIT 1', $rNow - self::KEEP_SEC);
			$rSeen = $rFirst > 0 ? $rFirst - 1 : $rMax;
		}
		$rAt = max(0, $rSeen - self::OVERLAP);
		$n = 0;
		while ($rAt < $rMax) {
			$rTo = min($rAt + $rChunk, $rMax);
			$rRows = self::db()->fetchAll("SELECT `id`, `stream_id`, `server_id`, `date`, `error` FROM `streams_errors` WHERE `id` > ? AND `id` <= ? AND `error` LIKE '%[golive]%'", $rAt, $rTo) ?: [];
			foreach ($rRows as $r) {
				self::db()->query(
					'INSERT IGNORE INTO `source_health_golive_lines` (`error_id`, `date`, `stream_id`, `server_id`, `error`) VALUES (?, ?, ?, ?, ?)',
					(int) $r['id'], (int) $r['date'], (int) $r['stream_id'], (int) $r['server_id'], SourceHealthRepository::raw((string) $r['error'])
				);
				$n++;
			}
			$rAt = $rTo;
			SourceHealthRepository::setSetting('golive_lines_seen', (string) $rAt);
			if ($rAt < $rMax && microtime(true) >= $rEnd) {
				return $n; // the rest in the next run
			}
		}
		SourceHealthRepository::setSetting('golive_lines_seen', (string) $rMax);
		SourceHealthRepository::setSetting('golive_lines_ready', '1');
		self::db()->query('DELETE FROM `source_health_golive_lines` WHERE `date` < ?', $rNow - self::KEEP_SEC);
		return $n;
	}

	/** @return list<array{server_id:int, date:int, error:string}> golive's lines of the stream since $rFrom, oldest first */
	public static function of(int $rStreamID, int $rFrom): array {
		if (SourceHealthRepository::setting('golive_lines_ready') !== '1') {
			return self::search($rStreamID, $rFrom, 0);
		}
		$rRows = self::db()->fetchAll(
			'SELECT `server_id`, `date`, `error` FROM `source_health_golive_lines` WHERE `stream_id` = ? AND `date` >= ? ORDER BY `date`, `error_id` LIMIT ' . self::LIMIT,
			$rStreamID, $rFrom
		) ?: [];
		// What was written since the last run of the cron.
		return array_merge($rRows, self::search($rStreamID, $rFrom, (int) SourceHealthRepository::setting('golive_lines_seen')));
	}

	/** @return list<array{server_id:int, date:int, error:string}> */
	private static function search(int $rStreamID, int $rFrom, int $rAfterID): array {
		return self::db()->fetchAll(
			"SELECT `server_id`, `date`, `error` FROM `streams_errors` WHERE `stream_id` = ? AND `id` > ? AND `date` >= ? AND `error` LIKE '%[golive]%' ORDER BY `date`, `id` LIMIT " . self::LIMIT,
			$rStreamID, $rAfterID, $rFrom
		) ?: [];
	}
}
