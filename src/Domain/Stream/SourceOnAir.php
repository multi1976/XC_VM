<?php

namespace XcVm\Domain\Stream;

use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * Which of a live stream's sources each server is using: Edit Stream marks
 * that row "On air" (or "Starting", or "Last used" once the channel is down),
 * so an admin can tell the active source at a glance, also among several
 * sources of the same provider.
 *
 * The panel already keeps it: streams_servers.current_source is the source
 * entry the server started, written as it stands in the stream's source list
 * (a module's source keeps its scheme, golive://…). A stopped stream has
 * none. Relays (parent_id set) read another server, not a source: left out.
 */
final class SourceOnAir {
	use DatabaseAware;

	public const ON_AIR = 'on_air';
	public const STARTING = 'starting';
	public const LAST_USED = 'last_used';

	/** @return list<array{server_id:int,server:string,source:string,state:string}> */
	public static function forStream(int $rStreamID): array {
		$db = self::db();
		$db->query('SELECT `ss`.`server_id`, `s`.`server_name`, `ss`.`current_source`, `ss`.`pid`, `ss`.`stream_status` FROM `streams_servers` `ss` LEFT JOIN `servers` `s` ON `s`.`id` = `ss`.`server_id` WHERE `ss`.`stream_id` = ? AND `ss`.`parent_id` IS NULL ORDER BY `ss`.`server_id` ASC;', $rStreamID);
		return self::shape($db->get_raw_rows() ?: []);
	}

	/**
	 * @param list<array<string, mixed>> $rRows server_id, server_name, current_source, pid, stream_status
	 * @return list<array{server_id:int,server:string,source:string,state:string}>
	 */
	public static function shape(array $rRows): array {
		$rOut = [];
		foreach ($rRows as $rRow) {
			$rSource = trim((string) ($rRow['current_source'] ?? ''));
			if ($rSource === '') {
				continue;
			}
			$rRunning = (int) ($rRow['pid'] ?? 0) > 0;
			$rState = !$rRunning ? self::LAST_USED : ((int) ($rRow['stream_status'] ?? 0) === 2 ? self::STARTING : self::ON_AIR);
			$rID = (int) ($rRow['server_id'] ?? 0);
			$rOut[] = ['server_id' => $rID, 'server' => (string) ($rRow['server_name'] ?? '#' . $rID), 'source' => $rSource, 'state' => $rState];
		}
		return $rOut;
	}
}
