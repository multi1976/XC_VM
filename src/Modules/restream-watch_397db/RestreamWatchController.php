<?php

namespace XcVm\Module\RestreamWatch;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Http\RequestManager;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Core\Util\LayoutRenderer;
use XcVm\Public\Controllers\Admin\Ajax\BaseAjaxController;

/**
 * `restream_watch` (the page, admin only) and
 * `api?action=restream_watch_action` (its buttons: turn protection on or off,
 * let an address in, take one off, settings, notifications read).
 */
class RestreamWatchController extends BaseAjaxController {
	public function page(): void {
		if (!Authorization::check('adv', 'users')) {
			AdminHelpers::goHome();
			exit;
		}
		$GLOBALS['_TITLE'] = 'Restream Watch';
		LayoutRenderer::renderHeader('admin');
		try {
			$rBody = RestreamWatchPage::render((int) RequestManager::get('id', 0), (string) RequestManager::get('view', ''), time(), Authorization::check('adv', 'edit_user'));
		} catch (\Throwable $e) {
			error_log('restream-watch page: ' . $e->getMessage());
			$rBody = '<p class="text-danger mb-0">The page could not be shown: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES) . '</p>';
		}
		echo '<div class="card"><div class="card-header"><h5 class="card-title mb-0">Restream Watch</h5></div><div class="card-body">' . $rBody . '</div></div>';
		LayoutRenderer::renderFooter('admin');
		echo '</body></html>';
	}

	public function action(): never {
		$this->requireXhr();
		$this->gateAny([['adv', 'edit_user']]);
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			$this->fail();
		}
		$rAdmin = (int) ($GLOBALS['rUserInfo']['id'] ?? 0);
		$rNow = time();
		$rUserID = (int) RequestManager::get('id', 0);
		$rIP = trim((string) RequestManager::get('ip', ''));
		$rError = match ((string) RequestManager::get('do', '')) {
			'enable' => RestreamWatchService::enable($rUserID, (array) (json_decode((string) RequestManager::get('ips', '[]'), true) ?: []), $rAdmin, $rNow),
			'disable' => self::run(static fn () => RestreamWatchService::disable($rUserID, $rAdmin, $rNow)),
			'allow' => RestreamWatchService::allow($rUserID, $rIP, $rAdmin, $rNow),
			'remove' => RestreamWatchService::remove($rUserID, $rIP, $rAdmin, $rNow),
			'settings' => self::run(static fn () => RestreamWatchService::saveConfig((array) (json_decode((string) RequestManager::get('settings', '{}'), true) ?: []))),
			'seen' => self::run(static fn () => RestreamWatchService::markSeen()),
			default => 'Unknown action.',
		};
		$rError === null ? $this->ok() : $this->fail(['message' => $rError]);
	}

	private static function run(callable $rDo): ?string {
		$rDo();
		return null;
	}
}
