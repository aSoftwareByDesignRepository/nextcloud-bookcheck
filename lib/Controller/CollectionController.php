<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\AuditService;
use OCA\BookCheck\Service\CollectionAccessService;
use OCA\BookCheck\Service\CollectionService;use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\IRequest;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;
use OCA\BookCheck\Support\ScalarValue;

/**
 * FM-09/FM-27: collection API. Every ID-bearing action resolves through
 * CollectionAccessService: no relationship → uniform 404, insufficient
 * role → 403 collection_forbidden.
 */
class CollectionController extends Controller
{
	public function __construct(
		IRequest $request,
		private CollectionService $collections,
		private CollectionAccessService $access,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(): DataResponse
	{
		return $this->wrap(fn() => ['collections' => $this->collections->listForUser($this->uid())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'collection-write', userLimit: 30, userPeriod: 60, ipLimit: 60, ipPeriod: 60)]
	public function create(): DataResponse
	{
		return $this->wrap(function () {
			$name = ScalarValue::string($this->request->getParam('name', ''));
			$description = $this->request->getParam('description');
			return ['collection' => $this->collections->create($this->uid(), $name, is_string($description) ? $description : null)];
		});
	}

	/**
	 * Directory search for grant principals (users/groups/circles).
	 * Uses Nextcloud's collaboration search so sharing restrictions apply.
	 */
	#[NoAdminRequired]
	public function principals(): DataResponse
	{
		return $this->wrap(function () {
			$q = trim(ScalarValue::string($this->request->getParam('search', $this->request->getParam('q', ''))));
			if ($q === '' || mb_strlen($q) < 1) {
				return ['principals' => []];
			}
			$types = [IShare::TYPE_USER, IShare::TYPE_GROUP];
			if ($this->access->circlesAvailable()) {
				$types[] = IShare::TYPE_CIRCLE;
			}
			$search = \OCP\Server::get(ISearch::class);
			$searchOut = $search->search($q, $types, false, 25, 0);
			$rowsByType = is_array($searchOut[0] ?? null) ? $searchOut[0] : [];
			$out = [];
			foreach ($rowsByType as $rows) {
				foreach ((array)$rows as $row) {
					$value = is_array($row['value'] ?? null) ? $row['value'] : [];
					$type = match ((int)($value['shareType'] ?? 0)) {
						IShare::TYPE_USER => 'user',
						IShare::TYPE_GROUP => 'group',
						IShare::TYPE_CIRCLE => 'circle',
						default => null,
					};
					$id = (string)($value['shareWith'] ?? '');
					if ($type === null || $id === '') {
						continue;
					}
					$out[] = ['type' => $type, 'id' => $id, 'label' => (string)($row['label'] ?? $id)];
				}
			}
			return ['principals' => $out];
		});
	}

	#[NoAdminRequired]
	public function show(string $collectionId): DataResponse
	{
		return $this->wrap(fn() => ['collection' => $this->collections->get($this->uid(), $this->id($collectionId))]);
	}

	#[NoAdminRequired]
	public function update(string $collectionId): DataResponse
	{
		return $this->wrap(function () use ($collectionId) {
			$fields = [];
			foreach (['name', 'description', 'visibility'] as $key) {
				if ($this->request->getParam($key) !== null) {
					$fields[$key] = $this->request->getParam($key);
				}
			}
			if ($this->request->getParam('syncKobo') !== null) {
				$value = $this->request->getParam('syncKobo');
				$fields['syncKobo'] = $value === true || $value === 1 || $value === '1' || $value === 'true';
			}
			return ['collection' => $this->collections->update($this->uid(), $this->id($collectionId), $fields)];
		});
	}

	#[NoAdminRequired]
	public function destroy(string $collectionId): DataResponse
	{
		return $this->wrap(function () use ($collectionId) {
			$this->collections->delete($this->uid(), $this->id($collectionId));
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	public function addItem(string $collectionId): DataResponse
	{
		return $this->wrap(function () use ($collectionId) {
			$fileId = $this->request->getParam('fileId');
			if (!is_numeric($fileId)) {
				throw new ValidationException('Choose a book.', ['fileId' => 'invalid']);
			}
			return ['collection' => $this->collections->addItem($this->uid(), $this->id($collectionId), (int)$fileId)];
		});
	}

	#[NoAdminRequired]
	public function removeItem(string $collectionId, string $fileId): DataResponse
	{
		return $this->wrap(fn() => ['collection' => $this->collections->removeItem($this->uid(), $this->id($collectionId), $this->id($fileId))]);
	}

	#[NoAdminRequired]
	public function reorder(string $collectionId): DataResponse
	{
		return $this->wrap(function () use ($collectionId) {
			$fileIds = $this->request->getParam('fileIds');
			if (!is_array($fileIds)) {
				throw new ValidationException('Send the ordered file list.', ['fileIds' => 'invalid']);
			}
			return ['collection' => $this->collections->reorder($this->uid(), $this->id($collectionId), array_map('intval', $fileIds))];
		});
	}

	#[NoAdminRequired]
	public function grants(string $collectionId): DataResponse
	{
		return $this->wrap(function () use ($collectionId) {
			$collection = $this->access->requireRole($this->uid(), $this->id($collectionId), ['owner']);
			return ['grants' => $this->collections->listGrants((int)$collection['id'])];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'collection-grant', userLimit: 30, userPeriod: 60, ipLimit: 60, ipPeriod: 60)]
	public function addGrant(string $collectionId): DataResponse
	{
		return $this->wrap(function () use ($collectionId) {
			$type = ScalarValue::string($this->request->getParam('principalType', ''));
			$principal = ScalarValue::string($this->request->getParam('principalId', ''));
			$role = ScalarValue::string($this->request->getParam('role', 'viewer'));
			return ['collection' => $this->collections->addGrant($this->uid(), $this->id($collectionId), $type, $principal, $role)];
		});
	}

	#[NoAdminRequired]
	public function revokeGrant(string $collectionId, string $grantId): DataResponse
	{
		return $this->wrap(fn() => ['collection' => $this->collections->revokeGrant($this->uid(), $this->id($collectionId), $this->id($grantId))]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'collection-transfer', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function transfer(string $collectionId): DataResponse
	{
		return $this->wrap(function () use ($collectionId) {
			$target = ScalarValue::string($this->request->getParam('targetUserId', ''));
			return ['collection' => $this->collections->transferOwnership($this->uid(), $this->id($collectionId), $target)];
		});
	}

	#[NoAdminRequired]
	public function leave(string $collectionId): DataResponse
	{
		return $this->wrap(function () use ($collectionId) {
			$this->collections->leave($this->uid(), $this->id($collectionId));
			return ['left' => true];
		});
	}

	private function id(string $raw): int
	{
		if (!ctype_digit($raw) || (int)$raw < 1) {
			// Malformed IDs are indistinguishable from missing ones.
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
		} catch (ForbiddenException $e) {
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'collection_forbidden',
				'message' => $e->getMessage(),
				'fields' => (object)$e->getFields(),
			], Http::STATUS_FORBIDDEN);
		} catch (NotFoundException) {
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'not_found',
				'message' => 'Not found.',
				'fields' => (object)[],
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck collection API failed', ['exception' => $e]);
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
