<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\Listener;

use OCA\GantaraIsolation\Service\Policy;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Backstop behind TalkMiddleware for a Talk entry point it does not know about: removes a user or
 * group that the signed-in user put into a conversation without sharing a group with it. Talk
 * dispatches AttendeesAddedEvent after it has stored the attendee and queued the notification, so
 * the person may already have been told; they do not stay. A warning names the conversation so
 * the entry point can be added to the middleware.
 *
 * Not acted on: nobody signed in (occ, cron, background jobs), admins (the portal's provisioning
 * account adds members to groups, and Talk then adds them to that group's conversations), a user
 * adding themselves (joining a public conversation, a file's conversation, group sync at login),
 * one-to-one conversations (Talk only creates those after core's enumeration check), and a user who
 * is already in the parent of a breakout room.
 *
 * @template-implements IEventListener<Event>
 */
class TalkAttendeesAddedListener implements IEventListener {
	public const EVENT = 'OCA\\Talk\\Events\\AttendeesAddedEvent';
	private const ONE_TO_ONE_TYPES = [1, 5];

	public function __construct(
		private ContainerInterface $container,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!is_a($event, self::EVENT)) {
			return;
		}
		$policy = $this->container->get(Policy::class);
		$me = $policy->subject();
		if ($me === null || $policy->isAdmin()) {
			return;
		}
		/** @var \OCA\Talk\Room $room */
		$room = $event->getRoom();
		if (in_array($room->getType(), self::ONE_TO_ONE_TYPES, true)) {
			return;
		}
		foreach ($event->getAttendees() as $attendee) {
			$type = $attendee->getActorType();
			$id = (string)$attendee->getActorId();
			if ($type === 'users') {
				if ($id === $me->getUID() || $policy->canSeeUid($id) || $this->inParent($room, $id)) {
					continue;
				}
			} elseif ($type === 'groups') {
				if ($policy->canSeeGroup($id, true)) {
					continue;
				}
			} else {
				continue;
			}
			$this->remove($room, $type, $id);
		}
	}

	private function inParent(object $room, string $uid): bool {
		if ($room->getObjectType() !== 'room') {
			return false;
		}
		try {
			$parent = $this->container->get('OCA\\Talk\\Manager')->getRoomByToken($room->getObjectId());
			$this->container->get('OCA\\Talk\\Service\\ParticipantService')->getParticipantByActor($parent, 'users', $uid);
			return true;
		} catch (\Throwable) {
			return false;
		}
	}

	private function remove(object $room, string $type, string $id): void {
		try {
			$participants = $this->container->get('OCA\\Talk\\Service\\ParticipantService');
			if ($type === 'users') {
				$user = $this->container->get(IUserManager::class)->get($id);
				if ($user !== null) {
					$participants->removeUser($room, $user, 'remove');
				}
			} else {
				$participant = $participants->getParticipantByActor($room, 'groups', $id);
				$participants->removeAttendee($room, $participant, 'remove');
			}
			$this->logger->warning('Removed a Talk ' . $type . ' attendee outside the user\'s groups (conversation ' . $room->getToken() . '); an entry point is missing from TalkMiddleware', ['app' => 'gantara_isolation']);
		} catch (\Throwable $e) {
			$this->logger->error('Could not remove a Talk ' . $type . ' attendee outside the user\'s groups (conversation ' . $room->getToken() . ')', ['app' => 'gantara_isolation', 'exception' => $e]);
		}
	}
}
