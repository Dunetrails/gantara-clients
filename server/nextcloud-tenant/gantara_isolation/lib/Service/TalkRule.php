<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\Service;

/**
 * Pure helpers for the Talk guard, free of Nextcloud and Talk types so tests/run.php can load
 * them on plain PHP.
 */
final class TalkRule {
	/** Room::TYPE_ONE_TO_ONE. */
	public const ONE_TO_ONE = 1;
	/** Room::LISTABLE_NONE. */
	public const LISTABLE_NONE = 0;

	/** Invitation kinds createRoom accepts that the guard never lets through. */
	public const REFUSED_KINDS = ['teams', 'emails', 'federated_users', 'phones'];

	/**
	 * Who a createRoom request would invite. `participants` is the v4 list grouped by kind;
	 * `invite` + `source` is the deprecated form, which Talk files under groups (or teams when
	 * source is "circles"). Anything that is not a list of strings counts as refused, so a
	 * malformed body cannot slip past.
	 *
	 * @return array{users: list<string>, groups: list<string>, refused: bool}
	 */
	public static function invitations(mixed $participants, mixed $invite, mixed $source): array {
		$out = ['users' => [], 'groups' => [], 'refused' => false];
		if ($participants !== null && $participants !== '' && !is_array($participants)) {
			$out['refused'] = true;
			return $out;
		}
		foreach (is_array($participants) ? $participants : [] as $kind => $ids) {
			if ($ids === [] || $ids === null || $ids === '') {
				continue;
			}
			if (!is_array($ids) || !in_array($kind, ['users', 'groups'], true)) {
				$out['refused'] = true;
				continue;
			}
			foreach ($ids as $id) {
				if (!is_string($id)) {
					$out['refused'] = true;
					continue;
				}
				$out[$kind][] = $id;
			}
		}
		if (is_string($invite) && $invite !== '') {
			if ($source === 'circles' || $source === 'teams') {
				$out['refused'] = true;
			} else {
				$out['groups'][] = $invite;
			}
		} elseif ($invite !== null && $invite !== '' && !is_string($invite)) {
			$out['refused'] = true;
		}
		return $out;
	}

	/** The target of a one-to-one createRoom request, as Talk picks it. */
	public static function oneToOneTarget(mixed $invite, mixed $participants): string {
		if (is_string($invite) && $invite !== '') {
			return $invite;
		}
		if (is_array($participants) && isset($participants['users'][0]) && is_string($participants['users'][0])) {
			return $participants['users'][0];
		}
		return '';
	}

	/**
	 * Takes user mentions back out of a rendered chat message, so that it reads as Talk renders
	 * a mention of an account that does not exist: the text as typed, no parameter, and the
	 * remaining user mentions numbered from 1 without a gap.
	 *
	 * @param array<string, mixed> $params the message parameters after Talk's UserMention parser
	 * @param list<string> $drop parameter ids to take out, e.g. "mention-user2"
	 * @param string $typed the message as the author wrote it, to restore the quoted form
	 * @return array{0: string, 1: array<string, mixed>}
	 */
	public static function dropUserMentions(string $message, array $params, array $drop, string $typed): array {
		if ($drop === []) {
			return [$message, $params];
		}
		foreach ($drop as $key) {
			$id = (string)($params[$key]['id'] ?? '');
			$quoted = '@"' . $id . '"';
			$text = str_contains($typed, $quoted) ? $quoted : '@' . $id;
			$message = str_replace('{' . $key . '}', $text, $message);
			unset($params[$key]);
		}

		$left = [];
		foreach (array_keys($params) as $key) {
			if (preg_match('/^mention-user(\d+)$/', (string)$key, $m) === 1) {
				$left[(int)$m[1]] = (string)$key;
			}
		}
		ksort($left);
		$renamed = [];
		$n = 0;
		foreach ($left as $old) {
			$renamed[$old] = 'mention-user' . (++$n);
		}
		// Two passes so "mention-user3" -> "mention-user2" cannot collide with a later rename.
		foreach ($renamed as $old => $new) {
			$message = str_replace('{' . $old . '}', "\0" . $new . "\0", $message);
		}
		foreach ($renamed as $new) {
			$message = str_replace("\0" . $new . "\0", '{' . $new . '}', $message);
		}
		$out = [];
		foreach ($params as $key => $value) {
			$out[$renamed[$key] ?? $key] = $value;
		}
		return [$message, $out];
	}

	/**
	 * Normalises a group list for Talk's allowed_groups: strings only, trimmed, unique, sorted,
	 * the anchor group always in. Returns null when the input is not a list of non-empty strings.
	 *
	 * @return list<string>|null
	 */
	public static function talkGroups(mixed $groups, string $anchor): ?array {
		if (!is_array($groups)) {
			return null;
		}
		$out = [$anchor];
		foreach ($groups as $g) {
			if (!is_string($g) || trim($g) === '') {
				return null;
			}
			$out[] = trim($g);
		}
		$out = array_values(array_unique($out));
		sort($out, SORT_STRING);
		return $out;
	}
}
