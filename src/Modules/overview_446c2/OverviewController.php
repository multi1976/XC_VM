<?php

namespace XcVm\Module\Overview;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Core\Util\LayoutRenderer;
use XcVm\Public\Controllers\Admin\Ajax\BaseAjaxController;

/**
 * `overview` (the page) and `api?action=overview_data` (its slow part).
 */
class OverviewController extends BaseAjaxController {
	/** `overview` — the dashboard page; its numbers arrive from the polled endpoints. */
	public function page(): void {
		if (!Authorization::check('adv', 'index')) {
			AdminHelpers::goHome();
			exit;
		}
		global $rServers, $rUserInfo;
		$GLOBALS['_TITLE'] = 'Overview';
		LayoutRenderer::renderHeader('admin');
		echo OverviewPage::render([
			'user' => (string) ($rUserInfo['username'] ?? ''),
			'servers' => OverviewPage::serverList(is_array($rServers) ? $rServers : [], (int) SERVER_ID),
			'can' => [
				'restart' => Authorization::check('adv', 'quick_tools'),
				'add_stream' => Authorization::check('adv', 'add_stream'),
				'add_line' => Authorization::check('adv', 'add_user'),
				'events' => Authorization::check('adv', 'streams'),
				'source_audit' => class_exists('XcVm\\Module\\SourceHealth\\SourceAuditPage') && Authorization::check('adv', 'streams'),
			],
		]);
		LayoutRenderer::renderFooter('admin');
		echo '</body></html>';
	}

	/** `api?action=overview_data` — everything that changes slowly, polled every minute. */
	public function data(): never {
		$this->requireXhr();
		$this->gate('adv', 'index');
		$this->json(OverviewData::collect(time()), JSON_PARTIAL_OUTPUT_ON_ERROR);
	}
}
