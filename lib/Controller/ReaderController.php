<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\ComicReaderService;
use OCA\BookCheck\Service\ReflowableReaderService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use OCA\BookCheck\Support\ScalarValue;

/**
 * FM-05/FM-06 reading paths: sanitized EPUB chapters, comic pages, honest
 * fallbacks. Every call re-resolves the book file for the requesting user.
 */
class ReaderController extends Controller
{
	public function __construct(
		IRequest $request,
		private ReflowableReaderService $reader,
		private ComicReaderService $comics,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function toc(string $bookId): DataResponse
	{
		return $this->wrap(fn() => ['toc' => $this->reader->toc($this->uid(), $this->id($bookId))]);
	}

	#[NoAdminRequired]
	public function chapter(string $bookId): DataResponse
	{
		return $this->wrap(function () use ($bookId) {
			$href = $this->request->getParam('href');
			if (!is_string($href) || trim($href) === '') {
				throw new ValidationException('Choose a chapter.', ['href' => 'required']);
			}
			return ['chapter' => $this->reader->chapter(
				$this->uid(),
				$this->id($bookId),
				$href,
				ScalarValue::string($this->request->getParam('theme', 'light')),
				ScalarValue::int($this->request->getParam('fontSize', 18)) ?? 0,
				ScalarValue::float($this->request->getParam('lineHeight', 1.6)) ?? 0.0,
				ScalarValue::string($this->request->getParam('fontFamily', 'serif')),
				ScalarValue::string($this->request->getParam('justify', '0')) === '1',
			)];
		});
	}

	#[NoAdminRequired]
	public function comicPages(string $bookId): DataResponse
	{
		return $this->wrap(fn() => ['pages' => $this->comics->pages($this->uid(), $this->id($bookId))]);
	}

	#[NoAdminRequired]
	public function comicPage(string $bookId, string $index): Http\Response
	{
		try {
			if (!ctype_digit($index)) {
				throw new NotFoundException();
			}
			$page = $this->comics->page($this->uid(), $this->id($bookId), (int)$index);
			return new DataDisplayResponse($page['bytes'], Http::STATUS_OK, [
				'Content-Type' => $page['mime'],
				'Cache-Control' => 'private, max-age=60',
				'X-Content-Type-Options' => 'nosniff',
			]);
		} catch (NotFoundException) {
			return new JSONResponse(['ok' => false, 'error' => 'not_found', 'message' => 'Not found.'], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck comic page failed', ['exception' => $e]);
			return new JSONResponse(['ok' => false, 'error' => 'not_found', 'message' => 'Not found.'], Http::STATUS_NOT_FOUND);
		}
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
			$this->logger->error('BookCheck reader failed', ['exception' => $e]);
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'server_error',
				'message' => 'This book could not be opened. Try again or download the file.',
				'fields' => (object)[],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
