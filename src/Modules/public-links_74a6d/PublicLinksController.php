<?php

namespace XcVm\Module\PublicLinks;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Http\RequestManager;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Core\Util\LayoutRenderer;
use XcVm\Core\Util\PublicLinks;
use XcVm\Public\Controllers\Admin\Ajax\BaseAjaxController;
use XcVm\Streaming\Routing\DomainRules;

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
			'rules' => DomainRules::rules(),
			'categories' => PublicLinksAdmin::categoryList(),
			'servers' => $rNames,
			'coverage' => PublicLinksAdmin::coverage(DomainRules::rules(), is_array($rServers) ? $rServers : []),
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

	/** `api?action=public_links_domains` — store the domain rules. */
	public function domains(): never {
		$this->guard();
		$rCountries = json_decode((string) RequestManager::get('countries', '[]'), true);
		$rCategories = json_decode((string) RequestManager::get('categories', '[]'), true);
		if (!is_array($rCountries) || !is_array($rCategories)) {
			$this->fail();
		}
		$rResult = PublicLinksAdmin::saveDomainRules(array_values(array_filter($rCountries, 'is_array')), array_values(array_filter($rCategories, 'is_array')));
		$rResult['ok'] ? $this->ok() : $this->fail(['bad' => $rResult['bad'] ?? []]);
	}

	/** `api?action=public_links_route` — where a viewer from a country would be sent for a stream. */
	public function route(): never {
		$this->guard();
		global $rServers;
		$rResult = PublicLinksAdmin::testRoute(strtoupper(trim((string) RequestManager::get('country', ''))), (int) RequestManager::get('stream', 0), is_array($rServers) ? $rServers : []);
		$rResult === null ? $this->fail(['message' => 'No stream has that id.']) : $this->ok($rResult);
	}

	/** `api?action=public_links_dns` — whether the rules' hostnames reach their servers. */
	public function dns(): never {
		$this->guard();
		global $rServers;
		set_time_limit(60);
		$rServers = is_array($rServers) ? $rServers : [];
		$this->ok(['hosts' => PublicLinksAdmin::checkDns(PublicLinksAdmin::coverage(DomainRules::rules(), $rServers), $rServers)]);
	}

	private function guard(): void {
		$this->requireXhr();
		$this->gate('adv', 'settings');
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			$this->fail();
		}
	}
}
