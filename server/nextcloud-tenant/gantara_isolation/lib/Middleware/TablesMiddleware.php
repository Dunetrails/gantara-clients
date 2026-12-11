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
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use Psr\Container\ContainerInterface;

/**
 * Registered for every app's controllers; acts on Tables' only. Tables' own sharing honours
 * shareapi_only_share_with_group_members, but two other ways do not (measured on path, Tables
 * 2.5.0; identity-and-billing.md, "Forms, Polls and Tables on the shared instance"). While the
 * rule applies:
 *
 *  - Transferring a table or an application (context) is limited to accounts the user may see.
 *    An unknown uid gets the same answer (Tables itself accepts one, leaving the table ownerless).
 *    Transferring an application gives the new owner read and write access to its tables.
 *  - A user/group column is refused for everyone but admins, wherever a request asks for one
 *    (the column APIs, a scheme, an import's columnsConfig). A cell of that type shows the display
 *    name of any uid written into it and refuses an unknown one, and cells are written through
 *    too many routes (web, two APIs, CSV and scheme import) to check each value.
 *
 * The answer is Tables' own for a permission error.
 */
class TablesMiddleware extends Middleware {
	private const TABLES = 'OCA\\Tables\\Controller\\';
	private const PERMISSION = 'A permission error occurred. More details can be found in the logs. Please reach out to your administration.';

	private ?Refusal $refusal = null;

	public function __construct(
		private ContainerInterface $container,
		private IRequest $request,
	) {
	}

	#[\Override]
	public function beforeController(Controller $controller, string $methodName): void {
		$class = get_class($controller);
		if (!str_starts_with($class, self::TABLES)) {
			return;
		}
		$policy = $this->container->get(Policy::class);
		if (!$policy->isActive()) {
			return;
		}
		$name = substr($class, strlen(self::TABLES));
		$method = strtolower($methodName);

		if ($method === 'transfer' && $name === 'ApiTablesController') {
			$this->checkUser($policy, $this->request->getParam('newOwnerUserId'));
		} elseif ($method === 'transfer' && $name === 'ContextController') {
			$type = $this->request->getParam('newOwnerType', 0);
			if (!is_numeric($type) || (int)$type !== 0) {
				$this->refuse();
			}
			$this->checkUser($policy, $this->request->getParam('newOwnerId'));
		}

		if ($policy->isAdmin()) {
			return;
		}
		if (($name === 'ApiColumnsController' && $method === 'createusergroupcolumn')
			|| CollabRule::asksForUsergroupColumn($this->request->getParams())) {
			$this->refuse();
		}
	}

	#[\Override]
	public function afterException($controller, $methodName, \Exception $exception): Response {
		if ($this->refusal === null || $exception !== $this->refusal) {
			throw $exception;
		}
		return $this->refusal->response($controller);
	}

	private function checkUser(Policy $policy, mixed $uid): void {
		if (!is_scalar($uid) || !$policy->canSeeUid((string)$uid)) {
			$this->refuse();
		}
	}

	private function refuse(): never {
		$this->refusal = new Refusal(Http::STATUS_FORBIDDEN, ['message' => self::PERMISSION]);
		throw $this->refusal;
	}
}
