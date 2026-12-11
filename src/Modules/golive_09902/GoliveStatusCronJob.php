<?php

namespace XcVm\Module\Golive;

use XcVm\Cli\CommandInterface;
use XcVm\Cli\CronTrait;
use XcVm\Core\Cluster\NodeRole;
use XcVm\Domain\Stream\StreamProcess;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * `cron:golive_status` — every minute, MAIN only: what golive's engines said
 * about their sources (TMP_PATH golive/<id>.status.json, golive 0.5). A
 * switch to another source goes to the stream log (SOURCE_SWITCH, once), and
 * the panel's current source follows the source the engine plays, so Manage
 * Streams shows the right one. Runs as xc_vm.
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
		if (!NodeRole::isMain()) {
			return 0;
		}
		$this->initCron('XC_VM[golive status]');
		self::report();
		return 0;
	}

	/** Every engine's status file: returns how many switches were logged now. */
	public static function report(): int {
		$rLogged = 0;
		foreach (glob(TMP_PATH . 'golive/*.status.json') ?: [] as $rFile) {
			if (!preg_match('~/(\d+)\.status\.json$~', $rFile, $m)) {
				continue;
			}
			$rStatus = json_decode((string) @file_get_contents($rFile), true);
			if (!is_array($rStatus) || (int) ($rStatus['switches'] ?? 0) === 0) {
				continue;
			}
			$rLogged += self::one((int) $m[1], $rStatus, $rFile . '.seen');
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
