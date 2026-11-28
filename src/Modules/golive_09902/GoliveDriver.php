<?php

namespace XcVm\Module\Golive;

use XcVm\Core\Module\SourceDriverInterface;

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
 */
final class GoliveDriver implements SourceDriverInterface {
	public const BINARY = 'xcvm-golive';
	private const SCHEMES = ['golive' => 'http', 'golives' => 'https'];

	public function schemes(): array {
		return array_keys(self::SCHEMES);
	}

	public function binary(): string {
		return self::BINARY;
	}

	public function buildArgv(array $ctx): array {
		$rUpstream = self::upstream((string) $ctx['url']);
		if ($rUpstream === null) {
			throw new \InvalidArgumentException('not a valid golive:// or golives:// URL');
		}
		$rHls = $ctx['hls'];
		$argv = [
			self::binaryPath(),
			// the source URL goes to the 0600 config with the fetch options: provider
			// URLs carry the account in their path, and argv is visible to `ps`
			'--config', self::writeConfig((int) $ctx['stream_id'], $rUpstream, (array) ($ctx['fetch'] ?? [])),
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
		$rUpstream = self::upstream($url);
		if ($rUpstream === null || !is_executable(self::binaryPath())) {
			return false;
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

	private static function writeConfig(int $streamId, string $source, array $fetch): string {
		$rDir = dirname(self::configPath($streamId));
		if (!is_dir($rDir) && !@mkdir($rDir, 0700, true) && !is_dir($rDir)) {
			throw new \RuntimeException('cannot create ' . $rDir);
		}
		$rFetch = array_intersect_key($fetch, array_flip(['user_agent', 'proxy', 'cookie', 'headers']));
		$rPath = self::configPath($streamId);
		$rTmp = $rPath . '.' . getmypid() . '.tmp';
		if (file_put_contents($rTmp, json_encode(['source' => $source, 'fetch' => (object) $rFetch], JSON_UNESCAPED_SLASHES)) === false) {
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
