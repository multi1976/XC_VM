<?php

namespace XcVm\Module\Golive;

use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * The loops golive found on its sources (golive_loops, 0.7.1), for Overview:
 * the loops still open, then the ones that ended within the window, newest
 * first, with the channel's name. Labels only ("source 2"), never a URL.
 */
final class GoliveLoops {
	use DatabaseAware;

	/**
	 * @return list<array{stream_id:int, name:string, server_id:int, since:int, source:string, msg:string, switched_to:string, ended:int}>
	 */
	public static function recent(int $rNow, int $rWindow = 86400): array {
		try {
			$rRows = self::db()->fetchAll(
				'SELECT l.`stream_id`, l.`server_id`, l.`since`, l.`source`, l.`msg`, l.`switched_to`, l.`ended`, s.`stream_display_name` AS `name`'
				. ' FROM `golive_loops` l LEFT JOIN `streams` s ON s.`id` = l.`stream_id`'
				. ' WHERE l.`ended` = 0 OR l.`ended` >= ? ORDER BY (l.`ended` = 0) DESC, l.`since` DESC LIMIT 100',
				$rNow - $rWindow
			) ?: [];
		} catch (\Throwable) {
			return []; // the module is not migrated to 0.7.1 yet
		}
		return array_map(static fn (array $r): array => [
			'stream_id'   => (int) $r['stream_id'],
			'name'        => (string) ($r['name'] ?? ''),
			'server_id'   => (int) $r['server_id'],
			'since'       => (int) $r['since'],
			'source'      => (string) $r['source'],
			'msg'         => (string) $r['msg'],
			'switched_to' => (string) $r['switched_to'],
			'ended'       => (int) $r['ended'],
		], $rRows);
	}
}
