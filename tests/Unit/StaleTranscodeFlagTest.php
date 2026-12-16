<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use XcVm\Tests\Support\InstallSchema;

/**
 * A live channel whose transcoding profile was removed kept enable_transcode
 * = 1 and ran as transcoded (no native remuxer, no source driver). Migration
 * 904 clears the flag where no profile is set; the stream form now follows the
 * profile both ways.
 */
final class StaleTranscodeFlagTest extends TestCase {
	public function testTheFlagFollowsTheProfile(): void {
		$rDb = new TestDb();
		$rDb->exec(InstallSchema::table('streams'));
		foreach ([[1, 1, 1, 0], [2, 1, 1, 5], [3, 1, 0, 0], [4, 2, 1, 0], [5, 3, 1, 0]] as [$rID, $rType, $rFlag, $rProfile]) {
			$rDb->query('INSERT INTO `streams` (`id`, `type`, `enable_transcode`, `transcode_profile_id`, `stream_display_name`, `stream_source`) VALUES (?, ?, ?, ?, ?, ?)', $rID, $rType, $rFlag, $rProfile, 'c' . $rID, '[]');
		}
		$rDb->exec(InstallSchema::migration('904_clear_stale_transcode_flag'));
		$rFlags = $rDb->pdo->query('SELECT `id`, `enable_transcode` FROM `streams` ORDER BY `id`')->fetchAll(\PDO::FETCH_KEY_PAIR);
		$this->assertSame([1 => 0, 2 => 1, 3 => 0, 4 => 1, 5 => 1], array_map('intval', $rFlags), 'only live channels without a profile; movies and created channels keep their own rules');
		$this->assertStringContainsString("\$rArray['enable_transcode'] = (int) (\$rArray['transcode_profile_id'] > 0);", (string) file_get_contents(dirname(__DIR__, 2) . '/src/Domain/Stream/StreamService.php'));
	}
}
