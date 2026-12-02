<?php

namespace XcVm\Module\MatchReview;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Http\Router;
use XcVm\Core\Module\BaseModule;
use XcVm\Core\Module\NavbarItem;
use XcVm\Core\Module\NavbarRegistry;

/**
 * TMDb match review: VOD → TMDb matches. The import writes in each movie's
 * and episode's Notes how its TMDb record was found ("TMDb match: by name
 * 78% #603", VodItemImporter::matchNote()); this page lists those to check.
 */
class MatchReviewModule extends BaseModule {
	public function getName(): string {
		return 'match-review';
	}

	public function getVersion(): string {
		return '0.1.0';
	}

	public function registerRoutes(Router $router): void {
		$router->get('match_review', [MatchReviewController::class, 'page'], ['permission' => static fn (): bool => Authorization::check('adv', 'movies') || Authorization::check('adv', 'episodes')]);
	}

	public function registerNavbar(NavbarRegistry $registry): void {
		NavbarRegistry::add((new NavbarItem('vod.match_review'))
			->parent('vod')->url('match_review')
			->label('', 'TMDb matches')->permissions(['movies', 'episodes'])->order(30));
	}
}
