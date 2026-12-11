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
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Backstop behind TalkMiddleware: a conversation the signed-in user made open to other users
 * ("listable") through an entry point the middleware does not know about is set back to "not
 * listed". Admins and requests without a signed-in user are left alone.
 *
 * @template-implements IEventListener<Event>
 */
class TalkListableListener implements IEventListener {
	public const EVENT = 'OCA\\Talk\\Events\\RoomModifiedEvent';

	public function __construct(
		private ContainerInterface $container,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!is_a($event, self::EVENT) || $event->getProperty() !== 'listable' || (int)$event->getNewValue() === 0) {
			return;
		}
		$policy = $this->container->get(Policy::class);
		if (!$policy->isActive() || $policy->isAdmin()) {
			return;
		}
		$room = $event->getRoom();
		try {
			$this->container->get('OCA\\Talk\\Service\\RoomService')->setListable($room, 0);
			$this->logger->warning('Set a Talk conversation back to not listed (conversation ' . $room->getToken() . '); an entry point is missing from TalkMiddleware', ['app' => 'gantara_isolation']);
		} catch (\Throwable $e) {
			$this->logger->error('Could not set a Talk conversation back to not listed (conversation ' . $room->getToken() . ')', ['app' => 'gantara_isolation', 'exception' => $e]);
		}
	}
}
