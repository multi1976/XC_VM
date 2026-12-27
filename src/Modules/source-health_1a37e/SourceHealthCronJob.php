<?php

namespace XcVm\Module\SourceHealth;

use XcVm\Cli\CommandInterface;
use XcVm\Cli\CronTrait;
use XcVm\Core\Cluster\NodeRole;
use XcVm\Streaming\Codec\FfmpegPaths;

/**
 * `cron:source_health` — CLI wrapper of SourceHealthCron and SourceProber (every 5 minutes, MAIN only).
 * Runs as xc_vm; started as root (from root's crontab) it re-runs itself as xc_vm.
 */
class SourceHealthCronJob implements CommandInterface {
	use CronTrait;

	public function getName(): string {
		return 'cron:source_health';
	}

	public function getDescription(): string {
		return 'Cron: record the fingerprint of every source on air (Source Health module)';
	}

	public function execute(array $rArgs): int {
		// Module cron lines land in root's crontab (StartupCommand::installRootCrontab()
		// writes them without `sudo -u`), so a root run hands itself over to the
		// panel user instead of refusing.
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
		$this->initCron('XC_VM[Source Health]');
		SourceHealthCron::run(time());
		// golive's lines of the errors, before anything below reads them.
		GoliveLines::sync(time());
		// Active probes of the streams the admin opted in (none by default).
		SourceProber::run(time(), (string) FfmpegPaths::probe(), (string) FfmpegPaths::cpu());
		// Source Audit: a light check of every source of every live stream, a few at a time.
		SourceAudit::run(time());
		SourceActions::prune(time());
		// Since 0.9.2 a golive:// source is kept under its http(s) key: move once what was kept under the raw one.
		if (SourceHealthRepository::setting('rekeyed') !== '0.9.2') {
			SourceHealthRepository::rekey();
			SourceHealthRepository::setSetting('rekeyed', '0.9.2');
		}
		// Loops: sources whose server pulls the same stream from this panel (resolved every 15 min).
		LoopGuard::run(time());
		// Old stream IDs: put the nginx include back if a panel update emptied custom.conf.
		StreamAliases::heal();
		SourceSnapshot::prune(time());
		// Auto-rank in shadow mode: a few probes of its own (proposed sources, backups with no
		// profile yet), then which source it would put first and in what order. Changes nothing.
		AutoProbe::run(time(), (string) FfmpegPaths::probe(), (string) FfmpegPaths::cpu());
		AutoRank::run(time());
		return 0;
	}
}
