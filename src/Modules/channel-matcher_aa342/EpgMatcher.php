<?php

namespace XcVm\Module\ChannelMatcher;

use XcVm\Core\Events\EventDispatcher;
use XcVm\Core\Events\Stream\StreamsChangedEvent;
use XcVm\Domain\Epg\CreatedChannelEpg;
use XcVm\Domain\Epg\EpgMerge;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * EPG for many channels at once, with a review: the channels of a category
 * against the channels of one EPG source (or all), each with its best
 * matches and how alike they are. Nothing is stored until the admin applies
 * the rows they keep; the last apply can be undone.
 */
final class EpgMatcher {
	use DatabaseAware;

	/** At or above: picked for the admin. */
	public const PICK = 90.0;
	/** Below: no proposal worth showing as one. */
	public const WEAK = 70.0;
	public const ALTERNATIVES = 5;

	/**
	 * The EPG sources a channel can be matched to: those with their own
	 * channels (not a merged guide, not the created channels' own).
	 *
	 * @return array<int, string> id => name
	 */
	public static function sources(): array {
		$db = self::db();
		$db->query('SELECT `id`, `epg_name`, `epg_file`, `merge_config` FROM `epg` ORDER BY `epg_name`');
		$rOut = [];
		foreach ((array) $db->get_rows() as $rRow) {
			if (EpgMerge::config($rRow) !== [] || empty($rRow['epg_file']) || $rRow['epg_name'] === CreatedChannelEpg::SOURCE_NAME) {
				continue;
			}
			$rOut[(int) $rRow['id']] = (string) $rRow['epg_name'];
		}
		return $rOut;
	}

	/** @return list<array{id: int, name: string}> the live categories */
	public static function categories(): array {
		$db = self::db();
		$db->query("SELECT `id`, `category_name` FROM `streams_categories` WHERE `category_type` = 'live' ORDER BY `cat_order`, `category_name`");
		return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['category_name']], (array) $db->get_rows());
	}

	/**
	 * The proposals: each live channel of the category (0: all) — only those
	 * without EPG unless $rAll — with its best matches in the source (0: every
	 * source), best first.
	 *
	 * @return list<array{id: int, name: string, current: array{epg_id: int, channel_id: string, name: string}|null, locked: bool, matches: list<array{epg_id: int, channel_id: string, name: string, source: string, score: float}>, pick: bool}>
	 */
	public static function propose(int $rCategory, int $rSource, bool $rAll, float $rPick = self::PICK): array {
		$db = self::db();
		$rSources = self::sources();
		if ($rSource > 0 && !isset($rSources[$rSource])) {
			return [];
		}
		$rIDs = $rSource > 0 ? [$rSource] : array_keys($rSources);
		if ($rIDs === []) {
			return [];
		}
		$db->query('SELECT `epg_id`, `channel_id`, `name` FROM `epg_channels` WHERE `epg_id` IN (' . implode(',', array_map('intval', $rIDs)) . ')');
		$rChannels = [];
		$rIndex = [];
		$rNames = [];
		foreach ((array) $db->get_rows() as $rRow) {
			$rKey = count($rChannels);
			$rWords = NameMatch::words((string) $rRow['name']);
			$rIdWords = NameMatch::idWords((string) $rRow['channel_id']);
			$rChannels[$rKey] = ['epg_id' => (int) $rRow['epg_id'], 'channel_id' => (string) $rRow['channel_id'], 'name' => (string) $rRow['name'], 'words' => $rWords, 'id_words' => $rIdWords];
			$rNames[(int) $rRow['epg_id'] . '|' . $rRow['channel_id']] = (string) $rRow['name'];
			foreach (array_unique(array_merge($rWords, $rIdWords)) as $rWord) {
				$rIndex[self::stem($rWord)][$rKey] = true;
			}
		}

		$rWhere = '`type` = 1';
		$rArgs = [];
		if ($rCategory > 0) {
			$rWhere .= ' AND JSON_CONTAINS(`category_id`, ?)';
			$rArgs[] = (string) $rCategory;
		}
		if (!$rAll) {
			$rWhere .= " AND (`epg_id` IS NULL OR `channel_id` IS NULL OR `channel_id` = '')";
		}
		$db->query('SELECT `id`, `stream_display_name`, `epg_id`, `channel_id`, `epg_bindings` FROM `streams` WHERE ' . $rWhere . ' ORDER BY `id`', ...$rArgs);
		$rOut = [];
		foreach ((array) $db->get_rows() as $rStream) {
			$rWords = NameMatch::words((string) $rStream['stream_display_name']);
			$rCandidates = [];
			foreach ($rWords as $rWord) {
				$rCandidates += $rIndex[self::stem($rWord)] ?? [];
			}
			$rScored = [];
			foreach (array_keys($rCandidates) as $rKey) {
				$rChannel = $rChannels[$rKey];
				$rScore = max(NameMatch::scoreWords($rWords, $rChannel['words']), NameMatch::scoreWords($rWords, $rChannel['id_words']) - 3);
				if ($rScore > 0) {
					$rScored[] = ['epg_id' => $rChannel['epg_id'], 'channel_id' => $rChannel['channel_id'], 'name' => $rChannel['name'], 'source' => $rSources[$rChannel['epg_id']] ?? '', 'score' => round($rScore, 1)];
				}
			}
			usort($rScored, static fn (array $a, array $b): int => [$b['score'], $a['name']] <=> [$a['score'], $b['name']]);
			$rScored = array_slice($rScored, 0, self::ALTERNATIVES);
			$rCurrent = null;
			if (!empty($rStream['epg_id']) && (string) $rStream['channel_id'] !== '') {
				$rCurrent = ['epg_id' => (int) $rStream['epg_id'], 'channel_id' => (string) $rStream['channel_id'], 'name' => $rNames[(int) $rStream['epg_id'] . '|' . $rStream['channel_id']] ?? (string) $rStream['channel_id']];
			}
			$rBest = $rScored[0] ?? null;
			$rSame = $rBest !== null && $rCurrent !== null && $rBest['epg_id'] === $rCurrent['epg_id'] && $rBest['channel_id'] === $rCurrent['channel_id'];
			$rLocked = trim((string) ($rStream['epg_bindings'] ?? '')) !== '';
			$rOut[] = [
				'id' => (int) $rStream['id'],
				'name' => (string) $rStream['stream_display_name'],
				'current' => $rCurrent,
				// The stream takes its guide from an EPG selection (Edit Stream): not changed here.
				'locked' => $rLocked,
				'matches' => $rScored,
				'pick' => !$rLocked && !$rSame && $rBest !== null && $rBest['score'] >= $rPick,
				'sort' => implode(' ', $rWords) . ' ' . $rStream['id'],
			];
		}
		// By name without its tags: "AL: RTSH 2" next to "RTSH 1".
		usort($rOut, static fn (array $a, array $b): int => strnatcmp($a['sort'], $b['sort']));
		return array_map(static function (array $rRow): array {
			unset($rRow['sort']);
			return $rRow;
		}, $rOut);
	}

	/**
	 * Store the rows kept: [stream id, EPG source id, EPG channel id]. A row
	 * whose channel the source does not have, or whose stream takes an EPG
	 * selection, is refused; the rest are stored together and can be undone.
	 *
	 * @param list<array{0: mixed, 1: mixed, 2: mixed}> $rRows
	 * @return array{applied: int, refused: list<int>, batch: string|null}
	 */
	public static function apply(array $rRows, int $rUserID, int $rNow): array {
		$db = self::db();
		$rApplied = [];
		$rRefused = [];
		$rBatch = bin2hex(random_bytes(8));
		foreach ($rRows as $rRow) {
			$rStreamID = (int) ($rRow[0] ?? 0);
			$rEpgID = (int) ($rRow[1] ?? 0);
			$rChannel = (string) ($rRow[2] ?? '');
			$db->query('SELECT `langs` FROM `epg_channels` WHERE `epg_id` = ? AND `channel_id` = ? LIMIT 1', $rEpgID, $rChannel);
			$rEpg = $db->get_row();
			$db->query('SELECT `id`, `epg_id`, `channel_id`, `epg_lang`, `epg_bindings` FROM `streams` WHERE `id` = ? AND `type` = 1', $rStreamID);
			$rStream = $db->get_row();
			if (!is_array($rEpg) || !array_key_exists('langs', $rEpg) || !is_array($rStream) || empty($rStream['id']) || trim((string) ($rStream['epg_bindings'] ?? '')) !== '') {
				$rRefused[] = $rStreamID;
				continue;
			}
			$rLang = (string) ((json_decode((string) $rEpg['langs'], true) ?: [])[0] ?? '');
			$db->query(
				'INSERT INTO `channel_matcher_undo` (`batch`, `stream_id`, `kind`, `epg_id`, `channel_id`, `epg_lang`, `user_id`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
				$rBatch, $rStreamID, 'epg', $rStream['epg_id'], $rStream['channel_id'], $rStream['epg_lang'], $rUserID, $rNow
			);
			$db->query('UPDATE `streams` SET `epg_id` = ?, `channel_id` = ?, `epg_lang` = ? WHERE `id` = ?', $rEpgID, $rChannel, $rLang, $rStreamID);
			$rApplied[] = $rStreamID;
		}
		if ($rApplied !== []) {
			EventDispatcher::dispatch(new StreamsChangedEvent($rApplied));
		}
		return ['applied' => count($rApplied), 'refused' => $rRefused, 'batch' => $rApplied === [] ? null : $rBatch];
	}

	/** The last EPG apply: when, by whom (id) and how many channels; null when there is none. @return array{batch: string, at: int, count: int}|null */
	public static function lastBatch(): ?array {
		$db = self::db();
		$db->query("SELECT `batch`, MAX(`created_at`) AS `at`, COUNT(*) AS `n` FROM `channel_matcher_undo` WHERE `kind` = 'epg' GROUP BY `batch` ORDER BY `at` DESC, MAX(`id`) DESC LIMIT 1");
		$rRow = $db->get_row();
		return is_array($rRow) && !empty($rRow['batch']) ? ['batch' => (string) $rRow['batch'], 'at' => (int) $rRow['at'], 'count' => (int) $rRow['n']] : null;
	}

	/** Put back what the last EPG apply changed; answers how many channels. */
	public static function undoLast(): int {
		$rLast = self::lastBatch();
		if ($rLast === null) {
			return 0;
		}
		$db = self::db();
		$db->query('SELECT `stream_id`, `epg_id`, `channel_id`, `epg_lang` FROM `channel_matcher_undo` WHERE `batch` = ? ORDER BY `id` DESC', $rLast['batch']);
		$rIDs = [];
		foreach ((array) $db->get_rows() as $rRow) {
			$db->query('UPDATE `streams` SET `epg_id` = ?, `channel_id` = ?, `epg_lang` = ? WHERE `id` = ?', $rRow['epg_id'], $rRow['channel_id'], $rRow['epg_lang'], (int) $rRow['stream_id']);
			$rIDs[] = (int) $rRow['stream_id'];
		}
		$db->query('DELETE FROM `channel_matcher_undo` WHERE `batch` = ?', $rLast['batch']);
		if ($rIDs !== []) {
			EventDispatcher::dispatch(new StreamsChangedEvent(array_values(array_unique($rIDs))));
		}
		return count(array_unique($rIDs));
	}

	/**
	 * The channels of a source whose name or id contains $rQuery, for picking
	 * one by hand. @return list<array{epg_id: int, channel_id: string, name: string, source: string}>
	 */
	public static function search(string $rQuery, int $rSource): array {
		$rQuery = trim($rQuery);
		if (mb_strlen($rQuery) < 2) {
			return [];
		}
		$rSources = self::sources();
		$rIDs = $rSource > 0 ? array_intersect([$rSource], array_keys($rSources)) : array_keys($rSources);
		if ($rIDs === []) {
			return [];
		}
		$db = self::db();
		$rLike = '%' . addcslashes($rQuery, '%_\\') . '%';
		$db->query('SELECT `epg_id`, `channel_id`, `name` FROM `epg_channels` WHERE `epg_id` IN (' . implode(',', array_map('intval', $rIDs)) . ') AND (`name` LIKE ? OR `channel_id` LIKE ?) ORDER BY `name` LIMIT 30', $rLike, $rLike);
		return array_map(static fn (array $r): array => ['epg_id' => (int) $r['epg_id'], 'channel_id' => (string) $r['channel_id'], 'name' => (string) $r['name'], 'source' => $rSources[(int) $r['epg_id']] ?? ''], (array) $db->get_rows());
	}

	/**
	 * What each EPG channel airs at $rNow and next, from the preview the EPG
	 * cron keeps of every channel (TMP_PATH/epg_preview/<source>.json); a
	 * channel the preview has not got answers nothing. $rDir stands in for
	 * that folder in tests.
	 *
	 * @param list<array{0: int, 1: string}> $rChannels [source id, channel id]
	 * @return array<string, array{now: string, next: string}> "source|channel" => titles
	 */
	public static function airing(array $rChannels, int $rNow, ?string $rDir = null): array {
		$rDir ??= (defined('TMP_PATH') ? TMP_PATH : sys_get_temp_dir() . '/') . 'epg_preview/';
		$rBySource = [];
		foreach ($rChannels as $rPair) {
			$rBySource[(int) $rPair[0]][] = (string) $rPair[1];
		}
		$rOut = [];
		foreach ($rBySource as $rSource => $rIDs) {
			$rPath = $rDir . $rSource . '.json';
			$rPreview = is_file($rPath) ? json_decode((string) file_get_contents($rPath), true) : null;
			if (!is_array($rPreview)) {
				continue;
			}
			foreach (array_unique($rIDs) as $rID) {
				$rNowTitle = '';
				$rNext = null;
				foreach ((array) ($rPreview[$rID] ?? []) as $rProgramme) {
					[$rStart, $rStop, $rTitle] = [(int) ($rProgramme[0] ?? 0), (int) ($rProgramme[1] ?? 0), (string) ($rProgramme[2] ?? '')];
					if ($rStart <= $rNow && $rNow < $rStop) {
						$rNowTitle = $rTitle;
					} elseif ($rStart > $rNow && ($rNext === null || $rStart < $rNext[0])) {
						$rNext = [$rStart, $rTitle];
					}
				}
				if ($rNowTitle !== '' || $rNext !== null) {
					$rOut[$rSource . '|' . $rID] = ['now' => $rNowTitle, 'next' => $rNext === null ? '' : date('H:i', $rNext[0]) . ' ' . $rNext[1]];
				}
			}
		}
		return $rOut;
	}

	/** The first letters of a word: what the index groups channels by. */
	private static function stem(string $rWord): string {
		return preg_match('/^\+?\d+$/', $rWord) === 1 ? '#' . $rWord : substr($rWord, 0, 3);
	}
}
