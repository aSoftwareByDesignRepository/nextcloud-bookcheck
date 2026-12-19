<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\ExternalRefService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * FM-28: contextual references to sibling Check apps (provenance snapshots).
 */
class ExternalRefController extends Controller
{
	public function __construct(
		IRequest $request,
		private ExternalRefService $refs,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(string $bookId): DataResponse
	{
		return $this->wrap(fn() => ['references' => $this->refs->listForBook($this->uid(), $this->id($bookId))]);
	}

	#[NoAdminRequired]
	public function create(string $bookId): DataResponse
	{
		return $this->wrap(function () use ($bookId) {
			$input = [
				'sourceApp' => $this->request->getParam('sourceApp', ''),
				'sourceRef' => $this->request->getParam('sourceRef', ''),
				'displayLabel' => $this->request->getParam('displayLabel', ''),
				'urlSnapshot' => $this->request->getParam('urlSnapshot'),
			];
			return ['reference' => $this->refs->addForBook($this->uid(), $this->id($bookId), $input)];
		});
	}

	#[NoAdminRequired]
	public function destroy(string $refId): DataResponse
	{
		return $this->wrap(function () use ($refId) {
			$this->refs->delete($this->uid(), $this->id($refId));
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
				'ok' => false,
				'success' => false,
				'error' => 'validation_error',
				'message' => $e->getMessage(),
				'fields' => (object)$e->getFields(),
			], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (NotFoundException) {
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'not_found',
				'message' => 'Not found.',
				'fields' => (object)[],
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck external reference API failed', ['exception' => $e]);
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'server_error',
				'message' => 'Something went wrong. Please try again.',
				'fields' => (object)[],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
