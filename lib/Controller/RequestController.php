<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\ConflictException;
use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\RequestService;
use OCA\BookCheck\Util\RequestStateMachine;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use OCA\BookCheck\Support\ScalarValue;

/**
 * FM-16: request queue API. Ordinary requesters never see connector/release
 * data (none is exposed here at all); moderation needs App Admin.
 */
class RequestController extends Controller
{
	public function __construct(
		IRequest $request,
		private RequestService $requests,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(): DataResponse
	{
		return $this->wrap(function () {
			$scope = ScalarValue::string($this->request->getParam('scope', 'mine'));
			$state = $this->request->getParam('state');
			$limit = $this->request->getParam('limit', '50');
			return ['requests' => $this->requests->listForUser(
				$this->uid(),
				$scope === 'all',
				is_string($state) && $state !== '' ? $state : null,
				is_numeric($limit) ? (int)$limit : 50,
			)];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'request-create', userLimit: 30, userPeriod: 60, ipLimit: 60, ipPeriod: 60)]
	public function create(): DataResponse
	{
		return $this->wrap(fn() => ['request' => $this->requests->create($this->uid(), [
			'title' => $this->request->getParam('title', ''),
			'author' => $this->request->getParam('author', ''),
			'isbn' => $this->request->getParam('isbn', ''),
			'medium' => $this->request->getParam('medium', 'ebook'),
			'language' => $this->request->getParam('language', 'en'),
			'note' => $this->request->getParam('note', ''),
			'bookId' => $this->request->getParam('bookId'),
			'destinationLibraryId' => $this->request->getParam('destinationLibraryId'),
		])]);
	}

	#[NoAdminRequired]
	public function show(string $requestId): DataResponse
	{
		return $this->wrap(fn() => ['request' => $this->requests->get($this->uid(), $this->id($requestId))]);
	}

	#[NoAdminRequired]
	public function join(string $requestId): DataResponse
	{
		return $this->wrap(fn() => ['request' => $this->requests->join($this->uid(), $this->id($requestId))]);
	}

	#[NoAdminRequired]
	public function leave(string $requestId): DataResponse
	{
		return $this->wrap(function () use ($requestId) {
			$this->requests->leave($this->uid(), $this->id($requestId));
			return ['left' => true];
		});
	}

	#[NoAdminRequired]
	public function approve(string $requestId): DataResponse
	{
		return $this->wrap(fn() => ['request' => $this->requests->transition(
			$this->uid(), $this->id($requestId), RequestStateMachine::APPROVED,
			(ScalarValue::string($this->request->getParam('note')) ?: null),
		)]);
	}

	#[NoAdminRequired]
	public function reject(string $requestId): DataResponse
	{
		return $this->wrap(fn() => ['request' => $this->requests->transition(
			$this->uid(), $this->id($requestId), RequestStateMachine::REJECTED,
			(ScalarValue::string($this->request->getParam('note')) ?: null),
		)]);
	}

	#[NoAdminRequired]
	public function cancel(string $requestId): DataResponse
	{
		return $this->wrap(fn() => ['request' => $this->requests->transition(
			$this->uid(), $this->id($requestId), RequestStateMachine::CANCELLED,
		)]);
	}

	#[NoAdminRequired]
	public function close(string $requestId): DataResponse
	{
		return $this->wrap(function () use ($requestId) {
			$bookId = $this->request->getParam('bookId');
			if (!is_numeric($bookId)) {
				throw new ValidationException('Choose the book that fulfills this request.', ['bookId' => 'invalid']);
			}
			return ['request' => $this->requests->closeAgainstBook($this->uid(), $this->id($requestId), (int)$bookId)];
		});
	}

	#[NoAdminRequired]
	public function destroy(string $requestId): DataResponse
	{
		return $this->wrap(function () use ($requestId) {
			$this->requests->deleteSettled($this->uid(), $this->id($requestId));
			return ['deleted' => true];
		});
	}

	private function id(string $raw): int
	{
		if (!ctype_digit($raw) || (int)$raw < 1) {
			throw new NotFoundException();
		}
		return (int)$raw;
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
				'ok' => false, 'success' => false, 'error' => 'request_forbidden',
				'message' => $e->getMessage(), 'fields' => (object)[],
			], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'conflict',
				'message' => $e->getMessage(), 'fields' => (object)[], 'conflict' => $e->getPayload(),
			], Http::STATUS_CONFLICT);
		} catch (NotFoundException) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'not_found',
				'message' => 'Not found.', 'fields' => (object)[],
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck request API failed', ['exception' => $e]);
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'server_error',
				'message' => 'Something went wrong. Please try again.', 'fields' => (object)[],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
