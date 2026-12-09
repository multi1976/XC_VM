<?php

namespace XcVm\Module\SourceHealth;

use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * One place where another module (golive) reads what Source Health thinks of
 * each source of a stream: its score, its profile group, and whether it is
 * kept out of an in-process failover.
 *
 * Table `source_health_scores`, one row per (stream_id, source_hash), the
 * source hash being SourceProber::key(). Written by auto-rank at each
 * evaluation (every stream with two sources or more, about every 30 minutes).
 * Other modules only read it.
 *
 * Exclusion, with hysteresis so a source near the line does not flap:
 *   - a source is excluded when Source Audit finds it down or dead, when it is
 *     a loop, or when its score is under EXCLUDE_BELOW (default 20);
 *   - an excluded source comes back only when its score is above
 *     INCLUDE_ABOVE (default 30) and Source Audit has nothing against it;
 *   - nothing is excluded on a stream with two sources or fewer, nor when
 *     excluding would leave no source at all.
 * A source with no score yet (not enough seen) is not excluded for its score.
 * Excluded sources are still probed and scored as before.
 */
final class SourceScores {
	use DatabaseAware;

	public const SETTING_BELOW = 'golive_exclude_below';
	public const SETTING_ABOVE = 'golive_include_above';
	public const DEFAULT_BELOW = 20;
	public const DEFAULT_ABOVE = 30;
	/** A stream needs more sources than this for any of them to be excluded. */
	public const MIN_SOURCES = 2;

	/** @return array{below:int, above:int} */
	public static function thresholds(): array {
		$rBelow = SourceHealthRepository::setting(self::SETTING_BELOW);
		$rAbove = SourceHealthRepository::setting(self::SETTING_ABOVE);
		return ['below' => $rBelow === '' ? self::DEFAULT_BELOW : (int) $rBelow, 'above' => $rAbove === '' ? self::DEFAULT_ABOVE : (int) $rAbove];
	}

	/** Why not, or null. */
	public static function refuseThresholds(int $rBelow, int $rAbove): ?string {
		return match (true) {
			$rBelow < 0 || $rBelow > 100 || $rAbove < 0 || $rAbove > 100 => 'both are scores from 0 to 100',
			$rAbove < $rBelow                                            => 'the score to come back must not be lower than the score to be excluded',
			default                                                      => null,
		};
	}

	public static function setThresholds(int $rBelow, int $rAbove): void {
		SourceHealthRepository::setSetting(self::SETTING_BELOW, (string) $rBelow);
		SourceHealthRepository::setSetting(self::SETTING_ABOVE, (string) $rAbove);
	}

	/**
	 * Which sources are kept out, and why. PURE.
	 *
	 * @param list<array{hash:string, score:?int, status:string}> $rSources the stream's sources, in list order
	 * @param array<string, bool> $rWasExcluded hash => excluded at the last evaluation
	 * @return array<string, string> hash => why, for the excluded ones
	 */
	public static function exclusions(array $rSources, array $rWasExcluded, int $rBelow, int $rAbove): array {
		if (count($rSources) <= self::MIN_SOURCES) {
			return [];
		}
		$rOut = [];
		foreach ($rSources as $s) {
			$rWhy = match (true) {
				$s['status'] === 'loop'                                    => 'a loop',
				in_array($s['status'], ['dead', 'down'], true)             => $s['status'] . ' by Source Audit',
				$s['score'] !== null && $s['score'] < $rBelow              => 'score ' . $s['score'] . ' under ' . $rBelow,
				!empty($rWasExcluded[$s['hash']]) && ($s['score'] === null || $s['score'] <= $rAbove) => 'not back above ' . $rAbove . ' yet' . ($s['score'] !== null ? ' (score ' . $s['score'] . ')' : ''),
				default                                                    => null,
			};
			if ($rWhy !== null) {
				$rOut[$s['hash']] = $rWhy;
			}
		}
		return count($rOut) >= count($rSources) ? [] : $rOut;
	}

	/**
	 * The profile group of a label ("h264 1920x1080 25p · aac 48k 2ch"):
	 * video codec, size, audio codec. PURE.
	 *
	 * @return array{video_codec:string, width:int, height:int, audio_codec:string}
	 */
	public static function group(string $rLabel): array {
		$rOut = ['video_codec' => '', 'width' => 0, 'height' => 0, 'audio_codec' => ''];
		$rParts = array_map('trim', explode('·', $rLabel));
		foreach ($rParts as $i => $rPart) {
			$rTokens = preg_split('/\s+/', $rPart) ?: [];
			if (preg_match('/^(\d+)x(\d+)$/', $rTokens[1] ?? '', $m) === 1 || ($i === 0 && count($rParts) > 1)) {
				$rOut['video_codec'] = strtolower($rTokens[0] ?? '');
				$rOut['width'] = (int) ($m[1] ?? 0);
				$rOut['height'] = (int) ($m[2] ?? 0);
			} else {
				$rOut['audio_codec'] = strtolower($rTokens[0] ?? '');
			}
		}
		return $rOut;
	}

	/**
	 * Write a stream's rows after an evaluation.
	 *
	 * @param list<array<string, mixed>> $rRows AutoRank::rows() of the stream, in list order
	 * @param array<string, array<string, mixed>> $rAudit audit state, with loops marked
	 */
	public static function save(int $rStreamID, array $rRows, array $rAudit, int $rNow): void {
		$rBefore = [];
		foreach (self::db()->fetchAll('SELECT `source_hash`, `excluded`, `excluded_since` FROM `source_health_scores` WHERE `stream_id` = ?', $rStreamID) ?: [] as $r) {
			$rBefore[(string) $r['source_hash']] = ['excluded' => (int) $r['excluded'] === 1, 'since' => (int) $r['excluded_since']];
		}
		$rProfiles = SourceHealthRepository::profiles($rStreamID);
		$rSources = [];
		foreach ($rRows as $r) {
			$rHash = SourceProber::key((string) $r['source']);
			$rSources[] = ['hash' => $rHash, 'score' => $r['score'] === null ? null : (int) round((float) $r['score']), 'status' => (string) ($rAudit[$rHash]['status'] ?? ''), 'row' => $r];
		}
		$rThr = self::thresholds();
		$rOut = self::exclusions($rSources, array_map(static fn (array $b): bool => $b['excluded'], $rBefore), $rThr['below'], $rThr['above']);
		$rKeep = [];
		foreach ($rSources as $i => $s) {
			$p = $rProfiles[$s['hash']] ?? null;
			$rLabel = $p !== null ? SourceHealthRepository::raw((string) $p['label']) : (string) ($s['row']['profile'] ?? '');
			$g = $p !== null && (string) $p['video_codec'] !== ''
				? ['video_codec' => (string) $p['video_codec'], 'width' => (int) $p['width'], 'height' => (int) $p['height'], 'audio_codec' => (string) $p['audio_codec']]
				: self::group($rLabel);
			$rExcluded = isset($rOut[$s['hash']]);
			$rSince = $rExcluded ? (($rBefore[$s['hash']]['excluded'] ?? false) ? ($rBefore[$s['hash']]['since'] ?: $rNow) : $rNow) : 0;
			self::db()->query(
				'REPLACE INTO `source_health_scores` (`stream_id`, `source_hash`, `position`, `score`, `confidence`, `status`, `profile`, `video_codec`, `width`, `height`, `audio_codec`, `excluded`, `excluded_why`, `excluded_since`, `updated_at`)
				 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
				$rStreamID, $s['hash'], $i, $s['score'], (string) ($s['row']['confidence'] ?? 'none'), $s['status'], mb_substr($rLabel, 0, 190),
				mb_substr($g['video_codec'], 0, 32), $g['width'], $g['height'], mb_substr($g['audio_codec'], 0, 32), $rExcluded ? 1 : 0, mb_substr($rOut[$s['hash']] ?? '', 0, 120), $rSince, $rNow
			);
			$rKeep[] = $s['hash'];
		}
		// Sources the stream no longer has.
		self::db()->query('DELETE FROM `source_health_scores` WHERE `stream_id` = ?' . ($rKeep !== [] ? ' AND `source_hash` NOT IN (' . implode(',', array_fill(0, count($rKeep), '?')) . ')' : ''), $rStreamID, ...$rKeep);
	}

	/** @return list<array<string, mixed>> a stream's rows, in list order */
	public static function forStream(int $rStreamID): array {
		return self::db()->fetchAll('SELECT * FROM `source_health_scores` WHERE `stream_id` = ? ORDER BY `position`', $rStreamID) ?: [];
	}

	/**
	 * What the thresholds do, to set them on real scores: how many scored
	 * sources fall in each band of ten, and how many are excluded now.
	 *
	 * @return array{bands: array<int, int>, unscored:int, sources:int, excluded:int, streams:int, by_why: array<string, int>}
	 */
	public static function summary(): array {
		$rBands = array_fill(0, 10, 0);
		$rOut = ['unscored' => 0, 'sources' => 0, 'excluded' => 0, 'streams' => 0, 'by_why' => []];
		$rStreams = [];
		foreach (self::db()->fetchAll('SELECT `stream_id`, `score`, `excluded`, `excluded_why` FROM `source_health_scores`') ?: [] as $r) {
			$rOut['sources']++;
			$rStreams[(int) $r['stream_id']] = true;
			if ($r['score'] === null) {
				$rOut['unscored']++;
			} else {
				$rBands[min(9, intdiv(max(0, (int) $r['score']), 10))]++;
			}
			if ((int) $r['excluded'] === 1) {
				$rOut['excluded']++;
				$rWhy = preg_replace('/\s*\(.*$|\d+/', '', (string) $r['excluded_why']);
				$rWhy = trim((string) preg_replace('/\s+/', ' ', (string) $rWhy));
				$rOut['by_why'][$rWhy] = ($rOut['by_why'][$rWhy] ?? 0) + 1;
			}
		}
		$rOut['streams'] = count($rStreams);
		return ['bands' => $rBands] + $rOut;
	}
}
