<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Process\ProcessRunner;
use XcVm\Domain\Stream\SourceOnAir;
use XcVm\Tests\Support\InstallSchema;

/**
 * Edit Stream's "On air" mark: which source each server of a live stream is
 * using, read from streams_servers.current_source.
 */
final class SourceOnAirTest extends TestCase {
	public function testEachServersSourceAndState(): void {
		$rOut = SourceOnAir::shape([
			['server_id' => 1, 'server_name' => 'Main', 'current_source' => 'golive://a.test/1.ts', 'pid' => 100, 'stream_status' => 0],
			['server_id' => 2, 'server_name' => 'LB1', 'current_source' => ' http://b.test/2.ts ', 'pid' => 200, 'stream_status' => 2],
			['server_id' => 3, 'server_name' => 'LB2', 'current_source' => 'http://c.test/3.ts', 'pid' => null, 'stream_status' => 1],
			['server_id' => 4, 'server_name' => 'LB3', 'current_source' => null, 'pid' => null, 'stream_status' => 0],
			['server_id' => 5, 'server_name' => null, 'current_source' => 'http://d.test/4.ts', 'pid' => 0, 'stream_status' => 0],
		]);
		$this->assertSame([
			['server_id' => 1, 'server' => 'Main', 'source' => 'golive://a.test/1.ts', 'state' => SourceOnAir::ON_AIR],
			['server_id' => 2, 'server' => 'LB1', 'source' => 'http://b.test/2.ts', 'state' => SourceOnAir::STARTING],
			['server_id' => 3, 'server' => 'LB2', 'source' => 'http://c.test/3.ts', 'state' => SourceOnAir::LAST_USED],
			['server_id' => 5, 'server' => '#5', 'source' => 'http://d.test/4.ts', 'state' => SourceOnAir::LAST_USED],
		], $rOut);
	}

	public function testReadsTheStreamsServersButNotItsRelays(): void {
		$rDb = new TestDb();
		$rDb->exec(InstallSchema::table('streams_servers'));
		$rDb->exec(InstallSchema::table('servers'));
		$rDb->exec("INSERT INTO `servers` (`id`, `server_name`) VALUES (1, 'Main'), (2, 'LB1')");
		$rDb->exec("INSERT INTO `streams_servers` (`stream_id`, `server_id`, `parent_id`, `pid`, `stream_status`, `current_source`) VALUES
			(7, 2, NULL, 300, 0, 'http://b.test/2.ts'), (7, 1, NULL, 100, 0, 'http://a.test/1.ts'),
			(7, 3, 1, 400, 0, 'http://main/relay'), (8, 1, NULL, 500, 0, 'http://other.test/x.ts')");
		$rProp = new ReflectionProperty(SourceOnAir::class, 'db');
		$rProp->setValue(null, $rDb);
		try {
			$this->assertSame([
				['server_id' => 1, 'server' => 'Main', 'source' => 'http://a.test/1.ts', 'state' => 'on_air'],
				['server_id' => 2, 'server' => 'LB1', 'source' => 'http://b.test/2.ts', 'state' => 'on_air'],
			], SourceOnAir::forStream(7));
		} finally {
			$rProp->setValue(null, null);
		}
	}

	public function testTheMarkInEditStream(): void {
		[$rNodeExit] = ProcessRunner::capture(['node', '--version']);
		if ($rNodeExit !== 0) {
			$this->markTestSkipped('Node.js is required to exercise the Edit Stream script.');
		}
		[$rExit, $rOutput] = ProcessRunner::capture(['node', dirname(__DIR__) . '/Support/source-onair.cjs']);
		$this->assertSame(0, $rExit, $rOutput);
	}

	public function testAWrongSourceIsMarkedInEditStream(): void {
		[$rNodeExit] = ProcessRunner::capture(['node', '--version']);
		if ($rNodeExit !== 0) {
			$this->markTestSkipped('Node.js is required to exercise the Edit Stream script.');
		}
		[$rExit, $rOutput] = ProcessRunner::capture(['node', dirname(__DIR__) . '/Support/source-check.cjs']);
		$this->assertSame(0, $rExit, $rOutput);
	}
}
