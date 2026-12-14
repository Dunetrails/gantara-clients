<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\Service;

/**
 * Pure helpers for the public-sharing floor (FreePlan), free of Nextcloud types so tests/run.php
 * can load them on plain PHP.
 */
final class FreeRule {
	/** OCP\Share\IShare::TYPE_* values of shares that reach somebody outside the instance. */
	public const LINK = 3;
	public const EMAIL = 4;
	public const REMOTE = 6;
	public const REMOTE_GROUP = 9;

	/** A public link (file requests included), a share by e-mail or a federated share. */
	public static function leavesInstance(int $shareType): bool {
		return in_array($shareType, [self::LINK, self::EMAIL, self::REMOTE, self::REMOTE_GROUP], true);
	}

	/**
	 * Whether an account with this quota is below the floor. An unlimited quota never is. A quota
	 * that cannot be read (null) is: the account is then treated as the smallest plan.
	 */
	public static function belowFloor(int|float|null $quotaBytes, bool $unlimited, int|float $floorBytes): bool {
		if ($unlimited) {
			return false;
		}
		return $quotaBytes === null || $quotaBytes < $floorBytes;
	}
}
