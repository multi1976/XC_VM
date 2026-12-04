<?php

namespace XcVm\Module\PublicLinks;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Http\RequestManager;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Core\Util\LayoutRenderer;
use XcVm\Core\Util\PublicLinks;
use XcVm\Public\Controllers\Admin\Ajax\BaseAjaxController;

/**
 * `public_links` (the page) and its three actions: `public_links_save`,
 * `public_links_rotate`, `public_links_icons`. All need the `settings`
 * permission; the actions are XHR POSTs.
 */
class PublicLinksController extends BaseAjaxController {
	public function page(): void {
		if (!Authorization::check('adv', 'settings')) {
			AdminHelpers::goHome();
			exit;
		}
		global $rServers;
		$rNames = [];
		foreach (is_array($rServers) ? $rServers : [] as $rID => $rServer) {
			$rNames[(int) $rID] = (string) ($rServer['server_name'] ?? ('server #' . $rID));
		}
		$GLOBALS['_TITLE'] = 'Public Links';
		LayoutRenderer::renderHeader('admin');
		echo PublicLinksPage::render([
			'settings' => PublicLinks::settings(),
			'tokens' => PublicLinksAdmin::tokenCounts(),
			'icons' => PublicLinksAdmin::iconStats($rNames),
		]);
		LayoutRenderer::renderFooter('admin');
		echo '</body></html>';
	}

	public function save(): never {
		$this->guard();
		$rResult = PublicLinksAdmin::save(
			(string) RequestManager::get('epg_tokens', '0') === '1',
			(string) RequestManager::get('epg_base', ''),
			(string) RequestManager::get('images_base', '')
		);
		$rResult['ok'] ? $this->ok() : $this->fail(['field' => $rResult['field'] ?? '']);
	}

	public function rotate(): never {
		$this->guard();
		$rAll = (string) RequestManager::get('all', '0') === '1';
		$rUsername = trim((string) RequestManager::get('username', ''));
		if (!$rAll && $rUsername === '') {
			$this->fail(['message' => 'No line given.']);
		}
		$rCount = PublicLinksAdmin::rotate($rAll ? null : $rUsername);
		$rCount === null ? $this->fail(['message' => 'No line has that username.']) : $this->ok(['rotated' => $rCount]);
	}

	public function icons(): never {
		$this->guard();
		set_time_limit(120);
		$this->ok(PublicLinksAdmin::copyIcons(max(0, (int) RequestManager::get('after', 0))));
	}

	private function guard(): void {
		$this->requireXhr();
		$this->gate('adv', 'settings');
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			$this->fail();
		}
	}
}
