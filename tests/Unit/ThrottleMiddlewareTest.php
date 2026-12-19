<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OC\Security\RateLimiting\Exception\RateLimitExceededException;
use OCA\BookCheck\Controller\ThrottledFixtureController;
use OCA\BookCheck\Middleware\ThrottleMiddleware;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\RateLimiting\ILimiter;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixtures/ThrottledFixtureController.php';

final class ThrottleMiddlewareTest extends TestCase {
	private function controller(): ThrottledFixtureController {
		return new ThrottledFixtureController($this->createMock(IRequest::class));
	}

	public function testBothDimensionsAreRegisteredForAuthenticatedRequest(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getRemoteAddress')->willReturn('203.0.113.7');
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('reader');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$limiter = $this->createMock(ILimiter::class);
		$limiter->expects($this->once())->method('registerUserRequest')
			->with($this->stringContains(':user'), 5, 60, $user);
		$limiter->expects($this->once())->method('registerAnonRequest')
			->with($this->stringContains(':ip'), 9, 30, '203.0.113.7');

		$middleware = new ThrottleMiddleware($request, $session, $limiter);
		$middleware->beforeController($this->controller(), 'throttled');
	}

	public function testIpDimensionStillAppliesWithoutUser(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getRemoteAddress')->willReturn('198.51.100.9');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$limiter = $this->createMock(ILimiter::class);
		$limiter->expects($this->never())->method('registerUserRequest');
		$limiter->expects($this->once())->method('registerAnonRequest')
			->with($this->stringContains(':ip'), 9, 30, '198.51.100.9');

		$middleware = new ThrottleMiddleware($request, $session, $limiter);
		$middleware->beforeController($this->controller(), 'throttled');
	}

	public function testUnthrottledMethodRegistersNothing(): void {
		$request = $this->createMock(IRequest::class);
		$session = $this->createMock(IUserSession::class);
		$limiter = $this->createMock(ILimiter::class);
		$limiter->expects($this->never())->method('registerUserRequest');
		$limiter->expects($this->never())->method('registerAnonRequest');

		$middleware = new ThrottleMiddleware($request, $session, $limiter);
		$middleware->beforeController($this->controller(), 'plain');
	}

	public function testRateLimitExceededRenders429WithRetryAfter(): void {
		$middleware = new ThrottleMiddleware(
			$this->createMock(IRequest::class),
			$this->createMock(IUserSession::class),
			$this->createMock(ILimiter::class),
		);
		$response = $middleware->afterException($this->controller(), 'throttled', new RateLimitExceededException());
		$this->assertSame(429, $response->getStatus());
		$this->assertSame('60', $response->getHeaders()['Retry-After']);
	}

	public function testOtherExceptionsAreRethrown(): void {
		$middleware = new ThrottleMiddleware(
			$this->createMock(IRequest::class),
			$this->createMock(IUserSession::class),
			$this->createMock(ILimiter::class),
		);
		$this->expectException(\RuntimeException::class);
		$middleware->afterException($this->controller(), 'throttled', new \RuntimeException('boom'));
	}
}
