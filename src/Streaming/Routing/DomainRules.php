<?php

namespace XcVm\Streaming\Routing;

use XcVm\Core\Config\SettingsManager;

/**
 * Domain rules: which domain a viewer is sent to, by the viewer's country
 * or the channel's category (setting `domain_rules`). The load balancer is
 * still the panel's choice (StreamRedirector); a rule only picks the name the
 * redirect uses for it: the hostname in that server's Domain Name list that
 * belongs to the rule's domain (`lb-de.de-domain.com` for `de-domain.com`).
 *
 *   1. the viewer's country has a rule: that domain, for every category;
 *   2. else the first of the channel's categories with a rule;
 *   3. else no rule: the server's own address, as without rules.
 *
 * A server with no hostname in the rule's domain keeps its own address, so a
 * rule never sends a viewer to a name that does not reach the server.
 */
final class DomainRules {
	/** @var array{0: string, 1: array{country: array<string, string>, category: array<int, string>}}|null */
	private static ?array $rMemo = null;

	/** @return array{country: array<string, string>, category: array<int, string>} */
	public static function rules(): array {
		$rRaw = SettingsManager::getString('domain_rules');
		if (self::$rMemo === null || self::$rMemo[0] !== $rRaw) {
			self::$rMemo = [$rRaw, self::parse($rRaw)];
		}
		return self::$rMemo[1];
	}

	/**
	 * The stored JSON, keeping only well-formed entries.
	 *
	 * @return array{country: array<string, string>, category: array<int, string>}
	 */
	public static function parse(?string $rJSON): array {
		$rData = json_decode((string) $rJSON, true);
		$rRules = ['country' => [], 'category' => []];
		if (!is_array($rData)) {
			return $rRules;
		}
		foreach ((array) ($rData['country'] ?? []) as $rCountry => $rDomain) {
			$rCountry = strtoupper(trim((string) $rCountry));
			$rDomain = self::normalizeDomain((string) $rDomain);
			if (preg_match('/^[A-Z]{2}$/', $rCountry) === 1 && $rDomain !== null) {
				$rRules['country'][$rCountry] = $rDomain;
			}
		}
		foreach ((array) ($rData['category'] ?? []) as $rCategory => $rDomain) {
			$rDomain = self::normalizeDomain((string) $rDomain);
			if ((int) $rCategory > 0 && $rDomain !== null) {
				$rRules['category'][(int) $rCategory] = $rDomain;
			}
		}
		return $rRules;
	}

	/**
	 * The domain the rules give a viewer from $rCountry watching a stream in
	 * $rCategories (the stream's `category_id`: a JSON list, a list or an id),
	 * and which rule gave it; null when no rule applies.
	 *
	 * @return array{domain: string, by: string}|null
	 */
	public static function domainFor(?string $rCountry, mixed $rCategories, ?array $rRules = null): ?array {
		$rRules ??= self::rules();
		$rCountry = strtoupper(trim((string) $rCountry));
		if ($rCountry !== '' && isset($rRules['country'][$rCountry])) {
			return ['domain' => $rRules['country'][$rCountry], 'by' => 'country:' . $rCountry];
		}
		foreach (self::categories($rCategories) as $rCategory) {
			if (isset($rRules['category'][$rCategory])) {
				return ['domain' => $rRules['category'][$rCategory], 'by' => 'category:' . $rCategory];
			}
		}
		return null;
	}

	/**
	 * The hostname on this server for $rDomain: the first entry of its Domain
	 * Name list that is the domain or ends in `.domain`. Null when it has none.
	 *
	 * @param array<string, mixed> $rServer a $rServers row (domains.urls, or domain_name)
	 */
	public static function hostOn(array $rServer, string $rDomain): ?string {
		$rHosts = $rServer['domains']['urls'] ?? array_filter(array_map('trim', explode(',', (string) ($rServer['domain_name'] ?? ''))));
		foreach ((array) $rHosts as $rHost) {
			$rHost = strtolower(trim(str_replace(['http://', 'https://', '/'], '', (string) $rHost)));
			if ($rHost === $rDomain || substr($rHost, -strlen($rDomain) - 1) === '.' . $rDomain) {
				return $rHost;
			}
		}
		return null;
	}

	/**
	 * The hostname the redirect to this server uses for this viewer and
	 * stream, or null to keep the server's own address. A `wildcard.` host
	 * takes the line's id, as the server's own wildcard domains do.
	 *
	 * @param array<string, mixed> $rServer
	 */
	public static function host(array $rServer, ?string $rCountry, mixed $rCategories, ?int $rUserID = null, ?array $rRules = null): ?string {
		$rRules ??= self::rules();
		if ($rRules['country'] === [] && $rRules['category'] === []) {
			return null;
		}
		$rRule = self::domainFor($rCountry, $rCategories, $rRules);
		$rHost = $rRule === null ? null : self::hostOn($rServer, $rRule['domain']);
		if ($rHost !== null && $rUserID && strpos($rHost, 'wildcard.') === 0) {
			$rHost = $rUserID . '.' . substr($rHost, strlen('wildcard.'));
		}
		return $rHost;
	}

	/** @return list<int> */
	public static function categories(mixed $rCategories): array {
		if (is_string($rCategories)) {
			$rDecoded = json_decode($rCategories, true);
			$rCategories = is_array($rDecoded) ? $rDecoded : (is_numeric($rCategories) ? [(int) $rCategories] : []);
		} elseif (is_int($rCategories)) {
			$rCategories = [$rCategories];
		}
		return array_values(array_filter(array_map('intval', is_array($rCategories) ? $rCategories : []), static fn (int $i): bool => $i > 0));
	}

	/** A domain as `example.com` (lower case, no scheme, no path), or null. */
	public static function normalizeDomain(string $rDomain): ?string {
		$rDomain = strtolower(trim($rDomain));
		$rDomain = (string) preg_replace('#^https?://#', '', $rDomain);
		$rDomain = rtrim($rDomain, '/.');
		if ($rDomain === '' || strlen($rDomain) > 253 || preg_match('/^(?=.*[a-z])([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}$/', $rDomain) !== 1) {
			return null;
		}
		return $rDomain;
	}
}
