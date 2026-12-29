<?php

namespace XcVm\Cli\Commands;

use XcVm\Cli\CommandInterface;
use XcVm\Core\Process\ProcessManager;
use XcVm\Domain\Epg\CreatedChannelEpg;
use XcVm\Domain\Stream\PlayoutPrep;
use XcVm\Domain\Stream\StreamProcess;
use XcVm\Domain\Stream\StreamSource;
use XcVm\Domain\Stream\StreamStateWriter;
use XcVm\Streaming\Codec\FFmpegCommand;
use XcVm\Streaming\Codec\FfmpegPaths;
use XcVm\Streaming\Codec\FFprobeRunner;

/**
 * CreatedCommand — created command
 *
 * @package XC_VM_CLI_Commands
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class CreatedCommand implements CommandInterface {
	/** A source listed many times is prepared and read once. A module asks for this before it lists its songs over and over. */
	public const ONCE_PER_SOURCE = true;

	public function getName(): string {
		return 'created';
	}

	public function getDescription(): string {
		return 'Created Channel — create channel from sources';
	}

	public function execute(array $rArgs): int {
		if (posix_getpwuid(posix_geteuid())['name'] != 'xc_vm') {
			echo "Please run as XC_VM!\n";
			return 1;
		}

		if (empty($rArgs[0])) {
			return 0;
		}

		register_shutdown_function(function () {
			global $db;
			if (is_object($db)) {
				$db->close_mysql();
			}
		});

		$rStreamID = intval($rArgs[0]);
		$this->checkRunning($rStreamID);
		set_time_limit(0);
		cli_set_process_title('XC_VMCreate[' . $rStreamID . ']');

		global $db;

		// The channel and this node's row: MAIN's database, or its replica and its own store (StreamSource::local).
		$rStreamInfo = StreamSource::createdRow($rStreamID, $db);
		if ($rStreamInfo === null) {
			echo "Channel doesn't exist.\n";
			return 1;
		}
		$rServerInfo = StreamSource::builtServerRow($rStreamID, $db);

		if ($rServerInfo === null) {
			echo "Channel doesn't exist on this server.\n";
			return 1;
		}

		$rStreamInfo['stream_source'] = json_decode($rStreamInfo['stream_source'], true);
		$rServerInfo['cchannel_rsources'] = json_decode($rServerInfo['cchannel_rsources'], true);

		if (!$rServerInfo['cchannel_rsources']) {
			$rServerInfo['cchannel_rsources'] = [];
		}

		// a source listed more than once is prepared once
		$rSourcesLeft = array_unique(array_diff($rStreamInfo['stream_source'], $rServerInfo['cchannel_rsources']));

		if ($rSourcesLeft === [] && $rStreamInfo['stream_source'] === $rServerInfo['cchannel_rsources']) {
			// A build stopped after its items but before the list and the timeline
			// would otherwise never finish: the channel waits for <id>_.info forever.
			// A playout channel always goes on: its cards and list are cheap to check (a
			// card is only made when what it shows changed).
			// (the VOD cron moves a finished build's .info into cc_info: either counts)
			if (!PlayoutPrep::isPlayout($rStreamInfo) && is_file(CREATED_PATH . $rStreamID . '_.list') && (is_file(CREATED_PATH . $rStreamID . '_.info') || !empty($rServerInfo['cc_info']))) {
				echo 'Nothing to build - all sources are already encoded.' . "\n";
				@unlink(CREATED_PATH . $rStreamID . '_.create');
				return 0;
			}
			echo 'All sources are encoded; checking the cards and writing the channel list and timeline.' . "\n";
		}

		$rTotal = count(array_unique($rStreamInfo['stream_source']));
		$rDone = $rTotal - count($rSourcesLeft);
		echo 'Building channel ' . $rStreamID . ' (' . $rStreamInfo['stream_display_name'] . '): ' . count($rSourcesLeft) . ' of ' . $rTotal . ' source(s) left' . "\n";

		// Fingerprint every item (one probe each) and decide copy vs transcode so the
		// concat is a single uniform variant. A set transcode profile keeps the old
		// behaviour: every item is transcoded with it (sentinel target never matches).
		// The probe runs on the node-local resolved path and is reused for the duration below.
		$rFingerprints = $rProbes = [];
		foreach ($rStreamInfo['stream_source'] as $rI => $rSrc) {
			[, $rPath] = $this->localSource($rSrc);
			if (!array_key_exists($rSrc, $rProbes)) {
				$rProbes[$rSrc] = $rPath ? FFprobeRunner::probeStream($rPath) : null;
			}
			$rFingerprints[$rI] = StreamProcess::channelItemFingerprint($rProbes[$rSrc], (string) $rI);
		}
		// Playout (golive): every item is copied; only the audio is made AAC 48 kHz stereo.
		$rPlayout = PlayoutPrep::isPlayout($rStreamInfo);
		if ($rPlayout && ($rProblems = PlayoutPrep::problems($rProbes)) !== []) {
			// Checked before anything is built: one file a player cannot decode
			// would freeze or blank the channel when its turn comes.
			$rLines = [];
			foreach ($rProblems as $rSource => $rWhy) {
				$rName = basename((string) ($this->localSource($rSource)[1] ?: $rSource));
				$rLines[] = $rName . ': ' . $rWhy;
				echo 'Cannot play as it is: ' . $rName . ' - ' . $rWhy . "\n";
			}
			$rError = count($rProblems) . ' file(s) cannot be played without re-encoding; remove them or re-encode them, then save the channel again. ' . implode('; ', array_slice($rLines, 0, 5)) . (count($rLines) > 5 ? '; and ' . (count($rLines) - 5) . ' more' : '');
			StreamStateWriter::updateRow(intval($rServerInfo['server_stream_id']), ['progress_info' => json_encode(['cc_encode' => ['phase' => 'failed', 'error' => mb_substr($rError, 0, 1000)]], JSON_UNESCAPED_UNICODE)], $db);
			echo 'Build stopped.' . "\n";
			@unlink(CREATED_PATH . $rStreamID . '_.create');
			return 1;
		}
		$rHasProfile = !$rPlayout && !empty($rStreamInfo['transcode_profile_id']) && !empty($rStreamInfo['profile_options']);
		$rPlan = StreamProcess::channelItemPlan($rFingerprints, $rHasProfile ? ['v' => 'profile', 'a' => 'profile'] : null);
		// No profile: items off the dominant target are re-encoded TO it (channelTranscodeArgs).
		$rNormalizeTo = $rHasProfile ? null : StreamProcess::channelItemTarget($rFingerprints);
		$rPlanBySource = [];
		foreach ($rStreamInfo['stream_source'] as $rI => $rSrc) {
			$rPlanBySource[$rSrc] = $rPlan[$rI];
			if (strncmp($rFingerprints[$rI]['v'], '?', 1) === 0) {
				// Cannot inspect it, so cannot normalize it: build as copy.
				$rPlanBySource[$rSrc] = 'copy';
				echo 'Item not probeable, building as copy: ' . $rSrc . "\n";
			}
		}
		// Every item must share one encode target; the dominant target can shift
		// when the playlist is edited (e.g. adding items of a different codec).
		// Builds are incremental (only $rSourcesLeft is (re)encoded), so if the
		// target changed since the last build the already-built .ts were encoded
		// to a different target — rebuild every item, or the concat mixes codecs/
		// resolutions mid-stream. A set profile transcodes every item to it, so it
		// is keyed by profile id; no profile is keyed by the dominant fingerprint.
		$rTargetSig = $rPlayout ? 'po:1' : ($rHasProfile
			? 'p:' . intval($rStreamInfo['transcode_profile_id'])
			: 't:' . json_encode($rNormalizeTo));
		$rSigFile = CREATED_PATH . intval($rStreamID) . '_.target';
		$rPrevSig = is_file($rSigFile) ? trim((string) file_get_contents($rSigFile)) : '';
		// Rebuild every item when the target differs from the recorded one — OR when
		// items were already built but no signature exists (a channel built before
		// this guard, or whose sidecar was lost): their .ts were encoded to an
		// unknown target, so the only safe assumption is that they may not match.
		// $rTargetSig is never '' (it carries a p:/t: prefix), so a missing sig with
		// items already built always triggers the rebuild; a first-ever build has an
		// empty cchannel_rsources and is left to build incrementally.
		if ($rPrevSig !== $rTargetSig && $rServerInfo['cchannel_rsources'] !== []) {
			echo 'Canonical target changed; rebuilding all ' . $rTotal . " item(s).\n";
			$rServerInfo['cchannel_rsources'] = [];
			StreamStateWriter::updateRow(intval($rServerInfo['server_stream_id']), ['cchannel_rsources' => json_encode([])], $db);
			$rSourcesLeft = array_unique($rStreamInfo['stream_source']);
			$rDone = 0;
		}
		file_put_contents($rSigFile, $rTargetSig);
		foreach ($rSourcesLeft as $rSource) {
			$rMD5 = md5($rSource);
			$rProgressFile = CREATED_PATH . intval($rStreamID) . '_' . $rMD5 . '.progress';

			if (file_exists(CREATED_PATH . intval($rStreamID) . '_' . $rMD5 . '.pid')) {
				$rCurrentPID = intval(file_get_contents(CREATED_PATH . intval($rStreamID) . '_' . $rMD5 . '.pid'));

				if (ProcessManager::isRunning($rCurrentPID, FfmpegPaths::cpu())) {
					exec('kill -9 ' . $rCurrentPID);
				}
			}
			@unlink($rProgressFile);
			echo 'Processing source [' . ($rDone + 1) . '/' . $rTotal . ']: ' . $rSource . '...' . "\n";

			// Source duration (best effort, local sources only) — needed to turn
			// ffmpeg's out_time into a percentage.
			[, $rProbePath] = $this->localSource($rSource);
			if (strncmp($rSource, 'vod:', 4) === 0 && !$rProbePath) {
				// Not encoded on this server: nothing to add to the concat list. It is still
				// recorded in cchannel_rsources, so a VOD encoded later needs a rebuild to appear.
				echo "\t" . 'Skipped (VOD not encoded on this server)' . "\n";
				$rDone++;
				$rServerInfo['cchannel_rsources'][] = $rSource;
				StreamStateWriter::updateRow(intval($rServerInfo['server_stream_id']), ['cchannel_rsources' => json_encode($rServerInfo['cchannel_rsources'])], $db);
				continue;
			}
			$rDuration = 0;
			if ($rProbePath && ($rProbe = $rProbes[$rSource] ?? false)) {
				$rDuration = floatval($rProbe['of_duration'] ?? 0);
			}

			if ($rPlayout) {
				global $rServers;
				[, $rInput] = StreamProcess::resolveChannelSource($rSource, $rServers);
				$rItemBase = CREATED_PATH . intval($rStreamID) . '_' . $rMD5;
				@unlink($rItemBase . '.pid');
				// beside the one that may be on air now; it takes its name when it is whole
				shell_exec(PlayoutPrep::itemCommand((string) $rInput, $rItemBase . '.new', $rItemBase, $rProbes[$rSource] ?? null));
				$rItemPID = intval(@file_get_contents($rItemBase . '.pid'));
			} else {
				$rItemPID = FFmpegCommand::createChannelItem($rStreamID, $rSource, ($rPlanBySource[$rSource] ?? 'transcode') === 'copy', (($rPlanBySource[$rSource] ?? 'transcode') === 'transcode' ? $rNormalizeTo : null));
			}
			$db->close_mysql();
			if ($rItemPID > 0) {
				$rLastUpdate = 0;
				while (ProcessManager::isRunning($rItemPID, FfmpegPaths::cpu())) {
					sleep(1);
					if (time() - $rLastUpdate < 10) {
						continue;
					}
					$rLastUpdate = time();

					$rEncode = $this->readEncodeProgress($rProgressFile);
					$rOutSecs = (isset($rEncode['out_time_us']) ? intval($rEncode['out_time_us']) / 1000000 : 0);
					$rPct = ($rDuration > 0 ? min(99.9, round($rOutSecs / $rDuration * 100, 1)) : null);

					echo "\t" . 'Encoding ' . gmdate('H:i:s', (int) $rOutSecs)
						. ($rDuration > 0 ? ' / ' . gmdate('H:i:s', (int) $rDuration) . ' (' . $rPct . '%)' : '')
						. (isset($rEncode['speed']) ? ' @ ' . $rEncode['speed'] : '') . "\n";

					$this->reconnect($db);
					StreamStateWriter::updateRow(intval($rServerInfo['server_stream_id']), ['progress_info' => json_encode(['cc_encode' => [
						'source'   => $rDone + 1,
						'total'    => $rTotal,
						'pct'      => $rPct,
						'out_time' => gmdate('H:i:s', (int) $rOutSecs),
						'speed'    => ($rEncode['speed'] ?? null),
					]
					])
					], $db);
					$db->close_mysql();
				}
			}
			$this->reconnect($db);
			if ($rPlayout) {
				$rNew = CREATED_PATH . intval($rStreamID) . '_' . $rMD5;
				clearstatcache(true, $rNew . '.new');
				if ((int) @filesize($rNew . '.new') > 0) {
					rename($rNew . '.new', $rNew . '.ts');
				} else {
					@unlink($rNew . '.new');
				}
			}
			@unlink(CREATED_PATH . intval($rStreamID) . '_' . $rMD5 . '.pid');
			@unlink(CREATED_PATH . intval($rStreamID) . '_' . $rMD5 . '.errors');
			@unlink($rProgressFile);

			$rDone++;
			echo "\t" . 'Source finished (' . $rDone . '/' . $rTotal . ')' . "\n";
			$rServerInfo['cchannel_rsources'][] = $rSource;
			StreamStateWriter::updateRow(intval($rServerInfo['server_stream_id']), ['cchannel_rsources' => json_encode($rServerInfo['cchannel_rsources'])], $db);
		}

		// Every source is in; the cards, the list and the timeline are still to come:
		// the panel shows 99 % until they are, not 100 % (SearchAjaxController).
		StreamStateWriter::updateRow(intval($rServerInfo['server_stream_id']), ['progress_info' => json_encode(['cc_encode' => ['phase' => 'finishing']])], $db);

		// Playout: each film's title (for the EPG) and an "Up next" card before it (unless switched off).
		$rPlayed = PlayoutPrep::rounds($rStreamInfo['stream_source'], PlayoutPrep::roundCount($rStreamInfo));
		if (count($rPlayed) > count($rStreamInfo['stream_source'])) {
			echo 'Playing them in ' . count($rPlayed) / count($rStreamInfo['stream_source']) . ' different orders before the first comes again.' . "\n";
		}
		$rCards = $rPlayout ? $this->buildCards($rStreamID, $rPlayed, $rProbes, PlayoutPrep::bumpersOn($rStreamInfo)) : [];

		$rOutputList = '';
		$rListSources = [];
		$rListKinds = [];
		$rListTitles = [];
		foreach ($rPlayed as $rPlace => $rSource) {
			[$rServerID, $rSourcePath] = $this->localSource($rSource, true);

			if ($rServerID == SERVER_ID && intval($rStreamInfo['movie_symlink']) == 1) {
				if ($rSourcePath && file_exists($rSourcePath)) {
					$rOutputList .= self::concatLine($rSourcePath);
					$rListSources[] = $rSource;
				}
			} else {
				$rCreatedFile = CREATED_PATH . $rStreamID . '_' . md5($rSource) . '.ts';
				if (file_exists($rCreatedFile)) {
					if (($rCards[$rPlace]['file'] ?? null) !== null) {
						$rOutputList .= self::concatLine($rCards[$rPlace]['file']);
						$rListSources[] = null;
						$rListKinds[] = 'bumper';
						$rListTitles[] = '';
					}
					$rOutputList .= self::concatLine($rCreatedFile);
					$rListSources[] = $rSource;
					$rListKinds[] = 'film';
					$rListTitles[] = $rCards[$rPlace]['title'] ?? null;
				}
			}
		}

		// Write the list directly: a 1000+ episode list exceeds the ~128KB argv
		// limit when piped through the shell (E2BIG), so the channel never aired.
		file_put_contents(CREATED_PATH . intval($rStreamID) . '_.list', $rOutputList);

		StreamProcess::updateStream($rStreamID);

		$rInt = $rSeconds = 0;
		$rList = explode("\n", file_get_contents(CREATED_PATH . $rStreamID . '_.list'));
		$rReturn = [];
		$rFileInfos = [];
		$rLine = -1;

		foreach ($rList as $rItem) {
			$parts = explode("'", $rItem);
			if (!isset($parts[1])) {
				continue;
			}

			$rFilename = $parts[1];
			$rLine++;

			if (file_exists($rFilename)) {
				$rFirst = !isset($rFileInfos[$rFilename]);
				$rFileInfo = $rFileInfos[$rFilename] ??= FFprobeRunner::probeStream($rFilename);
				$rEntry = [
					'position' => $rInt,
					'filename' => basename($rFilename),
					'source' => $rListSources[$rLine] ?? null,
					'path' => $rFilename,
					// once is enough: a playout channel may list its songs many times over
					'stream_info' => $rFirst || !$rPlayout ? $rFileInfo : null,
					'seconds' => $rFileInfo['of_duration'],
					'start' => $rSeconds,
					'finish' => $rSeconds + $rFileInfo['of_duration']
				];
				if ($rPlayout) {
					// golive plays the list as is: what is a card, and each film's title for the EPG
					$rEntry['kind'] = $rListKinds[$rLine] ?? 'film';
					if (($rListTitles[$rLine] ?? null) !== null) {
						$rEntry['title'] = $rListTitles[$rLine];
					}
				}
				$rReturn[] = $rEntry;

				$rSeconds += $rFileInfo['of_duration'];
				$rInt++;
			}
		}

		$rInfoJson = json_encode($rReturn, JSON_UNESCAPED_UNICODE);
		file_put_contents(CREATED_PATH . $rStreamID . '_.info', $rInfoJson);
		// Persist the fresh timeline to cc_info now: regenerate() reads cc_info
		// first (the portable copy MAIN's daily cron uses), so without this an
		// incremental rebuild's EPG would reflect the previous build's timeline.
		StreamStateWriter::updateRow(intval($rServerInfo['server_stream_id']), ['cc_info' => $rInfoJson], $db);
		// What is built is exactly the list just written. The builder only added to this
		// record, so a source taken out of the channel, or one listed more than once, left
		// it with another count than stream_source, and the panel, which compares the
		// counts, showed the running channel as "100% DONE" and offered no player.
		StreamStateWriter::updateRow(intval($rServerInfo['server_stream_id']), [
			'cchannel_rsources' => json_encode($rStreamInfo['stream_source'], JSON_UNESCAPED_UNICODE),
			'progress_info' => '',
		], $db);
		// The build is over: golive plays a channel only once no build holds it.
		@unlink(CREATED_PATH . $rStreamID . '_.create');
		if ($rPlayout) {
			$this->startOver((int) $rStreamID, (int) $rServerInfo['server_stream_id'], $db);
		}
		CreatedChannelEpg::regenerate((int) $rStreamID);

		echo 'Completed!' . "\n";

		return 0;
	}

	/**
	 * A rebuilt playout channel starts over from its first film: its clock
	 * (stream_started) belonged to the old list, so a restart would resume
	 * somewhere in the middle of the new one, and its EPG would follow the old
	 * clock while the engine still plays the old items. The clock is cleared, so
	 * the next start begins at the first film and anchors the EPG there; a
	 * channel that is running is restarted now to pick up the new list.
	 */
	private function startOver(int $rStreamID, int $rServerStreamID, object $db): void {
		$db->query('SELECT `monitor_pid`, `pid` FROM `streams_servers` WHERE `server_stream_id` = ?;', $rServerStreamID);
		$rRow = $db->get_row() ?: [];
		StreamStateWriter::updateRow($rServerStreamID, ['stream_started' => 0], $db);
		if ((int) ($rRow['monitor_pid'] ?? 0) > 0 || (int) ($rRow['pid'] ?? 0) > 0) {
			echo 'Restarting the channel from its first film.' . "\n";
			StreamProcess::startMonitor($rStreamID, 1);
		}
	}

	/**
	 * The title of every film of a playout channel and, when $rMake, its "Up
	 * next" card, made once: place in the list => [file (null: no card), title].
	 * What comes next differs from round to round, so a film has several. A card
	 * that cannot be made is left out (the film still plays); cards no longer
	 * in use are deleted.
	 *
	 * @param list<string> $rSources
	 * @param array<string, mixed> $rProbes source => FFprobeRunner::probeStream()
	 * @return array<int, array{file:?string,title:string}>
	 */
	private function buildCards(int $rStreamID, array $rSources, array $rProbes, bool $rMake): array {
		$rFilms = $rInfo = $rKnown = [];
		foreach ($rSources as $rPlace => $rSource) {
			if (isset($rKnown[$rSource])) {
				$rFilms[] = $rFilms[$rKnown[$rSource]];
				$rInfo[] = ['place' => $rPlace] + $rInfo[$rKnown[$rSource]];
				continue;
			}
			if (!is_file(CREATED_PATH . $rStreamID . '_' . md5($rSource) . '.ts')) {
				continue;
			}
			[, $rPath] = $this->localSource($rSource);
			$rSeconds = floatval($rProbes[$rSource]['of_duration'] ?? 0);
			$rTitle = $rYear = $rPoster = '';
			if (preg_match('/^vod:(\d+)$/', $rSource, $m) && ($rVod = StreamSource::plainRow((int) $m[1])) !== null) {
				$rProps = json_decode((string) ($rVod['movie_properties'] ?? ''), true) ?: [];
				$rTitle = (string) (($rProps['name'] ?? '') !== '' ? $rProps['name'] : $rVod['stream_display_name']);
				$rYear = (string) ($rVod['year'] ?? '');
				if ($rYear === '' && preg_match('/^(\d{4})/', (string) ($rProps['release_date'] ?? $rProps['releasedate'] ?? ''), $y)) {
					$rYear = $y[1];
				}
				$rPoster = (string) ($rProps['movie_image'] ?? $rProps['cover_big'] ?? '');
			}
			if ($rTitle === '') {
				$rName = substr($rSource, 0, 2) === 's:' ? explode(':', $rSource, 3)[2] : $rSource;
				[$rTitle, $rYear] = PlayoutPrep::titleFromName(basename($rName));
			}
			$rKnown[$rSource] = count($rFilms);
			$rFilms[] = ['title' => $rTitle, 'year' => $rYear, 'seconds' => $rSeconds];
			$rInfo[] = ['place' => $rPlace, 'source' => $rSource, 'path' => $rPath, 'poster' => $rPoster, 'seconds' => $rSeconds];
		}
		$rCards = $rKeep = $rPictures = [];
		foreach (PlayoutPrep::bumperPlan($rFilms, 3, count($rKnown)) as $k => $rSpec) {
			$rSource = $rInfo[$k]['source'];
			$rPlace = $rInfo[$k]['place'];
			$rCards[$rPlace] = ['file' => null, 'title' => $rSpec['next']];
			if (!$rMake) {
				continue;
			}
			$rKey = PlayoutPrep::bumperKey($rSpec, $rInfo[$k]['poster'] !== '' ? $rInfo[$k]['poster'] : 'frame:' . $rSource);
			$rFile = CREATED_PATH . $rStreamID . '_b_' . $rKey . '.ts';
			$rKeep[$rFile] = true;
			if (!is_file($rFile)) {
				$rTmp = CREATED_PATH . $rStreamID . '_b_' . $rKey;
				// one poster per film, however many cards it has
				$rPicture = $rPictures[$rSource] ??= PlayoutPrep::picture($rInfo[$k]['poster'], $rInfo[$k]['path'], $rInfo[$k]['seconds'], CREATED_PATH . $rStreamID . '_b_' . md5($rSource) . '.jpg');
				echo 'Making the "Up next" card for ' . $rSpec['next'] . ' (background: ' . ($rPicture[0] ?? 'gradient') . ")\n";
				file_put_contents($rTmp . '.ass', PlayoutPrep::bumperAss($rSpec));
				$rArgs = PlayoutPrep::bumperArgs($rPicture, $rTmp . '.ass', dirname(FFMPEG_FONT), $rFile . '.part', count($rSpec['later']));
				exec('timeout 120 ' . implode(' ', array_map('escapeshellarg', $rArgs)) . ' 2>&1', $rOutput, $rCode);
				if ($rCode === 0 && is_file($rFile . '.part') && filesize($rFile . '.part') > 0) {
					rename($rFile . '.part', $rFile);
				} else {
					echo "\t" . 'Card not made (' . trim(implode(' ', array_slice($rOutput ?? [], -2))) . "): the film plays without it\n";
					@unlink($rFile . '.part');
				}
				$rOutput = [];
				@unlink($rTmp . '.ass');
			}
			if (is_file($rFile)) {
				$rCards[$rPlace]['file'] = $rFile;
			}
		}
		foreach (array_keys($rPictures) as $rSource) {
			@unlink(CREATED_PATH . $rStreamID . '_b_' . md5($rSource) . '.jpg');
		}
		foreach (glob(CREATED_PATH . $rStreamID . '_b_*.ts') ?: [] as $rOld) {
			if (!isset($rKeep[$rOld])) {
				@unlink($rOld);
			}
		}
		return $rCards;
	}

	/**
	 * [serverId, path] of a playlist entry. A `vod:<id>` entry resolves to its encoded
	 * file (null when not encoded here); `s:<server>:<path>` has a path only when local
	 * unless $rAnyServer.
	 *
	 * @return array{0:int,1:?string}
	 */
	private function localSource(string $rSource, bool $rAnyServer = false): array {
		if (strncmp($rSource, 'vod:', 4) === 0) {
			return [SERVER_ID, StreamProcess::resolveVodSource($rSource, SERVER_ID)];
		}
		if (substr($rSource, 0, 2) == 's:') {
			$rSplit = explode(':', $rSource, 3);
			$rServerID = intval($rSplit[1]);
			return [$rServerID, ($rAnyServer || $rServerID == SERVER_ID) ? $rSplit[2] : null];
		}
		return [SERVER_ID, $rSource];
	}

	/**
	 * MAIN's database again after an encode, unless this node's streams are
	 * its own (StreamSource::local): its writes then go to its store and the
	 * agent, and a write that falls back to MAIN's row reconnects by itself.
	 */
	private function reconnect(object $rDb): void {
		if (!StreamSource::local()) {
			$rDb->db_connect();
		}
	}

	/**
	 * Parse the tail of an ffmpeg -progress file into key => value pairs.
	 * Later blocks overwrite earlier keys, so the result reflects the
	 * most recent progress snapshot.
	 */
	private function readEncodeProgress(string $rFile): array {
		if (!is_file($rFile)) {
			return [];
		}

		$rHandle = @fopen($rFile, 'r');
		if (!$rHandle) {
			return [];
		}
		if (filesize($rFile) > 4096) {
			fseek($rHandle, -4096, SEEK_END);
		}
		$rTail = stream_get_contents($rHandle);
		fclose($rHandle);

		$rOutput = [];
		foreach (array_filter(array_map('trim', explode("\n", (string) $rTail))) as $rRow) {
			$rParts = explode('=', $rRow, 2);
			if (count($rParts) == 2) {
				$rOutput[trim($rParts[0])] = trim($rParts[1]);
			}
		}
		return $rOutput;
	}

	private function checkRunning($rStreamID): void {
		clearstatcache(true);

		$createFile = CREATED_PATH . $rStreamID . '_.create';
		$rPID = null;

		if (file_exists($createFile)) {
			$rPID = intval(file_get_contents($createFile));
		}

		if (empty($rPID)) {
			shell_exec("kill -9 `ps -ef | grep 'XC_VMCreate\\[" . intval($rStreamID) . "\\]' | grep -v grep | awk '{print \$2}'`;");
		} else {
			if (file_exists('/proc/' . $rPID)) {
				$rCommand = trim(file_get_contents('/proc/' . $rPID . '/cmdline'));
				if ($rCommand == 'XC_VMCreate[' . $rStreamID . ']') {
					posix_kill($rPID, 9);
				}
			}
		}

		file_put_contents($createFile, getmypid());
	}

	/**
	 * One file of the list ffmpeg's concat demuxer reads. A quote in the path
	 * is written as ffmpeg reads one inside quotes ('\\''): bare, it ended
	 * the path there, the list did not parse, and the channel never started.
	 */
	public static function concatLine(string $rPath): string {
		return "file '" . str_replace("'", "'\\''", $rPath) . "'\n";
	}
}
