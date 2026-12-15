<?php

namespace XcVm\Module\RestreamWatch;

use XcVm\Cli\CommandInterface;
use XcVm\Cli\CronTrait;
use XcVm\Core\Cluster\NodeRole;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * `cron:restream_watch` — every minute, MAIN only: the new refusals of the
 * protected restreamer lines, and what to do with their new addresses
 * (RestreamWatchService::run); then the other lines' alerts: restream tools,
 * resale, hidden restreamers (RestreamWatchOthers::run). Runs as xc_vm.
 */
class RestreamWatchCronJob implements CommandInterface {
	use CronTrait;
	use DatabaseAware;

	public function getName(): string {
		return 'cron:restream_watch';
	}

	public function getDescription(): string {
		return 'Cron: new addresses of protected restreamer lines (restream-watch module)';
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
		$this->initCron('XC_VM[restream watch]');
		$rNow = time();
		$rOut = RestreamWatchService::run($rNow);
		try {
			$rOut += RestreamWatchOthers::run($rNow, RestreamWatchService::config());
		} catch (\Throwable $e) {
			error_log('restream-watch other lines: ' . $e->getMessage()); // before 0.2.0 is migrated the tables are not there
		}
		if (array_sum($rOut) > 0) {
			echo json_encode($rOut) . "\n";
		}
		return 0;
	}
}
