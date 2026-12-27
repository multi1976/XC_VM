<?php

namespace XcVm\Module\SourceHealth;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Http\RequestManager;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Core\Util\LayoutRenderer;
use XcVm\Public\Controllers\Admin\Ajax\BaseAjaxController;
use XcVm\Streaming\Codec\FfmpegPaths;

/**
 * The Source Health full page (`source_health?id=N`) and
 * `api?action=source_health_probe`, which turns active probes of one
 * stream's sources on or off (the switch on the report).
 */
class SourceHealthController extends BaseAjaxController {
	/** `source_health?id=N` — the report on a full page (the Edit Stream tab sits in a narrow modal). */
	public function page(): void {
		if (!Authorization::check('adv', 'edit_stream')) {
			AdminHelpers::goHome();
			exit;
		}
		$rStream = SourceHealthRepository::stream((int) RequestManager::get('id', 0));
		$GLOBALS['_TITLE'] = 'Source Health';
		LayoutRenderer::renderHeader('admin');
		$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
		echo '<div class="card"><div class="card-header"><h5 class="card-title mb-0">Source Health'
			. ($rStream !== null ? ' — ' . $h($rStream['stream_display_name']) . ' <small class="text-muted">#' . (int) $rStream['id'] . '</small>' : '') . '</h5></div><div class="card-body">'
			. ($rStream !== null ? SourceHealthTab::render($rStream, 'edit', true) : '<p class="text-muted mb-0">No such live stream.</p>')
			. '</div></div>' . self::scrollButtons();
		LayoutRenderer::renderFooter('admin');
		echo '</body></html>';
	}

	/** `api?action=source_health_tab` — the report for the Edit Stream tab, asked for when the tab is opened. */
	public function tab(): never {
		$this->requireXhr();
		$this->gateAny([['adv', 'edit_stream']]);
		if (session_status() === PHP_SESSION_ACTIVE) {
			session_write_close(); // a slow report must not hold up the admin's other requests
		}
		// An encoder's line can hold bytes that are not UTF-8: they must not cost the whole report.
		$this->json(['result' => true, 'html' => SourceHealthTab::render(SourceHealthRepository::stream((int) RequestManager::get('id', 0)), 'edit')], JSON_INVALID_UTF8_SUBSTITUTE);
	}

	/** `source_audit` — every source of every live stream, by state (Content → Streams → Source Audit). */
	public function audit(): void {
		if (!Authorization::check('adv', 'streams')) {
			AdminHelpers::goHome();
			exit;
		}
		$GLOBALS['_TITLE'] = 'Source Audit';
		LayoutRenderer::renderHeader('admin');
		try {
			$rBody = SourceAuditPage::render(['status' => RequestManager::get('status', 'problems'), 'host' => RequestManager::get('host', ''), 'q' => RequestManager::get('q', ''), 'view' => RequestManager::get('view', ''), 'level' => RequestManager::get('level', ''), 'verdict' => RequestManager::get('verdict', '')], time());
		} catch (\Throwable $e) {
			error_log('source-health audit: ' . $e->getMessage());
			$rBody = '<p class="text-danger mb-0">The audit could not be shown: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES) . '</p>';
		}
		echo '<div class="card"><div class="card-header"><h5 class="card-title mb-0">Source Audit</h5></div><div class="card-body">' . $rBody . '</div></div>';
		echo self::scrollButtons();
		LayoutRenderer::renderFooter('admin');
		echo '</body></html>';
	}

	/** `api?action=source_audit_recheck` — one source now (hash + stream_id), or put many at the front of the queue (hashes). */
	public function recheck(): never {
		$this->requireXhr();
		$this->gateAny([['adv', 'streams']]);
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			$this->fail();
		}
		$rHashes = json_decode((string) RequestManager::get('hashes', ''), true);
		if (is_array($rHashes)) {
			$this->ok(['queued' => SourceHealthRepository::requeueAudit($rHashes)]);
		}
		$rHash = (string) RequestManager::get('hash', '');
		if (preg_match('/^[0-9a-f]{32}$/', $rHash) !== 1) {
			$this->fail();
		}
		$rResult = SourceAudit::recheckNow((int) RequestManager::get('stream_id', 0), $rHash);
		$rResult['ok'] ? $this->ok(['message' => $rResult['message']]) : $this->fail(['message' => $rResult['message']]);
	}

	/** `api?action=source_audit_providers` — add accounts found in sources to Stream Providers (through the core's own provider service). */
	public function providers(): never {
		$this->requireXhr();
		$this->gateAny([['adv', 'streams']]);
		$rHashes = json_decode((string) RequestManager::get('hashes', ''), true);
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_array($rHashes)) {
			$this->fail();
		}
		$rHashes = array_values(array_filter($rHashes, static fn ($h): bool => is_string($h) && preg_match('/^[0-9a-f]{32}$/', $h) === 1));
		$this->ok(ProviderImport::add($rHashes, (bool) RequestManager::get('enabled', 1)));
	}

	/**
	 * `api?action=source_audit_action` — delete or move to the end of their
	 * stream sources that are off. op=preview says what would happen, op=apply
	 * does it; both are worked out again from the streams as stored now.
	 */
	public function action(): never {
		$this->requireXhr();
		$this->gateAny([['adv', 'edit_stream']]);
		$rAction = (string) RequestManager::get('do', '');
		$rItems = json_decode((string) RequestManager::get('items', '[]'), true);
		$rHost = strtolower(trim((string) RequestManager::get('host', '')));
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !in_array($rAction, SourceActions::ACTIONS, true) || !is_array($rItems)) {
			$this->fail();
		}
		$rItems = array_values(array_filter(array_map(
			static fn ($i): ?array => is_array($i) && isset($i[0], $i[1]) && preg_match('/^[0-9a-f]{32}$/', (string) $i[1]) === 1 ? [(int) $i[0], (string) $i[1]] : null,
			$rItems
		)));
		if ($rItems === [] && $rHost === '') {
			$this->fail(['message' => 'Nothing selected.']);
		}
		$rMask = static fn (array $r): array => ['name' => $r['name'], 'source' => $r['source'] !== '' ? SourceHealthTab::mask($r['source']) : '', 'why' => $r['why']];
		if ((string) RequestManager::get('op', 'preview') === 'apply') {
			$rResult = SourceActions::apply($rAction, $rItems, $rHost, (int) ($GLOBALS['rUserInfo']['id'] ?? 0), time());
			$rResult['refused'] = array_map($rMask, $rResult['refused']);
			$this->ok($rResult);
		}
		$rState = SourceHealthRepository::auditState();
		[$rStreams, $rWanted] = SourceActions::select($rAction, $rItems, $rHost, $rState);
		$rPlan = SourceActions::plan($rAction, $rStreams, $rWanted, $rState, SourceHealthRepository::onAirSources(), time());
		$this->ok([
			'changes' => array_map(static fn (array $c): array => ['name' => $c['name'], 'sources' => array_map(static fn (array $m): string => '#' . ($m['position'] + 1) . ' ' . SourceHealthTab::mask($m['source']), $c['moved'])], $rPlan['changes']),
			'refused' => array_map($rMask, $rPlan['refused']),
		]);
	}

	/** `api?action=source_audit_add` — add provider channels picked in Find sources; the URLs are written from the providers here. */
	public function add(): never {
		$this->requireXhr();
		$this->gateAny([['adv', 'edit_stream']]);
		$rItems = json_decode((string) RequestManager::get('items', '[]'), true);
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_array($rItems)) {
			$this->fail();
		}
		$rItems = array_slice(array_values(array_filter(array_map(
			static fn ($i): ?array => is_array($i) && count($i) === 3 && (int) $i[0] > 0 && (int) $i[1] > 0 && (int) $i[2] > 0 ? [(int) $i[0], (int) $i[1], (int) $i[2]] : null,
			$rItems
		))), 0, 3000);
		if ($rItems === []) {
			$this->fail(['message' => 'Nothing selected.']);
		}
		$rResult = SourceActions::add($rItems, (int) ($GLOBALS['rUserInfo']['id'] ?? 0), time());
		$rResult['refused'] = array_map(static fn (array $r): array => ['name' => $r['name'], 'source' => $r['source'] !== '' ? SourceHealthTab::mask($r['source']) : '', 'why' => $r['why']], $rResult['refused']);
		$this->ok($rResult);
	}

	/** `api?action=source_audit_autorank` — let auto-rank apply its safe changes, or stop it. */
	public function autorank(): never {
		$this->requireXhr();
		$this->gateAny([['adv', 'edit_stream']]);
		$rOn = (string) RequestManager::get('apply', '');
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !in_array($rOn, ['0', '1'], true)) {
			$this->fail();
		}
		AutoRank::setApplying($rOn === '1');
		$this->ok(['apply' => AutoRank::applying()]);
	}

	/** `api?action=source_audit_alias` — point a deleted stream's ID at another stream (op=add), or stop (op=remove). */
	public function alias(): never {
		$this->requireXhr();
		$this->gateAny([['adv', 'edit_stream']]);
		$rOp = (string) RequestManager::get('op', '');
		$rOld = (int) RequestManager::get('old', 0);
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !in_array($rOp, ['add', 'remove'], true) || $rOld <= 0) {
			$this->fail();
		}
		$r = $rOp === 'add'
			? StreamAliases::add($rOld, (int) RequestManager::get('new', 0), (int) ($GLOBALS['rUserInfo']['id'] ?? 0) ?: null, time())
			: StreamAliases::remove($rOld);
		$r['ok'] ? $this->ok($r) : $this->fail(['message' => $r['error']]);
	}

	/**
	 * `api?action=source_audit_snapshot` — one picture: of a source of a stream
	 * (stream + hash), of a provider channel offered by Find sources (stream +
	 * item [stream, provider, channel]), or of the stream itself (stream + live=1).
	 * The URL is built here, never taken from the request.
	 */
	public function snapshot(): never {
		$this->requireXhr();
		$this->gateAny([['adv', 'streams']]);
		$rStreamID = (int) RequestManager::get('stream', 0);
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $rStreamID <= 0) {
			$this->fail();
		}
		$rNow = time();
		$rFfmpeg = (string) FfmpegPaths::cpu();
		if ((string) RequestManager::get('live', '') === '1') {
			$r = SourceSnapshot::live($rStreamID, $rFfmpeg, $rNow);
		} else {
			$rItem = json_decode((string) RequestManager::get('item', ''), true);
			$rHash = (string) RequestManager::get('hash', '');
			$rUrl = is_array($rItem) && count($rItem) === 3 && (int) $rItem[0] === $rStreamID
				? SourceSnapshot::channelOf((int) $rItem[1], (int) $rItem[2])
				: (preg_match('/^[0-9a-f]{32}$/', $rHash) === 1 ? SourceSnapshot::sourceOf($rStreamID, $rHash) : null);
			if ($rUrl === null) {
				$this->fail(['message' => 'No such source.']);
			}
			$r = SourceSnapshot::take($rUrl, $rStreamID, $rFfmpeg, $rNow);
		}
		$this->ok(['ok' => $r['ok'], 'why' => $r['why'], 'at' => $r['at'] > 0 ? date('H:i:s', $r['at']) : '',
			'src' => $r['ok'] ? './source_health_snap?key=' . $r['key'] . '&t=' . $r['at'] : '']);
	}

	/** `source_health_snap?key=` — a picture taken in the last day, to users who may see streams. */
	public function snapshotImage(): never {
		if (!Authorization::check('adv', 'streams')) {
			http_response_code(403);
			exit;
		}
		$rFile = SourceSnapshot::file((string) RequestManager::get('key', ''), time());
		if ($rFile === null) {
			http_response_code(404);
			exit;
		}
		header('Content-Type: image/jpeg');
		header('Cache-Control: private, max-age=86400');
		header('X-Content-Type-Options: nosniff');
		readfile($rFile);
		exit;
	}

	/** `api?action=source_audit_scores` — the two thresholds golive's exclusions follow. */
	public function scores(): never {
		$this->requireXhr();
		$this->gateAny([['adv', 'edit_stream']]);
		$rBelow = (int) RequestManager::get('below', -1);
		$rAbove = (int) RequestManager::get('above', -1);
		$rWhy = SourceScores::refuseThresholds($rBelow, $rAbove);
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $rWhy !== null) {
			$this->fail(['message' => $rWhy ?? 'POST only']);
		}
		SourceScores::setThresholds($rBelow, $rAbove);
		$this->ok(SourceScores::thresholds());
	}

	/** `api?action=source_audit_undo` — put a batch of changes back. */
	public function undo(): never {
		$this->requireXhr();
		$this->gateAny([['adv', 'edit_stream']]);
		$rBatch = (string) RequestManager::get('batch', '');
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || preg_match('/^[0-9a-f]{16}$/', $rBatch) !== 1) {
			$this->fail();
		}
		$this->ok(SourceActions::undo($rBatch, time()));
	}

	/** Two floating buttons to the top and the bottom of a long page; hidden while the page is short. */
	private static function scrollButtons(): string {
		return '<div id="sh-scroll" style="position:fixed;right:18px;bottom:18px;z-index:1050;display:none;flex-direction:column;gap:6px">'
			. '<button type="button" class="btn btn-sm btn-primary shadow" title="To the top" aria-label="To the top" onclick="window.scrollTo({top:0,behavior:\'smooth\'})">&#9650;</button>'
			. '<button type="button" class="btn btn-sm btn-primary shadow" title="To the bottom" aria-label="To the bottom" onclick="window.scrollTo({top:document.documentElement.scrollHeight,behavior:\'smooth\'})">&#9660;</button>'
			. '</div><script>(function(){var b=document.getElementById("sh-scroll");function f(){b.style.display=document.documentElement.scrollHeight>window.innerHeight*1.5?"flex":"none";}'
			. 'window.addEventListener("resize",f);window.addEventListener("load",f);setTimeout(f,300);})();</script>';
	}

	public function probe(): never {
		$this->requireXhr();
		$this->gateAny([['adv', 'edit_stream']]);
		$rStreamID = (int) RequestManager::get('stream_id', 0);
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $rStreamID <= 0) {
			$this->fail();
		}
		SourceHealthRepository::setProbe($rStreamID, (bool) RequestManager::get('enabled'), (int) ($GLOBALS['rUserInfo']['id'] ?? 0) ?: null);
		$this->ok(['enabled' => SourceHealthRepository::probeEnabled($rStreamID)]);
	}
}
