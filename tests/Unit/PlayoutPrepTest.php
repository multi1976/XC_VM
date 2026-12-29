<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\Epg\CreatedChannelEpg;
use XcVm\Domain\Stream\PlayoutPrep;
use XcVm\Streaming\Codec\FfmpegPaths;

final class PlayoutPrepTest extends TestCase {
	public function testPlayoutIsTheMinusTwoProfileAndCardsAreOnByDefault(): void {
		$this->assertTrue(PlayoutPrep::isPlayout(['transcode_profile_id' => '-2']));
		$this->assertFalse(PlayoutPrep::isPlayout(['transcode_profile_id' => -1]));
		$this->assertFalse(PlayoutPrep::isPlayout([]));
		$this->assertTrue(PlayoutPrep::bumpersOn(['movie_properties' => '{"type":1}']));
		$this->assertTrue(PlayoutPrep::bumpersOn(['movie_properties' => '{"type":1,"bumpers":1}']));
		$this->assertFalse(PlayoutPrep::bumpersOn(['movie_properties' => ['bumpers' => 0]]));
	}

	public function testAudioIsCopiedOnlyWhenAlreadyAac48kStereo(): void {
		$rAac = ['codecs' => ['audio' => ['codec_name' => 'aac', 'sample_rate' => '48000', 'channels' => 2]]];
		$this->assertSame(['-c:a', 'copy'], PlayoutPrep::audioArgs($rAac));
		foreach ([['aac', '44100', 2], ['ac3', '48000', 6], ['aac', '48000', 6]] as [$c, $r, $ch]) {
			$rArgs = PlayoutPrep::audioArgs(['codecs' => ['audio' => ['codec_name' => $c, 'sample_rate' => $r, 'channels' => $ch]]]);
			$this->assertSame(['-c:a', 'aac'], array_slice($rArgs, 0, 2), "$c $r $ch");
			$this->assertContains('48000', $rArgs);
		}
		$this->assertSame([], PlayoutPrep::audioArgs(['codecs' => ['video' => ['codec_name' => 'h264'], 'audio' => '']]), 'no audio track: nothing to map');
		$this->assertSame(['-c:a', 'aac'], array_slice(PlayoutPrep::audioArgs(null), 0, 2), 'not probed: made AAC, never ffmpeg\'s default codec');
	}

	public function testItemCommandCopiesVideoAndQuotesEveryPath(): void {
		$rCmd = PlayoutPrep::itemCommand("/srv/media/it's a film.mkv", '/c/1_x.ts', '/c/1_x', null);
		$this->assertStringContainsString("'-c:v' 'copy'", $rCmd);
		$this->assertStringContainsString("'0:a:0?'", $rCmd);
		$this->assertStringContainsString("'/srv/media/it'\\''s a film.mkv'", $rCmd);
		$this->assertStringContainsString("'-avoid_negative_ts' 'make_zero'", $rCmd);
		$this->assertStringEndsWith("echo $! > '/c/1_x.pid'", $rCmd);
		$this->assertStringNotContainsString('libx264', $rCmd);
	}

	public function testTitleAndYearFromAFileName(): void {
		$this->assertSame(['The Movie Name', '2019'], PlayoutPrep::titleFromName('01.The.Movie.Name.2019.1080p.WEB-DL_tv.mp4'));
		$this->assertSame(['Blade Runner 2049', ''], PlayoutPrep::titleFromName('Blade.Runner.2049.1080p.mkv'));
		$this->assertSame(['Shrek', ''], PlayoutPrep::titleFromName('Shrek.mp4'));
		$this->assertSame(['Horus: Prince of the Sun', ''], PlayoutPrep::titleFromName('Horus: Prince of the Sun.mp4'));
		$this->assertSame(['The Peanuts Movie', ''], PlayoutPrep::titleFromName('08.The Peanuts Movie_tv.mp4'));
		$this->assertSame(['Film One', '2019'], PlayoutPrep::titleFromName('Film One (2019).mkv'));
	}

	public function testLengthText(): void {
		$this->assertSame('45m', PlayoutPrep::lengthText(45 * 60 + 10));
		$this->assertSame('1h 30m', PlayoutPrep::lengthText(5400));
		$this->assertSame('2h', PlayoutPrep::lengthText(7200));
	}

	public function testEachCardNamesItsFilmAndTheThreeAfterIt(): void {
		$rFilms = [];
		foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $i => $t) {
			$rFilms[] = ['title' => $t, 'year' => $i === 0 ? '2001' : '', 'seconds' => $i === 0 ? 5400.0 : 0.0];
		}
		$rPlan = PlayoutPrep::bumperPlan($rFilms);
		$this->assertSame(['next' => 'A', 'meta' => '2001  ·  1h 30m', 'later' => ['B', 'C', 'D'], 'more' => 2], $rPlan[0]);
		$this->assertSame(['F', 'A', 'B'], $rPlan[4]['later'], 'the list wraps: the channel loops');
		$this->assertSame('', $rPlan[1]['meta']);
		$rTwo = PlayoutPrep::bumperPlan([['title' => 'X', 'year' => '', 'seconds' => 0.0], ['title' => 'Y', 'year' => '', 'seconds' => 0.0]]);
		$this->assertSame(['Y'], $rTwo[0]['later']);
		$this->assertSame(0, $rTwo[0]['more']);
		$this->assertNotSame(PlayoutPrep::bumperKey($rPlan[0], 'p'), PlayoutPrep::bumperKey($rPlan[1], 'p'));
		$this->assertNotSame(PlayoutPrep::bumperKey($rPlan[0], 'p'), PlayoutPrep::bumperKey($rPlan[0], 'q'), 'another picture, another card');
	}

	public function testRoundsKeepAFilmApartFromItself(): void {
		foreach ([4, 5, 6, 7, 10, 20, 41] as $n) {
			$rList = array_map(static fn (int $i): string => "vod:$i", range(1, $n));
			foreach ([2, 3, 10] as $rRounds) {
				$rAll = PlayoutPrep::rounds($rList, $rRounds);
				$this->assertCount($n * $rRounds, $rAll);
				$this->assertSame($rList, array_slice($rAll, 0, $n), 'the first round is the list as given');
				foreach (array_chunk($rAll, $n) as $rRound) {
					$this->assertEqualsCanonicalizing($rList, $rRound, 'every film once a round');
				}
				foreach ($rAll as $i => $rFilm) {
					for ($d = 1; $d <= intdiv($n, 3); $d++) {
						$this->assertNotSame($rFilm, $rAll[($i + $d) % count($rAll)], "$n films, $rRounds rounds, place $i");
					}
				}
			}
			$this->assertSame(PlayoutPrep::rounds($rList, 5), PlayoutPrep::rounds($rList, 5), 'a rebuild keeps the orders');
		}
		$rAll = array_chunk(PlayoutPrep::rounds(range('a', 'l'), 6), 12);
		$this->assertCount(6, array_unique(array_map('implode', $rAll)), 'every round is another order');
		$this->assertSame(['a', 'b', 'c'], PlayoutPrep::rounds(['a', 'b', 'c'], 10), 'three films cannot be kept apart');
		$this->assertSame(['a', 'b', 'c', 'd'], PlayoutPrep::rounds(['a', 'b', 'c', 'd'], 1));
	}

	public function testOnlyAPlayoutChannelOfFilmsHasRounds(): void {
		$rRow = static fn (array $rProps, int $rProfile = -2): array => ['transcode_profile_id' => $rProfile, 'movie_properties' => json_encode($rProps)];
		$this->assertSame(10, PlayoutPrep::roundCount($rRow(['type' => 2, 'rounds' => 10])));
		$this->assertSame(1, PlayoutPrep::roundCount($rRow(['type' => 0, 'rounds' => 10])), 'a series keeps its order');
		$this->assertSame(1, PlayoutPrep::roundCount($rRow(['type' => 2, 'rounds' => 10], 0)));
		$this->assertSame(1, PlayoutPrep::roundCount($rRow(['type' => 2])), 'a channel saved before');
		$this->assertSame(PlayoutPrep::MAX_ROUNDS, PlayoutPrep::roundCount($rRow(['type' => 1, 'rounds' => 999])));
		$this->assertSame(1, PlayoutPrep::roundCount(['transcode_profile_id' => -2, 'movie_properties' => null]));
	}

	public function testACardCountsEveryFilmOnce(): void {
		$rFilms = array_map(static fn (string $t): array => ['title' => $t, 'year' => '', 'seconds' => 0.0], PlayoutPrep::rounds(range('a', 'f'), 4));
		$rPlan = PlayoutPrep::bumperPlan($rFilms, 3, 6);
		$this->assertCount(24, $rPlan);
		$this->assertSame(2, $rPlan[0]['more']);
		$this->assertSame($rFilms[6]['title'], $rPlan[5]['later'][0], 'the last card of a round names the next round');
	}

	public function testCardTextIsEnglishAndCannotCarryAssOverrides(): void {
		$rAss = PlayoutPrep::bumperAss(['next' => 'Evil {\\pos(0,0)} Title', 'meta' => '2001  ·  1h 30m', 'later' => ['B', 'C'], 'more' => 4]);
		$this->assertStringContainsString('UP NEXT', $rAss);
		$this->assertStringContainsString('LATER', $rAss);
		$this->assertStringContainsString('+ 4 more on this channel', $rAss);
		$this->assertStringContainsString('Evil (/pos(0,0)) Title', $rAss);
		$this->assertSame(1, substr_count($rAss, 'Dialogue: 0,0:00:00.00,0:00:10.00,Next'));
		$this->assertSame(40, mb_strlen(PlayoutPrep::assText(str_repeat('x', 60), 40)), 'cut to 40 with an ellipsis');
	}

	public function testEpgStartsAFilmWithItsCard(): void {
		$rInfo = [
			['seconds' => 8, 'start' => 0, 'finish' => 8, 'kind' => 'bumper'],
			['seconds' => 100, 'start' => 8, 'finish' => 108, 'kind' => 'film'],
			['seconds' => 8, 'start' => 108, 'finish' => 116, 'kind' => 'bumper'],
			['seconds' => 84, 'start' => 116, 'finish' => 200, 'kind' => 'film'],
		];
		$rMeta = [1 => ['title' => 'A', 'desc' => ''], 3 => ['title' => 'B', 'desc' => '']];
		$rOut = CreatedChannelEpg::programmes($rInfo, 1000, $rMeta, 1000, 1400);
		$this->assertSame([
			['start' => 1000, 'end' => 1108, 'title' => 'A', 'description' => ''],
			['start' => 1108, 'end' => 1200, 'title' => 'B', 'description' => ''],
			['start' => 1200, 'end' => 1308, 'title' => 'A', 'description' => ''],
			['start' => 1308, 'end' => 1400, 'title' => 'B', 'description' => ''],
		], $rOut);
	}

	public function testACardIsMadeWithTheBundledFont(): void {
		$rFfmpeg = trim((string) shell_exec('command -v ffmpeg'));
		if ($rFfmpeg === '' || !str_contains((string) shell_exec($rFfmpeg . ' -hide_banner -filters 2>/dev/null'), ' subtitles ')) {
			$this->markTestSkipped('ffmpeg with libass not installed');
		}
		$rProp = new ReflectionProperty(FfmpegPaths::class, 'cpu');
		$rOld = $rProp->getValue();
		$rProp->setValue(null, $rFfmpeg);
		$rDir = sys_get_temp_dir() . '/playout-card-' . getmypid();
		@mkdir($rDir);
		try {
			$rSpec = PlayoutPrep::bumperPlan([['title' => 'Shrek', 'year' => '2001', 'seconds' => 5400.0], ['title' => 'Cars', 'year' => '', 'seconds' => 0.0]])[0];
			file_put_contents($rDir . '/c.ass', PlayoutPrep::bumperAss($rSpec));
			$rArgs = PlayoutPrep::bumperArgs([], $rDir . '/c.ass', dirname(__DIR__, 2) . '/src/bin', $rDir . '/c.ts', 1);
			exec(implode(' ', array_map('escapeshellarg', $rArgs)) . ' 2>&1', $rOut, $rCode);
			$this->assertSame(0, $rCode, implode("\n", $rOut));
			$rProbe = json_decode((string) shell_exec('ffprobe -v error -show_entries stream=codec_name,width,height,sample_rate,channels:format=duration -of json ' . escapeshellarg($rDir . '/c.ts')), true);
			$this->assertSame('h264', $rProbe['streams'][0]['codec_name']);
			$this->assertSame(1280, $rProbe['streams'][0]['width']);
			$this->assertSame('aac', $rProbe['streams'][1]['codec_name']);
			$this->assertSame('48000', $rProbe['streams'][1]['sample_rate']);
			$this->assertEqualsWithDelta(10.0, (float) $rProbe['format']['duration'], 0.2);

			// behind the text: a frame of the film itself, with no image file in between
			exec('ffmpeg -v error -y -f lavfi -i testsrc=s=640x360:r=25:d=30 -c:v libx264 -preset ultrafast ' . escapeshellarg($rDir . '/film.mp4'));
			$rPicture = PlayoutPrep::picture('', $rDir . '/film.mp4', 30.0, $rDir . '/unused.jpg');
			$this->assertSame(['frame', $rDir . '/film.mp4', 3.0], $rPicture);
			$this->assertFileDoesNotExist($rDir . '/unused.jpg');
			$rArgs = PlayoutPrep::bumperArgs($rPicture, $rDir . '/c.ass', dirname(__DIR__, 2) . '/src/bin', $rDir . '/f.ts', 1);
			exec(implode(' ', array_map('escapeshellarg', $rArgs)) . ' 2>&1', $rOut2, $rCode2);
			$this->assertSame(0, $rCode2, implode("\n", $rOut2));
			$this->assertEqualsWithDelta(10.0, (float) trim((string) shell_exec('ffprobe -v error -show_entries format=duration -of csv=p=0 ' . escapeshellarg($rDir . '/f.ts'))), 0.2);
			$this->assertSame([], PlayoutPrep::picture('', $rDir . '/missing.mp4', 30.0, $rDir . '/x.jpg'));
		} finally {
			$rProp->setValue(null, $rOld);
			exec('rm -rf ' . escapeshellarg($rDir));
		}
	}

	public function testFilesAPlayoutChannelCannotPlayAreFoundBeforeTheBuild(): void {
		$rProbe = static fn (string $rCodec, string $rPix = 'yuv420p'): array => ['codecs' => ['video' => $rCodec === '' ? '' : ['codec_name' => $rCodec, 'pix_fmt' => $rPix], 'audio' => ['codec_name' => 'ac3']]];
		$rOut = PlayoutPrep::problems([
			'/m/a.mkv' => $rProbe('h264'),
			'/m/b.mkv' => $rProbe('h264', 'yuvj420p'),
			'/m/c.mkv' => $rProbe('h264'),
			'/m/hevc.mkv' => $rProbe('hevc'),
			'/m/ten.mkv' => $rProbe('h264', 'yuv420p10le'),
			'/m/radio.mp3' => $rProbe(''),
			'/m/broken.mkv' => false,
			'vod:9' => null,
		]);
		$this->assertSame(['/m/hevc.mkv', '/m/ten.mkv', '/m/radio.mp3', '/m/broken.mkv'], array_keys($rOut), 'other audio, sizes and rates play; a file not on this server is left to the build');
		$this->assertStringContainsString('hevc while the channel\'s is h264', $rOut['/m/hevc.mkv']);
		$this->assertStringContainsString('yuv420p10le', $rOut['/m/ten.mkv']);
		$this->assertSame([], PlayoutPrep::problems(['/m/a.mkv' => $rProbe('h264'), '/m/x.mkv' => $rProbe('h264')]));
	}
}
