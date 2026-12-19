<?php

declare(strict_types=1);

namespace OCA\BookCheck\Middleware\Attribute;

use Attribute;

/**
 * Per-route throttle declaration (INV-2).
 *
 * Both dimensions are always applied: the authenticated principal (when a
 * user is present) AND the caller's IP subnet, so rotating a token or a
 * claimed identity cannot multiply the cap.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Throttle {
	public function __construct(
		public readonly string $bucket,
		public readonly int $userLimit = 60,
		public readonly int $userPeriod = 60,
		public readonly int $ipLimit = 120,
		public readonly int $ipPeriod = 60,
	) {
	}
}
