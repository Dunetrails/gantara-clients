<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\Service;

use OCA\GantaraIsolation\AppInfo\Application;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Who may publish Calendar booking pages on a shared instance: members of the groups in this
 * app's `appointment_groups` list, which the portal keeps at `admin` plus the subscription group of
 * every live Team plan. Calendar has no per-group setting for booking pages (its
 * disableAppointments only hides the button), so the list is this app's.
 */
class BookingAccess {
	public const ANCHOR = 'admin';
	public const KEY = 'appointment_groups';

	public function __construct(
		private IAppConfig $appConfig,
		private IGroupManager $groupManager,
		private IDBConnection $db,
		private IUserManager $userManager,
	) {
	}

	/** @return list<string> sorted, `admin` always included */
	public function groups(): array {
		try {
			$list = $this->appConfig->getValueArray(Application::APP_ID, self::KEY, []);
		} catch (AppConfigTypeConflictException) {
			$list = json_decode($this->appConfig->getValueMixed(Application::APP_ID, self::KEY, '[]'), true);
		}
		$out = [self::ANCHOR];
		foreach (is_array($list) ? $list : [] as $g) {
			if (is_string($g) && $g !== '') {
				$out[] = $g;
			}
		}
		$out = array_values(array_unique($out));
		sort($out, SORT_STRING);
		return $out;
	}

	/** @param list<string> $groups a list from TalkRule::talkGroups (sorted, with `admin`) */
	public function setGroups(array $groups): void {
		try {
			$this->appConfig->setValueArray(Application::APP_ID, self::KEY, $groups);
		} catch (AppConfigTypeConflictException) {
			$this->appConfig->deleteKey(Application::APP_ID, self::KEY);
			$this->appConfig->setValueArray(Application::APP_ID, self::KEY, $groups);
		}
	}

	/** An account that no longer exists is not on the list. */
	public function allowsUid(string $uid): bool {
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return false;
		}
		return CollabRule::onGroupList($this->groupManager->getUserGroupIds($user), $this->groups(), self::ANCHOR);
	}

	/**
	 * The owner of a booking page, by its public token, or null when no page has that token.
	 * Read from Calendar's table rather than its classes, which are internal to Calendar.
	 */
	public function ownerOfToken(string $token): ?string {
		$q = $this->db->getQueryBuilder();
		$q->select('user_id')
			->from('calendar_appt_configs')
			->where($q->expr()->eq('token', $q->createNamedParameter($token)))
			->setMaxResults(1);
		$r = $q->executeQuery();
		$uid = $r->fetchOne();
		$r->closeCursor();
		return is_string($uid) && $uid !== '' ? $uid : null;
	}
}
