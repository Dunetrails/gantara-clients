<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dunetrails
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GantaraIsolation\Middleware;

/**
 * A Talk request TalkMiddleware refuses, carrying the answer Talk itself gives in the matching
 * case (for an unknown account, the same status and error key), so a refusal and an unknown
 * account look alike.
 */
class TalkRefusal extends \Exception {
	/**
	 * @param array<string, mixed> $data
	 */
	public function __construct(
		public readonly int $status,
		public readonly array $data,
	) {
		parent::__construct('Talk request refused by gantara_isolation');
	}
}
