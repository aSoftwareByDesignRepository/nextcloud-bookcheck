<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\Service\AccessControlService;
use OCA\BookCheck\Service\FileAccessService;
use OCA\BookCheck\Service\IntegrationPermissionService;
use OCA\BookCheck\Service\KoboService;
use OCA\BookCheck\Service\KoboTokenService;
use OCA\BookCheck\Service\StreamResponseFactory;
use OCA\BookCheck\Service\TempFileDownloadResponse;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Security\RateLimiting\ILimiter;

/**
 * FM-12: public Kobo protocol endpoints under /kobo/{token}/v1/...
 *
 * No session is created and no cookie is read. Every request resolves the
 * bearer-like token to exactly one user, then re-checks the access door and
 * the `kobo_sync` permission. All failures collapse to one uniform 404.
 */
class KoboController extends Controller
{
	public function __construct(
		IRequest $request,
		private KoboTokenService $tokens,
		private KoboService $kobo,
		private AccessControlService $access,
		private IntegrationPermissionService $permissions,
		private IUserManager $users,
		private ILimiter $limiter,
		private StreamResponseFactory $streams,
		private IURLGenerator $urlGenerator,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo', userLimit: 240, ipLimit: 480)]
	public function initialization(string $token): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		$base = $this->kobo->koboBase($token);
		$imageHost = rtrim($this->urlGenerator->getAbsoluteURL('/'), '/');
		return new JSONResponse([
			'Resources' => [
				'account_page' => $base . '/v1/user/profile',
				'add_card' => $base . '/v1/user/profile',
				'aura_partners' => $base . '/v1/deals',
				'blackstone_header' => $imageHost . '/index.php/apps/bookcheck/img/app.svg',
				'configuration' => $base . '/v1/configuration',
				'deals' => $base . '/v1/deals',
				'image_host' => $imageHost,
				'image_url_quality_template' => $base . '/v1/library/{ImageId}/{Width}/{Height}/{Quality}/{IsGreyscale}/image.jpg',
				'image_url_template' => $base . '/v1/library/{ImageId}/{Width}/{Height}/false/image.jpg',
				'library_sync' => $base . '/v1/library/sync',
				'loyalty_benefits' => $base . '/v1/user/loyalty_benefits',
				'reading_state' => $base . '/v1/library/{RevisionId}/state',
				'recommendations' => $base . '/v1/deals',
				'store_home' => $base . '/v1/store',
				'wishlist' => $base . '/v1/user/wishlist',
			],
			'Headers' => new \stdClass(),
		]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo-auth', userLimit: 60, ipLimit: 120)]
	public function authDevice(string $token): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		return new JSONResponse([
			'token' => $token,
			'deviceid' => (int)$device['id'],
		]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo-auth', userLimit: 60, ipLimit: 120)]
	public function authDeviceRefresh(string $token): Response
	{
		return $this->authDevice($token);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo', userLimit: 240, ipLimit: 480)]
	public function librarySync(string $token): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		$userId = (string)$device['user_id'];
		$syncToken = $this->request->getParam('sync_token');
		$payload = $this->kobo->syncLibrary($userId, $device, $token, is_string($syncToken) ? $syncToken : null);
		$this->tokens->touch((int)$device['id'], true);
		return new JSONResponse($payload);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo', userLimit: 240, ipLimit: 480)]
	public function metadata(string $token, string $uuid): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		try {
			return new JSONResponse($this->kobo->metadata((string)$device['user_id'], $uuid, $token));
		} catch (NotFoundException) {
			return $this->notFound();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo-cover', userLimit: 240, ipLimit: 480)]
	public function coverQuality(string $token, string $uuid, string $imageId, int $width, int $height, string $quality, string $isGreyscale): Response
	{
		return $this->cover($token, $uuid, $imageId, $width, $height, $isGreyscale);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo-cover', userLimit: 240, ipLimit: 480)]
	public function cover(string $token, string $uuid, string $imageId, int $width, int $height, string $isGreyscale): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		try {
			$cover = $this->kobo->cover((string)$device['user_id'], $uuid);
		} catch (NotFoundException) {
			return $this->notFound();
		}
		if ($cover === null) {
			return $this->notFound();
		}
		return new DataDisplayResponse($cover['bytes'], Http::STATUS_OK, [
			'Content-Type' => $cover['mime'],
			'Cache-Control' => 'private, max-age=300',
			'X-Content-Type-Options' => 'nosniff',
		]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo-download', userLimit: 60, ipLimit: 120)]
	public function download(string $token, string $uuid): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		try {
			$delivery = $this->kobo->deliver((string)$device['user_id'], $device, $uuid);
		} catch (NotFoundException) {
			return $this->notFound();
		}
		if ($delivery['response'] === 'temp' && isset($delivery['tempPath'])) {
			return new TempFileDownloadResponse($delivery['tempPath'], $delivery['filename'], 'application/epub+zip');
		}
		$file = $delivery['file'];
		return $this->streams->createFromFile(
			$file,
			$this->request->getHeader('Range') ?: null,
			$this->request->getHeader('If-None-Match') ?: null,
			$this->request->getHeader('If-Range') ?: null,
		);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo-state', userLimit: 240, ipLimit: 480)]
	public function getState(string $token, string $uuid): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		try {
			return new JSONResponse($this->kobo->readingState((string)$device['user_id'], $uuid));
		} catch (NotFoundException) {
			return $this->notFound();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo-state', userLimit: 240, ipLimit: 480)]
	public function putState(string $token, string $uuid): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		$body = $this->jsonBody();
		if (!is_array($body)) {
			return $this->notFound();
		}
		// A device may address the state by URL uuid; make the body agree.
		if (!isset($body['EntitlementId']) && !isset($body['ReadingStates']) && !isset($body['UUID'])) {
			$body['EntitlementId'] = $uuid;
		}
		try {
			return new JSONResponse($this->kobo->pushReadingState((string)$device['user_id'], $device, $body));
		} catch (NotFoundException) {
			return $this->notFound();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo-state', userLimit: 240, ipLimit: 480)]
	public function ratings(string $token, string $uuid): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		$body = $this->jsonBody();
		$rating = is_array($body) ? ($body['Rating'] ?? $body['rating'] ?? 0) : 0;
		if (!is_numeric($rating)) {
			return $this->notFound();
		}
		try {
			return new JSONResponse($this->kobo->rate((string)$device['user_id'], $uuid, (int)$rating));
		} catch (NotFoundException) {
			return $this->notFound();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo-state', userLimit: 240, ipLimit: 480)]
	public function ratingsUpdate(string $token, string $uuid): Response
	{
		return $this->ratings($token, $uuid);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo', userLimit: 120, ipLimit: 240)]
	public function tags(string $token): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		return new JSONResponse(['tags' => $this->kobo->tags((string)$device['user_id'])]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo', userLimit: 120, ipLimit: 240)]
	public function createTag(string $token): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		$body = $this->jsonBody();
		$name = is_array($body) ? ($body['Name'] ?? $body['name'] ?? '') : '';
		if (!is_string($name) || trim($name) === '') {
			return $this->notFound();
		}
		return new JSONResponse(['tag' => $this->kobo->createTag((string)$device['user_id'], $name)]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo', userLimit: 120, ipLimit: 240)]
	public function deleteTag(string $token, string $tagId): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		try {
			$this->kobo->deleteTag((string)$device['user_id'], $tagId);
		} catch (NotFoundException) {
			return $this->notFound();
		}
		return new JSONResponse(['deleted' => true]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo', userLimit: 240, ipLimit: 480)]
	public function deleteBook(string $token, string $uuid): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		// Removing from the device only drops the device state; the library
		// entry and the user's progress stay untouched.
		$this->kobo->forgetDelivered((string)$device['user_id'], (int)$device['id'], $uuid);
		return new JSONResponse(['deleted' => true]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo-analytics', userLimit: 120, ipLimit: 240)]
	public function analytics(string $token): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		$body = $this->jsonBody();
		$events = is_array($body) && isset($body['events']) && is_array($body['events'])
			? $body['events']
			: (is_array($body) ? $body : []);
		return new JSONResponse($this->kobo->analytics((string)$device['user_id'], $device, $events));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo', userLimit: 120, ipLimit: 240)]
	public function profile(string $token): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		return new JSONResponse(['user' => ['id' => (string)$device['user_id']]]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo', userLimit: 120, ipLimit: 240)]
	public function configuration(string $token): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		return new JSONResponse(['features' => new \stdClass()]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo', userLimit: 120, ipLimit: 240)]
	public function loyalty(string $token): Response
	{
		return $this->empty($token);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo', userLimit: 120, ipLimit: 240)]
	public function wishlist(string $token): Response
	{
		return $this->empty($token);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'kobo', userLimit: 120, ipLimit: 240)]
	public function deals(string $token): Response
	{
		return $this->empty($token);
	}

	private function empty(string $token): Response
	{
		$device = $this->authorize($token);
		if ($device === null) {
			return $this->notFound();
		}
		return new JSONResponse(new \stdClass());
	}

	/** @return array<string,mixed>|null */
	private function authorize(string $token): ?array
	{
		$device = $this->tokens->resolveToken($token);
		if ($device === null) {
			return null;
		}
		$userId = (string)$device['user_id'];
		$user = $this->users->get($userId);
		if ($user === null || !$user->isEnabled()) {
			return null;
		}
		if (!$this->access->canUseApp($userId)) {
			return null;
		}
		if (!$this->permissions->isAllowed($userId, IntegrationPermissionService::KOBO)) {
			return null;
		}
		$prefs = $this->kobo->prefs($userId);
		if (!(bool)$prefs['syncEnabled']) {
			return null;
		}
		$this->tokens->touch((int)$device['id']);
		// Per-token dimension on top of the route's per-IP throttle (INV-2).
		$this->limiter->registerAnonRequest(
			'bookcheck:kobo:token:' . substr(hash('sha256', $token), 0, 16),
			240,
			60,
			$this->request->getRemoteAddress(),
		);
		return $device;
	}

	/** @return array<string,mixed>|null */
	private function jsonBody(): ?array
	{
		// Nextcloud decodes an application/json body into request params
		// (Request::decodeContent); getContent() itself is protected.
		$params = $this->request->getParams();
		unset($params['_route'], $params['_method']);
		return $params === [] ? null : $params;
	}

	private function notFound(): JSONResponse
	{
		return new JSONResponse([
			'success' => false,
			'error' => 'NOT_FOUND',
			'message' => 'Not found.',
			'fields' => new \stdClass(),
		], Http::STATUS_NOT_FOUND);
	}
}
