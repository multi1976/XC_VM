<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\Stream\SourcePreview;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\InstallSchema;

/**
 * Source preview: the ffmpeg command, the picture from a real source over
 * HTTP, the reasons when there is none (address kept out), and the guard
 * that keeps a check off a provider account already feeding a stream.
 */
final class SourcePreviewTest extends TestCase {
	private $rServer = null;
	private static ?string $rDir = null;

	protected function tearDown(): void {
		SourcePreview::useRunner(null);
		if (is_resource($this->rServer)) {
			proc_terminate($this->rServer);
			proc_close($this->rServer);
		}
		DatabaseFactory::reset();
	}

	public function testCommandCarriesFetchOptionsAndDecodesKeyframesOnly(): void {
		$rArgv = SourcePreview::command('/usr/bin/ffmpeg', 'http://prov.example/live/u/p/1.ts', ['user_agent' => 'UA', 'proxy' => 'http://10.0.0.1:3128', 'cookies' => '', 'headers' => "X-A: 1\nX-B: 2"]);
		$this->assertSame(['timeout', '-k', '2', '25', '/usr/bin/ffmpeg'], array_slice($rArgv, 0, 5));
		$this->assertSame('UA', $rArgv[array_search('-user_agent', $rArgv, true) + 1]);
		$this->assertSame('http://10.0.0.1:3128', $rArgv[array_search('-http_proxy', $rArgv, true) + 1]);
		$this->assertNotContains('-cookies', $rArgv, 'an empty option is left out');
		$this->assertSame("X-A: 1\nX-B: 2\r\n", $rArgv[array_search('-headers', $rArgv, true) + 1]);
		$this->assertLessThan(array_search('-i', $rArgv, true), array_search('-skip_frame', $rArgv, true), '-skip_frame nokey is an input option');
		$this->assertSame('pipe:1', end($rArgv));
		$this->assertContains("scale='min(960,iw)':-2", $rArgv, 'at most 960 px wide, no upscaling');
		$rRtmp = SourcePreview::command('ffmpeg', 'rtmp://x/app/key', ['user_agent' => 'UA']);
		$this->assertNotContains('-user_agent', $rRtmp, 'HTTP options only for http(s)');
	}

	public function testAPictureFromARealSource(): void {
		$rPort = $this->serve();
		$rResult = SourcePreview::grab(self::ffmpeg(), "http://127.0.0.1:$rPort/live.ts", []);
		$this->assertTrue($rResult['ok'], $rResult['error']);
		$rSize = getimagesizefromstring((string) $rResult['jpeg']);
		$this->assertSame(IMAGETYPE_JPEG, $rSize[2]);
		$this->assertSame(640, $rSize[0], 'a source narrower than WIDTH keeps its own size, never upscaled');
		$this->assertSame(360, $rSize[1], 'height follows the source');
		$this->assertLessThan(150000, strlen((string) $rResult['jpeg']));
	}

	public function testReasonsWhenThereIsNoPicture(): void {
		$rPort = $this->serve();
		$rRefused = SourcePreview::grab(self::ffmpeg(), "http://127.0.0.1:$rPort/live/user/secret/403.ts", []);
		$this->assertFalse($rRefused['ok']);
		$this->assertSame('The provider refused the account (HTTP 403).', $rRefused['error']);
		$rHtml = SourcePreview::grab(self::ffmpeg(), "http://127.0.0.1:$rPort/html", []);
		$this->assertStringContainsString('not a video stream', $rHtml['error']);
		$this->assertStringContainsString('Not a source address', SourcePreview::grab('ffmpeg', 'file:///etc/passwd', [])['error']);
		$this->assertStringContainsString('Not a source address', SourcePreview::grab('ffmpeg', "http://x/a\nb", [])['error']);

		SourcePreview::useRunner(static fn (array $a): array => [124, '', '']);
		$this->assertStringContainsString('No picture within 25 seconds', SourcePreview::grab('ffmpeg', 'http://x/1.ts', [])['error']);
		$rLeak = SourcePreview::reason(1, 'http://prov.example/live/user/secret/1.ts: Something odd', 'http://prov.example/live/user/secret/1.ts');
		$this->assertStringNotContainsString('secret', $rLeak, 'the account stays out of the message');
	}

	public function testAccountKey(): void {
		$this->assertSame('http://prov.example:8080/u/p/', SourcePreview::accountKey('http://prov.example:8080/live/u/p/101.ts'));
		$this->assertSame('http://prov.example:8080/u/p/', SourcePreview::accountKey('http://PROV.example:8080/u/p/202'));
		$this->assertSame('https://cdn.example:443/a/b/', SourcePreview::accountKey('https://cdn.example/a/b/index.m3u8'));
		$this->assertNull(SourcePreview::accountKey('not a url'));
	}

	public function testAccountOnAirUnlessTheProviderHasRoom(): void {
		$rDb = new TestDb();
		foreach (['streams', 'streams_servers', 'providers'] as $rTable) {
			$rDb->exec(InstallSchema::table($rTable));
		}
		DatabaseFactory::set($rDb);
		$rDb->exec("INSERT INTO `streams` (`id`, `type`, `stream_display_name`) VALUES (1, 1, 'Top Channel'), (2, 1, 'Idle')");
		$rDb->exec("INSERT INTO `streams_servers` (`stream_id`, `server_id`, `pid`, `stream_status`, `current_source`) VALUES (1, 1, 4242, 0, 'http://prov.example:8080/live/u/p/7.ts'), (2, 1, NULL, 0, 'http://other.example/live/x/y/1.ts')");

		$this->assertSame(['stream_id' => 1, 'name' => 'Top Channel'], SourcePreview::accountOnAir('http://prov.example:8080/u/p/99'), 'same account, provider unknown');
		$this->assertNull(SourcePreview::accountOnAir('http://prov.example:8080/live/u2/p/99.ts'), 'another account');
		$this->assertNull(SourcePreview::accountOnAir('http://other.example/live/x/y/5.ts'), 'that stream is not running');

		$rDb->exec("INSERT INTO `providers` (`name`, `ip`, `port`, `username`, `password`, `data`, `enabled`, `status`) VALUES ('Prov', 'http://prov.example', 8080, 'u', 'p', '{\"max_connections\":2,\"active_connections\":1}', 1, 1)");
		$this->assertNull(SourcePreview::accountOnAir('http://prov.example:8080/u/p/99'), 'the provider has a connection to spare');
		$rDb->exec("UPDATE `providers` SET `data` = '{\"max_connections\":1,\"active_connections\":1}'");
		$this->assertNotNull(SourcePreview::accountOnAir('http://prov.example:8080/u/p/99'), 'the provider is full');
	}

	private static function ffmpeg(): string {
		$rBin = trim((string) shell_exec('command -v ffmpeg'));
		if ($rBin === '') {
			self::markTestSkipped('ffmpeg is not installed');
		}
		return $rBin;
	}

	/** A PHP built-in server: a 6 s H.264 TS, a 403, an HTML page. */
	private function serve(): int {
		$rFfmpeg = self::ffmpeg();
		if (self::$rDir === null) {
			self::$rDir = sys_get_temp_dir() . '/srcprev-' . bin2hex(random_bytes(4));
			mkdir(self::$rDir);
			exec(escapeshellarg($rFfmpeg) . ' -v error -f lavfi -i testsrc2=size=640x360:rate=25 -t 6 -c:v libx264 -preset ultrafast -g 25 -f mpegts ' . escapeshellarg(self::$rDir . '/live.ts'), $o, $rc);
			$this->assertSame(0, $rc, 'test source');
			file_put_contents(self::$rDir . '/router.php', <<<'PHP'
<?php
$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($p === '/live.ts') { header('Content-Type: video/mp2t'); readfile(__DIR__ . '/live.ts'); }
elseif ($p === '/html') { $h = str_repeat('<html><body>Max connections reached</body></html>', 50); header('Content-Type: text/html'); header('Content-Length: ' . strlen($h)); echo $h; }
else { http_response_code(403); }
PHP);
		}
		$rSock = stream_socket_server('tcp://127.0.0.1:0');
		$rPort = (int) substr(strrchr(stream_socket_get_name($rSock, false), ':'), 1);
		fclose($rSock);
		$this->rServer = proc_open([PHP_BINARY, '-S', "127.0.0.1:$rPort", self::$rDir . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $rPipes);
		for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $rPort); $i++) {
			usleep(100000);
		}
		return $rPort;
	}
}
