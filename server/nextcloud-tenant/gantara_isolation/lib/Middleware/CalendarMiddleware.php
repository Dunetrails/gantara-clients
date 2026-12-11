<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\Middleware;

use OCA\GantaraIsolation\Service\BookingAccess;
use OCA\GantaraIsolation\Service\Policy;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use Psr\Container\ContainerInterface;

/**
 * Registered for every app's controllers; acts on Calendar's booking pages only, and only while
 * shareapi_only_share_with_group_members is on (a shared instance). Measured on Calendar 6.7.1
 * (identity-and-billing.md, "Tasks, Notes and booking pages on the shared instance"):
 *
 *  - The public index of a user's booking pages, /apps/calendar/appointments/{uid}, shows the
 *    display name of an existing account and nothing for an unknown one: an account oracle for
 *    anyone. Every uid gets the unknown-account page (nginx already answers 404 there; this is the
 *    second wall).
 *  - Booking pages are for Team plans. Calendar has no per-group setting (disableAppointments only
 *    hides the button), so creating or changing one is refused to an account outside
 *    BookingAccess's list, and a page whose owner has left the list (a plan that ended) answers
 *    like a token that does not exist (the guard gives that answer for both).
 */
class CalendarMiddleware extends Middleware {
	private const CALENDAR = 'OCA\\Calendar\\Controller\\';
	private const NOT_IN_PLAN = 'Booking pages are not part of your plan.';

	/** Public booking routes and the parameter that carries the page token. */
	private const BY_TOKEN = [
		'AppointmentController' => ['show' => 'token'],
		'BookingController' => ['getbookableslots' => 'appointmentConfigToken', 'bookslot' => 'appointmentConfigToken'],
	];

	private ?\Exception $refusal = null;
	private ?Response $answer = null;

	public function __construct(
		private ContainerInterface $container,
		private IRequest $request,
	) {
	}

	#[\Override]
	public function beforeController(Controller $controller, string $methodName): void {
		$class = get_class($controller);
		if (!str_starts_with($class, self::CALENDAR)) {
			return;
		}
		$policy = $this->container->get(Policy::class);
		if (!$policy->isolated()) {
			return;
		}
		$name = substr($class, strlen(self::CALENDAR));
		$method = strtolower($methodName);

		if ($name === 'AppointmentController' && $method === 'index') {
			$this->answer(self::unknownIndex());
		}
		$param = self::BY_TOKEN[$name][$method] ?? null;
		if ($param !== null) {
			$this->checkToken($this->request->getParam($param), $name === 'AppointmentController');
			return;
		}
		if ($name === 'AppointmentConfigController' && ($method === 'create' || $method === 'update')) {
			$me = $policy->subject();
			$access = $this->container->get(BookingAccess::class);
			if ($me === null || !$access->allowsUid($me->getUID())) {
				$this->answer(new JSONResponse(['status' => 'error', 'message' => self::NOT_IN_PLAN, 'data' => null], Http::STATUS_FORBIDDEN));
			}
		}
	}

	#[\Override]
	public function afterException($controller, $methodName, \Exception $exception): Response {
		if ($this->refusal === null || $exception !== $this->refusal || $this->answer === null) {
			throw $exception;
		}
		return $this->answer;
	}

	/**
	 * A page whose owner is off the list answers exactly like a token nobody has. Unknown tokens get
	 * that answer from here too: Calendar 6.7.1 lets bookSlot's ClientException escape as a 500,
	 * so its own "unknown" answer would differ from the one given here.
	 */
	private function checkToken(mixed $token, bool $page): void {
		if (!is_string($token) || $token === '') {
			return;
		}
		$access = $this->container->get(BookingAccess::class);
		$owner = $access->ownerOfToken($token);
		if ($owner !== null && $access->allowsUid($owner)) {
			return;
		}
		$this->answer($page
			? new TemplateResponse('calendar', 'appointments/404-booking', [], TemplateResponse::RENDER_AS_GUEST)
			: new JSONResponse(['status' => 'fail', 'data' => null], Http::STATUS_NOT_FOUND));
	}

	private static function unknownIndex(): Response {
		return new TemplateResponse('calendar', 'appointments/404-index', [], TemplateResponse::RENDER_AS_GUEST);
	}

	private function answer(Response $response): never {
		$this->answer = $response;
		$this->refusal = new \RuntimeException('Request answered by gantara_isolation');
		throw $this->refusal;
	}
}
