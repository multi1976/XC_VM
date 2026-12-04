<?php

namespace XcVm\Module\ChannelMatcher;

/**
 * How alike two channel names are, 0–100, for matching a stream to an EPG
 * channel or a logo. Pure.
 *
 * Both names lose what does not tell channels apart: a country prefix
 * (`AL:`, `|AL|`, `AL -`), quality tags (HD, FHD, 4K, HEVC, 50fps…),
 * accents (ë → e, ç → c) and punctuation. Then the words are compared one by
 * one and as a whole. Numbers must agree: "RTSH 1" and "RTSH 2" are different
 * channels however alike they read, and so are "Kanal" and "Kanal +1".
 */
final class NameMatch {
	/** Tags that say how a channel is sent, not which channel it is. */
	private const NOISE = [
		'hd', 'fhd', 'uhd', 'sd', 'hq', 'lq', '4k', '8k', 'hevc', 'h264', 'h265', 'x264', 'x265', 'avc',
		'1080p', '1080i', '720p', '2160p', '576p', '50fps', '60fps', '25fps', 'fps', 'raw', 'backup', 'bk', 'vip',
		'tv', 'live', 'hdr', 'orig', 'original',
	];

	private const ACCENTS = [
		'ë' => 'e', 'ç' => 'c', 'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a',
		'é' => 'e', 'è' => 'e', 'ê' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
		'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ø' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
		'ñ' => 'n', 'ß' => 'ss', 'ş' => 's', 'ș' => 's', 'ğ' => 'g', 'ı' => 'i', 'ž' => 'z', 'š' => 's', 'č' => 'c', 'ć' => 'c', 'đ' => 'd', 'ł' => 'l',
	];

	/**
	 * The name's words, lower case, without accents, noise, or a country prefix.
	 * Letters and digits written together are two words ("rtsh1" → rtsh, 1);
	 * "+1" stays one.
	 *
	 * @return list<string>
	 */
	public static function words(string $rName): array {
		$rName = strtr(mb_strtolower(trim($rName), 'UTF-8'), self::ACCENTS);
		if (class_exists(\Normalizer::class)) {
			$rName = (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($rName, \Normalizer::FORM_D));
		}
		// `AL:`, `AL |`, `AL -`, `|AL|`, `[AL]`, `(AL)` at the start: a country or group tag.
		$rName = (string) preg_replace('/^\s*(?:[|\[(]\s*[a-z]{2,4}\s*[|\])]|[a-z]{2,4}\s*[:|]|[a-z]{2,3}\s+[-–]\s)\s*/u', '', $rName);
		// Bracketed tags anywhere: [HD], (FHD), (AL).
		$rName = (string) preg_replace('/[\[(]\s*[a-z0-9+ ]{1,6}\s*[\])]/u', ' ', $rName);
		$rName = (string) preg_replace('/(?<=[a-z])(?=\d)|(?<=\d)(?=[a-z])/u', ' ', $rName);
		// "Vizion+" is "Vizion Plus"; "+1" stays a number.
		$rName = (string) preg_replace('/\+(?!\d)/u', ' plus ', $rName);
		preg_match_all('/\+\d+|[a-z0-9]+/u', $rName, $rMatch);
		return array_values(array_filter($rMatch[0], static fn (string $w): bool => !in_array($w, self::NOISE, true)));
	}

	/** The words that are numbers ("1", "+1"), sorted. @return list<string> */
	public static function numbers(array $rWords): array {
		$rNumbers = array_values(array_filter($rWords, static fn (string $w): bool => preg_match('/^\+?\d+$/', $w) === 1));
		sort($rNumbers);
		return $rNumbers;
	}

	/** How alike two names are, 0–100. */
	public static function score(string $rA, string $rB): float {
		return self::scoreWords(self::words($rA), self::words($rB));
	}

	/**
	 * @param list<string> $rA
	 * @param list<string> $rB
	 */
	public static function scoreWords(array $rA, array $rB): float {
		if ($rA === [] || $rB === []) {
			return 0.0;
		}
		$rJoinedA = implode('', $rA);
		$rJoinedB = implode('', $rB);
		if ($rJoinedA === $rJoinedB) {
			$rScore = 100.0;
		} else {
			similar_text($rJoinedA, $rJoinedB, $rWhole);
			$rScore = 0.5 * $rWhole + 0.5 * (self::wordsAlike($rA, $rB) + self::wordsAlike($rB, $rA)) / 2;
		}
		// Different numbers, different channels.
		if (self::numbers($rA) !== self::numbers($rB)) {
			$rScore = min($rScore, 45.0);
		}
		return round($rScore, 1);
	}

	/**
	 * The words an EPG channel id carries: `TopChannel.al` → top, channel;
	 * `rtsh-1.al` → rtsh, 1. The country suffix goes.
	 *
	 * @return list<string>
	 */
	public static function idWords(string $rID): array {
		$rID = (string) preg_replace('/\.[a-z]{2,3}$/i', '', trim($rID));
		$rID = (string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $rID);
		return self::words(str_replace(['.', '_', '-'], ' ', $rID));
	}

	/** Each word of $rA against its best match in $rB, 0–100. */
	private static function wordsAlike(array $rA, array $rB): float {
		$rTotal = 0.0;
		foreach ($rA as $rWord) {
			$rBest = 0.0;
			foreach ($rB as $rOther) {
				if ($rWord === $rOther) {
					$rBest = 100.0;
					break;
				}
				similar_text($rWord, $rOther, $rPct);
				$rBest = max($rBest, $rPct >= 75 ? $rPct : 0.0);
			}
			$rTotal += $rBest;
		}
		return $rTotal / count($rA);
	}
}
