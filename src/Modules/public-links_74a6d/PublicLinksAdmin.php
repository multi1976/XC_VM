<?php

namespace XcVm\Module\PublicLinks;

use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Events\EventDispatcher;
use XcVm\Core\Events\Settings\SettingsChangedEvent;
use XcVm\Core\Events\Stream\StreamsChangedEvent;
use XcVm\Core\Util\ImageUtils;
use XcVm\Core\Util\PublicLinks;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * What the Public Links page reads and changes: the three settings, the EPG
 * tokens (counted and rotated) and the channel icons (counted, and the ones
 * on other hosts copied to this panel).
 */
final class PublicLinksAdmin {
	use DatabaseAware;

	/** Live channels, created channels and radio: the streams with a channel icon. */
	private const ICON_TYPES = '1, 3, 4';

	/**
	 * Store the settings. An address that is not a plain http(s) address is
	 * refused, with the field it came from.
	 *
	 * @return array{ok: bool, field?: string}
	 */
	public static function save(bool $rEpgTokens, string $rEpgBase, string $rImagesBase): array {
		$rStored = [];
		foreach (['epg_base_url' => $rEpgBase, 'images_base_url' => $rImagesBase] as $rKey => $rValue) {
			$rValue = trim($rValue);
			$rNormal = $rValue === '' ? '' : PublicLinks::normalizeBase($rValue);
			if ($rNormal === null) {
				return ['ok' => false, 'field' => $rKey];
			}
			$rStored[$rKey] = $rNormal;
		}
		$rStored = ['epg_token_links' => $rEpgTokens ? 1 : 0] + $rStored;
		$rPrevious = SettingsManager::getAll();
		$db = self::db();
		if (!$db->query('UPDATE `settings` SET `epg_token_links` = ?, `epg_base_url` = ?, `images_base_url` = ?', $rStored['epg_token_links'], $rStored['epg_base_url'], $rStored['images_base_url'])) {
			return ['ok' => false];
		}
		if (defined('CACHE_TMP_PATH')) {
			SettingsManager::clearCache();
		}
		SettingsManager::set(array_merge($rPrevious, $rStored));
		// The nodes get the new values with their settings replica.
		EventDispatcher::dispatch(new SettingsChangedEvent($rPrevious, array_merge($rPrevious, $rStored), (int) ($GLOBALS['rUserInfo']['id'] ?? 0), microtime(true)));
		return ['ok' => true];
	}

	/** @return array{tokens: int, lines: int} */
	public static function tokenCounts(): array {
		$db = self::db();
		$db->query('SELECT (SELECT COUNT(*) FROM `line_epg_tokens`) AS `tokens`, (SELECT COUNT(*) FROM `lines`) AS `lines`');
		$rRow = $db->get_row() ?: [];
		return ['tokens' => (int) ($rRow['tokens'] ?? 0), 'lines' => (int) ($rRow['lines'] ?? 0)];
	}

	/**
	 * Give one line (by username) or every line a new EPG token: the old link
	 * stops working at once, the new one is made the next time it is asked
	 * for (a playlist, the lines page). Answers how many tokens went, or null
	 * for a username no line has.
	 */
	public static function rotate(?string $rUsername): ?int {
		$db = self::db();
		if ($rUsername === null) {
			$db->query('SELECT COUNT(*) AS `n` FROM `line_epg_tokens`');
			$rCount = (int) (($db->get_row() ?: [])['n'] ?? 0);
			$db->query('DELETE FROM `line_epg_tokens`');
			return $rCount;
		}
		$db->query('SELECT `id` FROM `lines` WHERE `username` = ? LIMIT 1', $rUsername);
		$rLine = $db->get_row();
		if (!is_array($rLine) || empty($rLine['id'])) {
			return null;
		}
		$db->query('SELECT COUNT(*) AS `n` FROM `line_epg_tokens` WHERE `user_id` = ?', (int) $rLine['id']);
		$rCount = (int) (($db->get_row() ?: [])['n'] ?? 0);
		$db->query('DELETE FROM `line_epg_tokens` WHERE `user_id` = ?', (int) $rLine['id']);
		return $rCount;
	}

	/**
	 * The channel icons: how many are empty, kept on a server of the panel
	 * (by server) or on another host (the hosts with the most first).
	 *
	 * @param array<int, string> $rServerNames server id => name
	 * @return array{total: int, empty: int, local: array<string, int>, external: int, hosts: array<string, int>}
	 */
	public static function iconStats(array $rServerNames): array {
		$db = self::db();
		$db->query('SELECT `stream_icon` FROM `streams` WHERE `type` IN (' . self::ICON_TYPES . ')');
		$rStats = ['total' => 0, 'empty' => 0, 'local' => [], 'external' => 0, 'hosts' => []];
		foreach ((array) $db->get_rows() as $rRow) {
			$rIcon = trim((string) ($rRow['stream_icon'] ?? ''));
			$rStats['total']++;
			if ($rIcon === '') {
				$rStats['empty']++;
			} elseif (preg_match('/^s:(\d+):/', $rIcon, $rMatch) === 1) {
				$rName = $rServerNames[(int) $rMatch[1]] ?? ('server #' . $rMatch[1]);
				$rStats['local'][$rName] = ($rStats['local'][$rName] ?? 0) + 1;
			} else {
				$rStats['external']++;
				$rHost = strtolower((string) parse_url($rIcon, PHP_URL_HOST));
				$rHost = $rHost !== '' ? $rHost : '(not an address)';
				$rStats['hosts'][$rHost] = ($rStats['hosts'][$rHost] ?? 0) + 1;
			}
		}
		arsort($rStats['hosts']);
		$rStats['hosts'] = array_slice($rStats['hosts'], 0, 10, true);
		return $rStats;
	}

	/**
	 * Copy the next channel icons that live on other hosts to this panel,
	 * in id order after $rAfter, and point their channels at the copies. An
	 * icon that could not be fetched, or is not a jpg or png, keeps its
	 * address. $rFetch stands in for ImageUtils::downloadImages in tests.
	 *
	 * @param (callable(list<string>): array<string, string>)|null $rFetch
	 * @return array{next: int|null, seen: int, copied: int, kept: list<array{id: int, name: string, icon: string}>}
	 */
	public static function copyIcons(int $rAfter, int $rLimit = 25, ?callable $rFetch = null): array {
		$db = self::db();
		$db->query("SELECT `id`, `stream_display_name`, `stream_icon` FROM `streams` WHERE `type` IN (" . self::ICON_TYPES . ") AND `id` > ? AND `stream_icon` LIKE 'http%' ORDER BY `id` LIMIT " . max(1, min(100, $rLimit)), $rAfter);
		$rRows = (array) $db->get_rows();
		if ($rRows === []) {
			return ['next' => null, 'seen' => 0, 'copied' => 0, 'kept' => []];
		}
		$rIcons = array_values(array_unique(array_map(static fn (array $r): string => (string) $r['stream_icon'], $rRows)));
		$rCopies = $rFetch !== null ? $rFetch($rIcons) : ImageUtils::downloadImages($rIcons);
		$rCopied = [];
		$rKept = [];
		foreach ($rRows as $rRow) {
			$rIcon = (string) $rRow['stream_icon'];
			$rCopy = (string) ($rCopies[$rIcon] ?? $rIcon);
			if (strpos($rCopy, 's:') === 0) {
				// Only if no one changed the icon meanwhile.
				$db->query('UPDATE `streams` SET `stream_icon` = ? WHERE `id` = ? AND `stream_icon` = ?', $rCopy, (int) $rRow['id'], $rIcon);
				$rCopied[] = (int) $rRow['id'];
			} else {
				$rKept[] = ['id' => (int) $rRow['id'], 'name' => (string) $rRow['stream_display_name'], 'icon' => $rIcon];
			}
		}
		if ($rCopied !== []) {
			EventDispatcher::dispatch(new StreamsChangedEvent($rCopied));
		}
		return ['next' => (int) end($rRows)['id'], 'seen' => count($rRows), 'copied' => count($rCopied), 'kept' => $rKept];
	}
}
