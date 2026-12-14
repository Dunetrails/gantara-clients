<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\AppInfo;

use OCA\DAV\Events\SabrePluginAddEvent;
use OCA\GantaraIsolation\Listener\DeckAclCreatedListener;
use OCA\GantaraIsolation\Listener\SabrePluginAddListener;
use OCA\GantaraIsolation\Listener\ShareCreatedListener;
use OCA\GantaraIsolation\Listener\TalkAttendeesAddedListener;
use OCA\GantaraIsolation\Listener\TalkListableListener;
use OCA\GantaraIsolation\Listener\TalkMentionListener;
use OCA\GantaraIsolation\Middleware\DeckMiddleware;
use OCA\GantaraIsolation\Middleware\FormsMiddleware;
use OCA\GantaraIsolation\Middleware\PollsMiddleware;
use OCA\GantaraIsolation\Middleware\ProvisioningMiddleware;
use OCA\GantaraIsolation\Middleware\CalendarMiddleware;
use OCA\GantaraIsolation\Middleware\TablesMiddleware;
use OCA\GantaraIsolation\Middleware\TalkMiddleware;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Share\Events\BeforeShareCreatedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'gantara_isolation';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(SabrePluginAddEvent::class, SabrePluginAddListener::class);
		// Global: they apply to other apps' controllers (Deck's, provisioning_api's, Talk's, Forms',
		// Polls', Tables').
		$context->registerMiddleware(DeckMiddleware::class, true);
		$context->registerMiddleware(ProvisioningMiddleware::class, true);
		$context->registerMiddleware(TalkMiddleware::class, true);
		$context->registerMiddleware(FormsMiddleware::class, true);
		$context->registerMiddleware(PollsMiddleware::class, true);
		$context->registerMiddleware(TablesMiddleware::class, true);
		$context->registerMiddleware(CalendarMiddleware::class, true);
		// The public-sharing floor (FreePlan): Files links, file requests and shares by e-mail.
		$context->registerEventListener(BeforeShareCreatedEvent::class, ShareCreatedListener::class);
		$context->registerEventListener(DeckAclCreatedListener::EVENT, DeckAclCreatedListener::class);
		// Talk's events, by name: they are only dispatched while Talk is installed.
		$context->registerEventListener(TalkMentionListener::EVENT, TalkMentionListener::class, TalkMentionListener::PRIORITY);
		$context->registerEventListener(TalkAttendeesAddedListener::EVENT, TalkAttendeesAddedListener::class);
		$context->registerEventListener(TalkListableListener::EVENT, TalkListableListener::class);
	}

	#[\Override]
	public function boot(IBootContext $context): void {
	}
}
