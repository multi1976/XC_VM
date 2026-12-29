<?php

namespace XcVm\Domain\Epg;

use XcVm\Core\Cluster\ReplicaBoot;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * CreatedChannelEpg — EPG of created channels, hung off one reserved `epg` source row.
 */
class CreatedChannelEpg {
	use DatabaseAware;

	public const SOURCE_NAME = 'Created Channels';

	/** Id of the reserved epg source; 0 when the row is missing (migration not applied). */
	public static function reservedSourceId(): int {
		$db = self::db();
		$db->query('SELECT `id` FROM `epg` WHERE `epg_name` = ? ORDER BY `id` LIMIT 1;', self::SOURCE_NAME);

		return (int) ($db->get_row()['id'] ?? 0);
	}

	/**
	 * Project the created channel's playlist timeline forward from its wall-clock
	 * anchor into EPG programmes, repeating the loop to fill the window. Pure.
	 * A programme is emitted when its [start,end) overlaps [windowStart,windowEnd).
	 * A playout "Up next" card (kind bumper) is no programme of its own: the film
	 * after it starts when its card does.
	 *
	 * @param array<int,array{seconds:int,start:int,finish:int}> $rInfo
	 * @param array<int,array{title:string,desc:string}> $rItemMeta
	 * @return list<array{start:int,end:int,title:string,description:string}>
	 */
	public static function programmes(array $rInfo, int $rStreamStarted, array $rItemMeta, int $rWindowStart, int $rWindowEnd): array {
		if ($rStreamStarted <= 0 || $rInfo === []) {
			return [];
		}
		// whole, with its fraction: cut to seconds, the guide ran ahead of the channel by up to one every time around
		$rTotal = (float) end($rInfo)['finish'];
		if ($rTotal <= 0) {
			return [];
		}
		$rCycle = max(0, (int) floor(($rWindowStart - $rStreamStarted) / $rTotal));
		$rOut = [];
		while (true) {
			$rBase = $rStreamStarted + (int) round($rCycle * $rTotal);
			if ($rBase >= $rWindowEnd) {
				break;
			}
			$rCard = null;
			foreach ($rInfo as $rI => $rItem) {
				if ((int) $rItem['seconds'] <= 0) {
					continue;
				}
				if (($rItem['kind'] ?? '') === 'bumper') {
					$rCard ??= (int) $rItem['start'];
					continue;
				}
				$rStart = $rBase + ($rCard ?? (int) $rItem['start']);
				$rCard = null;
				$rEnd = $rBase + (int) $rItem['finish'];
				if ($rEnd <= $rWindowStart || $rStart >= $rWindowEnd) {
					continue;
				}
				$rOut[] = [
					'start' => $rStart,
					'end' => $rEnd,
					'title' => (string) ($rItemMeta[$rI]['title'] ?? ''),
					'description' => (string) ($rItemMeta[$rI]['desc'] ?? ''),
				];
			}
			// A pathologically short loop would otherwise project millions of
			// transient programmes across the window before the caller caps them.
			if (count($rOut) >= self::MAX_PROGRAMMES) {
				break;
			}
			$rCycle++;
		}
		return array_slice($rOut, 0, self::MAX_PROGRAMMES);
	}

	/** Days of guide written ahead of now. */
	private const DAYS_AHEAD = 2;

	/** Hard cap on programmes written per channel (a very short loop would otherwise flood epg_data). */
	public const MAX_PROGRAMMES = 2000;

	/**
	 * Rebuild the channel's `epg_data` rows from its timeline and loop anchor.
	 * Returns the number of programmes written (0 when there is no timeline or anchor).
	 */
	public static function regenerate(int $rStreamId): int {
		// EPG lives on MAIN. A mode-2 (api) node has no MySQL and no epg tables,
		// so a monitor/build there must not touch them — MAIN's daily EPG cron
		// regenerates every type-3 channel (including this node's) from the
		// cc_info/stream_started its store syncs back.
		if (ReplicaBoot::apiMode()) {
			return 0;
		}
		$db = self::db();
		$rSource = self::reservedSourceId();
		if ($rSource <= 0) {
			return 0;
		}
		$rChannel = 'created_' . $rStreamId;

		$db->query('SELECT `stream_source`, `epg_lang`, `stream_display_name` FROM `streams` WHERE `id` = ? AND `type` = 3;', $rStreamId);
		$rStream = $db->get_row();
		$db->query('SELECT `cc_info`, `stream_started` FROM `streams_servers` WHERE `stream_id` = ? ORDER BY `stream_started` DESC LIMIT 1;', $rStreamId);
		$rServer = $db->get_row() ?: [];

		$rInfo = json_decode((string) ($rServer['cc_info'] ?? ''), true);
		if (!$rInfo && defined('CREATED_PATH') && is_file(CREATED_PATH . $rStreamId . '_.info')) {
			$rInfo = json_decode((string) file_get_contents(CREATED_PATH . $rStreamId . '_.info'), true);
		}
		$rStarted = (int) ($rServer['stream_started'] ?? 0);

		$rRows = [];
		if ($rStream && is_array($rInfo) && $rInfo && $rStarted > 0) {
			$rMeta = [];
			foreach (array_values($rInfo) as $rPos => $rItem) {
				$rEntry = (string) ($rItem['source'] ?? '');
				$rMeta[$rPos] = ['title' => (string) (($rItem['title'] ?? '') !== '' ? $rItem['title'] : ($rItem['filename'] ?? '')), 'desc' => ''];
				if (preg_match('/^vod:(\d+)$/', $rEntry, $m)) {
					$db->query('SELECT `stream_display_name`, `movie_properties` FROM `streams` WHERE `id` = ?;', (int) $m[1]);
					if ($rVod = $db->get_row()) {
						$rProps = json_decode((string) $rVod['movie_properties'], true) ?: [];
						$rMeta[$rPos] = [
							'title' => (string) (($rProps['name'] ?? '') !== '' ? $rProps['name'] : $rVod['stream_display_name']),
							'desc' => (string) ($rProps['plot'] ?? $rProps['description'] ?? ''),
						];
					}
				}
			}
			$rNow = time();
			$rRows = self::programmes($rInfo, $rStarted, $rMeta, $rNow - 3600, $rNow + self::DAYS_AHEAD * 86400);
			$rRows = array_slice($rRows, 0, self::MAX_PROGRAMMES);
		}

		$db->query('DELETE FROM `epg_data` WHERE `epg_id` = ? AND `channel_id` = ?;', $rSource, $rChannel);
		$rLang = (string) ($rStream['epg_lang'] ?? '');
		foreach (array_chunk($rRows, 500) as $rChunk) {
			$rArgs = [];
			foreach ($rChunk as $rP) {
				array_push($rArgs, $rSource, $rChannel, $rP['start'], $rP['end'], $rLang, $rP['title'], $rP['description']);
			}
			$db->query('INSERT INTO `epg_data` (`epg_id`,`channel_id`,`start`,`end`,`lang`,`title`,`description`) VALUES ' . implode(',', array_fill(0, count($rChunk), '(?,?,?,?,?,?,?)')) . ';', ...$rArgs);
		}

		self::writeStreamCache($rStreamId, $rSource, $rChannel);

		return count($rRows);
	}

	/**
	 * The per-stream EPG cache the portal, the player API and Enigma2 read
	 * (EPG_PATH stream_<id>, as `cron:epg` writes it), refreshed now for this
	 * channel: without it a rebuilt or restarted channel shows the old
	 * schedule until the next EPG run. Only when the channel uses its own
	 * created_<id> programme; XMLTV files still follow at the next `cron:epg`.
	 */
	private static function writeStreamCache(int $rStreamId, int $rSource, string $rChannel): void {
		if (!defined('EPG_PATH') || !is_dir(EPG_PATH)) {
			return;
		}
		$db = self::db();
		$db->query('SELECT `epg_id`, `channel_id` FROM `streams` WHERE `id` = ?;', $rStreamId);
		$rLink = $db->get_row();
		if (!$rLink || (int) $rLink['epg_id'] !== $rSource || (string) $rLink['channel_id'] !== $rChannel) {
			return;
		}
		$db->query('SELECT * FROM `epg_data` WHERE `epg_id` = ? AND `channel_id` = ? ORDER BY `start` ASC;', $rSource, $rChannel);
		$rData = [];
		$rSeen = [];
		foreach ($db->get_rows() ?: [] as $rProg) {
			if (!isset($rSeen[$rProg['start']])) {
				$rSeen[$rProg['start']] = true;
				$rData[] = $rProg;
			}
		}
		$rFile = EPG_PATH . 'stream_' . $rStreamId;
		if ($rData === []) {
			@unlink($rFile);
			return;
		}
		if (!function_exists('igbinary_serialize')) {
			return;
		}
		// Beside the name, then renamed: a reader never meets half a file.
		if (@file_put_contents($rFile . '.tmp', igbinary_serialize($rData)) !== false) {
			@rename($rFile . '.tmp', $rFile);
		}
	}
}
