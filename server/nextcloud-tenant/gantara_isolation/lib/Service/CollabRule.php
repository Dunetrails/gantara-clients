<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\Service;

/**
 * The parts of the Forms, Polls and Tables checks that need no Nextcloud: reading what a request
 * asks for. The middlewares decide with Policy what to do with it.
 */
final class CollabRule {
	/** Polls share types a user may add while the rule applies; anything else is refused. */
	public const POLL_SHARE_USER = 'user';
	public const POLL_SHARE_GROUP = 'group';

	/** Forms' share types (IShare::TYPE_*). */
	public const FORMS_SHARE_USER = 0;
	public const FORMS_SHARE_GROUP = 1;

	/** Tables' column type for user and group cells. */
	public const TABLES_USERGROUP = 'usergroup';

	/** How deep request parameters are searched; Tables' deepest is columnsConfig[i][key]. */
	private const MAX_DEPTH = 8;

	/**
	 * What a Polls share request asks for: [kind, id], where kind is user or group, or null when
	 * it is any other kind (public link, e-mail address, contact, external, team, contact group).
	 *
	 * @return array{0: string, 1: string}|null
	 */
	public static function pollShare(mixed $type, mixed $userId): ?array {
		if (!is_string($type) || !is_scalar($userId)) {
			return null;
		}
		return match ($type) {
			self::POLL_SHARE_USER => [self::POLL_SHARE_USER, (string)$userId],
			self::POLL_SHARE_GROUP => [self::POLL_SHARE_GROUP, (string)$userId],
			default => null,
		};
	}

	/** Whether a Polls update asks for open access (every account on the instance). */
	public static function pollOpensToAll(mixed $configuration): bool {
		return is_array($configuration)
			&& array_key_exists('access', $configuration)
			&& $configuration['access'] === 'open';
	}

	/** The new owner a Forms update asks for, or null when it asks for none. */
	public static function formsNewOwner(mixed $keyValuePairs): ?string {
		if (!is_array($keyValuePairs) || !array_key_exists('ownerId', $keyValuePairs)) {
			return null;
		}
		$owner = $keyValuePairs['ownerId'];
		return is_scalar($owner) ? (string)$owner : '';
	}

	/** Whether a Forms update asks to show the form to, or open it for, every account. */
	public static function formsOpensToAll(mixed $keyValuePairs): bool {
		if (!is_array($keyValuePairs) || !isset($keyValuePairs['access']) || !is_array($keyValuePairs['access'])) {
			return false;
		}
		$access = $keyValuePairs['access'];
		return !empty($access['showToAllUsers']) || !empty($access['permitAllUsers']);
	}

	/**
	 * Whether any request parameter asks for a Tables user/group column: a `type` of "usergroup"
	 * anywhere in the parameters, including inside JSON strings (an import's columnsConfig or a
	 * scheme can arrive JSON-encoded).
	 */
	public static function asksForUsergroupColumn(mixed $params, int $depth = 0): bool {
		if ($depth > self::MAX_DEPTH) {
			// Deeper than anything Tables accepts: refuse rather than guess.
			return true;
		}
		if (is_string($params)) {
			$trimmed = ltrim($params);
			if ($trimmed === '' || ($trimmed[0] !== '[' && $trimmed[0] !== '{')) {
				return false;
			}
			$decoded = json_decode($params, true);
			return is_array($decoded) && self::asksForUsergroupColumn($decoded, $depth + 1);
		}
		if (!is_array($params)) {
			return false;
		}
		foreach ($params as $key => $value) {
			if ($key === 'type' && is_string($value) && strtolower(trim($value)) === self::TABLES_USERGROUP) {
				return true;
			}
			if ((is_array($value) || is_string($value)) && self::asksForUsergroupColumn($value, $depth + 1)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an account in $userGroups is on the booking-page list. The list always counts
	 * `admin`; a list that cannot be read counts as `admin` alone, so a fault closes booking pages
	 * instead of opening them to every plan.
	 *
	 * @param list<string> $userGroups
	 */
	public static function onGroupList(array $userGroups, mixed $list, string $anchor): bool {
		$allowed = [$anchor];
		if (is_array($list)) {
			foreach ($list as $g) {
				if (is_string($g) && $g !== '') {
					$allowed[] = $g;
				}
			}
		}
		return array_intersect($userGroups, $allowed) !== [];
	}
}
