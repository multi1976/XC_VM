<?php

namespace XcVm\Module\MagSecurity;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Http\RequestManager;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Core\Util\LayoutRenderer;
use XcVm\Public\Controllers\Admin\Ajax\BaseAjaxController;

class MagSecurityController extends BaseAjaxController {
	/** `mag_security` — the MAG Security page. */
	public function page(): void {
		if (!Authorization::check('adv', 'manage_mag')) {
			AdminHelpers::goHome();
			exit;
		}
		$GLOBALS['_TITLE'] = 'MAG Security';
		LayoutRenderer::renderHeader('admin');
		try {
			$rBody = MagSecurityPage::render([
				'view' => RequestManager::get('view', ''), 'days' => RequestManager::get('days', 7), 'filter' => RequestManager::get('filter', ''),
				'q' => RequestManager::get('q', ''), 'id' => RequestManager::get('id', 0),
			], time());
		} catch (\Throwable $e) {
			error_log('mag-security: ' . $e->getMessage());
			$rBody = '<p class="text-danger mb-0">MAG Security could not be shown: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES) . '</p>';
		}
		echo '<div class="card"><div class="card-header"><h5 class="card-title mb-0">MAG Security</h5></div><div class="card-body">' . $rBody . '</div></div>';
		LayoutRenderer::renderFooter('admin');
		echo '</body></html>';
	}
}
