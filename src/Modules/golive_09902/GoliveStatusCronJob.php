<?php

namespace XcVm\Module\Golive;

use XcVm\Cli\CommandInterface;
use XcVm\Cli\CronTrait;
use XcVm\Core\Cluster\NodeRole;
use XcVm\Domain\Stream\ConnectionTracker;
use XcVm\Domain\Stream\StreamProcess;
use XcVm\Domain\Stream\StreamSource;
use XcVm\Infrastructure\Database\DatabaseAware;
use XcVm\Infrastructure\Redis\RedisManager;

/**
 * `cron:golive_status` — every minute. On MAIN: what golive's engines said
 * about their sources (TMP_PATH golive/<id>.status.json, golive 0.5). A
 * switch to another source goes to the stream log (SOURCE_SWITCH, once), and
 * the panel's current source follows the source the engine plays, so Manage
 * Streams shows the right one. A loop found on a source (0.7.1) goes to the
 * stream log too (SOURCE_LOOP when it starts, SOURCE_LOOP_END when it is over),
 * where Overview finds it. On a load balancer (0.9) it only removes the files
 * of channels that left the node. Runs as xc_vm.
 */
class GoliveStatusCronJob implements CommandInterface {
	use CronTrait;
	use DatabaseAware;

	public function getName(): string {
		return 'cron:golive_status';
	}

	public function getDescription(): string {
		return 'Cron: report the source switches of golive engines (golive module)';
	}

	public function execute(array $rArgs): int {
		if ((posix_getpwuid(posix_geteuid())['name'] ?? null) === 'root') {
			passthru('sudo -u xc_vm ' . escapeshellarg(PHP_BIN) . ' ' . escapeshellarg(MAIN_HOME . 'console.php') . ' ' . $this->getName(), $rCode);
			return (int) $rCode;
		}
		if (!$this->assertRunAsXcVm()) {
			return 1;
		}
		if (!NodeRole::mainBuild()) {
			self::cleanNode(time());
			return 0;
		}
		if (!NodeRole::isMain()) {
			return 0;
		}
		$this->initCron('XC_VM[golive status]');
		self::report();
		return 0;
	}

	/** How long a channel's files stay on a load balancer that no longer runs it. */
	public const NODE_KEEP = 86400;

	/**
	 * On a load balancer: the files of channels that left this node. The config
	 * holds the provider account, and the stream's deletion is only heard on MAIN.
	 * Returns how many channels were cleaned.
	 */
	public static function cleanNode(int $rNow): int {
		$rCleaned = 0;
		foreach (glob(TMP_PATH . 'golive/*.json') ?: [] as $rFile) {
			if (!preg_match('~/(\d+)\.json$~', $rFile, $m) || $rNow - (int) @filemtime($rFile) < self::NODE_KEEP) {
				continue;
			}
			try {
				$rGone = StreamSource::serverRow((int) $m[1]) === null;
			} catch (\Throwable) {
				continue; // not known: keep them
			}
			if ($rGone) {
				GoliveDriver::removeFiles((int) $m[1]);
				$rCleaned++;
			}
		}
		return $rCleaned;
	}

	/** Every engine's status file: returns how many switches were logged now. */
	public static function report(): int {
		$rLogged = 0;
		foreach (glob(TMP_PATH . 'golive/*.status.json') ?: [] as $rFile) {
			if (!preg_match('~/(\d+)\.status\.json$~', $rFile, $m)) {
				continue;
			}
			$rStatus = json_decode((string) @file_get_contents($rFile), true);
			if (!is_array($rStatus)) {
				continue;
			}
			if (is_array($rStatus['loop'] ?? null)) {
				try {
					$rLogged += self::loop((int) $m[1], $rStatus['loop'], time());
				} catch (\Throwable) {
					// before 0.7.1 the table is not there (module not migrated yet)
				}
			}
			if ((int) ($rStatus['switches'] ?? 0) > 0) {
				$rLogged += self::one((int) $m[1], $rStatus, $rFile . '.seen');
				try {
					self::maybeBack((int) $m[1], $rStatus, time());
				} catch (\Throwable) {
					// Source Health or the connection store not readable: stay where it is
				}
			}
		}
		try {
			self::closeStale(time());
		} catch (\Throwable) {
		}
		return $rLogged;
	}

	/** @param array{source?:string, last?:array{at:int,from:string,to:string,why:string}} $rStatus */
	public static function one(int $rStreamId, array $rStatus, string $rSeenFile): int {
		$rLast = $rStatus['last'] ?? null;
		$rLogged = 0;
		if (is_array($rLast) && (int) ($rLast['at'] ?? 0) > (int) @file_get_contents($rSeenFile)) {
			StreamProcess::streamLog($rStreamId, (int) SERVER_ID, 'SOURCE_SWITCH', self::line($rLast));
			@file_put_contents($rSeenFile, (string) (int) $rLast['at']);
			$rLogged = 1;
		}
		$rSource = self::sourceFor($rStreamId, (string) ($rStatus['source'] ?? ''));
		if ($rSource !== null) {
			self::db()->query('UPDATE `streams_servers` SET `current_source` = ? WHERE `stream_id` = ? AND `server_id` = ? AND (`current_source` IS NULL OR `current_source` <> ?);', $rSource, $rStreamId, (int) SERVER_ID, $rSource);
		}
		return $rLogged;
	}

	/**
	 * A loop golive found (0.7.1), kept in `golive_loops` for Overview (a row per
	 * loop: open while `ended` is 0) and logged on the stream: SOURCE_LOOP once
	 * when it starts, SOURCE_LOOP_END once when it is over (new pictures again, or
	 * golive left the source). Returns how many lines were logged.
	 *
	 * @param array{since?:int, source?:string, msg?:string, switched_to?:string, ended?:int} $rLoop
	 */
	public static function loop(int $rStreamId, array $rLoop, int $rNow): int {
		$rSince = (int) ($rLoop['since'] ?? 0);
		if ($rSince <= 0) {
			return 0;
		}
		$db = self::db();
		$rRow = $db->fetchAll('SELECT `ended` FROM `golive_loops` WHERE `stream_id` = ? AND `server_id` = ? AND `since` = ?', $rStreamId, (int) SERVER_ID, $rSince)[0] ?? null;
		$rLines = self::loopLines($rLoop, $rRow !== null, $rRow !== null && (int) $rRow['ended'] > 0);
		$db->query(
			'INSERT INTO `golive_loops` (`stream_id`, `server_id`, `since`, `source`, `msg`, `switched_to`, `ended`, `seen`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
			. ' ON DUPLICATE KEY UPDATE `msg` = VALUES(`msg`), `switched_to` = VALUES(`switched_to`), `ended` = VALUES(`ended`), `seen` = VALUES(`seen`)',
			$rStreamId, (int) SERVER_ID, $rSince, mb_substr((string) ($rLoop['source'] ?? ''), 0, 32), mb_substr((string) ($rLoop['msg'] ?? ''), 0, 190),
			mb_substr((string) ($rLoop['switched_to'] ?? ''), 0, 32), (int) ($rLoop['ended'] ?? 0), $rNow
		);
		foreach ($rLines as $rAction => $rLine) {
			StreamProcess::streamLog($rStreamId, (int) SERVER_ID, $rAction, $rLine);
		}
		return count($rLines);
	}

	/**
	 * Loops still open whose engine no longer reports them (the channel stopped or
	 * restarted while looping) end when they were last seen; rows older than 7 days go.
	 */
	public static function closeStale(int $rNow): void {
		$db = self::db();
		$db->query('UPDATE `golive_loops` SET `ended` = `seen` WHERE `server_id` = ? AND `ended` = 0 AND `seen` < ?', (int) SERVER_ID, $rNow - 180);
		$db->query('DELETE FROM `golive_loops` WHERE `since` < ?', $rNow - 7 * 86400);
	}

	/**
	 * What to log for a loop, given what was logged before. PURE.
	 *
	 * @return array<string,string> action => line (labels only, never a URL)
	 */
	public static function loopLines(array $rLoop, bool $rStartLogged, bool $rEndLogged): array {
		$rSource = (string) ($rLoop['source'] ?? '?');
		$rTo = (string) ($rLoop['switched_to'] ?? '');
		$rEnded = (int) ($rLoop['ended'] ?? 0) > 0;
		$rLines = [];
		if (!$rStartLogged) {
			$rLines['SOURCE_LOOP'] = $rSource . ': ' . (string) ($rLoop['msg'] ?? 'looping')
				. ($rTo !== '' ? '; switched to ' . $rTo : ($rEnded ? '' : '; no other source, stayed on it'));
		}
		if ($rEnded && !$rEndLogged) {
			$rLines['SOURCE_LOOP_END'] = $rTo !== '' ? $rSource . ': left for ' . $rTo : $rSource . ': new pictures again';
		}
		return $rLines;
	}

	/** After a switch the first source is not asked for again before this (it fails again, or the engine just left it). */
	public const BACK_AFTER = 600;

	/**
	 * golive 0.8: a channel playing another source than its first goes back to it
	 * when nobody watches (nobody sees the switch) and Source Health finds the first
	 * source fine. The request is a file the engine reads within 5 s.
	 */
	public static function maybeBack(int $rStreamId, array $rStatus, int $rNow): bool {
		$rPath = GoliveDriver::backPath($rStreamId);
		if (is_file($rPath)) {
			return false;
		}
		// 0.8.2: the engine says where it can go back to; an older engine: its config
		if (isset($rStatus['back_to']) && is_array($rStatus['back_to'])) {
			$rLabels = array_values(array_map('strval', $rStatus['back_to']));
		} else {
			$rConfig = json_decode((string) @file_get_contents(GoliveDriver::configPath($rStreamId)), true);
			$rLabels = array_column((array) ($rConfig['failover']['sources'] ?? []), 'label');
		}
		$db = self::db();
		$rRunning = (int) ($db->fetchAll('SELECT `pid` FROM `streams_servers` WHERE `stream_id` = ? AND `server_id` = ?', $rStreamId, (int) SERVER_ID)[0]['pid'] ?? 0) > 0;
		$rFirst = $db->fetchAll('SELECT `excluded`, `status` FROM `source_health_scores` WHERE `stream_id` = ? AND `position` = 0', $rStreamId)[0] ?? null;
		$rViewers = self::viewers($rStreamId);
		if (!self::shouldGoBack($rStatus, $rLabels, $rRunning, $rFirst, $rViewers, $rNow)) {
			return false;
		}
		return @file_put_contents($rPath, "source 1\n") !== false;
	}

	/**
	 * PURE: go back to source 1 now? On another source, switching on, source 1 in
	 * the engine's list, the last switch and the last failed way back (0.8.2)
	 * BACK_AFTER ago, the channel running, Source
	 * Health finding source 1 fine (not excluded, audit ok) and no viewer (null:
	 * not known, which is not "nobody").
	 *
	 * @param list<string> $rLabels the labels of the engine's failover list
	 * @param array{excluded?:mixed,status?:mixed}|null $rFirst source 1's row in source_health_scores
	 */
	public static function shouldGoBack(array $rStatus, array $rLabels, bool $rRunning, ?array $rFirst, ?int $rViewers, int $rNow): bool {
		return ($rStatus['source'] ?? '') !== 'source 1'
			&& ($rStatus['switching'] ?? false) === true
			&& in_array('source 1', $rLabels, true)
			&& $rNow - (int) ($rStatus['last']['at'] ?? 0) >= self::BACK_AFTER
			&& $rNow - (int) ($rStatus['back_failed']['at'] ?? 0) >= self::BACK_AFTER
			&& $rRunning
			&& $rFirst !== null && (int) ($rFirst['excluded'] ?? 1) === 0 && (string) ($rFirst['status'] ?? '') === 'ok'
			&& $rViewers === 0;
	}

	/** Viewers of the channel on this server plus servers restreaming it from here; null when not known. */
	private static function viewers(int $rStreamId): ?int {
		$rRestreams = (int) (ConnectionTracker::attachedRestreamCounts([$rStreamId], (int) SERVER_ID)[$rStreamId] ?? 0);
		if (RedisManager::instance() instanceof \Redis) {
			$rCounts = ConnectionTracker::streamViewerCounts([$rStreamId], (int) SERVER_ID);
			return $rCounts === null ? null : (int) ($rCounts[$rStreamId] ?? 0) + $rRestreams;
		}
		return (int) (ConnectionTracker::onlineClientCounts([$rStreamId], (int) SERVER_ID)[$rStreamId] ?? 0) + $rRestreams;
	}

	/** "source 1 -> source 3 (HTTP 404)": labels only, never a URL. PURE. */
	public static function line(array $rLast): string {
		return (string) ($rLast['from'] ?? '?') . ' -> ' . (string) ($rLast['to'] ?? '?') . ' (' . (string) ($rLast['why'] ?? 'lost') . ')';
	}

	/** The stream's source a "source N" label names, as the panel lists it. */
	private static function sourceFor(int $rStreamId, string $rLabel): ?string {
		if (!preg_match('/^source (\d+)$/', $rLabel, $m)) {
			return null;
		}
		$db = self::db();
		$db->query('SELECT `stream_source` FROM `streams` WHERE `id` = ?;', $rStreamId);
		$rSources = json_decode((string) ($db->get_row()['stream_source'] ?? ''), true);
		$rSource = is_array($rSources) ? ($rSources[(int) $m[1] - 1] ?? null) : null;
		return is_string($rSource) ? $rSource : null;
	}
}
