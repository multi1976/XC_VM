<?php

namespace XcVm\Module\ChannelMatcher;

use XcVm\Core\Events\EventDispatcher;
use XcVm\Core\Events\Stream\StreamsChangedEvent;
use XcVm\Core\Util\ImageUtils;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * Channel logos picked by hand from the logos the panel already knows: those
 * of the providers' channels (`providers_streams.stream_icon`) and of the EPG
 * sources' channels (`epg_channels.icon`), found by name. A logo taken is
 * kept on the panel (ImageUtils::downloadImage), or kept as a link when it
 * cannot be (not a jpg or png, or the host does not answer).
 */
final class LogoMatcher {
	use DatabaseAware;

	/** Below: not shown as a candidate. */
	public const MIN_SCORE = 55.0;
	public const CANDIDATES = 6;

	/** Live channels, created channels and radio. */
	private const TYPES = '1, 3, 4';

	/**
	 * Every known logo with the channel name it came with, one entry per
	 * logo address; $rLike narrows to names containing one of those words.
	 *
	 * @param list<string> $rLike
	 * @return list<array{url: string, name: string, source: string, words: list<string>}>
	 */
	public static function known(array $rLike = []): array {
		$db = self::db();
		$rLike = array_values(array_filter($rLike, static fn (string $w): bool => strlen($w) >= 3));
		$rArgs = array_map(static fn (string $w): string => '%' . addcslashes($w, '%_\\') . '%', $rLike);
		$rWhere = static fn (string $rColumn): string => $rLike === [] ? '' : ' AND (' . implode(' OR ', array_fill(0, count($rLike), $rColumn . ' LIKE ?')) . ')';
		$rOut = [];
		$db->query(
			"SELECT `ps`.`stream_display_name` AS `name`, `ps`.`stream_icon` AS `url`, `p`.`name` AS `provider` FROM `providers_streams` `ps` LEFT JOIN `providers` `p` ON `p`.`id` = `ps`.`provider_id`"
			. " WHERE `ps`.`type` = 'live' AND `ps`.`stream_icon` LIKE 'http%'" . $rWhere('`ps`.`stream_display_name`'),
			...$rArgs
		);
		foreach ((array) $db->get_rows() as $rRow) {
			$rOut[(string) $rRow['url']] ??= ['url' => (string) $rRow['url'], 'name' => (string) $rRow['name'], 'source' => 'Provider ' . (string) ($rRow['provider'] ?? ''), 'words' => NameMatch::words((string) $rRow['name'])];
		}
		$db->query(
			"SELECT `c`.`name`, `c`.`icon` AS `url`, `e`.`epg_name` FROM `epg_channels` `c` LEFT JOIN `epg` `e` ON `e`.`id` = `c`.`epg_id`"
			. " WHERE `c`.`icon` LIKE 'http%'" . $rWhere('`c`.`name`'),
			...$rArgs
		);
		foreach ((array) $db->get_rows() as $rRow) {
			$rOut[(string) $rRow['url']] ??= ['url' => (string) $rRow['url'], 'name' => (string) $rRow['name'], 'source' => 'EPG ' . (string) ($rRow['epg_name'] ?? ''), 'words' => NameMatch::words((string) $rRow['name'])];
		}
		return array_values(array_filter($rOut, static fn (array $r): bool => preg_match('#^https?://[^\s"<>]+$#i', $r['url']) === 1 && strlen($r['url']) <= 1000));
	}

	/**
	 * The known logos for a channel name, best first.
	 *
	 * @param list<array{url: string, name: string, source: string, words: list<string>}>|null $rKnown known(); read for this name when null
	 * @return list<array{url: string, name: string, source: string, score: float}>
	 */
	public static function candidates(string $rName, ?array $rKnown = null): array {
		$rWords = NameMatch::words($rName);
		if ($rWords === []) {
			return [];
		}
		$rKnown ??= self::known($rWords);
		$rOut = [];
		foreach ($rKnown as $rLogo) {
			$rScore = NameMatch::scoreWords($rWords, $rLogo['words']);
			if ($rScore >= self::MIN_SCORE) {
				$rOut[] = ['url' => $rLogo['url'], 'name' => $rLogo['name'], 'source' => $rLogo['source'], 'score' => $rScore];
			}
		}
		usort($rOut, static fn (array $a, array $b): int => [$b['score'], $a['name']] <=> [$a['score'], $b['name']]);
		return array_slice($rOut, 0, self::CANDIDATES);
	}

	/**
	 * The channels of a category (0: all) — only those without a logo unless
	 * $rAll — each with its logo now and the known logos for its name.
	 *
	 * @return list<array{id: int, name: string, icon: string, candidates: list<array{url: string, name: string, source: string, score: float}>}>
	 */
	public static function propose(int $rCategory, bool $rAll): array {
		$db = self::db();
		$rWhere = '`type` IN (' . self::TYPES . ')';
		$rArgs = [];
		if ($rCategory > 0) {
			$rWhere .= ' AND JSON_CONTAINS(`category_id`, ?)';
			$rArgs[] = (string) $rCategory;
		}
		if (!$rAll) {
			$rWhere .= " AND (`stream_icon` IS NULL OR `stream_icon` = '')";
		}
		$db->query('SELECT `id`, `stream_display_name`, `stream_icon` FROM `streams` WHERE ' . $rWhere . ' ORDER BY `id`', ...$rArgs);
		$rStreams = (array) $db->get_rows();
		if ($rStreams === []) {
			return [];
		}
		$rKnown = self::known();
		$rIndex = [];
		foreach ($rKnown as $rKey => $rLogo) {
			foreach (array_unique($rLogo['words']) as $rWord) {
				$rIndex[substr($rWord, 0, 3)][$rKey] = true;
			}
		}
		$rOut = [];
		foreach ($rStreams as $rStream) {
			$rWords = NameMatch::words((string) $rStream['stream_display_name']);
			$rNear = [];
			foreach ($rWords as $rWord) {
				$rNear += $rIndex[substr($rWord, 0, 3)] ?? [];
			}
			$rIcon = (string) ($rStream['stream_icon'] ?? '');
			$rOut[] = [
				'id' => (int) $rStream['id'],
				'name' => (string) $rStream['stream_display_name'],
				'icon' => $rIcon,
				'candidates' => array_values(array_filter(
					self::candidates((string) $rStream['stream_display_name'], array_values(array_intersect_key($rKnown, $rNear))),
					static fn (array $c): bool => $c['url'] !== $rIcon
				)),
				'sort' => implode(' ', $rWords) . ' ' . $rStream['id'],
			];
		}
		usort($rOut, static fn (array $a, array $b): int => strnatcmp($a['sort'], $b['sort']));
		return array_map(static function (array $rRow): array {
			unset($rRow['sort']);
			return $rRow;
		}, $rOut);
	}

	/**
	 * Give each channel the logo picked: [stream id, logo address]. Only a
	 * logo the panel knows (a provider's or an EPG source's) is taken. It is
	 * kept on the panel when it can be; $rDownload stands in for
	 * ImageUtils::downloadImage in tests.
	 *
	 * @param list<array{0: mixed, 1: mixed}> $rRows
	 * @param (callable(string): ?string)|null $rDownload
	 * @return array{applied: int, links: int, refused: list<int>}
	 */
	public static function apply(array $rRows, int $rUserID, int $rNow, ?callable $rDownload = null): array {
		$rDownload ??= static fn (string $rURL): ?string => ImageUtils::downloadImage($rURL, 1);
		$db = self::db();
		$rBatch = bin2hex(random_bytes(8));
		$rApplied = [];
		$rLinks = 0;
		$rRefused = [];
		foreach ($rRows as $rRow) {
			$rStreamID = (int) ($rRow[0] ?? 0);
			$rURL = (string) ($rRow[1] ?? '');
			$db->query("SELECT 1 AS `known` FROM `providers_streams` WHERE `stream_icon` = ? UNION SELECT 1 FROM `epg_channels` WHERE `icon` = ? LIMIT 1", $rURL, $rURL);
			$rKnown = $db->get_row();
			$db->query('SELECT `id`, `stream_icon` FROM `streams` WHERE `id` = ? AND `type` IN (' . self::TYPES . ')', $rStreamID);
			$rStream = $db->get_row();
			if ($rURL === '' || !is_array($rKnown) || empty($rKnown['known']) || !is_array($rStream) || empty($rStream['id'])) {
				$rRefused[] = $rStreamID;
				continue;
			}
			$rKept = (string) ($rDownload($rURL) ?? $rURL);
			if (strpos($rKept, 's:') !== 0) {
				$rKept = $rURL;
				$rLinks++;
			}
			$db->query(
				'INSERT INTO `channel_matcher_undo` (`batch`, `stream_id`, `kind`, `stream_icon`, `user_id`, `created_at`) VALUES (?, ?, ?, ?, ?, ?)',
				$rBatch, $rStreamID, 'logo', $rStream['stream_icon'], $rUserID, $rNow
			);
			$db->query('UPDATE `streams` SET `stream_icon` = ? WHERE `id` = ?', $rKept, $rStreamID);
			$rApplied[] = $rStreamID;
		}
		if ($rApplied !== []) {
			EventDispatcher::dispatch(new StreamsChangedEvent($rApplied));
		}
		return ['applied' => count($rApplied), 'links' => $rLinks, 'refused' => $rRefused];
	}

	/** The last logo apply; null when there is none. @return array{batch: string, at: int, count: int}|null */
	public static function lastBatch(): ?array {
		$db = self::db();
		$db->query("SELECT `batch`, MAX(`created_at`) AS `at`, COUNT(*) AS `n` FROM `channel_matcher_undo` WHERE `kind` = 'logo' GROUP BY `batch` ORDER BY `at` DESC, MAX(`id`) DESC LIMIT 1");
		$rRow = $db->get_row();
		return is_array($rRow) && !empty($rRow['batch']) ? ['batch' => (string) $rRow['batch'], 'at' => (int) $rRow['at'], 'count' => (int) $rRow['n']] : null;
	}

	/** Put back the logos the last apply replaced; answers how many channels. */
	public static function undoLast(): int {
		$rLast = self::lastBatch();
		if ($rLast === null) {
			return 0;
		}
		$db = self::db();
		$db->query("SELECT `stream_id`, `stream_icon` FROM `channel_matcher_undo` WHERE `batch` = ? AND `kind` = 'logo' ORDER BY `id` DESC", $rLast['batch']);
		$rIDs = [];
		foreach ((array) $db->get_rows() as $rRow) {
			$db->query('UPDATE `streams` SET `stream_icon` = ? WHERE `id` = ?', $rRow['stream_icon'], (int) $rRow['stream_id']);
			$rIDs[] = (int) $rRow['stream_id'];
		}
		$db->query('DELETE FROM `channel_matcher_undo` WHERE `batch` = ?', $rLast['batch']);
		if ($rIDs !== []) {
			EventDispatcher::dispatch(new StreamsChangedEvent(array_values(array_unique($rIDs))));
		}
		return count(array_unique($rIDs));
	}
}
