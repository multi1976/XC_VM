<?php

namespace XcVm\Module\Golive;

use XcVm\Core\Cluster\NodeRole;
use XcVm\Core\Module\SourceDriverInterface;
use XcVm\Domain\Stream\PlayoutPrep;
use XcVm\Domain\Stream\StreamSource;
use XcVm\Streaming\Health\ProcessChecker;

/**
 * Source driver for golive:// (http) and golives:// (https) sources.
 *
 * The URL is the upstream one with only the scheme changed (Pattern B of
 * docs/en/development/source-drivers.md):
 *   golive://prov.example:8080/live/u/p/123.ts → http://prov.example:8080/live/u/p/123.ts
 *
 * Core refuses the driver by itself on a channel that needs ffmpeg
 * (transcoding, logo, custom ffmpeg, track map, RTMP output, push, delay) and
 * moves to the next source, so a plain http backup in the same list still runs
 * on ffmpeg. The fetch options (user agent, proxy, cookie, headers) go to a
 * 0600 file, never into argv where `ps` would show them.
 *
 * playout://<stream id>/<epoch> (0.4) is a created channel set to "Playout":
 * the engine plays the items `console.php created` prepared (CREATED_PATH
 * <id>_.info, cards included) in a loop, from where the clock started at
 * <epoch> says the channel is. Core picks this source itself.
 *
 * On a load balancer (0.9) the engine reads the provider from that node. Such a
 * node may have no way to MAIN's database (cluster mode 2), so everything here
 * comes from StreamSource, which answers from the node's own copy there.
 */
final class GoliveDriver implements SourceDriverInterface {
	public const BINARY = 'xcvm-golive';
	private const SCHEMES = ['golive' => 'http', 'golives' => 'https'];

	public function schemes(): array {
		// a created channel on a load balancer keeps playing through ffmpeg's concat
		return NodeRole::mainBuild() ? [...array_keys(self::SCHEMES), 'playout'] : array_keys(self::SCHEMES);
	}

	public function binary(): string {
		return self::BINARY;
	}

	public function buildArgv(array $ctx): array {
		$rPlayout = self::playoutOf((string) $ctx['url']);
		if ($rPlayout !== null) {
			return $this->playoutArgv($ctx, $rPlayout);
		}
		$rUpstream = self::upstream((string) $ctx['url']);
		if ($rUpstream === null) {
			throw new \InvalidArgumentException('not a valid golive:// or golives:// URL');
		}
		// a load balancer gets the module's files without install()
		self::ensureExecutable();
		$rHls = $ctx['hls'];
		$argv = [
			self::binaryPath(),
			// the source URL goes to the 0600 config with the fetch options: provider
			// URLs carry the account in their path, and argv is visible to `ps`
			'--config', self::writeConfig((int) $ctx['stream_id'], $rUpstream, (array) ($ctx['fetch'] ?? []), GoliveFailover::forStream((int) $ctx['stream_id'], (string) $ctx['url'], time()), GoliveFailover::labelFor((int) $ctx['stream_id'], (string) $ctx['url'])),
			'--playlist', $rHls['dir'] . $rHls['playlist'],
			'--segment', $rHls['dir'] . $rHls['segment_pattern'],
			'--hls-time', (string) $rHls['seg_time'],
			'--hls-init-time', (string) min(2, (int) $rHls['seg_time']), // core's ffmpeg fast start
			'--hls-list-size', (string) $rHls['list_size'],
			'--hls-delete-threshold', (string) $rHls['delete_threshold'],
			'--progress', (string) $ctx['progress_path'],
		];
		if (!empty($ctx['ingest'])) {
			array_push($argv, '--ingest', (string) $ctx['ingest']);
		}
		return $argv;
	}

	/**
	 * Called in ffprobe's place before a start, a failover and the priority
	 * return: the engine must be runnable and the source must answer MPEG-TS
	 * within a few seconds (two tries of 4 s at most, a second apart). Only the
	 * first packets are read, then the connection is closed.
	 */
	public function available(int $streamId, string $url): bool {
		$rPlayout = self::playoutOf($url);
		if ($rPlayout !== null) {
			// not while the channel is being built: its files are being rewritten
			return is_executable(self::binaryPath()) && !self::building($rPlayout['id']) && self::playoutItems($rPlayout['id']) !== [];
		}
		$rUpstream = self::upstream($url);
		self::ensureExecutable();
		if ($rUpstream === null || !is_executable(self::binaryPath())) {
			return false;
		}
		// An on-demand channel starts while a viewer waits: the engine checks
		// the source itself on its first connection (an answer that is not
		// MPEG-TS ends it at once, and the panel or the engine's own failover
		// goes on to the next source), so a probe here would only cost a second
		// and a second connection to the provider, which some refuse.
		if (self::onDemand($streamId)) {
			return true;
		}
		$rFetch = self::lastFetch($streamId);
		if (self::looksLikeTs($rUpstream, $rFetch)) {
			return true;
		}
		// A provider often refuses for a moment right after a connection of
		// this line closed; one more try keeps that from counting as one of
		// the stop_failures failed starts.
		sleep(1);
		return self::looksLikeTs($rUpstream, $rFetch);
	}

	/**
	 * The channel and epoch of a playout:// URL. Null too on a core without
	 * playout channels, as the load balancers' is.
	 *
	 * @return array{id:int,epoch:int}|null
	 */
	private static function playoutOf(string $url): ?array {
		return class_exists(PlayoutPrep::class) ? PlayoutPrep::parseUrl($url) : null;
	}

	/** Whether the channel is on demand on this server (started by its first viewer). */
	private static function onDemand(int $streamId): bool {
		try {
			return defined('SERVER_ID') && !empty(StreamSource::serverRow($streamId)['on_demand']);
		} catch (\Throwable) {
			return false;
		}
	}

	/** Whether `console.php created` is building the channel now (its .create pid lives). */
	public static function building(int $streamId): bool {
		$rFile = CREATED_PATH . $streamId . '_.create';
		$rPid = is_file($rFile) ? intval(@file_get_contents($rFile)) : 0;
		return $rPid > 0 && ProcessChecker::checkPID($rPid, 'XC_VMCreate[' . $streamId . ']');
	}

	/**
	 * The items of a playout channel, in order: what `console.php created`
	 * prepared and listed in <id>_.info, as far as the files exist. The VOD
	 * cron moves that file into streams_servers.cc_info once the build is
	 * done, so the row is read when the file is gone.
	 *
	 * @return list<array{path:string,title:string}>
	 */
	public static function playoutItems(int $streamId): array {
		$rRaw = (string) @file_get_contents(CREATED_PATH . $streamId . '_.info');
		if ($rRaw === '') {
			try {
				$rRaw = (string) (StreamSource::serverRow($streamId)['cc_info'] ?? '');
			} catch (\Throwable) {
				$rRaw = '';
			}
		}
		$rInfo = json_decode($rRaw, true);
		$rItems = [];
		foreach (is_array($rInfo) ? $rInfo : [] as $rItem) {
			$rPath = (string) ($rItem['path'] ?? '');
			if ($rPath !== '' && is_file($rPath)) {
				$rItems[] = ['path' => $rPath, 'title' => ($rItem['kind'] ?? '') === 'bumper' ? '' : (string) ($rItem['title'] ?? '')];
			}
		}
		return $rItems;
	}

	/** @param array{id:int,epoch:int} $playout */
	private function playoutArgv(array $ctx, array $playout): array {
		$rItems = self::playoutItems($playout['id']);
		if ($rItems === []) {
			throw new \InvalidArgumentException('the playout channel has no prepared items');
		}
		$rDir = dirname(self::configPath($playout['id']));
		if (!is_dir($rDir) && !@mkdir($rDir, 0700, true) && !is_dir($rDir)) {
			throw new \RuntimeException('cannot create ' . $rDir);
		}
		$rPath = $rDir . '/' . $playout['id'] . '.playout.json';
		$rTmp = $rPath . '.' . getmypid() . '.tmp';
		$rConfig = [
			'items' => $rItems,
			'epoch' => $playout['epoch'],
			'cache' => $rDir . '/' . $playout['id'] . '.playout-cache.json',
			'now'   => $rDir . '/' . $playout['id'] . '.now.json',
		];
		if (file_put_contents($rTmp, json_encode($rConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false) {
			throw new \RuntimeException('cannot write ' . $rPath);
		}
		rename($rTmp, $rPath);
		$rHls = $ctx['hls'];
		$argv = [
			self::binaryPath(),
			'--playout', $rPath,
			'--playlist', $rHls['dir'] . $rHls['playlist'],
			'--segment', $rHls['dir'] . $rHls['segment_pattern'],
			'--hls-time', (string) $rHls['seg_time'],
			'--hls-init-time', (string) min(2, (int) $rHls['seg_time']),
			'--hls-list-size', (string) $rHls['list_size'],
			'--hls-delete-threshold', (string) $rHls['delete_threshold'],
			'--progress', (string) $ctx['progress_path'],
		];
		if (!empty($ctx['ingest'])) {
			array_push($argv, '--ingest', (string) $ctx['ingest']);
		}
		return $argv;
	}

	/** The fetch options of the stream's last start (written by buildArgv), so the check asks like the engine does. */
	private static function lastFetch(int $streamId): array {
		$rJson = @file_get_contents(self::configPath($streamId));
		$rData = is_string($rJson) ? json_decode($rJson, true) : null;
		return is_array($rData['fetch'] ?? null) ? $rData['fetch'] : [];
	}

	/** http(s) URL for a golive(s):// one, or null when it is not one of ours. */
	public static function upstream(string $url): ?string {
		if (!preg_match('~^([A-Za-z][A-Za-z0-9+.-]*)://(.+)$~', trim($url), $m)) {
			return null;
		}
		$rScheme = self::SCHEMES[strtolower($m[1])] ?? null;
		if ($rScheme === null || preg_match('~[\s\x00-\x1f]~', $m[2])) {
			return null;
		}
		$rUpstream = $rScheme . '://' . $m[2];
		$rHost = parse_url($rUpstream, PHP_URL_HOST);
		return is_string($rHost) && $rHost !== '' ? $rUpstream : null;
	}

	public static function binaryPath(): string {
		return __DIR__ . '/bin/' . self::BINARY;
	}

	public static function configPath(int $streamId): string {
		return TMP_PATH . 'golive/' . $streamId . '.json';
	}

	/** An archive or a copy can drop the executable bit; put it back. */
	public static function ensureExecutable(): void {
		$rBin = self::binaryPath();
		if (is_file($rBin) && !is_executable($rBin)) {
			@chmod($rBin, 0755);
		}
	}

	/** Where the engine tells which source it plays, its last switch (failover) and the last loop found. */
	public static function statusPath(int $streamId): string {
		return TMP_PATH . 'golive/' . $streamId . '.status.json';
	}

	/** Where the panel asks the engine to go back to a source of its list (0.8: back to source 1 when nobody watches). */
	public static function backPath(int $streamId): string {
		return TMP_PATH . 'golive/' . $streamId . '.back';
	}

	/** The fetch-option and status files of a channel. */
	public static function removeFiles(int $streamId): void {
		foreach ([self::configPath($streamId), self::statusPath($streamId), self::statusPath($streamId) . '.seen', self::backPath($streamId)] as $rFile) {
			if (is_file($rFile)) {
				@unlink($rFile);
			}
		}
	}

	/** @param array{sources: list<array{url:string,label:string}>, label: string}|null $failover */
	private static function writeConfig(int $streamId, string $source, array $fetch, ?array $failover = null, string $label = ''): string {
		$rDir = dirname(self::configPath($streamId));
		if (!is_dir($rDir) && !@mkdir($rDir, 0700, true) && !is_dir($rDir)) {
			throw new \RuntimeException('cannot create ' . $rDir);
		}
		$rFetch = array_intersect_key($fetch, array_flip(['user_agent', 'proxy', 'cookie', 'headers']));
		$rPath = self::configPath($streamId);
		$rTmp = $rPath . '.' . getmypid() . '.tmp';
		// the status file: the source played, its switches (0.5) and a loop found on it (0.7.1)
		$rConfig = ['source' => $source, 'fetch' => (object) $rFetch, 'clock_repair' => GoliveClockCommand::mode($streamId), 'status' => self::statusPath($streamId), 'label' => $failover['label'] ?? $label];
		@unlink(self::statusPath($streamId));
		if ($failover !== null) {
			// the other sources carry accounts too: they stay in this 0600 file
			$rConfig['failover'] = ['sources' => $failover['sources'], 'label' => $failover['label'], 'switch_after' => 10, 'status' => self::statusPath($streamId)];
			$rConfig['back'] = self::backPath($streamId);
			@unlink(self::backPath($streamId));
		}
		if (file_put_contents($rTmp, json_encode($rConfig, JSON_UNESCAPED_SLASHES)) === false) {
			throw new \RuntimeException('cannot write ' . $rPath);
		}
		@chmod($rTmp, 0600);
		rename($rTmp, $rPath);
		return $rPath;
	}

	/** The source answers 200 with MPEG-TS sync bytes in its first packets. */
	private static function looksLikeTs(string $upstream, array $fetch = []): bool {
		$rBody = '';
		$rHeaders = [];
		foreach (preg_split('/\r?\n/', (string) ($fetch['headers'] ?? '')) as $rLine) {
			if (str_contains($rLine, ':')) {
				$rHeaders[] = trim($rLine);
			}
		}
		$ch = curl_init($upstream);
		curl_setopt_array($ch, [
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS      => 5,
			CURLOPT_CONNECTTIMEOUT => 3,
			CURLOPT_TIMEOUT        => 4,
			CURLOPT_USERAGENT      => (string) (($fetch['user_agent'] ?? '') !== '' ? $fetch['user_agent'] : 'VLC/3.0.20 LibVLC/3.0.20'),
			CURLOPT_HTTPHEADER     => $rHeaders,
			CURLOPT_SSL_VERIFYPEER => false,
			CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$rBody): int {
				$rBody .= $chunk;
				return strlen($rBody) >= 188 * 8 ? -1 : strlen($chunk); // enough: abort the transfer
			},
		]);
		if (($fetch['cookie'] ?? '') !== '') {
			curl_setopt($ch, CURLOPT_COOKIE, (string) $fetch['cookie']);
		}
		if (($fetch['proxy'] ?? '') !== '') {
			curl_setopt($ch, CURLOPT_PROXY, (string) $fetch['proxy']);
		}
		curl_exec($ch);
		$rCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		curl_close($ch);
		if ($rCode !== 200 || strlen($rBody) < 188 * 3) {
			return false;
		}
		for ($i = 0; $i < 188; $i++) {
			if ($rBody[$i] === "\x47" && $rBody[$i + 188] === "\x47" && $rBody[$i + 376] === "\x47") {
				return true;
			}
		}
		return false;
	}
}
