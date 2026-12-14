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
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Util;
use Psr\Log\LoggerInterface;

/**
 * The public-sharing floor: an account whose storage quota is below this app's
 * `public_share_min_quota` (for example "50 GB") may not publish anything outside the instance:
 * no public links or file requests, no shares by e-mail, no Photos album links, no published
 * calendars. On Gantara that is the Free plan, which has the smallest quota.
 *
 * The quota is the marker on purpose. A group holding every Free account would let its members
 * find each other (docs/plans.md, "Contacts and calendar on the shared instance"), and a list kept
 * by the portal is open until its next pass. The quota arrives from the identity provider with the
 * login, so the rule holds from the first request, and an account whose quota claim never arrived
 * sits on the instance default, which is below the floor too.
 *
 * Does nothing while the key is unset, while shareapi_only_share_with_group_members is off, and
 * for admins (the provisioning account sits on the default quota).
 */
class FreePlan {
	public const KEY = 'public_share_min_quota';

	private int|float|null|false $floor = false;

	public function __construct(
		private IAppConfig $appConfig,
		private Policy $policy,
		private IGroupManager $groupManager,
		private IUserManager $userManager,
		private IFactory $l10nFactory,
		private LoggerInterface $logger,
	) {
	}

	/** The floor in bytes, or null when the rule is off. */
	public function floorBytes(): int|float|null {
		if ($this->floor !== false) {
			return $this->floor;
		}
		try {
			$value = $this->appConfig->getValueString(Application::APP_ID, self::KEY, '');
		} catch (AppConfigTypeConflictException) {
			$value = (string)$this->appConfig->getValueMixed(Application::APP_ID, self::KEY, '');
		}
		$value = trim($value);
		if ($value === '') {
			return $this->floor = null;
		}
		$bytes = Util::computerFileSize($value);
		if ($bytes === false || $bytes <= 0) {
			$this->logger->error('gantara_isolation ' . self::KEY . ' is not a size ("' . $value . '"): the public-sharing floor is OFF', ['app' => Application::APP_ID]);
			return $this->floor = null;
		}
		return $this->floor = $bytes;
	}

	public function restricts(IUser $user): bool {
		$floor = $this->floorBytes();
		if ($floor === null || !$this->policy->isolated() || $this->groupManager->isAdmin($user->getUID())) {
			return false;
		}
		$quota = $user->getQuota();
		if ($quota === 'none') {
			return false;
		}
		$bytes = Util::computerFileSize($quota);
		return FreeRule::belowFloor($bytes === false ? null : $bytes, false, $floor);
	}

	/** An account that does not exist restricts nothing: core refuses the request by itself. */
	public function restrictsUid(?string $uid): bool {
		if ($uid === null || $uid === '') {
			return false;
		}
		$user = $this->userManager->get($uid);
		return $user !== null && $this->restricts($user);
	}

	public function restrictsSignedIn(): bool {
		$me = $this->policy->subject();
		return $me !== null && $this->restricts($me);
	}

	/** What the user is told, in their language. */
	public function message(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Public links and sharing by email are not included in your plan.');
	}
}
