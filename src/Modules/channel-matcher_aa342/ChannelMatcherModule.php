<?php

namespace XcVm\Module\ChannelMatcher;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Container\ServiceContainer;
use XcVm\Core\Http\Router;
use XcVm\Core\Module\BaseModule;
use XcVm\Core\Module\NavbarItem;
use XcVm\Core\Module\NavbarRegistry;
use XcVm\Core\Module\StreamFormRegistry;

/**
 * Channel Matcher: EPG and logos for many channels at once, reviewed
 * before they are stored (Content → Streams → Channel Matcher), and a
 * "Find logo" tab in Edit Stream.
 */
class ChannelMatcherModule extends BaseModule {
	public function getName(): string {
		return 'channel-matcher';
	}

	public function getVersion(): string {
		return '0.1.0';
	}

	public function boot(ServiceContainer $container): void {
		// Edit Stream: a "Find logo" tab next to the others.
		StreamFormRegistry::add('find-logo', 'Find logo', static fn (?array $rStream, string $rMode): string => LogoTab::render($rStream, $rMode), 'edit_stream');
	}

	public function registerRoutes(Router $router): void {
		$router->get('channel_matcher', [ChannelMatcherController::class, 'page'], ['permission' => static fn (): bool => Authorization::check('adv', 'edit_stream')]);
		$router->api('channel_matcher_epg', [ChannelMatcherController::class, 'propose']);
		$router->api('channel_matcher_airing', [ChannelMatcherController::class, 'airing']);
		$router->api('channel_matcher_epg_search', [ChannelMatcherController::class, 'search']);
		$router->api('channel_matcher_epg_apply', [ChannelMatcherController::class, 'apply']);
		$router->api('channel_matcher_epg_undo', [ChannelMatcherController::class, 'undo']);
		$router->api('channel_matcher_logos', [ChannelMatcherController::class, 'logos']);
		$router->api('channel_matcher_logo_search', [ChannelMatcherController::class, 'logoSearch']);
		$router->api('channel_matcher_logo_apply', [ChannelMatcherController::class, 'logoApply']);
		$router->api('channel_matcher_logo_undo', [ChannelMatcherController::class, 'logoUndo']);
	}

	public function registerNavbar(NavbarRegistry $registry): void {
		NavbarRegistry::add((new NavbarItem('content.streams.channel_matcher'))
			->parent('content.streams')->url('channel_matcher')
			->label('', 'Channel Matcher')->permissions(['edit_stream'])->order(46));
	}
}
