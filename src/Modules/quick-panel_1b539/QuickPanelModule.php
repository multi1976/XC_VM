<?php

namespace XcVm\Module\QuickPanel;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Http\Router;
use XcVm\Core\Module\BaseModule;
use XcVm\Core\Module\NavbarItem;
use XcVm\Core\Module\NavbarRegistry;

/**
 * Quick Panel: one page for a phone, for the jobs done away from a desk —
 * find a line, see whether it works and who is on it, extend, enable or
 * disable it, kick its connections, create one from a package and share its
 * playlist, restart the streams that are down. No tables of its own.
 */
class QuickPanelModule extends BaseModule {
	public function getName(): string {
		return 'quick-panel';
	}

	public function getVersion(): string {
		return '0.1.0';
	}

	public function registerRoutes(Router $router): void {
		$rLines = ['permission' => static fn (): bool => Authorization::check('adv', 'users')];
		$router->get('quick', [QuickPanelController::class, 'page'], $rLines);
		$router->get('quick_manifest', [QuickPanelController::class, 'manifest'], $rLines);
		$router->api('qp_search', [QuickPanelController::class, 'search']);
		$router->api('qp_line', [QuickPanelController::class, 'line']);
		$router->api('qp_packages', [QuickPanelController::class, 'packages']);
		$router->api('qp_create', [QuickPanelController::class, 'create']);
		$router->api('qp_extend', [QuickPanelController::class, 'extend']);
		$router->api('qp_down', [QuickPanelController::class, 'down']);
		$router->api('qp_restart_down', [QuickPanelController::class, 'restartDown']);
	}

	public function registerNavbar(NavbarRegistry $registry): void {
		NavbarRegistry::add((new NavbarItem('lines.quick_panel'))
			->parent('lines')->url('quick')
			->label('', 'Quick Panel (phone)')->permissions(['users'])->order(40));
	}
}
