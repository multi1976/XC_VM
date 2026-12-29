<?php

namespace XcVm\Domain\Stream;

use XcVm\Core\Util\ImageUtils;
use XcVm\Streaming\Codec\FfmpegPaths;

/**
 * Preparation of a created channel that golive plays as playout (transcode
 * profile PROFILE): every item is copied, never re-encoded, and an optional
 * short "Up next" card is made before each film.
 *
 * An item: video stream copy, the first audio track copied when it is AAC
 * 48 kHz stereo and otherwise made so (audio only), no subtitles or data, the
 * timestamps from 0. The engine joins items of any size and frame rate.
 *
 * A card: BUMPER_SECONDS of 1280x720 25p, the next film's poster (or a frame
 * of it) blurred behind its title, year and length and the films after it, a
 * short generated chime. Made once; its file name is the hash of what it shows.
 *
 * Core, not a module: a created channel is built on the server that plays it,
 * load balancers too.
 */
final class PlayoutPrep {
	/** transcode_profile_id of a playout channel. */
	public const PROFILE = -2;

	public const BUMPER_SECONDS = 10;

	/** Bumped when the card's look changes, so every card is made again. */
	private const BUMPER_VERSION = 2;

	/** The source a playout channel runs on: playout://<stream id>/<epoch>, the epoch being when its clock started. */
	public static function sourceUrl(int $rStreamID, int $rEpoch): string {
		return 'playout://' . $rStreamID . '/' . $rEpoch;
	}

	/** @return array{id:int,epoch:int}|null */
	public static function parseUrl(string $rUrl): ?array {
		if (!preg_match('~^playout://(\d+)/(\d+)$~i', trim($rUrl), $m)) {
			return null;
		}
		return ['id' => (int) $m[1], 'epoch' => (int) $m[2]];
	}

	/** Most rounds one build lays out. */
	public const MAX_ROUNDS = 20;

	/** In how many different orders the channel plays its films before the first comes again: movie_properties `rounds`. Never for a series. */
	public static function roundCount(array $rStream): int {
		$rProps = $rStream['movie_properties'] ?? [];
		if (is_string($rProps)) {
			$rProps = json_decode($rProps, true);
		}
		if (!self::isPlayout($rStream) || !is_array($rProps) || intval($rProps['type'] ?? 0) === 0) {
			return 1;
		}
		return max(1, min(self::MAX_ROUNDS, intval($rProps['rounds'] ?? 1)));
	}

	/**
	 * The films in several orders, one round after another: first as listed,
	 * then shuffled. All of it is laid out by the build, so the guide knows it
	 * ahead and nothing happens when a round ends. A film comes back only after
	 * a third of the others have played, from the last round to the first too.
	 * The same list always gives the same orders. Pure.
	 *
	 * @param list<string> $rSources
	 * @return list<string>
	 */
	public static function rounds(array $rSources, int $rRounds): array {
		$n = count($rSources);
		if ($rRounds < 2 || $n < 4) {
			return $rSources; // too few to keep apart
		}
		$rApart = intdiv($n, 3) + 1;
		$rRandom = new \Random\Randomizer(new \Random\Engine\Mt19937(crc32(implode("\n", $rSources))));
		$rPrevious = $rFirst = range(0, $n - 1);
		$rAll = $rFirst;
		for ($k = 1; $k < $rRounds; $k++) {
			$rLast = $k === $rRounds - 1;
			$rLeft = array_combine($rFirst, $rFirst);
			$rAt = array_flip($rPrevious);
			$rRound = [];
			for ($p = 0; $p < $n; $p++) {
				// the first round follows the last: its opening films must have played by now
				$rDue = $rLast && $p > $n - $rApart - 1 ? $rFirst[$p - $n + $rApart] : null;
				if ($rDue !== null && isset($rLeft[$rDue])) {
					$rPick = $rDue;
				} else {
					$rCan = array_values(array_filter($rLeft, static fn (int $f): bool => $n - $rAt[$f] + $p >= $rApart));
					$rPick = $rCan[$rRandom->getInt(0, count($rCan) - 1)];
				}
				unset($rLeft[$rPick]);
				$rRound[] = $rPick;
			}
			array_push($rAll, ...$rRound);
			$rPrevious = $rRound;
		}
		return array_map(static fn (int $f): string => $rSources[$f], $rAll);
	}

	/** Picture formats every player decodes: 8-bit 4:2:0. */
	public const PIX_FMTS = ['yuv420p', 'yuvj420p'];

	/**
	 * The items a playout channel cannot play as they are, checked before the
	 * build starts: copied video must be one codec in a format every player
	 * decodes, and the file must be readable. Audio, size and frame rate do not
	 * matter (audio is converted, players follow size and rate).
	 *
	 * @param array<string, mixed> $rProbes source => FFprobeRunner::probeStream(), null when the file is not on this server
	 * @return array<string, string> source => what is wrong
	 */
	public static function problems(array $rProbes): array {
		$rCodecs = [];
		foreach ($rProbes as $rProbe) {
			$rCodec = is_array($rProbe) ? (string) ($rProbe['codecs']['video']['codec_name'] ?? '') : '';
			if ($rCodec !== '') {
				$rCodecs[$rCodec] = ($rCodecs[$rCodec] ?? 0) + 1;
			}
		}
		arsort($rCodecs);
		$rMain = (string) array_key_first($rCodecs);
		$rOut = [];
		foreach ($rProbes as $rSource => $rProbe) {
			if ($rProbe === null) {
				continue; // not on this server: the build skips it as before
			}
			$rVideo = is_array($rProbe) ? ($rProbe['codecs']['video'] ?? null) : null;
			$rCodec = is_array($rVideo) ? (string) ($rVideo['codec_name'] ?? '') : '';
			$rPix = is_array($rVideo) ? (string) ($rVideo['pix_fmt'] ?? '') : '';
			$rWhy = match (true) {
				$rProbe === false => 'the file cannot be read',
				$rCodec === '' => 'it has no video',
				$rCodec !== $rMain => 'its video is ' . $rCodec . ' while the channel\'s is ' . $rMain . ': copied video must be one codec',
				$rPix !== '' && !in_array($rPix, self::PIX_FMTS, true) => 'its picture is ' . $rPix . ': players expect 8-bit 4:2:0 (yuv420p)',
				default => '',
			};
			if ($rWhy !== '') {
				$rOut[(string) $rSource] = $rWhy;
			}
		}
		return $rOut;
	}

	public static function isPlayout(array $rStream): bool {
		return intval($rStream['transcode_profile_id'] ?? 0) === self::PROFILE;
	}

	/** Cards before films: on unless the channel's movie_properties say bumpers = 0. */
	public static function bumpersOn(array $rStream): bool {
		$rProps = $rStream['movie_properties'] ?? [];
		if (is_string($rProps)) {
			$rProps = json_decode($rProps, true) ?: [];
		}
		return !is_array($rProps) || !array_key_exists('bumpers', $rProps) || !empty($rProps['bumpers']);
	}

	/**
	 * ffmpeg arguments for the first audio track: copied when already AAC 48 kHz
	 * stereo, else made so. Empty without audio.
	 *
	 * @param array|false|null $rProbe FFprobeRunner::probeStream()
	 * @return list<string>
	 */
	public static function audioArgs($rProbe): array {
		$rConvert = ['-c:a', 'aac', '-b:a', '160k', '-ar', '48000', '-ac', '2', '-af', 'aresample=async=1:first_pts=0'];
		if (!is_array($rProbe)) {
			return $rConvert; // not probed (a file on another server): made so, never ffmpeg's default codec
		}
		$rA = $rProbe['codecs']['audio'] ?? null;
		if (!is_array($rA) || $rA === []) {
			return [];
		}
		if (($rA['codec_name'] ?? '') === 'aac' && intval($rA['sample_rate'] ?? 0) === 48000 && intval($rA['channels'] ?? 0) === 2) {
			return ['-c:a', 'copy'];
		}
		return $rConvert;
	}

	/**
	 * The shell line that prepares one item in the background and writes its pid.
	 *
	 * @param array|false|null $rProbe
	 */
	public static function itemCommand(string $rSource, string $rOut, string $rBase, $rProbe): string {
		$rArgs = array_merge(
			[(string) FfmpegPaths::cpu(), '-y', '-nostdin', '-hide_banner', '-loglevel', 'error', '-progress', $rBase . '.progress',
				'-i', $rSource, '-map', '0:v:0', '-map', '0:a:0?', '-c:v', 'copy'],
			self::audioArgs($rProbe),
			['-sn', '-dn', '-avoid_negative_ts', 'make_zero', '-muxdelay', '0', '-muxpreload', '0', '-f', 'mpegts', $rOut]
		);
		return implode(' ', array_map('escapeshellarg', $rArgs))
			. ' >/dev/null 2>' . escapeshellarg($rBase . '.errors') . ' & echo $! > ' . escapeshellarg($rBase . '.pid');
	}

	/**
	 * Title and year from a file name, as a person would write them:
	 * "01.The.Movie.Name.2019.1080p.WEB-DL_tv.mp4" -> ["The Movie Name", "2019"].
	 * The year is the last 19xx/20xx before the first release tag, never the first word.
	 *
	 * @return array{0:string,1:string}
	 */
	public static function titleFromName(string $rName): array {
		$rBase = pathinfo($rName, PATHINFO_FILENAME);
		$rBase = preg_replace('/_(tv|po|mv)$/i', '', $rBase);
		$rBase = preg_replace('/^\s*\d{1,3}\s*[.\-_)]\s*/', '', $rBase); // a running number in front
		if (!str_contains($rBase, ' ')) {
			$rBase = strtr($rBase, ['.' => ' ', '_' => ' ']);
		}
		$rWords = preg_split('/\s+/', trim(strtr($rBase, ['[' => ' ', ']' => ' ', '(' => ' ', ')' => ' ']))) ?: [];
		$rTags = '/^(480p|576p|720p|1080p|2160p|4k|uhd|web-?dl|webrip|web|blu-?ray|brrip|bdrip|hdtv|dvdrip|remux|x264|x265|h264|h265|hevc|hdr|hdr10|proper|repack)$/i';
		$rEnd = count($rWords);
		for ($i = 1; $i < count($rWords); $i++) {
			if (preg_match($rTags, $rWords[$i])) {
				$rEnd = $i;
				break;
			}
		}
		$rYearAt = -1;
		$rMax = intval(date('Y')) + 1;
		for ($i = 1; $i < $rEnd; $i++) {
			if (preg_match('/^(19|20)\d{2}$/', $rWords[$i]) && intval($rWords[$i]) <= $rMax) {
				$rYearAt = $i;
			}
		}
		$rTitle = implode(' ', array_slice($rWords, 0, $rYearAt > 0 ? $rYearAt : $rEnd));
		$rTitle = trim(preg_replace('/[\s-]+$/', '', $rTitle));
		return [$rTitle !== '' ? $rTitle : $rBase, $rYearAt > 0 ? $rWords[$rYearAt] : ''];
	}

	/** "1h 30m", "45m". */
	public static function lengthText(float $rSeconds): string {
		$rMin = (int) round($rSeconds / 60);
		if ($rMin < 60) {
			return $rMin . 'm';
		}
		return intdiv($rMin, 60) . 'h' . ($rMin % 60 > 0 ? ' ' . ($rMin % 60) . 'm' : '');
	}

	/**
	 * What each card shows: the card before film k names film k and the films after it.
	 *
	 * @param list<array{title:string,year:string,seconds:float}> $rFilms in channel order
	 * @param int $rDifferent how many different films they are (0: all), for "+ 4 more"
	 * @return list<array{next:string,meta:string,later:list<string>,more:int}>
	 */
	public static function bumperPlan(array $rFilms, int $rLater = 3, int $rDifferent = 0): array {
		$n = count($rFilms);
		$rDifferent = $rDifferent > 0 ? $rDifferent : $n;
		$rOut = [];
		foreach ($rFilms as $k => $rFilm) {
			$rNames = [];
			for ($j = 1; $j <= min($rLater, $rDifferent - 1); $j++) {
				$rNames[] = $rFilms[($k + $j) % $n]['title'];
			}
			$rMeta = array_filter([$rFilm['year'], $rFilm['seconds'] > 0 ? self::lengthText($rFilm['seconds']) : '']);
			$rOut[] = [
				'next' => $rFilm['title'],
				'meta' => implode('  ·  ', $rMeta),
				'later' => $rNames,
				'more' => max(0, $rDifferent - 1 - count($rNames)),
			];
		}
		return $rOut;
	}

	/** File name part of a card: changes when what it shows, its picture or its look changes. */
	public static function bumperKey(array $rSpec, string $rPicture): string {
		return md5(json_encode([$rSpec, $rPicture, self::BUMPER_VERSION, self::BUMPER_SECONDS]));
	}

	/** Text for an ASS event: no override blocks, no line breaks, at most $rMax characters. */
	public static function assText(string $rText, int $rMax): string {
		$rText = trim(preg_replace('/\s+/u', ' ', strtr($rText, ['{' => '(', '}' => ')', '\\' => '/'])));
		if (mb_strlen($rText) > $rMax) {
			$rText = rtrim(mb_substr($rText, 0, $rMax - 1)) . '…';
		}
		return $rText;
	}

	/** The card's text layer (1280x720), in the panel's bundled font. */
	public static function bumperAss(array $rSpec, string $rFont = 'FreeSans'): string {
		$rEnd = sprintf('0:00:%05.2f', self::BUMPER_SECONDS);
		$rFade = '{\\fad(500,600)\\pos(%d,%d)}';
		// a long title gets a smaller size before it is cut
		$rNext = self::assText($rSpec['next'], 46);
		$rNextSize = mb_strlen($rNext) <= 26 ? 64 : (mb_strlen($rNext) <= 38 ? 48 : 40);
		$rStyles = [
			['Label', 30, '&H00B8C4D0', 0],
			['Next', $rNextSize, '&H00FFFFFF', -1],
			['Meta', 28, '&H00B8C4D0', 0],
			['List', 32, '&H00E8EDF2', 0],
		];
		$rOut = "[Script Info]\nScriptType: v4.00+\nPlayResX: 1280\nPlayResY: 720\nScaledBorderAndShadow: yes\n\n[V4+ Styles]\n"
			. "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n";
		foreach ($rStyles as [$rName, $rSize, $rColour, $rBold]) {
			$rOut .= sprintf("Style: %s,%s,%d,%s,&H000000FF,&H00000000,&H00000000,%d,0,0,0,100,100,%d,0,1,0,0,7,0,0,0,1\n", $rName, $rFont, $rSize, $rColour, $rBold, $rName === 'Label' ? 2 : 0);
		}
		$rOut .= "\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
		$rLine = static function (string $rStyle, int $x, int $y, string $rText) use ($rEnd, $rFade): string {
			return 'Dialogue: 0,0:00:00.00,' . $rEnd . ',' . $rStyle . ',,0,0,0,,' . sprintf($rFade, $x, $y) . $rText . "\n";
		};
		$rOut .= $rLine('Label', 120, 150, 'UP NEXT');
		$rOut .= $rLine('Next', 120, 195, $rNext);
		if ($rSpec['meta'] !== '') {
			$rOut .= $rLine('Meta', 120, 280, self::assText($rSpec['meta'], 60));
		}
		if ($rSpec['later'] !== []) {
			$rOut .= $rLine('Label', 120, 390, 'LATER');
			foreach (array_values($rSpec['later']) as $i => $rTitle) {
				$rOut .= $rLine('List', 120, 440 + 50 * $i, self::assText($rTitle, 50));
			}
			if ($rSpec['more'] > 0) {
				$rOut .= $rLine('Meta', 120, 440 + 50 * count($rSpec['later']) + 10, '+ ' . $rSpec['more'] . ' more on this channel');
			}
		}
		return $rOut;
	}

	/** A value inside an ffmpeg filter graph, quoted (a quote in it closes, escapes and reopens). */
	public static function filterValue(string $rValue): string {
		return "'" . str_replace("'", "'\\''", $rValue) . "'";
	}

	/**
	 * The ffmpeg argv that makes one card. $rPicture comes from picture(): an
	 * image, a frame of a film (read by the same ffmpeg, so no image encoder is
	 * needed), or nothing for a dark gradient.
	 *
	 * @param array{0?:string,1?:string,2?:float} $rPicture
	 * @return list<string>
	 */
	public static function bumperArgs(array $rPicture, string $rAssFile, string $rFontDir, string $rOut, int $rLines): array {
		$d = self::BUMPER_SECONDS;
		// four rising notes over a soft chord, fading out: made here, nothing to license
		$rChime = '0.22*(exp(-1.6*t)*sin(2*PI*523.25*t)+gte(t,0.22)*exp(-1.6*(t-0.22))*sin(2*PI*659.25*t)'
			. '+gte(t,0.44)*exp(-1.6*(t-0.44))*sin(2*PI*783.99*t)+gte(t,0.66)*exp(-1.2*(t-0.66))*sin(2*PI*1046.5*t))'
			. '+0.10*(sin(2*PI*130.81*t)+0.7*sin(2*PI*196*t))*min(1,t/1.5)';
		$rArgs = [(string) FfmpegPaths::cpu(), '-y', '-nostdin', '-hide_banner', '-loglevel', 'error'];
		$rBlur = 'scale=1280:720:force_original_aspect_ratio=increase,crop=1280:720,gblur=sigma=30,eq=saturation=0.7,setsar=1[bg]';
		if (($rPicture[0] ?? '') === 'image') {
			array_push($rArgs, '-loop', '1', '-i', $rPicture[1]);
			$rBg = '[0:v]' . $rBlur;
		} elseif (($rPicture[0] ?? '') === 'frame') {
			// one frame of the film, held for the whole card
			array_push($rArgs, '-ss', sprintf('%.1f', $rPicture[2] ?? 60.0), '-i', $rPicture[1]);
			$rBg = '[0:v]trim=end_frame=1,loop=loop=-1:size=1:start=0,setpts=N/25/TB,' . $rBlur;
		} else {
			array_push($rArgs, '-f', 'lavfi', '-i', 'gradients=s=1280x720:c0=0x0b1d2e:c1=0x16324a:x0=0:y0=0:x1=1280:y1=720:d=' . $d);
			$rBg = '[0:v]setsar=1[bg]';
		}
		array_push($rArgs, '-f', 'lavfi', '-i', 'aevalsrc=exprs=' . str_replace(',', '\\,', $rChime) . ':s=48000:d=' . $d);
		array_push($rArgs, '-f', 'lavfi', '-i', "color=black:s=1280x720:d=1,format=rgba,geq=r=0:g=0:b=0:a='clip(235*(1-X/1150),60,235)'");
		$rBar = $rLines > 0 ? ',drawbox=x=98:y=380:w=4:h=' . (36 + 50 * $rLines) . ':color=0x80C8FF@0.9:t=fill' : '';
		$rGraph = $rBg . ';[2:v]loop=-1:1[scrim];[bg][scrim]overlay=shortest=1' . $rBar
			. ',subtitles=filename=' . self::filterValue($rAssFile) . ':fontsdir=' . self::filterValue($rFontDir)
			. ',fade=in:st=0:d=0.4,fade=out:st=' . ($d - 0.7) . ':d=0.7,format=yuv420p[v]'
			. ';[1:a]aformat=channel_layouts=stereo,afade=in:st=0:d=0.05,afade=out:st=' . ($d - 1.7) . ':d=1.7[a]';
		array_push(
			$rArgs,
			'-filter_complex', $rGraph, '-map', '[v]', '-map', '[a]', '-t', (string) $d, '-r', '25',
			'-c:v', 'libx264', '-preset', 'veryfast', '-crf', '20', '-g', '50', '-pix_fmt', 'yuv420p',
			'-c:a', 'aac', '-b:a', '128k', '-ar', '48000', '-ac', '2',
			'-avoid_negative_ts', 'make_zero', '-muxdelay', '0', '-muxpreload', '0', '-f', 'mpegts', $rOut
		);
		return $rArgs;
	}

	/**
	 * A picture for the card before a film: its poster when it has one that can
	 * be fetched (downloaded to $rOut), otherwise a frame some way into the film
	 * itself, past the studio logos and before the end credits. [] when neither.
	 *
	 * @return array{0?:string,1?:string,2?:float} ['image', file] | ['frame', film, seconds] | []
	 */
	public static function picture(string $rPoster, ?string $rFilm, float $rSeconds, string $rOut): array {
		if ($rPoster !== '') {
			$rUrl = ImageUtils::validateURL($rPoster);
			if (preg_match('~^https?://~i', $rUrl) && self::download($rUrl, $rOut)) {
				return ['image', $rOut];
			}
			if (str_starts_with($rUrl, '/') && is_file($rUrl) && @copy($rUrl, $rOut)) {
				return ['image', $rOut];
			}
		}
		if ($rFilm !== null && $rFilm !== '' && is_file($rFilm)) {
			return ['frame', $rFilm, $rSeconds > 0 ? min(600.0, $rSeconds * 0.1) : 60.0];
		}
		return [];
	}

	private static function download(string $rUrl, string $rOut): bool {
		$rFile = @fopen($rOut, 'w');
		if ($rFile === false) {
			return false;
		}
		$ch = curl_init($rUrl);
		curl_setopt_array($ch, [
			CURLOPT_FILE => $rFile,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS => 3,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => 15,
			CURLOPT_SSL_VERIFYPEER => false,
		]);
		$rOk = curl_exec($ch) !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
		curl_close($ch);
		fclose($rFile);
		if (!$rOk || filesize($rOut) < 1000) {
			@unlink($rOut);
			return false;
		}
		return true;
	}
}
