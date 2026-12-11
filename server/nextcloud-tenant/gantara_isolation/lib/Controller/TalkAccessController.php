<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\Controller;

use OCA\GantaraIsolation\AppInfo\Application;
use OCA\GantaraIsolation\Service\TalkRule;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCSController;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;

/**
 * Who may use Talk: Talk's own `allowed_groups` (Talk cannot be limited to groups the way other
 * apps are; its info.xml sets prevent_group_restriction). The portal keeps it at `admin` plus the
 * subscription group of every live Team plan. Admin only: no #[NoAdminRequired], so Nextcloud
 * refuses everyone but an admin (the portal's provisioning account) before these methods run.
 *
 *   GET /ocs/v2.php/apps/gantara_isolation/api/v1/talk/groups
 *   PUT /ocs/v2.php/apps/gantara_isolation/api/v1/talk/groups   groups[]=...
 *
 * The list always contains `admin`: Talk reads an empty list as "everyone", so it can never be
 * written empty from here. Every group must exist (the portal creates them first); Talk would
 * otherwise keep a gid that matches nobody until the group appears.
 */
class TalkAccessController extends OCSController {
	public const ANCHOR = 'admin';
	private const APP = 'spreed';
	private const KEY = 'allowed_groups';

	public function __construct(
		IRequest $request,
		private IAppConfig $appConfig,
		private IGroupManager $groupManager,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * @return DataResponse<Http::STATUS_OK, array{groups: list<string>}, array{}>
	 */
	#[ApiRoute(verb: 'GET', url: '/api/v1/talk/groups')]
	public function get(): DataResponse {
		return new DataResponse(['groups' => $this->read()]);
	}

	/**
	 * @param list<string> $groups
	 * @return DataResponse<Http::STATUS_OK, array{groups: list<string>}, array{}>
	 */
	#[ApiRoute(verb: 'PUT', url: '/api/v1/talk/groups')]
	public function set(mixed $groups = []): DataResponse {
		$list = TalkRule::talkGroups($groups, self::ANCHOR);
		if ($list === null) {
			throw new OCSBadRequestException('groups must be a list of group ids');
		}
		foreach ($list as $gid) {
			if (!$this->groupManager->groupExists($gid)) {
				throw new OCSBadRequestException('unknown group ' . $gid);
			}
		}
		if ($this->read() !== $list) {
			$this->write($list);
		}
		return new DataResponse(['groups' => $this->read()]);
	}

	/** @return list<string> */
	private function read(): array {
		// Talk's lexicon types the key as an array; getValueMixed would return the default for it.
		// An entry stored untyped (older occ) refuses the typed read and is decoded by hand.
		try {
			$list = $this->appConfig->getValueArray(self::APP, self::KEY, []);
		} catch (AppConfigTypeConflictException) {
			$list = json_decode($this->appConfig->getValueMixed(self::APP, self::KEY, '[]'), true);
		}
		if (!is_array($list)) {
			return [];
		}
		$list = array_values(array_filter($list, 'is_string'));
		sort($list, SORT_STRING);
		return $list;
	}

	/** @param list<string> $list */
	private function write(array $list): void {
		// Talk reads the key with getAppValueArray, which decodes the JSON text whatever type the
		// entry has. An entry written earlier with another type (occ config:app:set stores
		// "mixed") refuses a typed write; only then is it dropped first, because an absent or
		// empty entry means "everyone" to Talk for as long as it lasts.
		try {
			$this->appConfig->setValueArray(self::APP, self::KEY, $list);
		} catch (AppConfigTypeConflictException) {
			$this->appConfig->deleteKey(self::APP, self::KEY);
			$this->appConfig->setValueArray(self::APP, self::KEY, $list);
		}
	}
}
