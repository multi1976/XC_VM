<?php

namespace XcVm\Module\RestreamWatch;

use XcVm\Cli\CommandRegistry;
use XcVm\Core\Auth\Authorization;
use XcVm\Core\Http\Router;
use XcVm\Core\Module\BaseModule;
use XcVm\Core\Module\NavbarItem;
use XcVm\Core\Module\NavbarRegistry;

/**
 * Restream Watch: restreamer lines kept to their own servers. The line's
 * allowed IPs hold its servers' addresses and the core refuses every other
 * address; a cron decides about the new ones (RestreamWatchRules) and tells
 * the administrator. Admin only; resellers do not see it.
 */
class RestreamWatchModule extends BaseModule {
	public function getName(): string {
		return 'restream-watch';
	}

	public function getVersion(): string {
		return '0.1.0';
	}

	public function registerRoutes(Router $router): void {
		$router->get('restream_watch', [RestreamWatchController::class, 'page'], ['permission' => static fn (): bool => Authorization::check('adv', 'users')]);
		$router->api('restream_watch_action', [RestreamWatchController::class, 'action']);
	}

	public function registerNavbar(NavbarRegistry $registry): void {
		NavbarRegistry::add((new NavbarItem('lines.restream_watch'))
			->parent('lines')->url('restream_watch')
			->label('', 'Restream Watch')->permissions(['users'])->order(40));
	}

	public function registerCommands(CommandRegistry $registry): void {
		$registry->register(new RestreamWatchCronJob());
	}

	public function getCronEntries(): array {
		return ['* * * * *' => 'cron:restream_watch'];
	}

	/** Uninstalling gives every protected line back its own list first: a learned list left behind would refuse the partner's next server for good. */
	public function uninstall(): void {
		try {
			RestreamWatchService::disableAll(time());
		} catch (\Throwable $e) {
			error_log('restream-watch uninstall: ' . $e->getMessage());
		}
	}
}
