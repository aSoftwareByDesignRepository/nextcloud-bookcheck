<?php

declare(strict_types=1);

namespace OCA\BookCheck\Middleware;

use OCA\BookCheck\Exception\AccessDeniedException;
use OCA\BookCheck\Service\AccessControlService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * FM-01/AC-01-1/AC-01-4/SEC-10: access door on every BookCheck controller.
 * Denial is uniform 404 (no existence oracle, no "access denied" leak).
 */
class AccessDoorMiddleware extends Middleware {
	public function __construct(
		private IUserSession $userSession,
		private AccessControlService $access,
		private IRequest $request,
	) {
	}

	public function beforeController($controller, $methodName): void {
		$class = is_object($controller) ? get_class($controller) : '';
		if (!str_starts_with($class, 'OCA\\BookCheck\\Controller\\')) {
			return;
		}
		$user = $this->userSession->getUser();
		if ($user === null) {
			return; // framework handles unauthenticated -> login
		}
		if ($this->access->canUseApp($user->getUID())) {
			return;
		}
		throw new AccessDeniedException();
	}

	public function afterException($controller, $methodName, \Exception $exception): Response {
		if (!$exception instanceof AccessDeniedException) {
			throw $exception;
		}
		$class = is_object($controller) ? get_class($controller) : '';
		if (str_contains($class, 'PageController')) {
			return new NotFoundResponse();
		}
		return new JSONResponse([
			'ok' => false,
			'success' => false,
			'error' => 'not_found',
			'message' => 'Not found.',
			'fields' => (object)[],
		], 404);
	}
}
