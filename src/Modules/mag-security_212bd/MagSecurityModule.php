<?php

namespace XcVm\Module\MagSecurity;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Http\Router;
use XcVm\Core\Module\BaseModule;
use XcVm\Core\Module\NavbarItem;
use XcVm\Core\Module\NavbarRegistry;

/**
 * MAG Security: what happens at the MAG portal, read from the core's MAG
 * portal log (`mag_portal_log`, migration 903). It shows MACs tried by other
 * boxes, addresses that scan MACs, devices left open and each device's
 * history, and changes nothing: what to do about a finding stays with the
 * administrator. Admin only; resellers do not see it.
 */
class MagSecurityModule extends BaseModule {
	public function getName(): string {
		return 'mag-security';
	}

	public function getVersion(): string {
		return '0.1.0';
	}

	public function registerRoutes(Router $router): void {
		$router->get('mag_security', [MagSecurityController::class, 'page'], ['permission' => static fn (): bool => Authorization::check('adv', 'manage_mag')]);
	}

	public function registerNavbar(NavbarRegistry $registry): void {
		NavbarRegistry::add((new NavbarItem('mag.security'))
			->parent('mag')->url('mag_security')
			->label('', 'MAG Security')->permissions(['manage_mag'])->order(40));
	}
}
