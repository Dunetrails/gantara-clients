<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\Middleware;

use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\OCSController;

/**
 * A Polls or Tables request refused by one of this app's middlewares, with the answer to give.
 * The same answer is used for an account the user may not see and for one that does not exist,
 * so the two cannot be told apart.
 */
class Refusal extends \Exception {
	/**
	 * @param array<string, mixed> $data
	 */
	public function __construct(
		public readonly int $status,
		public readonly array $data,
	) {
		parent::__construct('Request refused by gantara_isolation');
	}

	/** OCS controllers get a DataResponse, which core wraps in the OCS envelope; others JSON. */
	public function response(mixed $controller): Response {
		return $controller instanceof OCSController
			? new DataResponse($this->data, $this->status)
			: new JSONResponse($this->data, $this->status);
	}
}
