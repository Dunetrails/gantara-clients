<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\Middleware;

use OCA\GantaraIsolation\Service\CollabRule;
use OCA\GantaraIsolation\Service\Policy;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Middleware;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\IRequest;
use Psr\Container\ContainerInterface;

/**
 * Registered for every app's controllers; acts on Forms' only. Forms never consults
 * shareapi_only_share_with_group_members (measured on path, Forms 5.4.5; identity-and-billing.md,
 * "Forms, Polls and Tables on the shared instance"). While the rule applies:
 *
 *  - newShare: a user or group the user may not share with gets Forms' own answer for an unknown
 *    one (400 "Invalid user to share with." / "Invalid group to share with."), so the two look
 *    alike. Public links are left alone.
 *  - updateForm with an ownerId (transfer): a new owner the user may not see gets Forms' answer
 *    for an unknown one (400 "Could not find new form owner").
 *  - updateForm opening the form to every account (access.showToAllUsers / permitAllUsers):
 *    refused, with the answer Forms gives when its admin settings forbid it (an empty 403). The
 *    migrate Job switches those settings off as well; this holds if one is ever turned back on.
 *
 * The answers are OCS exceptions thrown before Forms runs; core's OCS middleware renders them
 * exactly as it renders Forms' own.
 */
class FormsMiddleware extends Middleware {
	private const FORMS = 'OCA\\Forms\\Controller\\';

	public function __construct(
		private ContainerInterface $container,
		private IRequest $request,
	) {
	}

	#[\Override]
	public function beforeController(Controller $controller, string $methodName): void {
		$class = get_class($controller);
		if (!str_starts_with($class, self::FORMS)) {
			return;
		}
		$name = substr($class, strlen(self::FORMS));
		$method = strtolower($methodName);
		if (!($name === 'ShareApiController' && $method === 'newshare')
			&& !($name === 'ApiController' && $method === 'updateform')) {
			return;
		}
		$policy = $this->container->get(Policy::class);
		if (!$policy->isActive()) {
			return;
		}

		if ($method === 'newshare') {
			$type = $this->request->getParam('shareType');
			$with = $this->request->getParam('shareWith', '');
			if (!is_numeric($type)) {
				return;
			}
			$with = is_scalar($with) ? (string)$with : '';
			if ((int)$type === CollabRule::FORMS_SHARE_USER && !$policy->canSeeUid($with)) {
				throw new OCSBadRequestException('Invalid user to share with.');
			}
			if ((int)$type === CollabRule::FORMS_SHARE_GROUP && !$policy->canSeeGroup($with, true)) {
				throw new OCSBadRequestException('Invalid group to share with.');
			}
			return;
		}

		$pairs = $this->request->getParam('keyValuePairs');
		$owner = CollabRule::formsNewOwner($pairs);
		if ($owner !== null && !$policy->canSeeUid($owner)) {
			throw new OCSBadRequestException('Could not find new form owner');
		}
		if (CollabRule::formsOpensToAll($pairs)) {
			throw new OCSForbiddenException();
		}
	}
}
