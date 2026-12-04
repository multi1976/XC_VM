<?php

namespace XcVm\Module\ChannelMatcher;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Http\RequestManager;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Core\Util\LayoutRenderer;
use XcVm\Public\Controllers\Admin\Ajax\BaseAjaxController;

/**
 * `channel_matcher` (the page) and its actions, all XHR POSTs that need
 * the `edit_stream` permission.
 */
class ChannelMatcherController extends BaseAjaxController {
	public function page(): void {
		if (!Authorization::check('adv', 'edit_stream')) {
			AdminHelpers::goHome();
			exit;
		}
		$GLOBALS['_TITLE'] = 'Channel Matcher';
		LayoutRenderer::renderHeader('admin');
		echo ChannelMatcherPage::render([
			'categories' => EpgMatcher::categories(),
			'sources' => EpgMatcher::sources(),
			'last' => EpgMatcher::lastBatch(),
			'last_logo' => LogoMatcher::lastBatch(),
		]);
		LayoutRenderer::renderFooter('admin');
		echo '</body></html>';
	}

	public function propose(): never {
		$this->guard();
		set_time_limit(120);
		$rPick = min(100.0, max(50.0, (float) RequestManager::get('pick', EpgMatcher::PICK)));
		$this->ok(['rows' => EpgMatcher::propose((int) RequestManager::get('category', 0), (int) RequestManager::get('source', 0), (string) RequestManager::get('all', '0') === '1', $rPick)]);
	}

	public function airing(): never {
		$this->guard();
		$rPairs = json_decode((string) RequestManager::get('channels', '[]'), true);
		$rPairs = is_array($rPairs) ? array_slice(array_values(array_filter($rPairs, static fn ($p): bool => is_array($p) && isset($p[0], $p[1]))), 0, 5000) : [];
		$this->ok(['airing' => EpgMatcher::airing($rPairs, time())]);
	}

	public function search(): never {
		$this->guard();
		$this->ok(['channels' => EpgMatcher::search((string) RequestManager::get('q', ''), (int) RequestManager::get('source', 0))]);
	}

	public function apply(): never {
		$this->guard();
		$rRows = json_decode((string) RequestManager::get('rows', '[]'), true);
		if (!is_array($rRows) || $rRows === []) {
			$this->fail(['message' => 'Nothing selected.']);
		}
		$rRows = array_values(array_filter($rRows, 'is_array'));
		$this->ok(EpgMatcher::apply($rRows, (int) ($GLOBALS['rUserInfo']['id'] ?? 0), time()));
	}

	public function undo(): never {
		$this->guard();
		$this->ok(['restored' => EpgMatcher::undoLast()]);
	}

	public function logos(): never {
		$this->guard();
		set_time_limit(120);
		$this->ok(['rows' => LogoMatcher::propose((int) RequestManager::get('category', 0), (string) RequestManager::get('all', '0') === '1')]);
	}

	public function logoSearch(): never {
		$this->guard();
		$this->ok(['logos' => LogoMatcher::candidates(mb_substr((string) RequestManager::get('q', ''), 0, 100))]);
	}

	public function logoApply(): never {
		$this->guard();
		set_time_limit(300);
		$rRows = json_decode((string) RequestManager::get('rows', '[]'), true);
		if (!is_array($rRows) || $rRows === []) {
			$this->fail(['message' => 'Nothing selected.']);
		}
		$this->ok(LogoMatcher::apply(array_values(array_filter($rRows, 'is_array')), (int) ($GLOBALS['rUserInfo']['id'] ?? 0), time()));
	}

	public function logoUndo(): never {
		$this->guard();
		$this->ok(['restored' => LogoMatcher::undoLast()]);
	}

	private function guard(): void {
		$this->requireXhr();
		$this->gate('adv', 'edit_stream');
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			$this->fail();
		}
	}
}
