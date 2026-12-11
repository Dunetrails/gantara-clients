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
 * Registered for every app's controllers; acts on Polls' only. Polls never consults
 * shareapi_only_share_with_group_members, and it reads but ignores its own "allow open polls" and
 * "allow public shares" settings (measured on path, Polls 9.3.0; identity-and-billing.md, "Forms,
 * Polls and Tables on the shared instance"). While the rule applies:
 *
 *  - Sharing a poll (or a poll group) is limited to users and groups the user may share with. An
 *    unknown uid or gid gets the same answer (Polls itself answers an unknown user with a 500 and
 *    an unknown group with a "deleted" share, which tells them apart).
 *  - Every other share kind is refused: public links, e-mail addresses, contacts, external users,
 *    teams and contact groups. A public or e-mail share is the way in to Polls' public pages,
 *    whose name check searches every account on the instance, and an e-mail share makes Polls
 *    send mail from the instance's sender to any address.
 *  - A poll open to every account (access "open") is refused.
 *  - Giving a poll to another owner is limited to accounts the user may see.
 *  - The public pages' name, e-mail and registration endpoints are refused, signed in or not:
 *    the name check answers whether a uid, display name or group exists anywhere on the instance.
 */
class PollsMiddleware extends Middleware {
	private const POLLS = 'OCA\\Polls\\Controller\\';
	private const SHARING = 'Sharing is only allowed with group members.';
	private const NOT_HERE = 'This is not available on this instance.';
	private const PUBLIC_ENTRY = [
		'PublicController' => ['validatepublicdisplayname', 'setdisplayname', 'setemailaddress', 'register', 'resendinvitation'],
		'ShareApiController' => ['register', 'setemailaddress'],
	];

	private ?Refusal $refusal = null;

	public function __construct(
		private ContainerInterface $container,
		private IRequest $request,
	) {
	}

	#[\Override]
	public function beforeController(Controller $controller, string $methodName): void {
		$class = get_class($controller);
		if (!str_starts_with($class, self::POLLS)) {
			return;
		}
		$name = substr($class, strlen(self::POLLS));
		$method = strtolower($methodName);
		$policy = $this->container->get(Policy::class);

		if (in_array($method, self::PUBLIC_ENTRY[$name] ?? [], true)) {
			if ($policy->isolated()) {
				$this->refuse(Http::STATUS_FORBIDDEN, self::NOT_HERE);
			}
			return;
		}
		if (!$policy->isActive()) {
			return;
		}

		match ([$name, $method]) {
			['ShareController', 'add'], ['ShareApiController', 'add'] => $this->checkShare($policy),
			['ShareController', 'addforpollgroup'] => $this->checkUser($policy, $this->request->getParam('userId')),
			['ShareController', 'addpublicshare'] => $this->refuse(Http::STATUS_FORBIDDEN, self::NOT_HERE),
			['PollController', 'update'] => $this->checkAccess($this->request->getParam('poll')),
			['PollApiController', 'update'] => $this->checkAccess($this->request->getParam('pollConfiguration')),
			['PollController', 'changeowner'] => $this->checkUser($policy, $this->request->getParam('targetUserId')),
			default => null,
		};
	}

	#[\Override]
	public function afterException($controller, $methodName, \Exception $exception): Response {
		if ($this->refusal === null || $exception !== $this->refusal) {
			throw $exception;
		}
		return $this->refusal->response($controller);
	}

	private function checkShare(Policy $policy): void {
		$share = CollabRule::pollShare($this->request->getParam('type'), $this->request->getParam('userId', ''));
		if ($share === null) {
			$this->refuse(Http::STATUS_FORBIDDEN, self::NOT_HERE);
		}
		[$kind, $id] = $share;
		$visible = $kind === CollabRule::POLL_SHARE_USER ? $policy->canSeeUid($id) : $policy->canSeeGroup($id, true);
		if (!$visible) {
			$this->refuse(Http::STATUS_FORBIDDEN, self::SHARING);
		}
	}

	private function checkUser(Policy $policy, mixed $uid): void {
		if (!is_scalar($uid) || !$policy->canSeeUid((string)$uid)) {
			$this->refuse(Http::STATUS_FORBIDDEN, self::SHARING);
		}
	}

	private function checkAccess(mixed $configuration): void {
		if (CollabRule::pollOpensToAll($configuration)) {
			$this->refuse(Http::STATUS_FORBIDDEN, self::NOT_HERE);
		}
	}

	private function refuse(int $status, string $message): never {
		$this->refusal = new Refusal($status, ['message' => $message]);
		throw $this->refusal;
	}
}
