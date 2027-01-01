<?php

namespace XcVm\Module\Golive;

use XcVm\Cli\CommandInterface;
use XcVm\Core\Cluster\NodeRole;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * `golive:clock [<stream id> [auto|off|always]]` — the clock repair of a
 * golive channel (golive 0.6). Auto (the default) repairs a source whose
 * timestamps run at the wrong speed or whose audio is far from the video;
 * off never touches them; always repairs sooner and smaller errors. Without
 * arguments it lists the channels that are not on auto. The change applies
 * at the channel's next start.
 */
class GoliveClockCommand implements CommandInterface {
	use DatabaseAware;

	public const MODES = ['auto', 'off', 'always'];

	public function getName(): string {
		return 'golive:clock';
	}

	public function getDescription(): string {
		return 'Clock repair of a golive channel: golive:clock [<stream id> [auto|off|always]] (golive module)';
	}

	public function execute(array $rArgs): int {
		if (!NodeRole::mainBuild()) {
			fwrite(STDERR, "golive:clock runs on the main server; a load balancer's channels are all on auto\n");
			return 1;
		}
		$rArgs = array_values(array_filter($rArgs, static fn ($a): bool => !str_starts_with((string) $a, '-')));
		if ($rArgs === []) {
			$rRows = self::db()->fetchAll('SELECT `stream_id`, `clock_repair` FROM `golive_options` WHERE `clock_repair` <> ? ORDER BY `stream_id`', 'auto') ?: [];
			echo $rRows === [] ? "Every golive channel: auto\n" : implode('', array_map(static fn (array $r): string => $r['stream_id'] . ': ' . $r['clock_repair'] . "\n", $rRows));
			return 0;
		}
		$rID = (int) $rArgs[0];
		if ($rID <= 0) {
			fwrite(STDERR, "Usage: golive:clock [<stream id> [auto|off|always]]\n");
			return 1;
		}
		if (!isset($rArgs[1])) {
			echo $rID . ': ' . self::mode($rID) . "\n";
			return 0;
		}
		$rMode = strtolower((string) $rArgs[1]);
		if (!in_array($rMode, self::MODES, true)) {
			fwrite(STDERR, "Mode: auto, off or always\n");
			return 1;
		}
		self::set($rID, $rMode);
		echo $rID . ': ' . $rMode . " (from the channel's next start)\n";
		return 0;
	}

	/** The channel's clock repair: auto unless set; auto too when the table is not there, and on a load balancer. */
	public static function mode(int $rStreamID): string {
		if (!NodeRole::mainBuild()) {
			return 'auto'; // golive_options is in MAIN's database
		}
		try {
			$rMode = (string) self::db()->fetchValue('SELECT `clock_repair` FROM `golive_options` WHERE `stream_id` = ?', $rStreamID);
		} catch (\Throwable) {
			return 'auto';
		}
		return in_array($rMode, self::MODES, true) ? $rMode : 'auto';
	}

	public static function set(int $rStreamID, string $rMode): void {
		if ($rMode === 'auto') {
			self::db()->query('DELETE FROM `golive_options` WHERE `stream_id` = ?', $rStreamID);
			return;
		}
		self::db()->query('REPLACE INTO `golive_options` (`stream_id`, `clock_repair`) VALUES (?, ?)', $rStreamID, $rMode);
	}
}
