<?php

declare(strict_types=1);

namespace OCA\BookCheck\Middleware;

use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;

/**
 * INV-2: dual-dimension throttling for auth surfaces and expensive routes.
 *
 * The Nextcloud framework attributes only apply one dimension per request
 * (user OR IP). BookCheck applies both through the same shared ILimiter:
 * a cap keyed only on a claim/token the attacker can rotate is not a bound.
 */
class ThrottleMiddleware extends Middleware {
	public function __construct(
		private IRequest $request,
		private IUserSession $userSession,
		private ILimiter $limiter,
	) {
	}

	public function beforeController($controller, $methodName): void {
		$class = is_object($controller) ? get_class($controller) : '';
		if (!str_starts_with($class, 'OCA\\BookCheck\\Controller\\')) {
			return;
		}
		$reflection = new \ReflectionMethod($controller, $methodName);
		$attributes = $reflection->getAttributes(Throttle::class);
		if ($attributes === []) {
			return;
		}
		$throttle = $attributes[0]->newInstance();
		$identifier = $class . '::' . $methodName . ':' . $throttle->bucket;
		$user = $this->userSession->getUser();
		if ($user !== null) {
			$this->limiter->registerUserRequest($identifier . ':user', $throttle->userLimit, $throttle->userPeriod, $user);
		}
		// Always apply the IP dimension, authenticated or not.
		$this->limiter->registerAnonRequest($identifier . ':ip', $throttle->ipLimit, $throttle->ipPeriod, $this->request->getRemoteAddress());
	}

	public function afterException($controller, $methodName, \Exception $exception): Response {
		if (!$exception instanceof IRateLimitExceededException) {
			throw $exception;
		}
		$response = new JSONResponse([
			'ok' => false,
			'success' => false,
			'error' => 'rate_limited',
			'message' => 'Too many requests. Please wait a moment and try again.',
			'fields' => (object)[],
		], 429);
		$response->addHeader('Retry-After', '60');
		return $response;
	}
}
