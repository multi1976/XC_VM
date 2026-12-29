<?php

namespace XcVm\Module\Overview;

use XcVm\Core\Cache\FileCache;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Reference\GeoReference;
use XcVm\Domain\Stream\ConnectionTracker;
use XcVm\Infrastructure\Database\DatabaseAware;
use XcVm\Public\Controllers\Admin\DashboardController;

/**
 * Everything on the Overview page that changes slowly, in one answer
 * (`api?action=overview_data`, polled every minute): the service checks, the
 * panel's own notices, lines by expiry, the channels' state and restarts,
 * provider accounts near their limit, how the channels' sources behaved, sources golive found looping and
 * connections by country.
 *
 * Read-only. Each part is read on its own: one that fails comes back null and
 * the page says it could not be read, the others are still shown.
 */
final class OverviewData {
	use DatabaseAware;

	/** Stream log actions that mean a channel went off air and was brought back (or was not). */
	public const RESTART_ACTIONS = ['STREAM_RESTART', 'STREAM_FAILED', 'STREAM_START_FAIL', 'FFMPEG_ERROR'];
	/** A channel restarted this often in 24 h is a notice; from RESTART_HIGH it is a red one. */
	public const RESTART_NOTICE = 6;
	public const RESTART_HIGH = 20;
	/** A provider account at this share of its connections, or more, is a notice. */
	public const PROVIDER_NOTICE = 0.9;
	/** How old a provider's answer may be to count as "now". */
	public const ACCOUNT_FRESH = 1800;
	/** Countries listed before the rest are summed as "Other". */
	public const COUNTRIES = 6;
	/** Down channels named in the notice. */
	public const DOWN_NAMED = 3;

	/** Channels with golive:// and http(s):// mixed that get a notice of their own. */
	public const MIXED_NAMED = 5;

	/** Down: a monitored, non-direct channel whose process is gone and that is not stopped on purpose (the core's definition). */
	private const DOWN_WHERE = '`streams`.`type` = 1 AND `streams`.`direct_source` = 0 AND `streams_servers`.`monitor_pid` IS NOT NULL AND `streams_servers`.`monitor_pid` > 0 AND (`streams_servers`.`pid` IS NULL OR `streams_servers`.`pid` <= 0) AND `streams_servers`.`stream_status` <> 0';

	/** @return array<string, mixed> */
	public static function collect(int $rNow): array {
		// The checks probe files, the watchdog and the backups: read at most every 50 s, however many tabs poll.
		$rSystem = self::part(static fn (): array => (new FileCache(CACHE_TMP_PATH))->remember('overview_checks', 50, static fn (): array => self::system(array_merge(DashboardController::statusChecks(DashboardController::statusServers()), self::tmpfsChecks()))));
		$rLines = self::part(static fn (): array => self::lineSummary(self::lineRow($rNow)));
		$rStreams = self::part(static fn (): array => self::streamCounts());
		$rDown = self::part(static fn (): array => self::downStreams(self::DOWN_NAMED));
		$rRestarts = self::part(static fn (): ?array => self::restarts($rNow));
		$rProviders = self::part(static fn (): array => self::providerLoad(self::providerRows()));
		$rAccounts = self::part(static fn (): array => self::accountLoad(self::accountRows(), $rProviders ?? [], $rNow));
		$rLoops = self::part(static fn (): array => self::loopRows($rNow));
		$rMixed = self::part(static fn (): array => self::mixedRows());
		$rSources = self::part(static fn (): ?array => OverviewSources::collect($rNow));
		$rNames = GeoReference::countryCodes();
		$rNowCountries = self::part(static fn (): array => self::topCountries(self::countriesNow(), $rNames));
		$rWeek = self::part(static function () use ($rNow, $rNames): ?array {
			$rCounts = self::countriesWeek($rNow);
			return $rCounts === null ? null : self::topCountries($rCounts, $rNames);
		});

		return [
			'time' => $rNow,
			'system' => $rSystem,
			'notices' => self::notices($rStreams['down'] ?? 0, $rDown ?? [], $rRestarts['top'] ?? [], $rProviders ?? [], $rLines['today'] ?? 0, $rAccounts ?? [], $rLoops ?? [], $rMixed ?? []),
			'lines' => $rLines,
			'streams' => $rStreams,
			'restarts' => $rRestarts,
			'sources' => $rSources,
			'countries' => ['now' => $rNowCountries, 'week' => $rWeek, 'week_on' => (bool) SettingsManager::get('save_closed_connection')],
			'logging' => (bool) SettingsManager::get('save_restart_logs'),
		];
	}

	/**
	 * The service checks, split: what is wrong (fail first, then warn) and how many are fine.
	 * A check that is switched off (cluster off, no proxies) counts as fine.
	 *
	 * @param list<array{state:string,title:string,detail:string}> $rChecks
	 * @return array{ok:int,total:int,items:list<array{state:string,title:string,detail:string}>}
	 */
	public static function system(array $rChecks): array {
		$rItems = [];
		$rOk = 0;
		foreach ($rChecks as $rCheck) {
			$rState = (string) ($rCheck['state'] ?? '');
			if ($rState === 'fail' || $rState === 'warn') {
				$rItems[] = ['state' => $rState, 'title' => (string) ($rCheck['title'] ?? ''), 'detail' => (string) ($rCheck['detail'] ?? '')];
			} else {
				$rOk++;
			}
		}
		usort($rItems, static fn (array $a, array $b): int => ($a['state'] === 'fail' ? 0 : 1) <=> ($b['state'] === 'fail' ? 0 : 1));
		return ['ok' => $rOk, 'total' => count($rChecks), 'items' => $rItems];
	}

	/** Above this, deleted stream files held open are worth a warning. */
	public const HELD_WARN = 256 * 1024 * 1024;

	/** The tmpfs check for this server, or nothing when it cannot be read. @return list<array{state:string,title:string,detail:string}> */
	private static function tmpfsChecks(): array {
		if (!defined('STREAMS_PATH') || !is_dir(STREAMS_PATH)) {
			return [];
		}
		try {
			return [self::tmpfsCheck(self::heldFiles(STREAMS_PATH), (int) (@disk_total_space(STREAMS_PATH) ?: 0))];
		} catch (\Throwable) {
			return [];
		}
	}

	/**
	 * Stream files that were deleted while a process still has them open. They stay in the tmpfs, so in RAM,
	 * until that process closes them, and `du` no longer sees them. Each open file is counted once.
	 * Only processes this user may look into are seen (the streams run as the panel user).
	 *
	 * @return array{bytes:int,files:int,streams:list<int>}
	 */
	public static function heldFiles(string $rDir, string $rProc = '/proc'): array {
		$rDir = rtrim($rDir, '/') . '/';
		$rSeen = [];
		$rBytes = 0;
		$rStreams = [];
		foreach (glob($rProc . '/[0-9]*/fd/*', GLOB_NOSORT) ?: [] as $rFd) {
			$rTarget = @readlink($rFd);
			if ($rTarget === false || !str_starts_with($rTarget, $rDir) || !str_ends_with($rTarget, ' (deleted)')) {
				continue;
			}
			$rStat = @stat($rFd);
			if ($rStat === false) {
				continue;
			}
			$rKey = $rStat['dev'] . ':' . $rStat['ino'];
			if (isset($rSeen[$rKey])) {
				continue;
			}
			$rSeen[$rKey] = true;
			$rBytes += (int) $rStat['size'];
			if (preg_match('/^(\d+)[._]/', basename(substr($rTarget, 0, -strlen(' (deleted)'))), $rMatch)) {
				$rStreams[(int) $rMatch[1]] = true;
			}
		}
		$rIds = array_keys($rStreams);
		sort($rIds);
		return ['bytes' => $rBytes, 'files' => count($rSeen), 'streams' => $rIds];
	}

	/**
	 * Fine below HELD_WARN, a warning above it, a failure past a quarter of the tmpfs.
	 *
	 * @param array{bytes:int,files:int,streams:list<int>} $rHeld
	 * @return array{state:string,title:string,detail:string}
	 */
	public static function tmpfsCheck(array $rHeld, int $rTotal): array {
		$rBytes = $rHeld['bytes'];
		if ($rBytes < self::HELD_WARN) {
			return ['state' => 'ok', 'title' => 'Streams tmpfs', 'detail' => 'No deleted files held in RAM'];
		}
		$rIds = $rHeld['streams'];
		$rNamed = implode(', ', array_slice($rIds, 0, 8)) . (count($rIds) > 8 ? ' and ' . (count($rIds) - 8) . ' more' : '');
		$rShare = $rTotal > 0 ? ' (' . round($rBytes * 100 / $rTotal) . ' % of the tmpfs)' : '';
		return [
			'state' => ($rTotal > 0 && $rBytes * 4 >= $rTotal) ? 'fail' : 'warn',
			'title' => 'Streams tmpfs: ' . self::size($rBytes) . ' held in RAM by deleted files' . $rShare,
			'detail' => $rHeld['files'] . ' deleted ' . ($rHeld['files'] === 1 ? 'file is' : 'files are') . ' still open'
				. ($rIds ? ' (streams ' . $rNamed . ')' : '') . '. Restarting those streams frees the memory.',
		];
	}

	private static function size(int $rBytes): string {
		return $rBytes >= 1073741824 ? round($rBytes / 1073741824, 1) . ' GB' : round($rBytes / 1048576) . ' MB';
	}

	/**
	 * Enabled lines that have not expired, by when they do.
	 *
	 * @param array<string, mixed> $rRow total, d7 (within 7 days), d30 (8 to 30 days), today, trials
	 * @return array{active:int,week:int,month:int,safe:int,today:int,trials:int}
	 */
	public static function lineSummary(array $rRow): array {
		$rActive = (int) ($rRow['total'] ?? 0);
		$rWeek = (int) ($rRow['d7'] ?? 0);
		$rMonth = (int) ($rRow['d30'] ?? 0);
		return [
			'active' => $rActive,
			'week' => $rWeek,
			'month' => $rMonth,
			'safe' => max(0, $rActive - $rWeek - $rMonth),
			'today' => (int) ($rRow['today'] ?? 0),
			'trials' => (int) ($rRow['trials'] ?? 0),
		];
	}

	/** @return array<string, mixed> */
	private static function lineRow(int $rNow): array {
		$rWeek = $rNow + 7 * 86400;
		$rMonth = $rNow + 30 * 86400;
		$rToday = (int) strtotime('tomorrow', $rNow) - 1;
		$db = self::db();
		$db->query('SELECT COUNT(*) AS `total`, SUM(`exp_date` IS NOT NULL AND `exp_date` <= ?) AS `d7`, SUM(`exp_date` > ? AND `exp_date` <= ?) AS `d30`, SUM(`exp_date` IS NOT NULL AND `exp_date` <= ?) AS `today`, SUM(`is_trial` = 1) AS `trials` FROM `lines` WHERE `enabled` = 1 AND `admin_enabled` = 1 AND (`exp_date` IS NULL OR `exp_date` > ?);', $rWeek, $rWeek, $rMonth, $rToday, $rNow);
		return $db->get_row() ?: [];
	}

	/**
	 * Live channels by state, counted per server as the core dashboard counts them.
	 *
	 * @return array{total:int,online:int,down:int,idle:int}
	 */
	private static function streamCounts(): array {
		$db = self::db();
		$rCount = static function (string $rWhere) use ($db): int {
			$db->query('SELECT COUNT(*) AS `count` FROM `streams_servers` LEFT JOIN `streams` ON `streams`.`id` = `streams_servers`.`stream_id` WHERE ' . $rWhere . ';');
			return (int) ($db->get_row()['count'] ?? 0);
		};
		$rTotal = $rCount('`streams`.`type` = 1 AND `streams_servers`.`stream_status` <> 2');
		$rOnline = $rCount('`streams`.`type` = 1 AND `streams_servers`.`pid` > 0');
		$rDown = $rCount(self::DOWN_WHERE);
		return ['total' => $rTotal, 'online' => $rOnline, 'down' => $rDown, 'idle' => max(0, $rTotal - $rOnline - $rDown)];
	}

	/** @return list<array{id:int,name:string,server:string}> */
	private static function downStreams(int $rLimit): array {
		$db = self::db();
		$db->query('SELECT `streams`.`id`, `streams`.`stream_display_name`, `servers`.`server_name` FROM `streams_servers` LEFT JOIN `streams` ON `streams`.`id` = `streams_servers`.`stream_id` LEFT JOIN `servers` ON `servers`.`id` = `streams_servers`.`server_id` WHERE ' . self::DOWN_WHERE . ' ORDER BY `streams`.`stream_display_name` ASC LIMIT ' . max(1, $rLimit) . ';');
		return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) ($r['stream_display_name'] ?? '#' . $r['id']), 'server' => (string) ($r['server_name'] ?? '')], $db->get_raw_rows() ?: []);
	}

	/**
	 * Restarts and failures in the last 24 h from the stream log: the total and
	 * the channels with the most. Null when the panel does not keep the log.
	 *
	 * @return array{total:int,top:list<array{id:int,name:string,count:int}>}|null
	 */
	private static function restarts(int $rNow): ?array {
		if (!SettingsManager::get('save_restart_logs')) {
			return null;
		}
		$db = self::db();
		$rIn = implode(',', array_map(static fn (string $a): string => "'" . $a . "'", self::RESTART_ACTIONS));
		$db->query('SELECT `l`.`stream_id`, `s`.`stream_display_name`, COUNT(*) AS `count` FROM `streams_logs` `l` LEFT JOIN `streams` `s` ON `s`.`id` = `l`.`stream_id` WHERE `l`.`date` >= ? AND `l`.`action` IN (' . $rIn . ') GROUP BY `l`.`stream_id`, `s`.`stream_display_name` ORDER BY `count` DESC LIMIT 50;', $rNow - 86400);
		$rTotal = 0;
		$rTop = [];
		foreach ($db->get_raw_rows() ?: [] as $r) {
			$rTotal += (int) $r['count'];
			if (count($rTop) < 5) {
				$rTop[] = ['id' => (int) $r['stream_id'], 'name' => (string) ($r['stream_display_name'] ?? '#' . $r['stream_id']), 'count' => (int) $r['count']];
			}
		}
		return ['total' => $rTotal, 'top' => $rTop];
	}

	/** @return list<array<string, mixed>> */
	private static function providerRows(): array {
		$db = self::db();
		$db->query('SELECT `id`, `name`, `ip`, `data` FROM `providers` WHERE `enabled` = 1;');
		return $db->get_raw_rows() ?: [];
	}

	/**
	 * Provider accounts at PROVIDER_NOTICE of their connections or more, fullest
	 * first, from what the provider said on its last check (providers.data).
	 *
	 * @param list<array<string, mixed>> $rRows id, name, ip, data
	 * @return list<array{id:int,name:string,active:int,max:int}>
	 */
	public static function providerLoad(array $rRows): array {
		$rOut = [];
		foreach ($rRows as $rRow) {
			$rData = json_decode((string) ($rRow['data'] ?? ''), true);
			if (!is_array($rData)) {
				continue;
			}
			$rMax = (int) ($rData['max_connections'] ?? 0);
			$rActive = (int) ($rData['active_connections'] ?? 0);
			if ($rMax > 0 && $rActive / $rMax >= self::PROVIDER_NOTICE) {
				$rName = trim((string) ($rRow['name'] ?? ''));
				$rOut[] = ['id' => (int) ($rRow['id'] ?? 0), 'name' => $rName !== '' ? $rName : (string) ($rRow['ip'] ?? ''), 'host' => self::host((string) ($rRow['ip'] ?? '')), 'active' => $rActive, 'max' => $rMax];
			}
		}
		usort($rOut, static fn (array $a, array $b): int => $b['active'] / $b['max'] <=> $a['active'] / $a['max']);
		return $rOut;
	}

	/**
	 * The provider accounts Source Health keeps (`source_health_accounts`,
	 * Source Health 0.10.0+), or none when the module is not installed.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function accountRows(): array {
		if (!class_exists('XcVm\\Module\\SourceHealth\\ProviderAccount')) {
			return [];
		}
		return self::db()->fetchAll('SELECT `account_hash`, `host`, `checked_at`, `api`, `max_conn`, `active_cons`, `peak_active`, `peak_at` FROM `source_health_accounts` WHERE `api` = 1 AND `max_conn` > 0') ?: [];
	}

	/**
	 * Provider accounts of the channels' sources near or at their limit: full
	 * now, at PROVIDER_NOTICE now, or full at some moment of the last 24 hours.
	 * "Now" is what the provider said within ACCOUNT_FRESH; an account already
	 * named by a Stream Provider notice is left out.
	 *
	 * @param list<array<string, mixed>>            $rRows      source_health_accounts
	 * @param list<array{host?:string}>             $rProviders the Stream Provider notices
	 * @return list<array{host:string,active:int,max:int,peak:int,peak_at:int,now:bool}>
	 */
	public static function accountLoad(array $rRows, array $rProviders, int $rNow): array {
		$rNamed = array_flip(array_filter(array_map(static fn (array $p): string => (string) ($p['host'] ?? ''), $rProviders), 'strlen'));
		$rOut = [];
		foreach ($rRows as $rRow) {
			$rMax = (int) ($rRow['max_conn'] ?? 0);
			$rHost = self::host((string) ($rRow['host'] ?? ''));
			if ($rMax <= 0 || isset($rNamed[$rHost])) {
				continue;
			}
			$rFresh = $rNow - (int) ($rRow['checked_at'] ?? 0) <= self::ACCOUNT_FRESH;
			$rActive = (int) ($rRow['active_cons'] ?? 0);
			$rPeak = (int) ($rRow['peak_active'] ?? 0);
			$rPeakAt = (int) ($rRow['peak_at'] ?? 0);
			$rNowNear = $rFresh && $rActive / $rMax >= self::PROVIDER_NOTICE;
			$rPeakFull = $rPeak >= $rMax && $rPeakAt >= $rNow - 86400;
			if ($rNowNear || $rPeakFull) {
				$rOut[] = ['host' => $rHost !== '' ? $rHost : 'unknown host', 'active' => $rActive, 'max' => $rMax, 'peak' => $rPeak, 'peak_at' => $rPeakAt, 'now' => $rNowNear];
			}
		}
		usort($rOut, static fn (array $a, array $b): int => [(int) $b['now'], $b['active'] / $b['max'], $b['peak_at']] <=> [(int) $a['now'], $a['active'] / $a['max'], $a['peak_at']]);
		return $rOut;
	}

	/**
	 * The loops golive found on the channels' sources (golive 0.7.1+): open ones,
	 * then those over within 24 h; none when golive is not installed.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function loopRows(int $rNow): array {
		if (!class_exists('XcVm\\Module\\Golive\\GoliveLoops')) {
			return [];
		}
		return \XcVm\Module\Golive\GoliveLoops::recent($rNow);
	}

	/**
	 * A notice per channel for its latest loop: still looping (golive had no other
	 * source to go to) is red, a loop golive left or that ended is yellow.
	 *
	 * @param list<array{stream_id:int,name:string,since:int,source:string,msg:string,switched_to:string,ended:int}> $rLoops newest first
	 * @return list<array{level:string,text:string,url:string}>
	 */
	public static function loopNotices(array $rLoops): array {
		$rOut = [];
		$rSeen = [];
		foreach ($rLoops as $rL) {
			$rId = (int) $rL['stream_id'];
			if (isset($rSeen[$rId])) {
				continue;
			}
			$rSeen[$rId] = true;
			$rName = $rL['name'] !== '' ? $rL['name'] : 'Channel ' . $rId;
			$rSource = $rL['source'] !== '' ? $rL['source'] : 'its source';
			$rOut[] = match (true) {
				$rL['ended'] === 0 => ['level' => 'high', 'text' => $rName . ': ' . $rSource . ' is replaying the same pictures since ' . date('H:i', $rL['since']) . ', no other source to switch to', 'url' => 'stream?id=' . $rId],
				$rL['switched_to'] !== '' => ['level' => 'medium', 'text' => $rName . ': ' . $rSource . ' was replaying the same pictures at ' . date('H:i', $rL['since']) . ', golive switched to ' . $rL['switched_to'], 'url' => 'stream?id=' . $rId],
				default => ['level' => 'medium', 'text' => $rName . ': ' . $rSource . ' replayed the same pictures from ' . date('H:i', $rL['since']) . ' to ' . date('H:i', $rL['ended']), 'url' => 'stream?id=' . $rId],
			};
		}
		return $rOut;
	}

	/** @return list<array{id:int,name:string,sources:string}> live channels with a golive:// source and an http(s):// one */
	private static function mixedRows(): array {
		// The slashes of the list are escaped or not, by who wrote it: the scheme and its colon are enough here.
		return self::db()->fetchAll(
			"SELECT `id`, `stream_display_name` AS `name`, `stream_source` AS `sources` FROM `streams` WHERE `type` = 1 AND `direct_source` = 0 AND `stream_source` LIKE '%\"golive%' AND `stream_source` LIKE '%\"http%' ORDER BY `stream_display_name`, `id`"
		) ?: [];
	}

	/**
	 * A notice per channel whose list mixes golive:// and http(s):// sources: golive
	 * switches only between golive:// ones, and on the others the panel restarts the
	 * channel with ffmpeg. Past MIXED_NAMED channels, how many more.
	 *
	 * @param list<array{id:int|string,name:string,sources:string}> $rRows
	 * @return list<array{level:string,text:string,url:string}>
	 */
	public static function mixedNotices(array $rRows): array {
		$rOut = [];
		$rMore = 0;
		foreach ($rRows as $rRow) {
			$rHttp = [];
			$rGolive = false;
			foreach (array_values((array) json_decode((string) $rRow['sources'], true)) as $i => $rSource) {
				$rScheme = is_string($rSource) ? strtolower((string) strstr(trim($rSource), '://', true)) : '';
				$rGolive = $rGolive || in_array($rScheme, ['golive', 'golives'], true);
				// golive reads MPEG-TS only: an HLS address belongs under http(s)://.
				if (in_array($rScheme, ['http', 'https'], true) && preg_match('~\.m3u8([?#]|$)~i', trim((string) $rSource)) !== 1) {
					$rHttp[] = $i + 1;
				}
			}
			if (!$rGolive || $rHttp === []) {
				continue;
			}
			if (count($rOut) >= self::MIXED_NAMED) {
				$rMore++;
				continue;
			}
			$rName = (string) $rRow['name'] !== '' ? (string) $rRow['name'] : 'Channel ' . (int) $rRow['id'];
			$rOut[] = [
				'level' => 'medium',
				'text' => $rName . ': source ' . implode(', ', $rHttp) . (count($rHttp) === 1 ? ' is' : ' are') . ' http(s)://, the others golive://'
					. ($rHttp[0] === 1 ? ': it starts with ffmpeg' : ': on ' . (count($rHttp) === 1 ? 'it' : 'them') . ' the channel falls back to ffmpeg'),
				'url' => 'stream?id=' . (int) $rRow['id'],
			];
		}
		if ($rMore > 0) {
			$rOut[] = ['level' => 'medium', 'text' => $rMore . ' more channel' . ($rMore === 1 ? '' : 's') . ' with golive:// and http(s):// sources mixed', 'url' => 'streams'];
		}
		return $rOut;
	}

	/** A host as both tables can compare it: lower case, without scheme or port. */
	private static function host(string $rHost): string {
		$rHost = strtolower(trim($rHost));
		$rHost = (string) preg_replace('~^[a-z][a-z0-9+.-]*://~', '', $rHost);
		$rHost = explode('/', $rHost, 2)[0];
		return (string) preg_replace('~:\d+$~', '', $rHost);
	}

	/**
	 * The panel's own notices, most urgent first.
	 *
	 * @param list<array{id:int,name:string,server:string}> $rDown the first down channels
	 * @param list<array{id:int,name:string,count:int}> $rRestarts
	 * @param list<array{id:int,name:string,active:int,max:int}> $rProviders
	 * @return list<array{level:string,text:string,url:string}>
	 */
	public static function notices(int $rDownCount, array $rDown, array $rRestarts, array $rProviders, int $rExpiringToday, array $rAccounts = [], array $rLoops = [], array $rMixed = []): array {
		$rOut = [];
		if ($rDownCount > 0) {
			$rNames = array_map(static fn (array $s): string => $s['name'], $rDown);
			$rMore = $rDownCount - count($rNames);
			$rOut[] = ['level' => 'high', 'text' => ($rDownCount === 1 ? '1 channel is down' : $rDownCount . ' channels are down') . ($rNames !== [] ? ': ' . implode(', ', $rNames) . ($rMore > 0 ? ' and ' . $rMore . ' more' : '') : ''), 'url' => 'streams'];
		}
		foreach ($rProviders as $rP) {
			$rOut[] = ['level' => $rP['active'] >= $rP['max'] ? 'high' : 'medium', 'text' => 'Provider ' . $rP['name'] . ' at ' . $rP['active'] . ' of ' . $rP['max'] . ' connections', 'url' => 'providers'];
		}
		foreach ($rAccounts as $rA) {
			$rOut[] = match (true) {
				$rA['now'] && $rA['active'] >= $rA['max'] => ['level' => 'high', 'text' => 'Provider account ' . $rA['host'] . ' is full: ' . $rA['active'] . ' of ' . $rA['max'] . ' connections', 'url' => 'source_audit?view=accounts'],
				$rA['now'] => ['level' => 'medium', 'text' => 'Provider account ' . $rA['host'] . ' at ' . $rA['active'] . ' of ' . $rA['max'] . ' connections', 'url' => 'source_audit?view=accounts'],
				default => ['level' => 'medium', 'text' => 'Provider account ' . $rA['host'] . ' reached its limit (' . $rA['peak'] . ' of ' . $rA['max'] . ') at ' . date('H:i', $rA['peak_at']) . ' in the last 24 h', 'url' => 'source_audit?view=accounts'],
			};
		}
		array_push($rOut, ...self::loopNotices($rLoops), ...self::mixedNotices($rMixed));
		foreach ($rRestarts as $rS) {
			if ($rS['count'] >= self::RESTART_NOTICE) {
				$rOut[] = ['level' => $rS['count'] >= self::RESTART_HIGH ? 'high' : 'medium', 'text' => $rS['name'] . ' restarted ' . $rS['count'] . ' times in 24 h', 'url' => 'stream?id=' . $rS['id']];
			}
		}
		if ($rExpiringToday > 0) {
			$rOut[] = ['level' => 'medium', 'text' => ($rExpiringToday === 1 ? '1 line expires' : $rExpiringToday . ' lines expire') . ' today', 'url' => 'lines'];
		}
		usort($rOut, static fn (array $a, array $b): int => ($a['level'] === 'high' ? 0 : 1) <=> ($b['level'] === 'high' ? 0 : 1));
		return $rOut;
	}

	/** @return array<string, int> country code => open connections */
	private static function countriesNow(): array {
		$rCounts = [];
		if (SettingsManager::get('redis_handler')) {
			[, $rData] = ConnectionTracker::getConnections();
			foreach ($rData as $rConn) {
				if (is_array($rConn) && empty($rConn['hls_end'])) {
					$rCode = (string) ($rConn['geoip_country_code'] ?? '');
					$rCounts[$rCode] = ($rCounts[$rCode] ?? 0) + 1;
				}
			}
			return $rCounts;
		}
		$db = self::db();
		$db->query('SELECT `geoip_country_code`, COUNT(*) AS `count` FROM `lines_live` WHERE `hls_end` = 0 GROUP BY `geoip_country_code`;');
		foreach ($db->get_raw_rows() ?: [] as $r) {
			$rCounts[(string) ($r['geoip_country_code'] ?? '')] = (int) $r['count'];
		}
		return $rCounts;
	}

	/**
	 * Connections closed in the last 7 days, by country; null when the panel
	 * does not keep closed connections. Read at most every 5 minutes.
	 *
	 * @return array<string, int>|null
	 */
	private static function countriesWeek(int $rNow): ?array {
		if (!SettingsManager::get('save_closed_connection')) {
			return null;
		}
		$rRows = (new FileCache(CACHE_TMP_PATH))->remember('overview_countries_week', 300, static function () use ($rNow): array|false {
			$db = self::db();
			if (!$db->query('SELECT `geoip_country_code`, COUNT(*) AS `count` FROM `lines_activity` WHERE `date_end` >= ? GROUP BY `geoip_country_code`;', $rNow - 7 * 86400)) {
				return false;
			}
			return $db->get_raw_rows() ?: [];
		});
		if (!is_array($rRows)) {
			return null;
		}
		$rCounts = [];
		foreach ($rRows as $r) {
			$rCounts[(string) ($r['geoip_country_code'] ?? '')] = (int) $r['count'];
		}
		return $rCounts;
	}

	/**
	 * The countries with the most connections; past COUNTRIES the rest are
	 * one "Other" row. pct is each count against the largest, for the bar.
	 *
	 * @param array<string, int> $rCounts code => count
	 * @param array<string, string> $rNames code => name
	 * @return array{total:int,rows:list<array{code:string,name:string,count:int,pct:int}>}
	 */
	public static function topCountries(array $rCounts, array $rNames): array {
		$rCounts = array_filter($rCounts, static fn (int $n): bool => $n > 0);
		// Most first; on a tie a known country before Unknown, then by code, so the order does not jump between polls.
		uksort($rCounts, static fn ($a, $b): int => [-$rCounts[$a], (string) $a === '', (string) $a] <=> [-$rCounts[$b], (string) $b === '', (string) $b]);
		$rTotal = array_sum($rCounts);
		$rRows = [];
		$rKeep = count($rCounts) > self::COUNTRIES ? self::COUNTRIES - 1 : self::COUNTRIES;
		foreach (array_slice($rCounts, 0, $rKeep, true) as $rCode => $rCount) {
			$rCode = (string) $rCode;
			$rRows[] = ['code' => $rCode, 'name' => $rCode === '' ? 'Unknown' : ($rNames[$rCode] ?? $rCode), 'count' => $rCount];
		}
		$rRest = array_sum(array_slice($rCounts, $rKeep, null, true));
		if ($rRest > 0) {
			$rRows[] = ['code' => '', 'name' => 'Other', 'count' => $rRest];
		}
		$rMax = max(array_merge([1], array_column($rRows, 'count')));
		foreach ($rRows as &$rRow) {
			$rRow['pct'] = (int) round($rRow['count'] / $rMax * 100);
		}
		unset($rRow);
		return ['total' => $rTotal, 'rows' => $rRows];
	}

	/**
	 * One part of the answer: its value, or null when reading it failed (logged).
	 *
	 * @template T
	 * @param callable(): T $rRead
	 * @return T|null
	 */
	private static function part(callable $rRead): mixed {
		try {
			return $rRead();
		} catch (\Throwable $e) {
			error_log('overview: ' . $e->getMessage());
			return null;
		}
	}
}
