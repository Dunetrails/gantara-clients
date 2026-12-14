<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\Listener;

use OCA\GantaraIsolation\Service\FreePlan;
use OCA\GantaraIsolation\Service\FreeRule;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Share\Events\BeforeShareCreatedEvent;

/**
 * Refuses a public link, file request, share by e-mail or federated share from an account below
 * the public-sharing floor (FreePlan). The share manager dispatches the event before any provider
 * stores the share or sends a mail, and turns the error into the answer the user sees.
 *
 * Not through the signed-in user: the account that shares is on the share, so the rule also holds
 * for a share created on the user's behalf.
 *
 * @template-implements IEventListener<BeforeShareCreatedEvent>
 */
class ShareCreatedListener implements IEventListener {
	public function __construct(
		private FreePlan $freePlan,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof BeforeShareCreatedEvent) {
			return;
		}
		$share = $event->getShare();
		if (!FreeRule::leavesInstance($share->getShareType()) || !$this->freePlan->restrictsUid($share->getSharedBy())) {
			return;
		}
		$event->setError($this->freePlan->message());
		$event->stopPropagation();
	}
}
