<?php

namespace XcVm\Module\SourceHealth;

use XcVm\Core\Util\AtomicFile;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * Old stream IDs pointed at new ones.
 *
 * A stream deleted and created again gets a new ID; every playlist and every
 * restream panel that holds the old one keeps asking for it, and the panel
 * refuses it as NOT_IN_BOUQUET (an ID that no longer exists is in no
 * bouquet). An alias has the panel's nginx turn a request for the old ID into
 * one for the new before anything else reads it: /live/u/p/OLD.ts becomes
 * /live/u/p/NEW.ts, and the panel then checks the line, its bouquet and its
 * limit as for any request. Nothing is let through that the line could not
 * open with the new ID.
 *
 * The rules live in conf/stream_aliases.conf, which conf/custom.conf (empty
 * as shipped, included ahead of the panel's own rewrites) includes. An update
 * of the panel may put custom.conf back empty: the cron puts the include back.
 * Every change is checked with `nginx -t` and undone when nginx refuses it.
 */
final class StreamAliases {
	use DatabaseAware;

	public const FILE = 'stream_aliases.conf';
	public const CUSTOM = 'custom.conf';
	public const INCLUDE = 'include stream_aliases.conf;   # Source Health: old stream IDs (Source Audit > Old IDs)';
	/** How far back refused requests for deleted IDs are counted. */
	public const WINDOW_SEC = 7 * 86400;

	/** @var callable|null test seam: fn(list<string> $argv): array{0:int, 1:string} */
	public static $rRunner = null;

	/** The nginx rules for these aliases. PURE. @param array<int, int> $rAliases old id => new id */
	public static function render(array $rAliases): string {
		ksort($rAliases);
		$rOut = "# Written by the Source Health module (Source Audit > Old IDs). Do not edit: it is rewritten.\n";
		foreach ($rAliases as $rOld => $rNew) {
			$rOut .= 'rewrite "^/(live/)?([^/]+)/([^/]+)/' . (int) $rOld . '(\.[A-Za-z0-9]+)?$" /$1$2/$3/' . (int) $rNew . '$4;' . "\n";
		}
		return $rOut;
	}

	/**
	 * Why an alias may not be made, or null. PURE.
	 *
	 * @param array<int, array{id:int, type:int, name:string}> $rStreams every stream by id
	 * @param array<int, int> $rAliases the aliases there are
	 */
	public static function refuse(int $rOld, int $rNew, array $rStreams, array $rAliases): ?string {
		return match (true) {
			$rOld <= 0 || $rNew <= 0              => 'both IDs are needed',
			$rOld === $rNew                       => 'the two IDs are the same',
			isset($rStreams[$rOld])               => 'stream #' . $rOld . ' still exists: only the ID of a deleted stream can be pointed elsewhere',
			!isset($rStreams[$rNew])              => 'there is no stream #' . $rNew,
			!in_array($rStreams[$rNew]['type'], [1, 3, 4], true) => 'stream #' . $rNew . ' is not a live channel or radio',
			isset($rAliases[$rNew])               => '#' . $rNew . ' is itself an old ID',
			default                               => null,
		};
	}

	/** @return array<int, int> old id => new id */
	public static function all(): array {
		$rOut = [];
		foreach (self::db()->fetchAll('SELECT `old_id`, `new_id` FROM `source_health_aliases`') ?: [] as $r) {
			$rOut[(int) $r['old_id']] = (int) $r['new_id'];
		}
		return $rOut;
	}

	/** @return list<array{old_id:int, new_id:int, created_at:int, user_id:?int}> */
	public static function rows(): array {
		return array_map(static fn (array $r): array => ['old_id' => (int) $r['old_id'], 'new_id' => (int) $r['new_id'], 'created_at' => (int) $r['created_at'], 'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null],
			self::db()->fetchAll('SELECT * FROM `source_health_aliases` ORDER BY `created_at` DESC') ?: []);
	}

	/**
	 * Point an old ID at a stream, and put the rules in place.
	 *
	 * @return array{ok:bool, error:string}
	 */
	public static function add(int $rOld, int $rNew, ?int $rUserID, int $rNow, ?string $rConfDir = null): array {
		$rWhy = self::refuse($rOld, $rNew, self::streams(), self::all());
		if ($rWhy !== null) {
			return ['ok' => false, 'error' => $rWhy];
		}
		// Aliases that pointed at the old ID now point at the new one: no chains.
		self::db()->query('UPDATE `source_health_aliases` SET `new_id` = ? WHERE `new_id` = ?', $rNew, $rOld);
		self::db()->query('REPLACE INTO `source_health_aliases` (`old_id`, `new_id`, `created_at`, `user_id`) VALUES (?, ?, ?, ?)', $rOld, $rNew, $rNow, $rUserID);
		$r = self::apply($rConfDir);
		if (!$r['ok']) {
			self::db()->query('DELETE FROM `source_health_aliases` WHERE `old_id` = ?', $rOld);
			self::apply($rConfDir);
		}
		return ['ok' => $r['ok'], 'error' => $r['error']];
	}

	/** @return array{ok:bool, error:string} */
	public static function remove(int $rOld, ?string $rConfDir = null): array {
		self::db()->query('DELETE FROM `source_health_aliases` WHERE `old_id` = ?', $rOld);
		$r = self::apply($rConfDir);
		return ['ok' => $r['ok'], 'error' => $r['error']];
	}

	/**
	 * Write the rules and the include, check them with `nginx -t`, reload.
	 * When nginx refuses them, both files are put back as they were.
	 *
	 * @return array{ok:bool, changed:bool, reloaded:bool, error:string}
	 */
	public static function apply(?string $rConfDir = null): array {
		$rConf = rtrim($rConfDir ?? self::confDir(), '/') . '/';
		$rWant = [self::FILE => self::render(self::all())];
		$rCustom = is_file($rConf . self::CUSTOM) ? (string) file_get_contents($rConf . self::CUSTOM) : '';
		$rWant[self::CUSTOM] = str_contains($rCustom, 'include ' . self::FILE) ? $rCustom : rtrim($rCustom) . ($rCustom !== '' ? "\n" : '') . self::INCLUDE . "\n";
		$rBefore = [];
		foreach ($rWant as $rFile => $rContent) {
			$rOld = is_file($rConf . $rFile) ? (string) file_get_contents($rConf . $rFile) : null;
			if ($rOld === $rContent) {
				continue;
			}
			$rBefore[$rFile] = $rOld;
			if (!AtomicFile::write($rConf . $rFile, $rContent, 0644)) {
				self::restore($rConf, $rBefore);
				return ['ok' => false, 'changed' => false, 'reloaded' => false, 'error' => 'cannot write ' . $rConf . $rFile];
			}
		}
		if ($rBefore === []) {
			return ['ok' => true, 'changed' => false, 'reloaded' => false, 'error' => ''];
		}
		$rBin = dirname($rConf) . '/sbin/nginx';
		[$rCode, $rText] = self::run([$rBin, '-t', '-c', $rConf . 'nginx.conf']);
		if ($rCode !== 0) {
			self::restore($rConf, $rBefore);
			return ['ok' => false, 'changed' => false, 'reloaded' => false, 'error' => 'nginx refused the rules, nothing was changed: ' . trim($rText)];
		}
		[$rCode, $rText] = self::run([$rBin, '-s', 'reload', '-c', $rConf . 'nginx.conf']);
		return ['ok' => $rCode === 0, 'changed' => true, 'reloaded' => $rCode === 0,
			'error' => $rCode === 0 ? '' : 'the rules are written and valid, but nginx did not reload (' . trim($rText) . '): they take effect at its next reload or restart'];
	}

	/** The cron: put the include back after an update emptied custom.conf. @return bool whether anything was written */
	public static function heal(?string $rConfDir = null): bool {
		$rConf = rtrim($rConfDir ?? self::confDir(), '/') . '/';
		if (self::all() === [] && !is_file($rConf . self::FILE)) {
			return false;
		}
		$r = self::apply($rConfDir);
		if (!$r['ok']) {
			error_log('source-health: stream aliases: ' . $r['error']);
		}
		return $r['changed'];
	}

	/**
	 * Deleted stream IDs still asked for: refused as NOT_IN_BOUQUET in the
	 * window, by how many requests and lines, and the lines that ask most.
	 *
	 * @return list<array{stream_id:int, requests:int, lines:int, last:int, names:list<string>}>
	 */
	public static function orphanRequests(int $rNow): array {
		$rRows = self::db()->fetchAll(
			"SELECT l.`stream_id`, COUNT(*) AS `n`, COUNT(DISTINCT l.`user_id`) AS `lines`, MAX(l.`date`) AS `last`
			 FROM `lines_logs` l LEFT JOIN `streams` s ON s.`id` = l.`stream_id`
			 WHERE l.`client_status` = 'NOT_IN_BOUQUET' AND l.`date` >= ? AND l.`stream_id` > 0 AND s.`id` IS NULL
			 GROUP BY l.`stream_id` ORDER BY `n` DESC LIMIT 200",
			$rNow - self::WINDOW_SEC
		) ?: [];
		$rOut = [];
		foreach ($rRows as $r) {
			$rNames = self::db()->fetchColumn(
				"SELECT u.`username` FROM `lines_logs` l JOIN `lines` u ON u.`id` = l.`user_id` WHERE l.`stream_id` = ? AND l.`client_status` = 'NOT_IN_BOUQUET' AND l.`date` >= ? GROUP BY u.`username` ORDER BY COUNT(*) DESC LIMIT 3",
				(int) $r['stream_id'], $rNow - self::WINDOW_SEC
			) ?: [];
			$rOut[] = ['stream_id' => (int) $r['stream_id'], 'requests' => (int) $r['n'], 'lines' => (int) $r['lines'], 'last' => (int) $r['last'], 'names' => array_map('strval', $rNames)];
		}
		return $rOut;
	}

	/** @return array<int, array{id:int, type:int, name:string}> */
	public static function streams(): array {
		$rOut = [];
		foreach (self::db()->fetchAll('SELECT `id`, `type`, `stream_display_name` FROM `streams`') ?: [] as $r) {
			$rOut[(int) $r['id']] = ['id' => (int) $r['id'], 'type' => (int) $r['type'], 'name' => SourceHealthRepository::raw((string) $r['stream_display_name'])];
		}
		return $rOut;
	}

	private static function confDir(): string {
		return (defined('MAIN_HOME') ? MAIN_HOME : '/home/xc_vm/') . 'bin/nginx/conf/';
	}

	/** @param array<string, ?string> $rBefore */
	private static function restore(string $rConf, array $rBefore): void {
		foreach ($rBefore as $rFile => $rContent) {
			if ($rContent === null) {
				@unlink($rConf . $rFile);
			} else {
				AtomicFile::write($rConf . $rFile, $rContent, 0644);
			}
		}
	}

	/** @param list<string> $rArgv @return array{0:int, 1:string} */
	private static function run(array $rArgv): array {
		if (self::$rRunner !== null) {
			$r = (self::$rRunner)($rArgv);
			return [(int) ($r[0] ?? 1), (string) ($r[1] ?? '')];
		}
		if (!is_executable($rArgv[0])) {
			return [127, $rArgv[0] . ' is not executable'];
		}
		$rProc = proc_open($rArgv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rPipes);
		if (!is_resource($rProc)) {
			return [127, 'cannot run ' . $rArgv[0]];
		}
		$rText = (string) stream_get_contents($rPipes[1]) . (string) stream_get_contents($rPipes[2]);
		fclose($rPipes[1]);
		fclose($rPipes[2]);
		return [proc_close($rProc), $rText];
	}
}
