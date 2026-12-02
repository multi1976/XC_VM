<?php

namespace XcVm\Module\MatchReview;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Http\RequestManager;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Core\Util\LayoutRenderer;
use XcVm\Public\Controllers\Admin\Ajax\BaseAjaxController;

/**
 * `match_review` — the imports to check: matched to TMDb by name (or by the
 * file's title tag, or the provider's id) with a title score under the
 * threshold, or not matched at all. Filters by kind and threshold; each row
 * opens the movie or the episode to correct it.
 */
class MatchReviewController extends BaseAjaxController {
	public const THRESHOLDS = [80, 90, 95, 100];

	public function page(): void {
		$rMovies = Authorization::check('adv', 'movies');
		$rEpisodes = Authorization::check('adv', 'episodes');
		if (!$rMovies && !$rEpisodes) {
			AdminHelpers::goHome();
			exit;
		}
		$rKind = (string) RequestManager::get('kind', 'all');
		$rKind = in_array($rKind, ['all', 'movie', 'episode'], true) ? $rKind : 'all';
		if (!$rMovies) {
			$rKind = 'episode';
		} elseif (!$rEpisodes) {
			$rKind = 'movie';
		}
		$rThreshold = (int) RequestManager::get('under', 90);
		$rThreshold = in_array($rThreshold, self::THRESHOLDS, true) ? $rThreshold : 90;
		$rAll = RequestManager::get('show') === 'all';

		$GLOBALS['_TITLE'] = 'TMDb matches';
		LayoutRenderer::renderHeader('admin');
		echo self::render(MatchReview::list($rKind, !$rAll, $rThreshold), $rKind, $rThreshold, $rAll, $rMovies && $rEpisodes, Authorization::check('adv', 'edit_movie'), Authorization::check('adv', 'edit_episode'));
		LayoutRenderer::renderFooter('admin');
		echo '</body></html>';
	}

	/** @param array{rows:list<array<string,mixed>>,counts:array<string,int>,total:int,more:bool} $rData */
	public static function render(array $rData, string $rKind, int $rThreshold, bool $rAll, bool $rBothKinds, bool $rEditMovie, bool $rEditEpisode): string {
		$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
		$rLink = static function (array $rArgs) use ($rKind, $rThreshold, $rAll): string {
			$rArgs += ['kind' => $rKind, 'under' => $rThreshold, 'show' => $rAll ? 'all' : 'review'];
			return './match_review?' . http_build_query($rArgs);
		};
		$c = $rData['counts'];
		$rLabels = ['tag' => ['Id in the name', 'success'], 'provider' => ["Provider's id", 'info'], 'name' => ['By name', 'warning'], 'metadata' => ["File's title tag", 'warning'], 'none' => ['No match', 'danger']];

		$rOut = '<div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mb-4">'
			. '<div><h4 class="mb-1">TMDb matches</h4><p class="mb-0 text-body-secondary">How the VOD import found each title. Check the ones it matched by name with a low score, or did not match.</p></div></div>';

		// Counts
		$rOut .= '<div class="row g-3 mb-4">';
		$rOut .= '<div class="col-6 col-md-4 col-xl-2"><div class="card h-100"><div class="card-body"><div class="text-body-secondary small">To check</div><div class="fs-3 fw-semibold">' . (int) $c['review'] . '</div><div class="small text-body-secondary">under ' . $rThreshold . '% or no match</div></div></div></div>';
		foreach ($rLabels as $rKey => [$rLabel, $rTone]) {
			$rOut .= '<div class="col-6 col-md-4 col-xl-2"><div class="card h-100"><div class="card-body"><div class="small"><span class="badge rounded-pill bg-label-' . $rTone . '">' . $h($rLabel) . '</span></div><div class="fs-3 fw-semibold mt-1">' . (int) $c[$rKey] . '</div><div class="small text-body-secondary">of ' . (int) $rData['total'] . ' imports</div></div></div></div>';
		}
		$rOut .= '</div>';

		// Filters
		$rOut .= '<div class="card"><div class="card-body"><div class="d-flex flex-wrap gap-2 align-items-center mb-3">';
		$rOut .= '<div class="btn-group btn-group-sm" role="group" aria-label="Show">'
			. '<a class="btn ' . (!$rAll ? 'btn-primary' : 'btn-outline-secondary') . '" href="' . $h($rLink(['show' => 'review'])) . '">To check</a>'
			. '<a class="btn ' . ($rAll ? 'btn-primary' : 'btn-outline-secondary') . '" href="' . $h($rLink(['show' => 'all'])) . '">All imports</a></div>';
		if ($rBothKinds) {
			$rOut .= '<div class="btn-group btn-group-sm" role="group" aria-label="Kind">';
			foreach (['all' => 'Movies and episodes', 'movie' => 'Movies', 'episode' => 'Episodes'] as $rKey => $rLabel) {
				$rOut .= '<a class="btn ' . ($rKind === $rKey ? 'btn-primary' : 'btn-outline-secondary') . '" href="' . $h($rLink(['kind' => $rKey])) . '">' . $rLabel . '</a>';
			}
			$rOut .= '</div>';
		}
		$rOut .= '<div class="btn-group btn-group-sm" role="group" aria-label="Score under">';
		foreach (self::THRESHOLDS as $rT) {
			$rOut .= '<a class="btn ' . ($rThreshold === $rT ? 'btn-primary' : 'btn-outline-secondary') . '" href="' . $h($rLink(['under' => $rT])) . '">under ' . $rT . '%</a>';
		}
		$rOut .= '</div></div>';

		if ($rData['rows'] === []) {
			$rOut .= '<p class="text-body-secondary mb-0">' . ($rData['total'] === 0
				? 'No import has recorded its TMDb match yet: imports from this version on write it in each item\'s Notes.'
				: 'Nothing to check: every import matched by an id or with a score of ' . $rThreshold . '% or more.') . '</p>';
		} else {
			$rOut .= '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Title</th><th>Kind</th><th>Matched</th><th class="text-end">Score</th><th>TMDb</th><th>Added</th><th></th></tr></thead><tbody>';
			foreach ($rData['rows'] as $r) {
				[$rLabel, $rTone] = $rLabels[$r['by']];
				$rEdit = $r['kind'] === 'movie'
					? ($rEditMovie ? './movie?id=' . $r['id'] : '')
					: ($rEditEpisode ? './episode?id=' . $r['id'] . '&sid=' . $r['series_id'] : '');
				$rTmdb = $r['tmdb'] ? '<a href="https://www.themoviedb.org/' . ($r['kind'] === 'movie' ? 'movie' : 'tv') . '/' . (int) $r['tmdb'] . '" target="_blank" rel="noopener noreferrer">#' . (int) $r['tmdb'] . '</a>' : '<span class="text-body-secondary">–</span>';
				$rOut .= '<tr>'
					. '<td>' . $h($r['name']) . ($r['series'] !== '' ? '<div class="small text-body-secondary">' . $h($r['series']) . '</div>' : '') . '</td>'
					. '<td>' . ($r['kind'] === 'movie' ? 'Movie' : 'Episode') . '</td>'
					. '<td><span class="badge rounded-pill bg-label-' . $rTone . '">' . $h($rLabel) . '</span></td>'
					. '<td class="text-end" style="font-variant-numeric:tabular-nums">' . ($r['score'] !== null ? (int) $r['score'] . '%' : '–') . '</td>'
					. '<td>' . $rTmdb . '</td>'
					. '<td class="text-nowrap small text-body-secondary">' . ($r['added'] ? date('Y-m-d H:i', $r['added']) : '') . '</td>'
					. '<td class="text-end">' . ($rEdit !== '' ? '<a class="btn btn-sm btn-label-primary" href="' . $h($rEdit) . '">Check</a>' : '') . '</td>'
					. '</tr>';
			}
			$rOut .= '</tbody></table></div>';
			if ($rData['more']) {
				$rOut .= '<p class="small text-body-secondary mt-2 mb-0">The newest ' . MatchReview::SHOWN . ' are shown.</p>';
			}
		}
		$rOut .= '</div></div>';
		return $rOut;
	}
}
