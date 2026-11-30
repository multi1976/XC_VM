<?php

namespace XcVm\Module\QuickPanel;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Config\DomainResolver;
use XcVm\Core\Http\RequestManager;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Domain\Line\LineService;
use XcVm\Domain\Server\ServerRepository;
use XcVm\Domain\Stream\LiveStreamQuickTools;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Public\Controllers\Admin\Ajax\BaseAjaxController;

/**
 * `quick` — the phone page — and its `api?action=qp_*` calls.
 *
 * Reads are GET; writes are POST with the page's token (X-QP-Token), checked
 * against the session, on top of the core's XHR guard. Enable, disable, kill
 * and a single stream restart go to the core's own actions (action=line,
 * action=stream) straight from the page, with the core's permission checks.
 * Phase 1 is admin only: every check is an `adv` permission, which a reseller
 * session never holds.
 */
final class QuickPanelController extends BaseAjaxController {
	private const TOKEN = 'quick_panel_token';

	/** `quick` — the page itself: no panel chrome, built for a phone. */
	public function page(): void {
		if (!Authorization::check('adv', 'users')) {
			AdminHelpers::goHome();
			exit;
		}
		header('Content-Type: text/html; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Frame-Options: DENY');
		header("Referrer-Policy: same-origin");
		echo QuickPanelPage::render([
			'token' => self::token(),
			'site_url' => self::siteUrl(),
			'can' => [
				'add' => Authorization::check('adv', 'add_user'),
				'edit' => Authorization::check('adv', 'edit_user'),
				'live' => Authorization::check('adv', 'live_connections'),
				'streams' => Authorization::check('adv', 'streams'),
				'restart' => Authorization::check('adv', 'edit_stream'),
			],
		]);
		exit;
	}

	/** `quick_manifest` — lets the phone keep the page on its home screen. */
	public function manifest(): void {
		if (!Authorization::check('adv', 'users')) {
			http_response_code(403);
			exit;
		}
		header('Content-Type: application/manifest+json');
		echo json_encode([
			'name' => 'XC_VM Quick Panel',
			'short_name' => 'Quick Panel',
			'start_url' => 'quick',
			'scope' => './',
			'display' => 'standalone',
			'background_color' => '#f4f5fb',
			'theme_color' => '#5a4fdc',
			'icons' => [['src' => 'assets/img/favicon/favicon.ico', 'sizes' => '48x48', 'type' => 'image/x-icon']],
		], JSON_UNESCAPED_SLASHES);
		exit;
	}

	/** `api?action=qp_search&q=` */
	public function search(): never {
		$this->requireXhr();
		$this->gate('adv', 'users');
		$this->ok(['lines' => QuickPanelService::search((string) RequestManager::get('q', ''), time())]);
	}

	/** `api?action=qp_line&id=` */
	public function line(): never {
		$this->requireXhr();
		$this->gate('adv', 'users');
		$rLine = QuickPanelService::line((int) RequestManager::get('id', 0), time());
		if ($rLine === null) {
			$this->fail(['message' => 'No such line.']);
		}
		if (!Authorization::check('adv', 'live_connections')) {
			$rLine['live'] = []; // the count stays; who and where is the live-connections right
		}
		$this->ok(['line' => $rLine]);
	}

	/** `api?action=qp_packages` */
	public function packages(): never {
		$this->requireXhr();
		$this->gate('adv', 'add_user');
		$this->ok(['packages' => QuickPanelService::packages()]);
	}

	/** `api?action=qp_create` (POST package, username?, password?, notes?, contact?) */
	public function create(): never {
		$this->guardWrite();
		$this->gate('adv', 'add_user');
		$rData = QuickPanelService::lineDataFromPackage(
			(int) RequestManager::get('package', 0),
			trim((string) RequestManager::get('username', '')),
			trim((string) RequestManager::get('password', '')),
			trim((string) RequestManager::get('notes', '')),
			trim((string) RequestManager::get('contact', '')),
			time()
		);
		if ($rData === null) {
			$this->fail(['message' => 'Choose a line package.']);
		}
		$rResult = LineService::process($rData);
		$rStatus = is_array($rResult) ? ($rResult['status'] ?? null) : null;
		if ($rStatus === STATUS_SUCCESS) {
			$this->ok(['line' => QuickPanelService::line((int) $rResult['data']['insert_id'], time())]);
		}
		$this->fail(['message' => match ($rStatus) {
			STATUS_EXISTS_USERNAME => 'That username is taken.',
			STATUS_INVALID_USERNAME => 'That username cannot be used.',
			STATUS_INVALID_PASSWORD => 'That password cannot be used.',
			default => 'The line could not be created.',
		}]);
	}

	/** `api?action=qp_extend` (POST id, months) */
	public function extend(): never {
		$this->guardWrite();
		$this->gate('adv', 'edit_user');
		$rResult = QuickPanelService::extend((int) RequestManager::get('id', 0), (int) RequestManager::get('months', 0), time());
		$rResult['ok'] ? $this->ok(['exp_date' => $rResult['exp_date']]) : $this->fail(['message' => $rResult['message']]);
	}

	/** `api?action=qp_down` */
	public function down(): never {
		$this->requireXhr();
		$this->gate('adv', 'streams');
		$this->ok(['streams' => QuickPanelService::downStreams()]);
	}

	/** `api?action=qp_restart_down` (POST) — the core's Restart Down Streams tool. */
	public function restartDown(): never {
		$this->guardWrite();
		$this->gate('adv', 'edit_stream');
		$rResult = LiveStreamQuickTools::restart(DatabaseFactory::get(), LiveStreamQuickTools::DOWN);
		$this->ok(['matched' => $rResult['matched'], 'submitted' => $rResult['submitted'], 'all' => $rResult['result']]);
	}

	/** POST, XHR, and the page's token. */
	private function guardWrite(): void {
		$this->requireXhr();
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			$this->fail(['message' => 'POST only.']);
		}
		$rSent = (string) ($_SERVER['HTTP_X_QP_TOKEN'] ?? '');
		$rKept = (string) ($_SESSION[self::TOKEN] ?? '');
		if ($rKept === '' || !hash_equals($rKept, $rSent)) {
			$this->fail(['message' => 'The page expired: reload it.']);
		}
	}

	private static function token(): string {
		if (empty($_SESSION[self::TOKEN])) {
			$_SESSION[self::TOKEN] = bin2hex(random_bytes(16));
		}
		return (string) $_SESSION[self::TOKEN];
	}

	/** The address players use, as Manage Lines builds its playlist links. */
	private static function siteUrl(): string {
		$rUrl = rtrim((string) (ServerRepository::getAll()[SERVER_ID]['site_url'] ?? ''), '/');
		if ($rUrl === '') {
			$rUrl = rtrim((string) DomainResolver::resolve(SERVER_ID), '/');
		}
		return $rUrl;
	}
}
