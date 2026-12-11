<?php

namespace XcVm\Module\Overview;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Http\Router;
use XcVm\Core\Module\BaseModule;
use XcVm\Core\Module\NavbarItem;
use XcVm\Core\Module\NavbarRegistry;

/**
 * Overview: the admin dashboard on one screen. It reads what the panel
 * already keeps (the stats the core dashboard polls, the service checks,
 * the stream log, lines, providers, connections) and changes nothing.
 *
 * The page polls the core's own endpoints for what moves fast
 * (`stats` every 5 s, `graph_stats` every minute, `stream_events`) and
 * `overview_data` here, every minute, for the rest.
 */
class OverviewModule extends BaseModule {
	public function getName(): string {
		return 'overview';
	}

	public function getVersion(): string {
		return '0.2.3';
	}

	public function registerRoutes(Router $router): void {
		$router->get('overview', [OverviewController::class, 'page'], ['permission' => static fn (): bool => Authorization::check('adv', 'index')]);
		$router->api('overview_data', [OverviewController::class, 'data']);
		$router->api('overview_library', [OverviewController::class, 'library']);
	}

	public function registerNavbar(NavbarRegistry $registry): void {
		NavbarRegistry::add((new NavbarItem('dashboard.overview'))
			->parent('dashboard')->url('overview')
			->label('', 'Overview')->order(2));
	}
}
