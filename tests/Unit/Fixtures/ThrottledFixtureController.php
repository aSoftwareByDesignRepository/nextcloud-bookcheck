<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCP\AppFramework\Controller;
use OCP\IRequest;

/**
 * Test fixture: a controller in the app namespace so ThrottleMiddleware's
 * namespace guard treats it like a real BookCheck controller.
 */
final class ThrottledFixtureController extends Controller {
	public function __construct(IRequest $request) {
		parent::__construct('bookcheck', $request);
	}

	#[Throttle(bucket: 'fixture', userLimit: 5, userPeriod: 60, ipLimit: 9, ipPeriod: 30)]
	public function throttled(): void {
	}

	public function plain(): void {
	}
}
