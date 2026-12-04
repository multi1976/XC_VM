<?php

namespace XcVm\Module\PublicLinks;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Http\Router;
use XcVm\Core\Module\BaseModule;
use XcVm\Core\Module\NavbarItem;
use XcVm\Core\Module\NavbarRegistry;

/**
 * Public Links: the settings page for the links the panel gives out for the
 * EPG and the channel icons. The links themselves are the core's
 * (Core\Util\PublicLinks, its settings and `line_epg_tokens`): the playlist
 * and EPG endpoints run where no module is loaded.
 */
class PublicLinksModule extends BaseModule {
	public function getName(): string {
		return 'public-links';
	}

	public function getVersion(): string {
		return '0.2.0';
	}

	public function registerRoutes(Router $router): void {
		$router->get('public_links', [PublicLinksController::class, 'page'], ['permission' => static fn (): bool => Authorization::check('adv', 'settings')]);
		$router->api('public_links_save', [PublicLinksController::class, 'save']);
		$router->api('public_links_rotate', [PublicLinksController::class, 'rotate']);
		$router->api('public_links_icons', [PublicLinksController::class, 'icons']);
		$router->api('public_links_domains', [PublicLinksController::class, 'domains']);
		$router->api('public_links_route', [PublicLinksController::class, 'route']);
		$router->api('public_links_dns', [PublicLinksController::class, 'dns']);
	}

	public function registerNavbar(NavbarRegistry $registry): void {
		NavbarRegistry::add((new NavbarItem('profile.public_links'))
			->parent('profile')->url('public_links')
			->label('', 'Public Links')->permissions(['settings'])->order(35));
	}
}
