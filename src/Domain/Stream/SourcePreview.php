<?php

namespace XcVm\Domain\Stream;

use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * A picture of what a source is showing now, taken on MAIN before it is
 * trusted: a source can answer, carry video and still be the wrong channel,
 * a black screen or a provider's "not available" card.
 *
 * One ffmpeg run opens the source with the stream's own fetch options, skips
 * to the first keyframe after SEEK_SEC (past the connect burst and the
 * provider's splash), decodes only that keyframe and writes a JPEG of up to
 * WIDTH pixels to stdout. Nothing is stored: the caller sends the picture to the browser.
 *
 * A check is one more connection to the provider. accountOnAir() tells when
 * the source's account is already feeding a running stream and the provider
 * has no connection to spare (or its limit is unknown): on a one-connection
 * account the check would knock that stream off.
 */
final class SourcePreview {
	use DatabaseAware;

	/** Seconds into the source the picture is taken at (first keyframe after). */
	public const SEEK_SEC = 3;
	/** Hard limit for the whole run. */
	public const TIMEOUT_SEC = 25;
	/** Largest width of the picture (a smaller source keeps its own); the height follows its shape. Large enough to read a channel logo. */
	public const WIDTH = 960;
	/** Schemes ffmpeg may open from here. */
	public const SCHEMES = ['http', 'https', 'rtmp', 'rtmps', 'rtsp', 'udp', 'rtp', 'srt'];
	/** First path segments of an Xtream-style URL before <user>/<pass>/<id>. */
	private const KINDS = ['live', 'movie', 'series', 'timeshift', 'hls', 'play'];

	/** @var (callable(list<string>): array{0:int,1:string,2:string})|null */
	private static $rRunner = null;

	/** Tests replace the process run: fn(argv) => [exit code, stdout, stderr]. */
	public static function useRunner(?callable $rRunner): void {
		self::$rRunner = $rRunner;
	}

	/**
	 * The ffmpeg command. Fetch options are the stream's: user_agent,
	 * proxy, cookies and headers (http and https sources only).
	 *
	 * @param array{user_agent?:?string,proxy?:?string,cookies?:?string,headers?:?string} $rFetch
	 * @return list<string>
	 */
	public static function command(string $rFfmpeg, string $rUrl, array $rFetch = []): array {
		$rArgv = ['timeout', '-k', '2', (string) self::TIMEOUT_SEC, $rFfmpeg, '-nostdin', '-hide_banner', '-v', 'error'];
		if (preg_match('~^https?://~i', $rUrl) === 1) {
			array_push($rArgv, '-rw_timeout', '10000000');
			foreach (['user_agent' => '-user_agent', 'proxy' => '-http_proxy', 'cookies' => '-cookies', 'headers' => '-headers'] as $rKey => $rFlag) {
				$rValue = trim((string) ($rFetch[$rKey] ?? ''));
				if ($rValue !== '') {
					array_push($rArgv, $rFlag, $rKey === 'headers' ? rtrim(str_replace("\r\n", "\n", $rValue), "\n") . "\r\n" : $rValue);
				}
			}
		}
		// keyframes only are decoded; the output seek drops what comes before SEEK_SEC
		array_push($rArgv, '-skip_frame', 'nokey', '-i', $rUrl, '-map', '0:v:0', '-ss', (string) self::SEEK_SEC, '-frames:v', '1',
			'-vf', "scale='min(" . self::WIDTH . ",iw)':-2", '-q:v', '4', '-f', 'image2', '-c:v', 'mjpeg', 'pipe:1');
		return $rArgv;
	}

	/**
	 * Take the picture.
	 *
	 * @param array<string, ?string> $rFetch
	 * @return array{ok:bool, jpeg:?string, error:string}
	 */
	public static function grab(string $rFfmpeg, string $rUrl, array $rFetch = []): array {
		$rUrl = trim($rUrl);
		$rScheme = strtolower((string) parse_url($rUrl, PHP_URL_SCHEME));
		if ($rUrl === '' || !in_array($rScheme, self::SCHEMES, true) || preg_match('~[\s\x00-\x1f]~', $rUrl) === 1) {
			return ['ok' => false, 'jpeg' => null, 'error' => 'Not a source address that can be checked here.'];
		}
		[$rCode, $rOut, $rErr] = self::run(self::command($rFfmpeg, $rUrl, $rFetch));
		if (strncmp($rOut, "\xFF\xD8", 2) === 0 && strlen($rOut) > 200) {
			return ['ok' => true, 'jpeg' => $rOut, 'error' => ''];
		}
		return ['ok' => false, 'jpeg' => null, 'error' => self::reason($rCode, $rErr, $rUrl)];
	}

	/** Why there is no picture, in words, the source's address (it carries the account) left out. PURE. */
	public static function reason(int $rCode, string $rErr, string $rUrl = ''): string {
		if ($rUrl !== '') {
			$rErr = str_replace($rUrl, '<source>', $rErr);
		}
		$rErr = (string) preg_replace('~[a-z][a-z0-9+.-]*://\S+~i', '<source>', $rErr);
		$rMap = [
			'~Connection refused~i' => 'The provider refused the connection.',
			'~timed out|Operation timed out~i' => 'The provider did not answer in time.',
			'~Name or service not known|Failed to resolve|could not resolve~i' => 'The provider\'s address does not resolve.',
			'~Invalid data found when processing input~i' => 'The answer is not a video stream (often the provider\'s HTML error page).',
			'~Output file #0 does not contain any stream|matches no streams~i' => 'The source has no video.',
		];
		if (preg_match('~(?:HTTP error|Server returned) (\d{3})~i', $rErr, $m) === 1) {
			return match ($m[1]) {
				'401', '403' => 'The provider refused the account (HTTP ' . $m[1] . ').',
				'404' => 'The provider does not have this channel (HTTP 404).',
				default => 'The provider answered HTTP ' . $m[1] . '.',
			};
		}
		foreach ($rMap as $rPattern => $rText) {
			if (preg_match($rPattern, $rErr) === 1) {
				return $rText;
			}
		}
		if ($rCode === 124 || $rCode === 137) {
			return 'No picture within ' . self::TIMEOUT_SEC . ' seconds: the source sends nothing, or no keyframe.';
		}
		$rLine = trim((string) strtok(trim($rErr), "\n"));
		return $rLine !== '' ? 'ffmpeg: ' . mb_substr($rLine, 0, 160) : 'No picture (ffmpeg exit ' . $rCode . ').';
	}

	/**
	 * The provider account a URL belongs to: scheme, host, port, then
	 * <user>/<pass> for an Xtream-style path (/live/u/p/1.ts, /u/p/1, .m3u8
	 * alike), else the path without its last segment. PURE.
	 */
	public static function accountKey(string $rUrl): ?string {
		$rParts = parse_url(trim($rUrl));
		if (!is_array($rParts) || empty($rParts['host'])) {
			return null;
		}
		$rScheme = strtolower((string) ($rParts['scheme'] ?? ''));
		$rPort = $rParts['port'] ?? match ($rScheme) { 'http' => 80, 'https' => 443, default => '' };
		$rBase = $rScheme . '://' . strtolower((isset($rParts['user']) ? $rParts['user'] . '@' : '') . $rParts['host']) . ':' . $rPort;
		$rPath = str_replace('\\', '/', (string) ($rParts['path'] ?? '/'));
		$rSegs = array_values(array_filter(explode('/', $rPath), static fn (string $s): bool => $s !== ''));
		if (count($rSegs) >= 4 && in_array(strtolower($rSegs[0]), self::KINDS, true)) {
			return $rBase . '/' . $rSegs[1] . '/' . $rSegs[2] . '/';
		}
		if (count($rSegs) === 3 && in_array($rScheme, ['http', 'https'], true) && !in_array(strtolower($rSegs[0]), self::KINDS, true)) {
			return $rBase . '/' . $rSegs[0] . '/' . $rSegs[1] . '/';
		}
		return $rBase . rtrim(dirname($rPath), '/') . '/';
	}

	/**
	 * A running stream fed by the same provider account, when that account has
	 * no connection to spare. Null when the check is safe: nothing of that
	 * account is on air, or its Stream Provider shows a free connection.
	 *
	 * @return array{stream_id:int, name:string}|null
	 */
	public static function accountOnAir(string $rUrl): ?array {
		$rKey = self::accountKey($rUrl);
		if ($rKey === null) {
			return null;
		}
		$db = self::db();
		$db->query(
			'SELECT ss.`stream_id`, ss.`current_source`, s.`stream_display_name` FROM `streams_servers` ss INNER JOIN `streams` s ON s.`id` = ss.`stream_id`'
			. " WHERE ss.`pid` > 0 AND ss.`current_source` IS NOT NULL AND ss.`current_source` <> ''"
		);
		$rHit = null;
		foreach ($db->get_raw_rows() as $rRow) {
			if (self::accountKey((string) $rRow['current_source']) === $rKey) {
				$rHit = ['stream_id' => (int) $rRow['stream_id'], 'name' => (string) $rRow['stream_display_name']];
				break;
			}
		}
		if ($rHit === null) {
			return null;
		}
		return self::providerHasRoom($rUrl) ? null : $rHit;
	}

	/** The Stream Provider of this account shows fewer connections in use than allowed. */
	private static function providerHasRoom(string $rUrl): bool {
		$rParts = parse_url(trim($rUrl));
		$rSegs = array_values(array_filter(explode('/', (string) ($rParts['path'] ?? '')), static fn (string $s): bool => $s !== ''));
		if (count($rSegs) >= 4 && in_array(strtolower($rSegs[0]), self::KINDS, true)) {
			$rUser = $rSegs[1];
		} elseif (count($rSegs) === 3) {
			$rUser = $rSegs[0];
		} else {
			return false;
		}
		$rHost = strtolower((string) ($rParts['host'] ?? ''));
		$db = self::db();
		$db->query('SELECT `ip`, `data` FROM `providers` WHERE `enabled` = 1 AND `username` = ?', $rUser);
		foreach ($db->get_raw_rows() as $rRow) {
			$rIp = strtolower((string) preg_replace('~:\d+$~', '', rtrim((string) preg_replace('~^https?://~i', '', (string) $rRow['ip']), '/')));
			if ($rIp !== $rHost) {
				continue;
			}
			$rData = json_decode((string) $rRow['data'], true) ?: [];
			$rMax = (int) ($rData['max_connections'] ?? 0);
			$rActive = (int) ($rData['active_connections'] ?? 0);
			return $rMax > 0 && $rActive < $rMax;
		}
		return false;
	}

	/** @return array{0:int,1:string,2:string} */
	private static function run(array $rArgv): array {
		if (self::$rRunner !== null) {
			return (self::$rRunner)($rArgv);
		}
		// An argv list, no shell; the URL was checked for scheme and control characters.
		// nosemgrep: php.lang.security.exec-use.exec-use
		$rProc = @proc_open($rArgv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rPipes);
		if (!is_resource($rProc)) {
			return [127, '', 'ffmpeg did not start'];
		}
		stream_set_blocking($rPipes[1], false);
		stream_set_blocking($rPipes[2], false);
		$rOut = '';
		$rErr = '';
		while (!feof($rPipes[1]) || !feof($rPipes[2])) {
			$rRead = array_filter([$rPipes[1], $rPipes[2]], static fn ($p): bool => !feof($p));
			$w = $e = null;
			if (@stream_select($rRead, $w, $e, 1) === false) {
				break;
			}
			foreach ($rRead as $rPipe) {
				$rChunk = (string) fread($rPipe, 65536);
				if ($rPipe === $rPipes[1] && strlen($rOut) < (2 << 20)) {
					$rOut .= $rChunk;
				} elseif ($rPipe === $rPipes[2] && strlen($rErr) < 16384) {
					$rErr .= $rChunk;
				}
			}
		}
		fclose($rPipes[1]);
		fclose($rPipes[2]);
		return [proc_close($rProc), $rOut, $rErr];
	}
}
