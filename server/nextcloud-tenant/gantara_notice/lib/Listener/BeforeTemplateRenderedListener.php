<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraNotice\Listener;

use OCA\GantaraNotice\AppInfo\Application;
use OCA\GantaraNotice\Service\Notice;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\L10N\IFactory;
use OCP\Util;

/**
 * Adds the banner to the pages of a signed-in user while a notice is current. One small local
 * file read per page; no script and no state are added otherwise.
 *
 * @template-implements IEventListener<BeforeTemplateRenderedEvent>
 */
class BeforeTemplateRenderedListener implements IEventListener {
	public function __construct(
		private IInitialState $initialState,
		private IFactory $l10nFactory,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof BeforeTemplateRenderedEvent || !$event->isLoggedIn()) {
			return;
		}
		// Full pages only: not the public share pages, not error or blank pages.
		if ($event->getResponse()->getRenderAs() !== TemplateResponse::RENDER_AS_USER) {
			return;
		}
		try {
			$notice = Notice::fromFile(Notice::FILE, time(), $this->l10nFactory->findLanguage());
		} catch (\Throwable) {
			return;
		}
		if ($notice === null) {
			return;
		}
		$this->initialState->provideInitialState('notice', $notice);
		Util::addScript(Application::APP_ID, 'notice');
		Util::addStyle(Application::APP_ID, 'notice');
	}
}
