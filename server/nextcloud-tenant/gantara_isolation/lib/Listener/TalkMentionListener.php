<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\Listener;

use OCA\GantaraIsolation\Service\Policy;
use OCA\GantaraIsolation\Service\TalkRule;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Talk's UserMention parser renders "@<uid>" in any chat message with that account's display
 * name, whether or not the author or the reader shares a group with it, and "@"group/<gid>"" with
 * the group's display name. Anyone could read the names behind guessed uids in their own "Note to
 * self". Registered after it (priority -200 against its -100), this listener takes such mentions
 * back out for the account reading the message, unless the mentioned user or group is in the
 * conversation:
 *
 *  - a user mention becomes the text as typed, exactly as Talk leaves a mention of an unknown uid,
 *    and the remaining user mentions are renumbered so no gap gives it away;
 *  - a group mention keeps its parameter with the gid as its name, as Talk renders an unknown gid.
 *
 * @template-implements IEventListener<Event>
 */
class TalkMentionListener implements IEventListener {
	public const EVENT = 'OCA\\Talk\\Events\\MessageParseEvent';
	public const PRIORITY = -200;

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
		if (!$policy->isActive()) {
			return;
		}
		/** @var \OCA\Talk\Model\Message $message */
		$message = $event->getMessage();
		$params = $message->getMessageParameters();
		$drop = [];
		$changed = false;
		foreach ($params as $key => $param) {
			if (!is_array($param) || !str_starts_with((string)$key, 'mention-')) {
				continue;
			}
			$type = $param['type'] ?? null;
			$id = (string)($param['id'] ?? '');
			if ($type === 'user' && preg_match('/^mention-user\d+$/', (string)$key) === 1 && !isset($param['server'])) {
				if (!$policy->canSeeUid($id) && !$this->inRoom($message, 'users', $id)) {
					$drop[] = (string)$key;
				}
			} elseif ($type === 'user-group') {
				if (!$policy->canSeeGroup($id, false) && !$this->inRoom($message, 'groups', $id)
					&& ($param['name'] ?? null) !== $id) {
					$params[$key]['name'] = $id;
					$changed = true;
				}
			}
		}
		if ($drop === [] && !$changed) {
			return;
		}
		$typed = $message->getComment()?->getMessage() ?? '';
		[$text, $params] = TalkRule::dropUserMentions($message->getMessage(), $params, $drop, $typed);
		$message->setMessage($text, $params, $message->getMessageRaw());
	}

	private function inRoom(object $message, string $actorType, string $actorId): bool {
		try {
			$this->container->get('OCA\\Talk\\Service\\ParticipantService')
				->getParticipantByActor($message->getRoom(), $actorType, $actorId);
			return true;
		} catch (\Throwable $e) {
			if (!is_a($e, 'OCA\\Talk\\Exceptions\\ParticipantNotFoundException')) {
				$this->logger->error('Could not check a mentioned Talk participant; hiding the mention', ['app' => 'gantara_isolation', 'exception' => $e]);
			}
			return false;
		}
	}
}
