<?php

namespace XcVm\Module\SourceHealth;

use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * One picture of a source, to see that it carries the channel it is named
 * after: a source can answer, play, and be another channel altogether.
 *
 * Only on demand, one frame (the first keyframe, 960 px wide, a JPEG of about
 * 60 KB, shown small and enlarged on a click), a few seconds of one connection to the provider, at most SLOTS at
 * once. A source whose account is full, whose login is on air through another
 * domain, that Source Audit found dead or that is a loop is not opened. The
 * stream's own picture comes from its own segments on disk, never from the
 * provider. Pictures live in the panel's tmp folder, are served only through
 * the panel to users who may see streams, and are deleted after a day. The
 * URL is never taken from the browser: the server builds it, from a source of
 * the stream or a channel of a configured provider.
 */
final class SourceSnapshot {
	use DatabaseAware;

	public const KEEP_SEC = 86400;
	/** Pictures taken at the same time, across the panel. */
	public const SLOTS = 3;
	public const TIMEOUT_SEC = 15;
	/** Wide enough to read a channel's logo once enlarged; shown small until clicked. */
	public const WIDTH = 960;
	/** The stream's own picture is taken again after this long. */
	public const LIVE_FRESH_SEC = 60;

	/** @var callable|null test seam: fn(list<string> $argv, string $rOut): int exit code (writes $rOut on success) */
	public static $rRunner = null;
	public static ?string $rDir = null;

	/**
	 * A picture of a source of a stream, or of a channel of a provider.
	 *
	 * @return array{ok:bool, key:string, at:int, why:string}
	 */
	public static function take(string $rUrl, int $rStreamID, string $rFfmpeg, int $rNow): array {
		$rKey = SourceProber::key($rUrl);
		$rUrl = SourceProber::normalize($rUrl);   // golive:// is opened at the http(s) address it stands for
		$rWhy = self::blocked($rUrl, $rStreamID, $rNow);
		if ($rWhy !== null) {
			return ['ok' => false, 'key' => $rKey, 'at' => 0, 'why' => $rWhy];
		}
		$rArgv = [$rFfmpeg, '-nostdin', '-hide_banner', '-v', 'error', '-y', '-rw_timeout', '10000000'];
		if (preg_match('~^https?://~i', $rUrl)) {
			foreach (SourceHealthRepository::fetchOptions($rStreamID) as $rOpt => $rValue) {
				if (in_array($rOpt, ['user_agent', 'http_proxy', 'cookies', 'headers'], true) && (string) $rValue !== '') {
					array_push($rArgv, '-' . $rOpt, (string) $rValue);
				}
			}
		}
		return self::grab(array_merge($rArgv, ['-i', $rUrl]), $rKey, $rNow);
	}

	/**
	 * The stream's own picture, from its HLS playlist on this server: no
	 * connection to any provider.
	 *
	 * @return array{ok:bool, key:string, at:int, why:string}
	 */
	public static function live(int $rStreamID, string $rFfmpeg, int $rNow, ?string $rStreamsPath = null): array {
		$rKey = 'live_' . $rStreamID;
		$rFile = self::dir() . $rKey . '.jpg';
		if (is_file($rFile) && $rNow - (int) filemtime($rFile) < self::LIVE_FRESH_SEC) {
			return ['ok' => true, 'key' => $rKey, 'at' => (int) filemtime($rFile), 'why' => ''];
		}
		$rPath = $rStreamsPath ?? (defined('STREAMS_PATH') ? STREAMS_PATH : '/home/xc_vm/content/streams/');
		$rPlaylist = $rPath . $rStreamID . '_.m3u8';
		if (!is_file($rPlaylist)) {
			return ['ok' => false, 'key' => $rKey, 'at' => 0, 'why' => 'the stream is not on air on this server'];
		}
		return self::grab([$rFfmpeg, '-nostdin', '-hide_banner', '-v', 'error', '-y', '-i', $rPlaylist], $rKey, $rNow);
	}

	/**
	 * Why a source may not be opened now, or null.
	 */
	public static function blocked(string $rUrl, int $rStreamID, int $rNow): ?string {
		if (!in_array(strtolower((string) parse_url($rUrl, PHP_URL_SCHEME)), SourceProber::SCHEMES, true)) {
			return 'only http(s) sources';
		}
		$rHash = SourceProber::key($rUrl);
		$rOnAir = SourceHealthRepository::onAirSources();
		if (in_array($rUrl, array_map([SourceProber::class, 'normalize'], $rOnAir), true)) {
			return 'on air: see the stream\'s own picture';
		}
		if (in_array((string) (SourceHealthRepository::auditState()[$rHash]['status'] ?? ''), ['dead', 'down'], true)) {
			return 'Source Audit found it ' . SourceHealthRepository::auditState()[$rHash]['status'];
		}
		if ((LoopGuard::all()[$rStreamID][$rHash]['kind'] ?? '') === 'loop') {
			return 'a loop: it would show this panel';
		}
		$rKey = (string) SourceProber::accountKey($rUrl);
		$rBusy = SourceAudit::busyAccounts($rOnAir);
		if (isset($rBusy[$rKey]) && !ProviderAccount::admits(SourceHealthRepository::accounts()[md5($rKey)] ?? null, $rNow)) {
			return 'its provider account is in use and has no free connection';
		}
		$rLogin = SourceFinder::login($rUrl);
		if (!isset($rBusy[$rKey]) && $rLogin !== null) {
			foreach ($rOnAir as $rSource) {
				if (SourceFinder::login((string) $rSource) === $rLogin) {
					return 'the same login is on air through another domain';
				}
			}
		}
		return null;
	}

	/** A source of a stream, by its hash: the URL never comes from the browser. */
	public static function sourceOf(int $rStreamID, string $rHash): ?string {
		$rStream = SourceHealthRepository::stream($rStreamID);
		if ($rStream === null) {
			return null;
		}
		foreach ((array) json_decode(SourceHealthRepository::raw((string) $rStream['stream_source']), true) as $rSource) {
			if (is_string($rSource) && SourceProber::key($rSource) === $rHash) {
				return trim($rSource);
			}
		}
		return null;
	}

	/** A channel of a configured provider, as Find sources offers it. */
	public static function channelOf(int $rProviderID, int $rChannel): ?string {
		$p = SourceFinder::providers()[$rProviderID] ?? null;
		if ($p === null || (int) self::db()->fetchValue("SELECT COUNT(*) FROM `providers_streams` WHERE `provider_id` = ? AND `stream_id` = ? AND `type` = 'live'", $rProviderID, $rChannel) === 0) {
			return null;
		}
		return SourceFinder::url($p, $rChannel);
	}

	/** The picture's file, when there is one and it is less than a day old. */
	public static function file(string $rKey, int $rNow): ?string {
		if (preg_match('/^([0-9a-f]{32}|live_\d+)$/', $rKey) !== 1) {
			return null;
		}
		$rFile = self::dir() . $rKey . '.jpg';
		return is_file($rFile) && $rNow - (int) filemtime($rFile) < self::KEEP_SEC ? $rFile : null;
	}

	/** @return int pictures deleted */
	public static function prune(int $rNow): int {
		$n = 0;
		foreach (glob(self::dir() . '*.jpg') ?: [] as $rFile) {
			if ($rNow - (int) filemtime($rFile) >= self::KEEP_SEC && @unlink($rFile)) {
				$n++;
			}
		}
		return $n;
	}

	public static function dir(): string {
		$rDir = self::$rDir ?? (defined('TMP_PATH') ? TMP_PATH : '/home/xc_vm/tmp/') . 'source_health_snaps/';
		if (!is_dir($rDir)) {
			@mkdir($rDir, 0750, true);
		}
		return rtrim($rDir, '/') . '/';
	}

	/**
	 * The buttons' script: a click asks for a picture and shows it under the
	 * button; "Pictures of all shown" asks for every one on the page, two at a
	 * time, at most 60.
	 */
	public static function script(): string {
		return <<<'JS'
<style>.sa-snap-out img{display:block;max-width:240px;border-radius:4px;margin-top:4px;cursor:zoom-in}.sa-snap-out small{display:block}
#sa-snap-zoom{position:fixed;inset:0;z-index:2000;background:rgba(0,0,0,.85);display:none;align-items:center;justify-content:center;cursor:zoom-out;padding:16px}
#sa-snap-zoom img{max-width:96vw;max-height:92vh;border-radius:6px;box-shadow:0 8px 32px rgba(0,0,0,.6)}</style>
<script>
(function () {
	if (window.saSnapReady) { return; }
	window.saSnapReady = true;
	function take(b, done) {
		var out = b.nextElementSibling, p = {stream: b.dataset.stream};
		if (b.dataset.item) { p.item = b.dataset.item; } else if (b.dataset.hash) { p.hash = b.dataset.hash; } else { p.live = '1'; }
		b.disabled = true;
		out.innerHTML = '<small class="text-muted">taking a picture…</small>';
		jQuery.post('./api?action=source_audit_snapshot', p, function (r) {
			out.innerHTML = r && r.ok ? '<img loading="lazy" alt="" src="' + r.src + '"><small class="text-muted">' + r.at + '</small>'
				: '<small class="text-warning">' + jQuery('<i>').text((r && (r.why || r.message)) || 'no picture').html() + '</small>';
		}, 'json').fail(function () { out.innerHTML = '<small class="text-danger">the request failed</small>'; })
			.always(function () { b.disabled = false; if (done) { done(); } });
	}
	// A click on a picture shows it at its full size; a click anywhere or Esc closes it.
	var zoom = document.createElement('div');
	zoom.id = 'sa-snap-zoom';
	zoom.innerHTML = '<img alt="">';
	document.body.appendChild(zoom);
	function close() { zoom.style.display = 'none'; zoom.firstChild.removeAttribute('src'); }
	zoom.addEventListener('click', close);
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });
	document.addEventListener('click', function (e) {
		var pic = e.target.closest('.sa-snap-out img');
		if (pic) { zoom.firstChild.src = pic.src; zoom.style.display = 'flex'; return; }
		var b = e.target.closest('.sa-snap');
		if (b) { e.preventDefault(); take(b); return; }
		var all = e.target.closest('.sa-snap-all');
		if (!all) { return; }
		var queue = Array.prototype.slice.call(document.querySelectorAll('.sa-snap')).filter(function (x) { return x.offsetParent !== null; }).slice(0, 60);
		var running = 0;
		all.disabled = true;
		(function next() {
			while (running < 2 && queue.length) {
				running++;
				take(queue.shift(), function () { running--; next(); });
			}
			if (!running && !queue.length) { all.disabled = false; }
		})();
	});
})();
</script>
JS;
	}

	/** @param list<string> $rInput ffmpeg up to and including its input @return array{ok:bool, key:string, at:int, why:string} */
	private static function grab(array $rInput, string $rKey, int $rNow): array {
		$rSlot = self::slot();
		if ($rSlot === null) {
			return ['ok' => false, 'key' => $rKey, 'at' => 0, 'why' => self::SLOTS . ' pictures are being taken already: try again in a few seconds'];
		}
		try {
			$rOut = self::dir() . $rKey . '.jpg';
			$rTmp = $rOut . '.part.jpg';
			$rArgv = array_merge($rInput, ['-map', '0:v:0', '-frames:v', '1', '-vf', 'scale=' . self::WIDTH . ':-2', '-q:v', '5', '-f', 'image2', $rTmp]);
			$rCode = self::$rRunner !== null ? (self::$rRunner)($rArgv, $rTmp) : self::run($rArgv);
			if ($rCode !== 0 || !is_file($rTmp) || filesize($rTmp) === 0) {
				@unlink($rTmp);
				return ['ok' => false, 'key' => $rKey, 'at' => 0, 'why' => $rCode === 124 ? 'no picture within ' . self::TIMEOUT_SEC . ' s' : 'no picture: the source did not open or has no video'];
			}
			rename($rTmp, $rOut);
			return ['ok' => true, 'key' => $rKey, 'at' => $rNow, 'why' => ''];
		} finally {
			flock($rSlot, LOCK_UN);
			fclose($rSlot);
		}
	}

	/** One of SLOTS lock files, or null when every one is taken. @return resource|null */
	private static function slot() {
		for ($i = 0; $i < self::SLOTS; $i++) {
			$rHandle = @fopen(self::dir() . '.slot' . $i, 'c');
			if ($rHandle !== false && flock($rHandle, LOCK_EX | LOCK_NB)) {
				return $rHandle;
			}
			if ($rHandle !== false) {
				fclose($rHandle);
			}
		}
		return null;
	}

	/** @param list<string> $rArgv */
	private static function run(array $rArgv): int {
		$rProc = proc_open(array_merge(['timeout', (string) self::TIMEOUT_SEC], $rArgv), [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $rPipes);
		return is_resource($rProc) ? proc_close($rProc) : 127;
	}
}
