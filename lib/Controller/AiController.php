<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\Service\AccessControlService;
use OCA\BookCheck\Service\AiService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * FM-20 AI API and the public guide-share page.
 *
 * Server routes fail closed when no TaskProcessing provider exists; the guest
 * page is token-gated, noindex/no-store/no-referrer, script-free and returns
 * one uniform 404 for unknown/expired/revoked/source-lost tokens.
 */
class AiController extends Controller
{
	public function __construct(
		IRequest $request,
		private AiService $ai,
		private AccessControlService $access,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function availability(): DataResponse
	{
		return $this->wrap(fn() => ['availability' => $this->ai->availability($this->uid())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'ai-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function giveConsent(): DataResponse
	{
		return $this->wrap(function (): array {
			$feature = (string)$this->request->getParam('feature', '');
			return ['consent' => $this->ai->giveConsent($this->uid(), $feature)];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'ai-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function acknowledge(): DataResponse
	{
		return $this->wrap(function (): array {
			$this->requireAdmin();
			return ['ack' => $this->ai->acknowledge($this->uid())];
		});
	}

	#[NoAdminRequired]
	public function features(): DataResponse
	{
		return $this->wrap(function (): array {
			$this->requireAdmin();
			return ['features' => $this->ai->features()];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'ai-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function saveFeatures(): DataResponse
	{
		return $this->wrap(function (): array {
			$this->requireAdmin();
			$input = $this->request->getParams();
			unset($input['_route'], $input['_method']);
			return ['features' => $this->ai->saveFeatures($this->uid(), $input)];
		});
	}

	#[NoAdminRequired]
	public function usage(): DataResponse
	{
		return $this->wrap(fn() => ['usage' => $this->ai->usage($this->uid()), 'budget' => $this->ai->budgetStatus($this->uid())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'ai-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function estimateGuide(int $bookId): DataResponse
	{
		return $this->wrap(fn() => ['estimate' => $this->ai->buildGuide($this->uid(), $bookId, false)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'ai-write', userLimit: 5, userPeriod: 60, ipLimit: 10, ipPeriod: 60)]
	public function buildGuide(int $bookId): DataResponse
	{
		return $this->wrap(fn() => ['job' => $this->ai->buildGuide($this->uid(), $bookId, true)]);
	}

	#[NoAdminRequired]
	public function getGuide(int $bookId): DataResponse
	{
		return $this->wrap(fn() => ['guide' => $this->ai->guide($this->uid(), $bookId)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'ai-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function recap(int $bookId): DataResponse
	{
		return $this->wrap(fn() => ['recap' => $this->ai->recap($this->uid(), $bookId)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'ai-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function ask(int $bookId): DataResponse
	{
		return $this->wrap(function () use ($bookId): array {
			$question = (string)$this->request->getParam('question', '');
			return ['answer' => $this->ai->ask($this->uid(), $bookId, $question)];
		});
	}

	#[NoAdminRequired]
	public function job(int $jobId): DataResponse
	{
		return $this->wrap(fn() => ['job' => $this->ai->jobStatus($this->uid(), $jobId)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'ai-write', userLimit: 30, userPeriod: 60, ipLimit: 60, ipPeriod: 60)]
	public function processJob(int $jobId): DataResponse
	{
		return $this->wrap(fn() => ['process' => $this->ai->processJobs($this->uid(), $jobId, 1), 'job' => $this->ai->jobStatus($this->uid(), $jobId)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'ai-write', userLimit: 30, userPeriod: 60, ipLimit: 60, ipPeriod: 60)]
	public function cancelJob(int $jobId): DataResponse
	{
		return $this->wrap(fn() => ['job' => $this->ai->cancelJob($this->uid(), $jobId)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'ai-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function createShare(int $bookId): DataResponse
	{
		return $this->wrap(function () use ($bookId): array {
			$days = $this->request->getParam('expiryDays', 30);
			return ['share' => $this->ai->shareGuide($this->uid(), $bookId, is_numeric($days) ? (int)$days : 30)];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'ai-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function revokeShare(int $shareId): DataResponse
	{
		return $this->wrap(function () use ($shareId): array {
			$this->ai->revokeShare($this->uid(), $shareId);
			return ['revoked' => true];
		});
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'ai-share', userLimit: 30, ipLimit: 60)]
	public function guideShare(string $token): Response
	{
		$resolved = $this->ai->resolveShare($token);
		if ($resolved === null) {
			// Uniform 404: unknown, expired, revoked and source-lost look alike.
			$response = new TemplateResponse('core', '404', [], 'guest');
			$response->setStatus(Http::STATUS_NOT_FOUND);
			$response->addHeader('X-Robots-Tag', 'noindex, nofollow');
			$response->addHeader('Cache-Control', 'no-store');
			$response->addHeader('Referrer-Policy', 'no-referrer');
			return $response;
		}
		$response = new TemplateResponse(Application::APP_ID, 'pages/guide-share', [
			'guide' => $resolved['guide'],
			'title' => $resolved['title'],
			'authors' => $resolved['authors'],
			'expiresAt' => $resolved['expiresAt'],
		], 'guest');
		$response->addHeader('X-Robots-Tag', 'noindex, nofollow');
		$response->addHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
		$response->addHeader('Pragma', 'no-cache');
		$response->addHeader('Referrer-Policy', 'no-referrer');
		$response->addHeader('X-Frame-Options', 'DENY');
		$csp = new ContentSecurityPolicy();
		$csp->addAllowedImageDomain("'self'");
		$csp->addAllowedImageDomain('data:');
		$csp->addAllowedStyleDomain("'self'");
		$csp->addAllowedFontDomain("'self'");
		$response->setContentSecurityPolicy($csp);
		return $response;
	}

	private function requireAdmin(): void
	{
		if (!$this->access->isAppAdmin($this->uid())) {
			throw new ForbiddenException('BookCheck app admin access is required.');
		}
	}

	private function uid(): string
	{
		$uid = (string)($this->userId ?? '');
		if ($uid === '') {
			throw new NotFoundException();
		}
		return $uid;
	}

	private function wrap(callable $fn): DataResponse
	{
		try {
			return new DataResponse(array_merge(['ok' => true], $fn()));
		} catch (ValidationException $e) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'validation_error',
				'message' => $e->getMessage(), 'fields' => (object)$e->getFields(),
			], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (ForbiddenException $e) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'forbidden',
				'message' => $e->getMessage(), 'fields' => (object)$e->getFields(),
			], Http::STATUS_FORBIDDEN);
		} catch (NotFoundException) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'not_found',
				'message' => 'Not found.', 'fields' => (object)[],
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck AI API failed', ['exception' => $e]);
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'server_error',
				'message' => 'The request could not be completed.', 'fields' => (object)[],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
