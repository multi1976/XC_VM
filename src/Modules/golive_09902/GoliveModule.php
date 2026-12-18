<?php

namespace XcVm\Module\Golive;

use XcVm\Cli\CommandRegistry;
use XcVm\Core\Events\ListensTo;
use XcVm\Core\Events\Stream\StreamsDeletedEvent;
use XcVm\Core\Module\BaseModule;
use XcVm\Infrastructure\Database\DatabaseFactory;

/**
 * Go Live Engine: a source driver (GoliveDriver) that runs copy-only live
 * channels through bin/xcvm-golive in ffmpeg's place. Two tables (the clock
 * repair per channel, golive_options; the loops the engine found, golive_loops,
 * which Overview reads), no pages:
 * a channel uses the engine when one of its sources is written
 * golive://host/path (http) or golives://host/path (https).
 */
class GoliveModule extends BaseModule {
	public function getName(): string {
		return 'golive';
	}

	public function getVersion(): string {
		return '0.8.4';
	}

	public function registerCommands(CommandRegistry $registry): void {
		$registry->register(new GoliveStatusCronJob());
		$registry->register(new GoliveClockCommand());
	}

	/** The engines' source switches, into the stream log and the panel's current source. */
	public function getCronEntries(): array {
		return ['* * * * *' => 'cron:golive_status'];
	}

	public function install(): void {
		GoliveDriver::ensureExecutable();
	}

	/** The per-stream fetch-option and status files of deleted streams. */
	#[ListensTo(StreamsDeletedEvent::class)]
	public function onStreamsDeleted(StreamsDeletedEvent $event): void {
		foreach ($event->streamIds as $rID) {
			@unlink(GoliveDriver::configPath((int) $rID));
			@unlink(GoliveDriver::statusPath((int) $rID));
			@unlink(GoliveDriver::statusPath((int) $rID) . '.seen');
			@unlink(GoliveDriver::backPath((int) $rID));
		}
		try {
			$rIds = implode(',', array_map('intval', $event->streamIds));
			DatabaseFactory::get()?->query('DELETE FROM `golive_options` WHERE `stream_id` IN (' . $rIds . ')');
			DatabaseFactory::get()?->query('DELETE FROM `golive_loops` WHERE `stream_id` IN (' . $rIds . ')');
		} catch (\Throwable) {
			// before 0.6 the table is not there
		}
	}
}
