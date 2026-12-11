<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\Middleware;

use OCA\GantaraIsolation\Service\Policy;
use OCA\GantaraIsolation\Service\TalkRule;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Registered for every app's controllers; acts on Talk's only. Talk's user search honours
 * shareapi_only_share_with_group_members, but most of Talk does not (identity-and-billing.md,
 * "Talk on the shared instance"). While the rule applies:
 *
 *  - createRoom: a one-to-one conversation with an account the user may not see is refused as
 *    Talk refuses an unknown one (404 "invite"; Talk itself answers 403 for an invisible one, which
 *    tells the two apart). Any other conversation is refused, with the same 404, when its
 *    invitation list names a user or group the user may not share with (unknown ones included, so
 *    the answer never depends on whether the account exists), or any team, e-mail address,
 *    federated user or phone number. A conversation open to other users (listable > 0) is refused.
 *  - addParticipantToRoom: a user or group the user may not share with gets Talk's answer for an
 *    unknown one (404 "new-participant"); teams, e-mail addresses, federated users and phone
 *    numbers are refused.
 *  - setListable: anything but "not listed" is refused.
 *  - importEmailsAsParticipants and resendInvitations: refused. Talk sends those mails from the
 *    instance's sender to any address.
 *  - banActor on a user: Talk answers with that account's display name, so banning a uid the user
 *    may not see, and who is not in the conversation, is refused as an invalid actor.
 *
 * The answers are DataResponses; Talk's controllers are OCS controllers, so core's OCS middleware
 * wraps them in the same envelope as Talk's own errors.
 */
class TalkMiddleware extends Middleware {
	private const TALK = 'OCA\\Talk\\Controller\\';

	public function __construct(
		private ContainerInterface $container,
		private IRequest $request,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function beforeController(Controller $controller, string $methodName): void {
		$class = get_class($controller);
		if (!str_starts_with($class, self::TALK)) {
			return;
		}
		$name = substr($class, strlen(self::TALK));
		$method = strtolower($methodName);
		if (!in_array($name, ['RoomController', 'BanController'], true)) {
			return;
		}
		$policy = $this->container->get(Policy::class);
		if (!$policy->isActive()) {
			return;
		}

		if ($name === 'BanController') {
			if ($method === 'banactor') {
				$this->checkBan($policy);
			}
			return;
		}

		match ($method) {
			'createroom' => $this->checkCreate($policy),
			'addparticipanttoroom' => $this->checkAdd($policy),
			'setlistable' => $this->checkListable($this->request->getParam('scope')),
			'importemailsasparticipants', 'resendinvitations' => throw new TalkRefusal(Http::STATUS_BAD_REQUEST, ['error' => 'email']),
			default => null,
		};
	}

	#[\Override]
	public function afterException($controller, $methodName, \Exception $exception): Response {
		if (!$exception instanceof TalkRefusal) {
			throw $exception;
		}
		return new DataResponse($exception->data, $exception->status);
	}

	private function checkCreate(Policy $policy): void {
		$this->checkListable($this->request->getParam('listable', TalkRule::LISTABLE_NONE));

		$participants = $this->request->getParam('participants');
		$invite = $this->request->getParam('invite');
		if ((int)$this->request->getParam('roomType', 2) === TalkRule::ONE_TO_ONE) {
			$target = TalkRule::oneToOneTarget($invite, $participants);
			if ($target !== '' && !$policy->canSeeUid($target)) {
				throw new TalkRefusal(Http::STATUS_NOT_FOUND, ['error' => 'invite']);
			}
			return;
		}

		$list = TalkRule::invitations($participants, $invite, $this->request->getParam('source'));
		$ok = !$list['refused'];
		foreach ($list['users'] as $uid) {
			$ok = $ok && $policy->canSeeUid($uid);
		}
		foreach ($list['groups'] as $gid) {
			$ok = $ok && $policy->canSeeGroup($gid, true);
		}
		if (!$ok) {
			throw new TalkRefusal(Http::STATUS_NOT_FOUND, ['error' => 'invite']);
		}
	}

	private function checkAdd(Policy $policy): void {
		$who = $this->request->getParam('newParticipant');
		$source = $this->request->getParam('source', 'users');
		if (!is_string($who) || !is_string($source)) {
			throw new TalkRefusal(Http::STATUS_NOT_FOUND, ['error' => 'new-participant']);
		}
		$allowed = match ($source) {
			'users' => $policy->canSeeUid($who),
			'groups' => $policy->canSeeGroup($who, true),
			default => false,
		};
		if (!$allowed) {
			throw new TalkRefusal(Http::STATUS_NOT_FOUND, ['error' => 'new-participant']);
		}
	}

	private function checkListable(mixed $scope): void {
		if ($scope !== null && (!is_numeric($scope) || (int)$scope !== TalkRule::LISTABLE_NONE)) {
			throw new TalkRefusal(Http::STATUS_BAD_REQUEST, ['error' => 'listable']);
		}
	}

	private function checkBan(Policy $policy): void {
		if ($this->request->getParam('actorType') !== 'users') {
			return;
		}
		$uid = $this->request->getParam('actorId');
		if (!is_string($uid)) {
			throw new TalkRefusal(Http::STATUS_BAD_REQUEST, ['error' => 'bannedActor']);
		}
		if ($policy->canSeeUid($uid) || $this->isInRoom((string)$this->request->getParam('token'), $uid)) {
			return;
		}
		throw new TalkRefusal(Http::STATUS_BAD_REQUEST, ['error' => 'bannedActor']);
	}

	private function isInRoom(string $token, string $uid): bool {
		try {
			$room = $this->container->get('OCA\\Talk\\Manager')->getRoomByToken($token);
			$this->container->get('OCA\\Talk\\Service\\ParticipantService')->getParticipantByActor($room, 'users', $uid);
			return true;
		} catch (\Throwable $e) {
			if (!is_a($e, 'OCA\\Talk\\Exceptions\\RoomNotFoundException')
				&& !is_a($e, 'OCA\\Talk\\Exceptions\\ParticipantNotFoundException')) {
				$this->logger->error('Could not check a Talk ban target; refusing it', ['app' => 'gantara_isolation', 'exception' => $e]);
			}
			return false;
		}
	}
}
