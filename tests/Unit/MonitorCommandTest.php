<?php

use PHPUnit\Framework\TestCase;
use XcVm\Cli\Commands\MonitorCommand;

/**
 * Unit tests for pure helpers extracted from MonitorCommand's obfuscated
 * goto-based execute(). Each helper replaces a self-contained goto cluster; the
 * tests lock its behaviour so the control-flow untangling cannot silently drift.
 */
final class MonitorCommandTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if (!defined('STREAMS_PATH')) {
			define('STREAMS_PATH', sys_get_temp_dir() . '/xcvm-mon-test/');
		}
		if (!is_dir(STREAMS_PATH)) {
			mkdir(STREAMS_PATH, 0777, true);
		}
	}

	/**
	 * Invoke a private MonitorCommand method via reflection on a constructor-less
	 * instance. Works for both instance and (still) static helpers — a static
	 * method ignores the object argument. The tested helpers are pure (no $this),
	 * so a bare instance is sufficient.
	 */
	private function call(string $method, ...$args) {
		$m = new ReflectionMethod(MonitorCommand::class, $method);
		$m->setAccessible(true);
		$instance = (new \ReflectionClass(MonitorCommand::class))->newInstanceWithoutConstructor();
		return $m->invoke($instance, ...$args);
	}

	// ── parseFrameRate (label768/780/1047/1052/1057) ───────────

	public function testPlainInteger(): void {
		$this->assertSame(30.0, $this->call('parseFrameRate', '30'));
		$this->assertSame(25.0, $this->call('parseFrameRate', 25));
	}

	public function testRationalFrameRate(): void {
		$this->assertSame(25.0, $this->call('parseFrameRate', '25/1'));
		$this->assertEqualsWithDelta(29.97, $this->call('parseFrameRate', '30000/1001'), 0.001);
	}

	public function testZeroAndMalformedAreZero(): void {
		$this->assertSame(0.0, $this->call('parseFrameRate', ''));
		$this->assertSame(0.0, $this->call('parseFrameRate', '0'));
		$this->assertSame(0.0, $this->call('parseFrameRate', '0/0'), 'division-by-zero guarded');
		$this->assertSame(0.0, $this->call('parseFrameRate', '30/0'), 'zero denominator guarded');
	}

	// ── isAutoRestartDue (label195 schedule chain) ─────────────

	public function testAutoRestartDueWhenDayHourMinuteMatch(): void {
		$now = mktime(14, 30, 0, 8, 8, 2026);
		// derive the expected components from the same $now -> timezone-agnostic.
		$day = date('l', $now);
		$at  = date('H', $now) . ':' . date('i', $now);
		$this->assertTrue($this->call('isAutoRestartDue', ['days' => [$day], 'at' => $at], $now));
	}

	public function testAutoRestartNotDueOnMismatch(): void {
		$now = mktime(14, 30, 0, 8, 8, 2026);
		$day = date('l', $now);
		$at  = date('H', $now) . ':' . date('i', $now);
		$this->assertFalse($this->call('isAutoRestartDue', ['days' => ['Nonesuch'], 'at' => $at], $now), 'wrong day');
		$this->assertFalse($this->call('isAutoRestartDue', ['days' => [$day], 'at' => ((intval(date('H', $now)) + 1) % 24) . ':' . date('i', $now)], $now), 'wrong hour');
		$this->assertFalse($this->call('isAutoRestartDue', ['days' => [$day], 'at' => date('H', $now) . ':' . (((intval(date('i', $now)) + 1) % 60)) ], $now), 'wrong minute');
	}

	public function testAutoRestartNotDueWhenUnconfigured(): void {
		$now = mktime(14, 30, 0, 8, 8, 2026);
		$this->assertFalse($this->call('isAutoRestartDue', [], $now));
		$this->assertFalse($this->call('isAutoRestartDue', ['days' => [], 'at' => '14:30'], $now), 'empty days');
		$this->assertFalse($this->call('isAutoRestartDue', ['days' => ['Saturday']], $now), 'no time');
	}

	public function testAutoRestartRunsOncePerScheduledMinute(): void {
		$start = mktime(5, 0, 0, 8, 8, 2026);
		$days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
		$last = null;
		$runs = [];
		// Two days, a look every second around the scheduled minute, as the monitor's loop does.
		foreach ([0, 86400] as $day) {
			for ($t = $start + $day - 5; $t < $start + $day + 90; $t++) {
				if ($this->call('isAutoRestartDue', ['days' => $days, 'at' => '05:00'], $t, $last)) {
					$last = date('Y-m-d H:i', $t);
					$runs[] = date('H:i:s', $t);
				}
			}
		}
		$this->assertSame(['05:00:00', '05:00:00'], $runs, 'once a day, not once per loop of that minute');
	}

	public function testMonitorRemembersTheScheduledRestart(): void {
		$src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Cli/Commands/MonitorCommand.php');
		$init = strpos($src, '$rAutoRestarted = null;');
		$loop = strpos($src, 'while (true) {', (int) $init);
		$due = strpos($src, '$this->isAutoRestartDue($rAutoRestart, null, $rAutoRestarted)');
		$set = strpos($src, "\$rAutoRestarted = date('Y-m-d H:i');");
		$this->assertNotFalse($init);
		$this->assertTrue($init < $loop && $loop < $due && $due < $set, 'set once before the loop, checked, then remembered');
	}

	// ── resolveStreamCodecMeta (label562 codec block) ──────────

	public function testCodecMetaEmptyOrNonArrayJson(): void {
		$this->assertSame([0, null, null, null], $this->call('resolveStreamCodecMeta', '', false));
		$this->assertSame([0, null, null, null], $this->call('resolveStreamCodecMeta', null, false));
		$this->assertSame([0, null, null, null], $this->call('resolveStreamCodecMeta', '"not-an-array"', false));
	}

	public function testCodecMetaCompatibleH264Aac(): void {
		$json = json_encode(['codecs' => [
			'video' => ['codec_name' => 'h264', 'height' => 1080],
			'audio' => ['codec_name' => 'aac'],
		]]);
		[$compat, $audio, $video, $res] = $this->call('resolveStreamCodecMeta', $json, false);
		$this->assertSame(1, $compat);
		$this->assertSame('aac', $audio);
		$this->assertSame('h264', $video);
		$this->assertSame(1080, $res);
	}

	public function testCodecMetaResolutionSnapsAndHevcGated(): void {
		$json = json_encode(['codecs' => [
			'video' => ['codec_name' => 'h264', 'height' => 700],
			'audio' => ['codec_name' => 'aac'],
		]]);
		$this->assertSame(720, $this->call('resolveStreamCodecMeta', $json, false)[3], '700 -> nearest 720');

		$hevc = json_encode(['codecs' => ['video' => ['codec_name' => 'hevc', 'height' => 2160], 'audio' => ['codec_name' => 'ac3']]]);
		$this->assertSame(0, $this->call('resolveStreamCodecMeta', $hevc, false)[0], 'hevc not allowed');
		$this->assertSame(1, $this->call('resolveStreamCodecMeta', $hevc, true)[0], 'hevc allowed');
	}

	// ── persistSegmentDuration (label195/label562 probe core) ──

	public function testPersistSegmentDurationClampsAndBumps(): void {
		[$probe, $seg] = $this->call('persistSegmentDuration', ['of_duration' => 15], 4242, 4);
		$this->assertSame(10, $probe['of_duration'], 'clamped to 10');
		$this->assertSame(10, $seg, 'segTime bumped to clamped duration');
		$this->assertSame('10', file_get_contents(STREAMS_PATH . '4242_.dur'));
	}

	public function testPersistSegmentDurationShortSegmentBumpsOrKeeps(): void {
		[$probe, $seg] = $this->call('persistSegmentDuration', ['of_duration' => 6], 4243, 4);
		$this->assertSame(6, $probe['of_duration'], 'not clamped');
		$this->assertSame(6, $seg, 'segTime bumped 4 -> 6');

		[, $seg2] = $this->call('persistSegmentDuration', ['of_duration' => 6], 4243, 8);
		$this->assertSame(8, $seg2, 'segTime kept (already larger)');
	}

	// ── FPS-drop restart ───────────────────────────────────────

	public function testFpsThresholdIsAPercentageOfTheBaseline(): void {
		// 90% of 25 fps = 22.5: 22 is a drop, 23 is not.
		$this->assertTrue(MonitorCommand::isFpsBelowThreshold(22.0, 25.0, 90));
		$this->assertFalse(MonitorCommand::isFpsBelowThreshold(23.0, 25.0, 90));
		// The old formula (fps * 90 < baseline) only fired below ~0.28 fps here.
		$this->assertTrue(MonitorCommand::isFpsBelowThreshold(12.5, 25.0, 90));
	}

	public function testFpsThresholdDefaultsTo90AndIsClamped(): void {
		$this->assertTrue(MonitorCommand::isFpsBelowThreshold(22.0, 25.0, 0), 'unset → 90%');
		$this->assertFalse(MonitorCommand::isFpsBelowThreshold(23.0, 25.0, ''), 'unset → 90%');
		$this->assertFalse(MonitorCommand::isFpsBelowThreshold(25.0, 25.0, 250), 'clamped to 100%');
		$this->assertFalse(MonitorCommand::isFpsBelowThreshold(10.0, 0.0, 90), 'no baseline, no restart');
	}

	// ── priority backup ────────────────────────────────────────

	public function testPriorityBackupOnlyConsidersHigherRankedSources(): void {
		$sources = ['A', 'B', 'C'];
		$this->assertSame(['A'], MonitorCommand::higherPrioritySources($sources, 'B'), 'from B only A, never C');
		$this->assertSame(['A', 'B'], MonitorCommand::higherPrioritySources($sources, 'C'));
		$this->assertSame([], MonitorCommand::higherPrioritySources($sources, 'A'), 'on the primary: nothing to switch back to');
		$this->assertSame($sources, MonitorCommand::higherPrioritySources($sources, 'X'), 'unknown current: all are candidates');
	}

	// ── stall check across a producer restart ──────────────────

	/**
	 * The stall check compares the playlist's first segment with the one probed
	 * last. A restarted producer numbers from _0.ts again, so the remembered name
	 * must be cleared whenever a new producer is watched; otherwise it can match
	 * ~5 min later and restart a healthy stream as FFMPEG_ERROR. The loop is not
	 * callable on its own, so this checks the source: the reset sits at the start
	 * of the per-producer block, before the watch loop and the stall check.
	 */
	public function testLastProbedSegmentIsForgottenForEveryNewProducer(): void {
		$src = file_get_contents((new \ReflectionClass(MonitorCommand::class))->getFileName());
		$block = strpos($src, 'if (0 < $rPID) {');
		$this->assertNotFalse($block, 'per-producer block not found');
		$watch = strpos($src, 'while (ProcessManager::isStreamRunning($rPID, $rStreamID)', $block);
		$stall = strpos($src, '$rSegment == $rLastSegment', $block);
		$reset = strpos($src, '$rLastSegment = null;', $block);
		$this->assertNotFalse($watch);
		$this->assertNotFalse($stall);
		$this->assertNotFalse($reset, 'the last probed segment is never cleared for a new producer');
		$this->assertLessThan($watch, $reset, 'it must be cleared before the watch loop starts');
	}
}
