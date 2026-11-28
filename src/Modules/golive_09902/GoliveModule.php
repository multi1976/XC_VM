<?php

namespace XcVm\Module\Golive;

use XcVm\Core\Events\ListensTo;
use XcVm\Core\Events\Stream\StreamsDeletedEvent;
use XcVm\Core\Module\BaseModule;

/**
 * Go Live Engine: a source driver (GoliveDriver) that runs copy-only live
 * channels through bin/xcvm-golive in ffmpeg's place. No tables, no pages:
 * a channel uses the engine when one of its sources is written
 * golive://host/path (http) or golives://host/path (https).
 */
class GoliveModule extends BaseModule {
	public function getName(): string {
		return 'golive';
	}

	public function getVersion(): string {
		return '0.3.0';
	}

	public function install(): void {
		GoliveDriver::ensureExecutable();
	}

	/** The per-stream fetch-option files of deleted streams. */
	#[ListensTo(StreamsDeletedEvent::class)]
	public function onStreamsDeleted(StreamsDeletedEvent $event): void {
		foreach ($event->streamIds as $rID) {
			@unlink(GoliveDriver::configPath((int) $rID));
		}
	}
}
