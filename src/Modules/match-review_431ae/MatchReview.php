<?php

namespace XcVm\Module\MatchReview;

use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * The imported movies and episodes and how the import found their TMDb
 * record, read back from the line it writes in their Notes:
 *
 *   TMDb match: id in the name #489925          (tag: sure)
 *   TMDb match: provider id #603, title 100%    (provider: checked by title)
 *   TMDb match: by name 78% #603                (name)
 *   TMDb match: file title tag 92% #603         (metadata: the file's own title)
 *   TMDb match: none                            (no record)
 *
 * Read-only: streams is the core's, nothing is written.
 */
final class MatchReview {
	use DatabaseAware;

	public const KINDS = [2 => 'movie', 5 => 'episode'];
	/** Rows read, newest first; the page shows at most SHOWN of those it keeps. */
	public const READ = 5000;
	public const SHOWN = 500;

	/**
	 * The last "TMDb match:" line of a Notes text: how, the title score and
	 * the TMDb id. Null when there is none (an item not imported, or before).
	 *
	 * @return array{by:string,score:?int,tmdb:?int}|null
	 */
	public static function parse(string $rNotes): ?array {
		if (!preg_match_all('/^TMDb match: (.+)$/m', $rNotes, $m)) {
			return null;
		}
		$rLine = trim((string) end($m[1]));
		$rTmdb = preg_match('/#(\d+)/', $rLine, $mm) ? (int) $mm[1] : null;
		$rScore = preg_match('/(\d{1,3})%/', $rLine, $mm) ? (int) $mm[1] : null;
		$rBy = match (true) {
			str_starts_with($rLine, 'id in the name') => 'tag',
			str_starts_with($rLine, 'provider id') => 'provider',
			str_starts_with($rLine, 'file title tag') => 'metadata',
			str_starts_with($rLine, 'by name') => 'name',
			str_starts_with($rLine, 'none') => 'none',
			default => null,
		};
		return $rBy === null ? null : ['by' => $rBy, 'score' => $rScore, 'tmdb' => $rTmdb];
	}

	/** To check by hand: no record, or a title score under the threshold (an id in the name is sure). */
	public static function needsReview(array $rMatch, int $rThreshold): bool {
		if ($rMatch['by'] === 'none') {
			return true;
		}
		if ($rMatch['by'] === 'tag') {
			return false;
		}
		return $rMatch['score'] === null || $rMatch['score'] < $rThreshold;
	}

	/**
	 * The imported items, newest first, each with its match; and how many of
	 * each kind of match there are among them.
	 *
	 * @param 'all'|'movie'|'episode' $rKind
	 * @return array{rows:list<array<string,mixed>>,counts:array<string,int>,total:int,more:bool}
	 */
	public static function list(string $rKind, bool $rOnlyReview, int $rThreshold): array {
		$rTypes = match ($rKind) {
			'movie' => [2],
			'episode' => [5],
			default => [2, 5],
		};
		$db = self::db();
		$db->query('SELECT `s`.`id`, `s`.`type`, `s`.`stream_display_name`, `s`.`notes`, `s`.`added`, `s`.`series_no`, `ss`.`title` AS `series` FROM `streams` `s` LEFT JOIN `streams_series` `ss` ON `ss`.`id` = `s`.`series_no` WHERE `s`.`type` IN (' . implode(',', $rTypes) . ") AND `s`.`notes` LIKE '%TMDb match:%' ORDER BY `s`.`added` DESC, `s`.`id` DESC LIMIT " . self::READ . ';');
		$rCounts = ['tag' => 0, 'provider' => 0, 'name' => 0, 'metadata' => 0, 'none' => 0, 'review' => 0];
		$rRows = [];
		$rTotal = 0;
		foreach ($db->get_raw_rows() ?: [] as $r) {
			$rMatch = self::parse((string) $r['notes']);
			if ($rMatch === null) {
				continue;
			}
			$rTotal++;
			$rCounts[$rMatch['by']]++;
			$rReview = self::needsReview($rMatch, $rThreshold);
			$rCounts['review'] += $rReview ? 1 : 0;
			if ($rOnlyReview && !$rReview) {
				continue;
			}
			$rRows[] = [
				'id' => (int) $r['id'],
				'kind' => self::KINDS[(int) $r['type']] ?? 'movie',
				'name' => (string) $r['stream_display_name'],
				'series' => (string) ($r['series'] ?? ''),
				'series_id' => (int) ($r['series_no'] ?? 0),
				'added' => (int) ($r['added'] ?? 0),
				'review' => $rReview,
			] + $rMatch;
		}
		return ['rows' => array_slice($rRows, 0, self::SHOWN), 'counts' => $rCounts, 'total' => $rTotal, 'more' => count($rRows) > self::SHOWN];
	}
}
