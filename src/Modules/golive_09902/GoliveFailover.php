<?php

namespace XcVm\Module\Golive;

use XcVm\Core\Cluster\NodeRole;
use XcVm\Domain\Stream\StreamSource;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * The channel's other sources golive may switch to inside the process
 * (golive 0.5), in the order to try them, from what Source Health knows
 * (`source_health_scores`, Source Health 0.10.0+). golive reads, Source Health
 * decides: a source Source Health keeps out (dead, down, loop, a score under
 * its threshold) is never offered.
 *
 * Only a source in the same format plays on without a restart:
 *   1. same video codec, size and audio codec, best score first;
 *   2. same codecs, another size (players follow a size change);
 *   another codec (video or audio) is left to the panel's restart.
 * Scores within CLOSE points are taken as equal and keep the panel's order.
 * Without Source Health, without a row for the stream, or when the source
 * golive starts with has no known profile, there is no list: the panel moves
 * to the next source as before.
 */
final class GoliveFailover {
	use DatabaseAware;

	/** Scores this close are equal: the panel's order decides. */
	public const CLOSE = 10;
	/** How old a provider's answer about its connections may be to skip a full account. */
	public const ACCOUNT_FRESH = 1800;

	/** "source N": where the URL sits in the channel's list (the panel's numbering), for the status file. */
	public static function labelFor(int $rStreamId, string $rUrl): string {
		try {
			$rSources = json_decode((string) (StreamSource::sourceRow($rStreamId)['stream_source'] ?? ''), true);
		} catch (\Throwable) {
			return '';
		}
		$rPos = is_array($rSources) ? array_search(trim($rUrl), array_map(static fn ($s): string => trim((string) $s), $rSources), true) : false;
		return $rPos === false ? '' : 'source ' . ($rPos + 1);
	}

	/**
	 * The failover config for the engine, or null when there is nothing to switch to.
	 *
	 * @return array{sources: list<array{url:string,label:string}>, label: string}|null
	 */
	public static function forStream(int $rStreamId, string $rUrl, int $rNow): ?array {
		// Source Health's scores are in MAIN's database, which a load balancer may not reach
		if (!NodeRole::mainBuild() || !class_exists('XcVm\\Module\\SourceHealth\\SourceProber')) {
			return null;
		}
		try {
			$db = self::db();
			$db->query('SELECT `stream_source` FROM `streams` WHERE `id` = ?;', $rStreamId);
			$rSources = json_decode((string) ($db->get_row()['stream_source'] ?? ''), true);
			if (!is_array($rSources) || count($rSources) < 2) {
				return null;
			}
			$rScores = [];
			foreach ($db->fetchAll('SELECT `source_hash`, `position`, `score`, `excluded`, `video_codec`, `width`, `height`, `audio_codec` FROM `source_health_scores` WHERE `stream_id` = ?', $rStreamId) ?: [] as $rRow) {
				$rScores[(string) $rRow['source_hash']] = $rRow;
			}
			if ($rScores === []) {
				return null;
			}
			$rAccounts = [];
			foreach ($db->fetchAll('SELECT `account_hash`, `checked_at`, `api`, `max_conn`, `active_cons` FROM `source_health_accounts`') ?: [] as $rRow) {
				$rAccounts[(string) $rRow['account_hash']] = $rRow;
			}
		} catch (\Throwable) {
			return null;
		}
		return self::plan($rUrl, array_values(array_map('strval', $rSources)), $rScores, $rAccounts, $rNow);
	}

	/**
	 * PURE: the ordered list and the starting source's label.
	 *
	 * @param list<string>                        $rSources  the stream's sources, in the panel's order
	 * @param array<string, array<string, mixed>> $rScores   source_health_scores by source_hash
	 * @param array<string, array<string, mixed>> $rAccounts source_health_accounts by account_hash
	 * @return array{sources: list<array{url:string,label:string}>, label: string}|null
	 */
	public static function plan(string $rUrl, array $rSources, array $rScores, array $rAccounts, int $rNow): ?array {
		$rCurrentKey = self::key($rUrl);
		$rCurrent = $rScores[$rCurrentKey] ?? null;
		if ($rCurrent === null || (string) $rCurrent['video_codec'] === '') {
			return null; // no known profile: golive cannot tell which sources play on
		}
		$rCurrentPos = array_search($rCurrentKey, array_map([self::class, 'key'], $rSources), true);
		$rList = [];
		foreach ($rSources as $rPos => $rSource) {
			$rKey = self::key($rSource);
			$rRow = $rScores[$rKey] ?? null;
			$rUpstream = self::upstream($rSource);
			if ($rKey === $rCurrentKey || $rRow === null || $rUpstream === null || (int) $rRow['excluded'] === 1) {
				continue;
			}
			$rTier = self::tier($rCurrent, $rRow);
			if ($rTier === null || self::accountFull($rSource, $rUrl, $rAccounts, $rNow)) {
				continue;
			}
			$rList[] = ['url' => $rUpstream, 'label' => 'source ' . ($rPos + 1), 'tier' => $rTier, 'score' => $rRow['score'] === null ? null : (int) $rRow['score'], 'pos' => (int) $rPos];
		}
		if ($rList === []) {
			return null;
		}
		usort($rList, [self::class, 'order']);
		return [
			'sources' => array_map(static fn (array $c): array => ['url' => $c['url'], 'label' => $c['label']], $rList),
			'label' => 'source ' . ($rCurrentPos === false ? '?' : $rCurrentPos + 1),
		];
	}

	/** 1: the same format; 2: the same codecs in another size; null: another codec. */
	public static function tier(array $rA, array $rB): ?int {
		if ((string) $rB['video_codec'] === '' || strcasecmp((string) $rA['video_codec'], (string) $rB['video_codec']) !== 0 || strcasecmp((string) $rA['audio_codec'], (string) $rB['audio_codec']) !== 0) {
			return null;
		}
		return ((int) $rA['width'] === (int) $rB['width'] && (int) $rA['height'] === (int) $rB['height']) ? 1 : 2;
	}

	/** Tier first; then the better score, scores within CLOSE and unscored sources keeping the panel's order. */
	private static function order(array $a, array $b): int {
		if ($a['tier'] !== $b['tier']) {
			return $a['tier'] <=> $b['tier'];
		}
		if ($a['score'] !== null && $b['score'] !== null && abs($a['score'] - $b['score']) >= self::CLOSE) {
			return $b['score'] <=> $a['score'];
		}
		if (($a['score'] === null) !== ($b['score'] === null)) {
			return $a['score'] === null ? 1 : -1; // a known score before an unknown one
		}
		return $a['pos'] <=> $b['pos'];
	}

	/**
	 * An account the provider said is full, lately: a switch to it would be
	 * refused or cut someone. golive closes the lost source before it opens the
	 * next, so on the lost source's own account one connection is its own.
	 */
	private static function accountFull(string $rSource, string $rCurrent, array $rAccounts, int $rNow): bool {
		if (!class_exists('XcVm\\Module\\SourceHealth\\SourceProber')) {
			return false;
		}
		$rAccountKey = \XcVm\Module\SourceHealth\SourceProber::accountKey($rSource);
		$rAcct = $rAccountKey === null ? null : ($rAccounts[md5($rAccountKey)] ?? null);
		if ($rAcct === null || !(int) $rAcct['api'] || (int) ($rAcct['max_conn'] ?? 0) <= 0 || $rNow - (int) $rAcct['checked_at'] > self::ACCOUNT_FRESH) {
			return false;
		}
		$rOwn = $rAccountKey === \XcVm\Module\SourceHealth\SourceProber::accountKey($rCurrent) ? 1 : 0;
		return (int) ($rAcct['active_cons'] ?? 0) - $rOwn >= (int) $rAcct['max_conn'];
	}

	/** The source's key in Source Health's tables (SourceProber::key). */
	public static function key(string $rSource): string {
		if (class_exists('XcVm\\Module\\SourceHealth\\SourceProber')) {
			return \XcVm\Module\SourceHealth\SourceProber::key($rSource);
		}
		return md5(GoliveDriver::upstream($rSource) ?? trim($rSource));
	}

	/** What golive connects to: golive(s):// as http(s), plain http(s) as it is; anything else is not for golive. */
	private static function upstream(string $rSource): ?string {
		$rUp = GoliveDriver::upstream($rSource);
		if ($rUp !== null) {
			return $rUp;
		}
		$rSource = trim($rSource);
		return preg_match('~^https?://[^\s]+$~i', $rSource) && parse_url($rSource, PHP_URL_HOST) ? $rSource : null;
	}
}
