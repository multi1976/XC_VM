<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Cli\CronJobs\ErrorsCronJob;

/**
 * The errors cron empties a stream's errors file in place while the stream's
 * process still writes to it: removing it left the process writing to a
 * deleted file that held its memory (a tmpfs) until the process exited.
 */
final class ErrorsFileDrainTest extends TestCase {
	private string $rDir;

	protected function setUp(): void {
		$this->rDir = sys_get_temp_dir() . '/xcvm-errors-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '/';
		mkdir($this->rDir);
	}

	protected function tearDown(): void {
		foreach (glob($this->rDir . '*') ?: [] as $rFile) {
			unlink($rFile);
		}
		rmdir($this->rDir);
	}

	public function testAFileItsProcessStillWritesIsEmptiedNotRemoved(): void {
		$rFile = $this->rDir . '7.errors';
		$rPidFile = $this->rDir . '7_.pid';
		// A stand-in for ffmpeg: appends a line to its stderr every 50 ms.
		$rPid = (int) shell_exec('sh -c \'while true; do echo "frame error" >&2; sleep 0.05; done\' 2>>' . escapeshellarg($rFile) . ' >/dev/null & echo $!');
		file_put_contents($rPidFile, (string) $rPid);
		try {
			usleep(300000);
			$rRead = ErrorsCronJob::drain($rFile, $rPidFile);
			$this->assertStringContainsString('frame error', $rRead);
			$this->assertFileExists($rFile, 'emptied in place: the process keeps writing to it');
			$rInode = fileinode($rFile);

			usleep(300000);
			clearstatcache();
			$this->assertSame($rInode, fileinode($rFile));
			$rAfter = (string) file_get_contents($rFile);
			$this->assertStringStartsWith('frame error', $rAfter, 'the next lines start the emptied file');
			$this->assertLessThan(strlen($rRead) + 200, strlen($rAfter));
			$this->assertSame(substr_count($rAfter, "\n"), substr_count(ErrorsCronJob::drain($rFile, $rPidFile), "\n"));
		} finally {
			posix_kill($rPid, SIGKILL);
		}

		// No process any more: the file goes, as before.
		usleep(100000);
		file_put_contents($rFile, "last words\n", FILE_APPEND);
		$this->assertStringContainsString('last words', ErrorsCronJob::drain($rFile, $rPidFile));
		$this->assertFileDoesNotExist($rFile);
	}

	public function testWithoutAPidFileTheFileIsReadAndRemoved(): void {
		$rFile = $this->rDir . '8.errors';
		file_put_contents($rFile, "[panel] stopped\n");

		$this->assertSame("[panel] stopped\n", ErrorsCronJob::drain($rFile, $this->rDir . '8_.pid'));
		$this->assertFileDoesNotExist($rFile);
		$this->assertSame('', ErrorsCronJob::drain($rFile, $this->rDir . '8_.pid'), 'gone: nothing to read');
	}
}
