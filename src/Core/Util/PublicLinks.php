<?php

namespace XcVm\Core\Util;

use XcVm\Core\Config\SettingsManager;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * The public links the panel gives out for the EPG and for images: an EPG
 * link per line that carries a token of its own instead of the line's
 * username and password (`epg_token_links`, served from `epg_base_url`), and
 * the address `s:` images are served from (`images_base_url`). With those
 * settings off or empty, every method answers null and the core keeps its
 * own links. Where the database cannot be reached (an LB without one) the
 * EPG link is the core's own too.
 *
 * The token only opens the line's EPG: it plays nothing and is not the
 * line's access token. It stays as long as the line does, and changes only
 * when it is rotated.
 */
final class PublicLinks {
	use DatabaseAware;

	/** 24 random bytes, base64url without padding. */
	public const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{32}$/';

	/** @var array{0: string, 1: array{epg_tokens: bool, epg_base: string, images_base: string}}|null */
	private static ?array $rMemo = null;

	/** @return array{epg_tokens: bool, epg_base: string, images_base: string} */
	public static function settings(): array {
		$rRaw = [SettingsManager::getBool('epg_token_links'), SettingsManager::getString('epg_base_url'), SettingsManager::getString('images_base_url')];
		// validateURL() asks for every image of a long list: the addresses are
		// checked again only when the settings changed.
		$rKey = serialize($rRaw);
		if (self::$rMemo === null || self::$rMemo[0] !== $rKey) {
			self::$rMemo = [$rKey, [
				'epg_tokens' => $rRaw[0],
				'epg_base' => (string) (self::normalizeBase($rRaw[1]) ?? ''),
				'images_base' => (string) (self::normalizeBase($rRaw[2]) ?? ''),
			]];
		}
		return self::$rMemo[1];
	}

	/**
	 * The EPG link for a line, or null for the core's own. $rDefaultBase is
	 * the address the core would have used (a playlist's domain), taken when
	 * no EPG address is set.
	 */
	public static function epgUrl(array $rLine, ?string $rDefaultBase = null): ?string {
		$rSettings = self::settings();
		$rID = (int) ($rLine['id'] ?? 0);
		if (!$rSettings['epg_tokens'] || $rID <= 0) {
			return null;
		}
		$rBase = $rSettings['epg_base'] !== '' ? $rSettings['epg_base'] : self::normalizeBase((string) $rDefaultBase);
		$rToken = $rBase ? self::tokenFor($rID) : null;
		return $rToken === null ? null : $rBase . 'epg.php?t=' . $rToken;
	}

	/** The line's EPG token, made the first time it is asked for. */
	public static function tokenFor(int $rLineID): ?string {
		try {
			$db = self::db();
			for ($rTry = 0; $rTry < 3; $rTry++) {
				$db->query('SELECT `token` FROM `line_epg_tokens` WHERE `user_id` = ?', $rLineID);
				$rRow = $db->get_row();
				if (is_array($rRow) && preg_match(self::TOKEN_PATTERN, (string) ($rRow['token'] ?? '')) === 1) {
					return (string) $rRow['token'];
				}
				// IGNORE: another request made it first (same line) or, once in a
				// very long while, the token was taken (unique key): read again.
				$db->query('INSERT IGNORE INTO `line_epg_tokens` (`user_id`, `token`, `created_at`) VALUES (?, ?, ?)', $rLineID, self::newToken(), time());
			}
		} catch (\Throwable $e) {
		}
		return null;
	}

	/** The line a token opens, or null. */
	public static function lineForEpgToken(string $rToken): ?int {
		if (preg_match(self::TOKEN_PATTERN, $rToken) !== 1 || !self::settings()['epg_tokens']) {
			return null;
		}
		try {
			$db = self::db();
			$db->query('SELECT `user_id` FROM `line_epg_tokens` WHERE `token` = ?', $rToken);
			$rRow = $db->get_row();
			return is_array($rRow) && (int) ($rRow['user_id'] ?? 0) > 0 ? (int) $rRow['user_id'] : null;
		} catch (\Throwable $e) {
			return null;
		}
	}

	/** Where `s:` images are served from (ends in /), or null for each server's own address. */
	public static function imagesBase(): ?string {
		$rBase = self::settings()['images_base'];
		return $rBase !== '' ? $rBase : null;
	}

	public static function newToken(): string {
		return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
	}

	/**
	 * An address as http(s)://host[:port][/path]/, or null: no user, no query,
	 * no fragment, nothing but a host and a path.
	 */
	public static function normalizeBase(string $rURL): ?string {
		$rURL = trim($rURL);
		if ($rURL === '' || preg_match('/\s/', $rURL) === 1) {
			return null;
		}
		$rParts = parse_url($rURL);
		if (!is_array($rParts) || !in_array(strtolower($rParts['scheme'] ?? ''), ['http', 'https'], true)
			|| empty($rParts['host']) || isset($rParts['user']) || isset($rParts['pass']) || isset($rParts['query']) || isset($rParts['fragment'])
			|| preg_match('/^[A-Za-z0-9.-]+$|^\[[0-9A-Fa-f:.]+\]$/', $rParts['host']) !== 1) {
			return null;
		}
		$rPath = (string) ($rParts['path'] ?? '');
		if (preg_match('#^[A-Za-z0-9._~/-]*$#', $rPath) !== 1 || strpos($rPath, '..') !== false) {
			return null;
		}
		return strtolower($rParts['scheme']) . '://' . $rParts['host'] . (isset($rParts['port']) ? ':' . (int) $rParts['port'] : '') . rtrim($rPath, '/') . '/';
	}
}
