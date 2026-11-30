<?php

namespace XcVm\Module\QuickPanel;

use XcVm\Domain\Line\LineService;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * What the Quick Panel reads and does, kept apart from HTTP so it can be
 * tested on a database. Every write goes through the core's own line services
 * (LineService::process for a new line, LineService::massEdit for an expiry),
 * so the panel's rules, signals and pairing apply as they do on the full forms.
 *
 * Phase 1 is the admin's: lines here are every subscriber line (not MAG or
 * Enigma2 boxes).
 */
final class QuickPanelService {
	use DatabaseAware;

	/** Months the expiry can be moved by from the phone. */
	public const EXTEND_MONTHS = [1, 3, 6, 12];

	/** active | expired | disabled (by its owner) | banned (by the admin). */
	public static function status(array $rLine, int $rNow): string {
		if ((int) ($rLine['admin_enabled'] ?? 1) === 0) {
			return 'banned';
		}
		if ((int) ($rLine['enabled'] ?? 1) === 0) {
			return 'disabled';
		}
		$rExp = $rLine['exp_date'] ?? null;
		if ($rExp !== null && $rExp !== '' && (int) $rExp <= $rNow) {
			return 'expired';
		}
		return 'active';
	}

	/**
	 * Lines matching a username, a note or a contact; an exact username first,
	 * then the ones used most recently.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function search(string $rQuery, int $rNow, int $rLimit = 25): array {
		$rQuery = trim($rQuery);
		if ($rQuery === '') {
			return [];
		}
		$rLike = '%' . addcslashes($rQuery, '%_\\') . '%';
		$db = self::db();
		$db->query(
			'SELECT l.`id`, l.`username`, l.`exp_date`, l.`enabled`, l.`admin_enabled`, l.`max_connections`, l.`is_trial`, l.`admin_notes`, l.`contact`,'
			. ' (SELECT COUNT(*) FROM `lines_live` ll WHERE ll.`user_id` = l.`id` AND ll.`hls_end` = 0) AS `connections`'
			. ' FROM `lines` l WHERE l.`is_mag` = 0 AND l.`is_e2` = 0'
			. ' AND (l.`username` LIKE ? OR l.`admin_notes` LIKE ? OR l.`reseller_notes` LIKE ? OR l.`contact` LIKE ?)'
			. ' ORDER BY (l.`username` = ?) DESC, l.`last_activity` DESC, l.`id` DESC LIMIT ' . max(1, min(100, $rLimit)),
			$rLike, $rLike, $rLike, $rLike, $rQuery
		);
		$rOut = [];
		foreach ($db->get_raw_rows() as $rRow) {
			$rOut[] = self::summary($rRow, $rNow);
		}
		return $rOut;
	}

	/**
	 * One line with what the card shows: status, expiry, package, and the
	 * connections open now (channel, IP, country, player).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function line(int $rID, int $rNow): ?array {
		$db = self::db();
		$db->query(
			'SELECT l.*, p.`package_name`,'
			. ' (SELECT COUNT(*) FROM `lines_live` ll WHERE ll.`user_id` = l.`id` AND ll.`hls_end` = 0) AS `connections`'
			. ' FROM `lines` l LEFT JOIN `users_packages` p ON p.`id` = l.`package_id`'
			. ' WHERE l.`id` = ? AND l.`is_mag` = 0 AND l.`is_e2` = 0',
			$rID
		);
		$rRow = $db->get_raw_row();
		if (!is_array($rRow) || $rRow === []) {
			return null;
		}
		$rLine = self::summary($rRow, $rNow) + [
			'password' => (string) $rRow['password'],
			'package' => $rRow['package_name'] !== null ? (string) $rRow['package_name'] : null,
			'created_at' => $rRow['created_at'] !== null ? (int) $rRow['created_at'] : null,
			'last_activity' => $rRow['last_activity'] !== null ? (int) $rRow['last_activity'] : null,
		];
		$db->query(
			'SELECT ll.`activity_id`, ll.`stream_id`, ll.`user_ip`, ll.`geoip_country_code`, ll.`user_agent`, ll.`date_start`, ll.`server_id`, s.`stream_display_name`'
			. ' FROM `lines_live` ll LEFT JOIN `streams` s ON s.`id` = ll.`stream_id`'
			. ' WHERE ll.`user_id` = ? AND ll.`hls_end` = 0 ORDER BY ll.`date_start` DESC LIMIT 20',
			$rID
		);
		$rLine['live'] = array_map(static fn (array $c): array => [
			'channel' => (string) ($c['stream_display_name'] ?? ('#' . (int) $c['stream_id'])),
			'ip' => (string) ($c['user_ip'] ?? ''),
			'country' => (string) ($c['geoip_country_code'] ?? ''),
			'player' => (string) ($c['user_agent'] ?? ''),
			'since' => $c['date_start'] !== null ? (int) $c['date_start'] : null,
		], $db->get_raw_rows());
		return $rLine;
	}

	/**
	 * Line packages the admin can create from: official, for lines.
	 *
	 * @return list<array{id:int,name:string,duration:int,duration_in:string,max_connections:int}>
	 */
	public static function packages(): array {
		$db = self::db();
		$db->query('SELECT `id`, `package_name`, `official_duration`, `official_duration_in`, `max_connections` FROM `users_packages` WHERE `is_line` = 1 AND `is_official` = 1 ORDER BY `package_name`;');
		return array_map(static fn (array $p): array => [
			'id' => (int) $p['id'],
			'name' => (string) $p['package_name'],
			'duration' => (int) $p['official_duration'],
			'duration_in' => (string) $p['official_duration_in'],
			'max_connections' => (int) $p['max_connections'],
		], $db->get_raw_rows());
	}

	/**
	 * The fields LineService::process needs for a new line made from a package:
	 * its bouquets, outputs, connections, duration and flags, as the full form
	 * would send them. Username and password empty: the core generates them.
	 *
	 * @return array<string, mixed>|null null for no such line package
	 */
	public static function lineDataFromPackage(int $rPackageID, string $rUsername, string $rPassword, string $rNotes, string $rContact, int $rNow): ?array {
		$db = self::db();
		$db->query('SELECT * FROM `users_packages` WHERE `id` = ? AND `is_line` = 1 AND `is_official` = 1;', $rPackageID);
		$rPackage = $db->get_raw_row();
		if (!is_array($rPackage) || $rPackage === []) {
			return null;
		}
		$rBouquets = json_decode((string) ($rPackage['bouquets'] ?? '[]'), true);
		$rOutputs = json_decode((string) ($rPackage['output_formats'] ?? '[]'), true);
		$rUnit = in_array($rPackage['official_duration_in'], ['hours', 'days', 'months', 'years'], true) ? $rPackage['official_duration_in'] : 'months';
		$rData = [
			'username' => $rUsername,
			'password' => $rPassword,
			'max_connections' => (int) $rPackage['max_connections'],
			'bouquets_selected' => json_encode(array_values(array_map('intval', is_array($rBouquets) ? $rBouquets : []))),
			'access_output' => array_values(array_map('intval', is_array($rOutputs) ? $rOutputs : [])),
			'exp_date' => date('Y-m-d H:i:s', strtotime('+' . max(1, (int) $rPackage['official_duration']) . ' ' . $rUnit, $rNow)),
			'package_id' => (int) $rPackage['id'],
			'force_server_id' => (int) ($rPackage['force_server_id'] ?? 0),
			'forced_country' => (string) ($rPackage['forced_country'] ?? ''),
			'admin_notes' => $rNotes,
			'contact' => $rContact,
			'isp_clear' => '',
		];
		// LineService::process reads these flags by presence, as checkboxes post them.
		foreach (['is_restreamer', 'is_isplock'] as $rFlag) {
			if ((int) ($rPackage[$rFlag] ?? 0) === 1) {
				$rData[$rFlag] = 1;
			}
		}
		return $rData;
	}

	/**
	 * The new expiry when a line is extended: from its expiry, or from now if
	 * it already ran out. Null for a line without an expiry or a refused span.
	 */
	public static function extendedExpiry(?int $rExpiry, int $rMonths, int $rNow): ?int {
		if ($rExpiry === null || !in_array($rMonths, self::EXTEND_MONTHS, true)) {
			return null;
		}
		$rFrom = max($rExpiry, $rNow);
		return (int) strtotime('+' . $rMonths . ' months', $rFrom);
	}

	/**
	 * Extend through LineService::massEdit, as Mass Edit Lines does (pairs and
	 * line signals included).
	 *
	 * @return array{ok:bool,exp_date?:int,message?:string}
	 */
	public static function extend(int $rID, int $rMonths, int $rNow): array {
		$db = self::db();
		$db->query('SELECT `exp_date` FROM `lines` WHERE `id` = ? AND `is_mag` = 0 AND `is_e2` = 0;', $rID);
		$rRow = $db->get_raw_row();
		if (!is_array($rRow) || $rRow === []) {
			return ['ok' => false, 'message' => 'No such line.'];
		}
		if ($rRow['exp_date'] === null) {
			return ['ok' => false, 'message' => 'This line never expires.'];
		}
		$rNew = self::extendedExpiry((int) $rRow['exp_date'], $rMonths, $rNow);
		if ($rNew === null) {
			return ['ok' => false, 'message' => 'Choose 1, 3, 6 or 12 months.'];
		}
		LineService::massEdit(['users_selected' => json_encode([$rID]), 'c_exp_date' => 1, 'exp_date' => date('Y-m-d H:i:s', $rNew)]);
		return ['ok' => true, 'exp_date' => $rNew];
	}

	/**
	 * Live streams down on a server (no producer, status not stopped), the
	 * selection the core's "Restart Down Streams" tool uses.
	 *
	 * @return list<array{stream_id:int,server_id:int,name:string,server:string}>
	 */
	public static function downStreams(): array {
		$db = self::db();
		$db->query(
			'SELECT ss.`stream_id`, ss.`server_id`, s.`stream_display_name`, srv.`server_name`'
			. ' FROM `streams_servers` ss INNER JOIN `streams` s ON s.`id` = ss.`stream_id`'
			. ' LEFT JOIN `servers` srv ON srv.`id` = ss.`server_id`'
			. ' WHERE s.`type` = 1 AND (ss.`pid` IS NULL OR ss.`pid` <= 0) AND ss.`stream_status` <> 0'
			. ' ORDER BY s.`stream_display_name` LIMIT 200;'
		);
		return array_map(static fn (array $r): array => [
			'stream_id' => (int) $r['stream_id'],
			'server_id' => (int) $r['server_id'],
			'name' => (string) ($r['stream_display_name'] ?? ''),
			'server' => (string) ($r['server_name'] ?? ''),
		], $db->get_raw_rows());
	}

	/** @param array<string, mixed> $rRow */
	private static function summary(array $rRow, int $rNow): array {
		$rExp = $rRow['exp_date'] !== null && $rRow['exp_date'] !== '' ? (int) $rRow['exp_date'] : null;
		$rNote = trim((string) ($rRow['admin_notes'] ?? ''));
		return [
			'id' => (int) $rRow['id'],
			'username' => (string) $rRow['username'],
			'status' => self::status($rRow, $rNow),
			'exp_date' => $rExp,
			'days_left' => $rExp === null ? null : (int) floor(($rExp - $rNow) / 86400),
			'max_connections' => (int) $rRow['max_connections'],
			'connections' => (int) ($rRow['connections'] ?? 0),
			'trial' => (int) ($rRow['is_trial'] ?? 0) === 1,
			'note' => mb_substr($rNote, 0, 80),
			'contact' => (string) ($rRow['contact'] ?? ''),
		];
	}
}
