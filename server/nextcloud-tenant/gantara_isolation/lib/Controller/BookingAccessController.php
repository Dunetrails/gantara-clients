<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\Controller;

use OCA\GantaraIsolation\AppInfo\Application;
use OCA\GantaraIsolation\Service\BookingAccess;
use OCA\GantaraIsolation\Service\TalkRule;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCSController;
use OCP\IGroupManager;
use OCP\IRequest;

/**
 * Who may publish Calendar booking pages (BookingAccess). The portal keeps the list at `admin` plus
 * the subscription group of every live Team plan, as it does Talk's. Admin only: no
 * #[NoAdminRequired], so Nextcloud refuses everyone but an admin before these methods run.
 *
 *   GET /ocs/v2.php/apps/gantara_isolation/api/v1/appointments/groups
 *   PUT /ocs/v2.php/apps/gantara_isolation/api/v1/appointments/groups   groups[]=...
 *
 * `admin` is always in the list and every group must exist (the portal creates them first).
 */
class BookingAccessController extends OCSController {
	public function __construct(
		IRequest $request,
		private BookingAccess $access,
		private IGroupManager $groupManager,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * @return DataResponse<Http::STATUS_OK, array{groups: list<string>}, array{}>
	 */
	#[ApiRoute(verb: 'GET', url: '/api/v1/appointments/groups')]
	public function get(): DataResponse {
		return new DataResponse(['groups' => $this->access->groups()]);
	}

	/**
	 * @param list<string> $groups
	 * @return DataResponse<Http::STATUS_OK, array{groups: list<string>}, array{}>
	 */
	#[ApiRoute(verb: 'PUT', url: '/api/v1/appointments/groups')]
	public function set(mixed $groups = []): DataResponse {
		$list = TalkRule::talkGroups($groups, BookingAccess::ANCHOR);
		if ($list === null) {
			throw new OCSBadRequestException('groups must be a list of group ids');
		}
		foreach ($list as $gid) {
			if (!$this->groupManager->groupExists($gid)) {
				throw new OCSBadRequestException('unknown group ' . $gid);
			}
		}
		if ($this->access->groups() !== $list) {
			$this->access->setGroups($list);
		}
		return new DataResponse(['groups' => $this->access->groups()]);
	}
}
