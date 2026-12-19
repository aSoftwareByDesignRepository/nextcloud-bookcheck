<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\Service\BookService;
use OCA\BookCheck\Service\CollectionService;
use OCA\BookCheck\Service\LibraryService;
use OCA\BookCheck\Service\MergeService;
use OCA\BookCheck\Support\ScalarValue;
use OCA\BookCheck\Util\BulkMetadataEdit;
use OCA\BookCheck\Util\ReadingStatus;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * FM-03/FM-04/FM-09: book-level management and bounded bulk operations.
 * Every action is owner-scoped, never touches Nextcloud Files, and reports
 * per-item results instead of failing a whole batch.
 */
class BookActionsController extends Controller {
	private const MAX_BULK = 200;

	public function __construct(
		IRequest $request,
		private BookService $books,
		private LibraryService $libraries,
		private CollectionService $collections,
		private MergeService $merges,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'book-edit', userLimit: 60, userPeriod: 60, ipLimit: 120, ipPeriod: 60)]
	public function update(int $bookId): DataResponse {
		return $this->wrap(function () use ($bookId) {
			$fields = [];
			foreach (['title', 'authors', 'status'] as $key) {
				if ($this->request->getParam($key) !== null) {
					$fields[$key] = $this->request->getParam($key);
				}
			}
			return ['book' => $this->books->updateBook($this->uid(), $bookId, $fields)];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'book-edit', userLimit: 60, userPeriod: 60, ipLimit: 120, ipPeriod: 60)]
	public function destroy(int $bookId): DataResponse {
		return $this->wrap(function () use ($bookId) {
			$this->books->hideBook($this->uid(), $bookId);
			return ['removed' => true];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'book-bulk', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function bulk(): DataResponse {
		return $this->wrap(function () {
			$action = ScalarValue::string($this->request->getParam('action', ''));
			$bookIds = $this->bookIds();
			$allowed = ['add-to-collection', 'hide', 'restore', 'rescan', 'set-status', 'edit-metadata'];
			if (!in_array($action, $allowed, true)) {
				throw new ValidationException('Choose a valid action.', ['action' => 'invalid']);
			}
			$collectionId = 0;
			if ($action === 'add-to-collection') {
				$raw = $this->request->getParam('collectionId');
				$collectionId = is_numeric($raw) ? (int)$raw : 0;
				if ($collectionId < 1) {
					throw new ValidationException('Choose a collection.', ['collectionId' => 'invalid']);
				}
			}
			$editOps = [];
			if ($action === 'edit-metadata') {
				$editOps = $this->metadataOps();
			}
			$status = '';
			if ($action === 'set-status') {
				$status = ScalarValue::string($this->request->getParam('status'));
				if (!ReadingStatus::isValid($status)) {
					throw new ValidationException('Choose a valid reading status.', ['status' => 'invalid']);
				}
			}

			$results = [];
			$scans = [];
			foreach ($bookIds as $bookId) {
				try {
					$book = $this->books->getBook($this->uid(), $bookId);
					switch ($action) {
						case 'add-to-collection':
							$this->collections->addItem($this->uid(), $collectionId, (int)$book['fileId']);
							break;
						case 'hide':
							$this->books->hideBook($this->uid(), $bookId);
							break;
						case 'restore':
							$this->books->restoreBook($this->uid(), $bookId);
							break;
						case 'set-status':
							$this->books->updateBook($this->uid(), $bookId, ['status' => $status]);
							break;
						case 'edit-metadata':
							$edited = BulkMetadataEdit::apply(
								(string)$book['title'],
								is_array($book['authors'] ?? null) ? $book['authors'] : [],
								(string)$book['status'],
								$editOps,
							);
							if ($edited['changed'] !== []) {
								$patch = [];
								if ($edited['title'] !== null) { $patch['title'] = $edited['title']; }
								if ($edited['authors'] !== null) { $patch['authors'] = $edited['authors']; }
								if ($edited['status'] !== null) { $patch['status'] = $edited['status']; }
								$this->books->updateBook($this->uid(), $bookId, $patch);
							}
							$changedFields = $edited['changed'];
							break;
						case 'rescan':
							$libraryId = (int)$book['libraryId'];
							if (!isset($scans[$libraryId])) {
								$scans[$libraryId] = $this->libraries->scanLibrary($this->uid(), $libraryId, 200);
							}
							break;
					}
					$results[] = ['bookId' => $bookId, 'ok' => true, 'changed' => $changedFields ?? []];
				} catch (NotFoundException) {
					// Missing and foreign ids collapse to the same per-item result.
					$results[] = ['bookId' => $bookId, 'ok' => false, 'error' => 'not_found'];
				} catch (ForbiddenException) {
					$results[] = ['bookId' => $bookId, 'ok' => false, 'error' => 'forbidden'];
				} catch (ValidationException $e) {
					$results[] = ['bookId' => $bookId, 'ok' => false, 'error' => 'validation', 'message' => $e->getMessage()];
				} catch (\Throwable $e) {
					$this->logger->error('BookCheck bulk action failed', ['action' => $action, 'bookId' => $bookId, 'exception' => $e]);
					$results[] = ['bookId' => $bookId, 'ok' => false, 'error' => 'server_error'];
				}
			}
			$ok = count(array_filter($results, static fn(array $r): bool => $r['ok']));
			return [
				'action' => $action,
				'results' => $results,
				'summary' => ['ok' => $ok, 'failed' => count($results) - $ok],
				'scans' => array_values($scans),
			];
		});
	}

	#[NoAdminRequired]
	public function previewMerge(int $bookId): DataResponse {
		return $this->wrap(fn() => $this->merges->preview($this->uid(), $bookId, $this->dropBookIds()));
	}

	/**
	 * One-way door: deletes the dropped records from BookCheck after moving
	 * their data. Requires the typed confirmation, enforced server-side too.
	 */
	#[NoAdminRequired]
	#[Throttle(bucket: 'book-merge', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function merge(int $bookId): DataResponse {
		return $this->wrap(function () use ($bookId) {
			$confirm = ScalarValue::string($this->request->getParam('confirm', ''));
			if ($confirm !== 'MERGE') {
				throw new ValidationException('Type MERGE to confirm that the other records are removed.', ['confirm' => 'invalid']);
			}
			return $this->merges->merge($this->uid(), $bookId, $this->dropBookIds());
		});
	}

	/** @return list<int> */
	private function dropBookIds(): array {
		$raw = $this->request->getParam('dropBookIds');
		if (is_string($raw) && $raw !== '') {
			$raw = explode(',', $raw);
		}
		if (!is_array($raw)) {
			throw new ValidationException('Choose at least one duplicate record to merge.', ['dropBookIds' => 'required']);
		}
		$ids = [];
		foreach ($raw as $value) {
			if (is_int($value)) {
				$ids[] = $value;
			} elseif (is_string($value) && ctype_digit($value)) {
				$ids[] = (int)$value;
			}
		}
		return $ids;
	}

	/**
	 * Validate bulk metadata operations. Literal only (no regex), bounded.
	 *
	 * @return array<string,string>
	 */
	private function metadataOps(): array {
		$ops = [];
		foreach (['titleFind', 'titleReplace', 'addAuthor', 'replaceAuthorFrom', 'replaceAuthorTo'] as $key) {
			$value = trim(mb_substr(ScalarValue::string($this->request->getParam($key)), 0, 255));
			if ($value !== '') {
				$ops[$key] = $value;
			}
		}
		$status = trim(ScalarValue::string($this->request->getParam('status')));
		if ($status !== '') {
			if (!ReadingStatus::isValid($status)) {
				throw new ValidationException('Choose a valid reading status.', ['status' => 'invalid']);
			}
			$ops['status'] = $status;
		}
		if ($ops === []) {
			throw new ValidationException('Choose at least one change to apply.', ['edit' => 'required']);
		}
		if (isset($ops['titleReplace']) && !isset($ops['titleFind'])) {
			throw new ValidationException('Enter the text to find in titles.', ['titleFind' => 'required']);
		}
		if (isset($ops['replaceAuthorTo']) && !isset($ops['replaceAuthorFrom'])) {
			throw new ValidationException('Enter the author to replace.', ['replaceAuthorFrom' => 'required']);
		}
		return $ops;
	}

	/** @return list<int> */
	private function bookIds(): array {
		$raw = $this->request->getParam('bookIds');
		if (!is_array($raw)) {
			throw new ValidationException('Choose at least one book.', ['bookIds' => 'required']);
		}
		$ids = [];
		foreach ($raw as $value) {
			if (is_int($value)) {
				$id = $value;
			} elseif (is_string($value) && ctype_digit($value)) {
				$id = (int)$value;
			} else {
				continue;
			}
			if ($id > 0 && !in_array($id, $ids, true)) {
				$ids[] = $id;
			}
		}
		if ($ids === []) {
			throw new ValidationException('Choose at least one book.', ['bookIds' => 'required']);
		}
		if (count($ids) > self::MAX_BULK) {
			throw new ValidationException('Select at most ' . self::MAX_BULK . ' books at once.', ['bookIds' => 'too_many']);
		}
		return $ids;
	}

	private function uid(): string {
		$uid = (string)($this->userId ?? '');
		if ($uid === '') {
			throw new NotFoundException();
		}
		return $uid;
	}

	private function wrap(callable $fn): DataResponse {
		try {
			return new DataResponse(array_merge(['ok' => true], $fn()));
		} catch (ValidationException $e) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'validation_error',
				'message' => $e->getMessage(), 'fields' => (object)$e->getFields(),
			], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (NotFoundException) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'not_found',
				'message' => 'Not found.', 'fields' => (object)[],
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck book action failed', ['exception' => $e]);
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'server_error',
				'message' => 'Something went wrong. Please try again.', 'fields' => (object)[],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
