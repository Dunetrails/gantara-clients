<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraNotice\Service;

/**
 * The platform notice as the platform writes it:
 *
 *   {"from": "2026-12-20T08:00:00Z", "until": "2026-12-20T20:30:00Z",
 *    "text": {"en": "...", "nl": "...", "fr": "..."}}
 *
 * Pure (no Nextcloud): tests/run.php covers it. Anything unreadable means "no notice": a broken
 * file must never break a page.
 */
final class Notice {
	/** Where the tenant chart mounts the ConfigMap (charts/nextcloud-tenant, platform-notice). */
	public const FILE = '/etc/gantara/notice/notice.json';
	/** A notice is a sentence or two; more is a mistake in the file. */
	public const MAX_BYTES = 8192;
	public const MAX_TEXT = 500;

	/**
	 * The text to show at $now to a user whose language is $language, or null for none.
	 *
	 * @return array{text: string, key: string}|null key: changes with the text, so a closed
	 *                                               banner comes back for a new notice
	 */
	public static function current(string $json, int $now, string $language): ?array {
		if ($json === '' || strlen($json) > self::MAX_BYTES) {
			return null;
		}
		try {
			$data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}
		if (!is_array($data) || !is_array($data['text'] ?? null)) {
			return null;
		}
		$from = self::time($data['from'] ?? '');
		$until = self::time($data['until'] ?? '');
		// A time that is set but unreadable hides the notice: showing it for ever is the worse error.
		if ($from === false || $until === false) {
			return null;
		}
		if (($from !== null && $now < $from) || ($until !== null && $now > $until)) {
			return null;
		}
		$text = self::text($data['text'], strtolower(substr($language, 0, 2)));
		if ($text === '') {
			return null;
		}
		return ['text' => $text, 'key' => substr(hash('sha256', $text), 0, 16)];
	}

	/** The notice in the file, or null. Never throws. */
	public static function fromFile(string $path, int $now, string $language): ?array {
		if (!@is_file($path) || !@is_readable($path)) {
			return null;
		}
		$json = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
		return is_string($json) ? self::current($json, $now, $language) : null;
	}

	/** @return int|null|false null: not set; false: set but not a time */
	private static function time(mixed $value): int|null|false {
		if ($value === null || $value === '') {
			return null;
		}
		if (!is_string($value)) {
			return false;
		}
		$t = strtotime($value);
		return $t === false ? false : $t;
	}

	private static function text(array $texts, string $language): string {
		foreach ([$language, 'en'] as $l) {
			$t = $texts[$l] ?? '';
			if (is_string($t)) {
				// One line of plain text: the banner shows it as text, this only tidies it.
				$t = trim((string)preg_replace('/\s+/u', ' ', $t));
				if ($t !== '') {
					return mb_substr($t, 0, self::MAX_TEXT);
				}
			}
		}
		return '';
	}
}
