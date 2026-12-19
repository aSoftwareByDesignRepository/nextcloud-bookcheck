<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Service\AccessControlService;
use OCA\BookCheck\Service\BookService;
use OCA\BookCheck\Service\CollectionService;
use OCA\BookCheck\Service\FileAccessService;
use OCA\BookCheck\Service\LibraryService;
use OCA\BookCheck\Service\MetadataExtractionService;
use OCA\BookCheck\Service\OpdsService;
use OCA\BookCheck\Service\SettingsService;
use OCA\BookCheck\Service\StreamResponseFactory;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUserSession;
use OCA\BookCheck\Support\ScalarValue;

/**
 * FM-11: OPDS 1.2 catalog.
 *
 * Auth: Nextcloud Basic auth (app password) resolved by the server before
 * dispatch. The global OPDS toggle defaults OFF and fails closed with a
 * uniform 404. Every download re-resolves the file through
 * FileAccessService; no session is ever created for OPDS clients.
 */
class OpdsController extends Controller
{
	private const PAGE_SIZE = 50;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private AccessControlService $access,
		private SettingsService $settings,
		private BookService $books,
		private LibraryService $libraries,
		private FileAccessService $files,
		private MetadataExtractionService $metadata,
		private StreamResponseFactory $streamFactory,
		private OpdsService $opds,
		private CollectionService $collections,
		private \OCA\BookCheck\Service\BookFileService $bookFiles,
		private IDBConnection $db,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'opds', userLimit: 120, ipLimit: 240)]
	public function root(): Response
	{
		$uid = $this->authorize();
		if ($uid === null) {
			return $this->opdsDenied();
		}
		$base = $this->opds->opdsBase();
		$entries = [
			$this->opds->navigationEntry('urn:bookcheck:opds:all', 'All Books', $base . '/all'),
			$this->opds->navigationEntry('urn:bookcheck:opds:recent', 'Recent Books', $base . '/recent'),
			$this->opds->navigationEntry('urn:bookcheck:opds:random', 'Random Books', $base . '/random'),
			$this->opds->navigationEntry('urn:bookcheck:opds:libraries', 'Libraries', $base . '/libraries'),
			$this->opds->navigationEntry('urn:bookcheck:opds:collections', 'Collections', $base . '/collections'),
			$this->opds->navigationEntry('urn:bookcheck:opds:authors', 'Authors', $base . '/authors'),
		];
		$xml = $this->opds->feed('urn:bookcheck:opds:root', 'BookCheck catalog', $base . '/', $entries, [
			['rel' => 'search', 'href' => $base . '/search.xml', 'type' => 'application/opensearchdescription+xml', 'title' => 'Search BookCheck'],
		], true);
		return $this->xml($xml, true);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'opds', userLimit: 120, ipLimit: 240)]
	public function all(): Response
	{
		$uid = $this->authorize();
		if ($uid === null) {
			return $this->opdsDenied();
		}
		return $this->bookList($uid, null, ScalarValue::string($this->request->getParam('q', '')), $this->page());
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'opds', userLimit: 120, ipLimit: 240)]
	public function recent(): Response
	{
		$uid = $this->authorize();
		if ($uid === null) {
			return $this->opdsDenied();
		}
		return $this->bookList($uid, null, '', 1);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'opds', userLimit: 120, ipLimit: 240)]
	public function random(): Response
	{
		$uid = $this->authorize();
		if ($uid === null) {
			return $this->opdsDenied();
		}
		$books = $this->books->randomBooks($uid, 25);
		$base = $this->opds->opdsBase();
		$formats = $this->bookFiles->formatsForBooks($uid, array_column($books, 'id'));
		$entries = array_map(fn(array $b): array => $this->entryFor($b, $base, $formats[(int)$b['id']] ?? []), $books);
		return $this->xml($this->opds->feed('urn:bookcheck:opds:random', 'Random Books', $base . '/random', $entries), false);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'opds', userLimit: 120, ipLimit: 240)]
	public function search(): Response
	{
		$uid = $this->authorize();
		if ($uid === null) {
			return $this->opdsDenied();
		}
		return $this->bookList($uid, null, ScalarValue::string($this->request->getParam('q', '')), $this->page());
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'opds', userLimit: 120, ipLimit: 240)]
	public function libraries(): Response
	{
		$uid = $this->authorize();
		if ($uid === null) {
			return $this->opdsDenied();
		}
		$base = $this->opds->opdsBase();
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name')->from(Schema::LIBRARIES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->orderBy('name', 'ASC');
		$result = $qb->executeQuery();
		$entries = [];
		foreach ($result->fetchAll() as $row) {
			$entries[] = $this->opds->navigationEntry('urn:bookcheck:opds:library:' . $row['id'], (string)$row['name'], $base . '/libraries/' . (int)$row['id']);
		}
		$result->closeCursor();
		return $this->xml($this->opds->feed('urn:bookcheck:opds:libraries', 'Libraries', $base . '/libraries', $entries, [], true), true);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'opds', userLimit: 120, ipLimit: 240)]
	public function library(string $libraryId): Response
	{
		$uid = $this->authorize();
		if ($uid === null) {
			return $this->opdsDenied();
		}
		if (!ctype_digit($libraryId)) {
			return $this->opdsDenied();
		}
		try {
			// Ownership check: foreign library ids are uniform 404.
			$library = $this->libraries->getLibrary($uid, (int)$libraryId);
		} catch (NotFoundException) {
			return $this->opdsDenied();
		}
		return $this->bookList($uid, (int)$libraryId, '', $this->page(), (string)$library['name']);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'opds', userLimit: 120, ipLimit: 240)]
	public function searchDescription(): Response
	{
		$uid = $this->authorize();
		if ($uid === null) {
			return $this->opdsDenied();
		}
		$base = $this->opds->opdsBase();
		$doc = new \DOMDocument('1.0', 'UTF-8');
		$root = $doc->createElementNS('http://a9.com/-/spec/opensearch/1.1/', 'OpenSearchDescription');
		$doc->appendChild($root);
		$short = $doc->createElement('ShortName', 'BookCheck');
		$root->appendChild($short);
		$description = $doc->createElement('Description', 'Search your BookCheck library');
		$root->appendChild($description);
		$url = $doc->createElement('Url');
		$url->setAttribute('type', 'application/atom+xml');
		$url->setAttribute('template', $base . '/search?q={searchTerms}');
		$root->appendChild($url);
		$out = $doc->saveXML();
		return new DataDisplayResponse($out !== false ? $out : '', Http::STATUS_OK, [
			'Content-Type' => 'application/opensearchdescription+xml',
			'X-Content-Type-Options' => 'nosniff',
		]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'opds', userLimit: 120, ipLimit: 240)]
	public function collections(): Response
	{
		$uid = $this->authorize();
		if ($uid === null) {
			return $this->opdsDenied();
		}
		$base = $this->opds->opdsBase();
		$entries = [];
		// Owned + shared-with-me; CollectionService already intersects items
		// per viewer and hides collections with no relationship.
		foreach ($this->collections->listForUser($uid) as $collection) {
			$entries[] = $this->opds->navigationEntry(
				'urn:bookcheck:opds:collection:' . $collection['id'],
				(string)$collection['name'],
				$base . '/collections/' . (int)$collection['id'],
				$collection['description'] !== null ? (string)$collection['description'] : null,
			);
		}
		return $this->xml($this->opds->feed('urn:bookcheck:opds:collections', 'Collections', $base . '/collections', $entries, [], true), true);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'opds', userLimit: 120, ipLimit: 240)]
	public function collection(string $collectionId): Response
	{
		$uid = $this->authorize();
		if ($uid === null) {
			return $this->opdsDenied();
		}
		if (!ctype_digit($collectionId)) {
			return $this->opdsDenied();
		}
		try {
			// Enforces grant role, global sharing toggle and per-viewer item
			// intersection; a non-grantee gets the same 404 as a missing id.
			$collection = $this->collections->get($uid, (int)$collectionId);
		} catch (NotFoundException) {
			return $this->opdsDenied();
		}
		$base = $this->opds->opdsBase();
		$entries = [];
		foreach ($collection['items'] as $item) {
			$bookUrl = $base . '/books/' . (int)$item['bookId'];
			$entries[] = $this->opds->bookEntry([
				'id' => (int)$item['bookId'],
				'title' => (string)$item['title'],
				'updated' => (int)$collection['updatedAt'],
				'authors' => $item['authors'],
				'links' => [[
					'rel' => OpdsService::REL_ACQUISITION,
					'href' => $bookUrl . '/download/' . (int)$item['fileId'],
					'type' => $this->opds->acquisitionMime((string)$item['format']),
				]],
			], $bookUrl);
		}
		return $this->xml($this->opds->feed('urn:bookcheck:opds:collection:' . $collectionId, (string)$collection['name'], $base . '/collections/' . (int)$collectionId, $entries), false);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'opds', userLimit: 120, ipLimit: 240)]
	public function authors(): Response
	{
		$uid = $this->authorize();
		if ($uid === null) {
			return $this->opdsDenied();
		}
		$base = $this->opds->opdsBase();
		$authors = $this->books->distinctAuthors($uid);
		$entries = [];
		foreach ($authors as $author) {
			$entries[] = $this->opds->navigationEntry('urn:bookcheck:opds:author:' . rawurlencode($author), $author, $base . '/all?q=' . rawurlencode($author));
		}
		return $this->xml($this->opds->feed('urn:bookcheck:opds:authors', 'Authors', $base . '/authors', $entries, [], true), true);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'opds', userLimit: 120, ipLimit: 240)]
	public function download(string $bookId): Response
	{
		$uid = $this->authorize();
		if ($uid === null) {
			return $this->opdsDenied();
		}
		if (!ctype_digit($bookId)) {
			return $this->opdsDenied();
		}
		try {
			[$book, $file] = $this->books->resolveReadableBookFile($uid, (int)$bookId);
			$response = $this->streamFactory->createFromFile(
				$file,
				$this->request->getHeader('Range') !== '' ? $this->request->getHeader('Range') : null,
				$this->request->getHeader('If-None-Match') !== '' ? $this->request->getHeader('If-None-Match') : null,
				$this->request->getHeader('If-Range') !== '' ? $this->request->getHeader('If-Range') : null,
			);
			$name = $this->safeFilename((string)$book['title'], 'book') . '.' . ((string)$book['format'] !== '' ? (string)$book['format'] : 'bin');
			$response->addHeader('Content-Disposition', 'attachment; filename*=UTF-8\'\'' . rawurlencode($name));
			$response->addHeader('Content-Type', $this->opds->acquisitionMime((string)$book['format']));
			return $response;
		} catch (NotFoundException) {
			return $this->opdsDenied();
		} catch (\Throwable) {
			return $this->opdsDenied();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'opds', userLimit: 120, ipLimit: 240)]
	public function downloadFormat(string $bookId, string $fileId): Response
	{
		$uid = $this->authorize();
		if ($uid === null || !ctype_digit($bookId) || !ctype_digit($fileId)) {
			return $this->opdsDenied();
		}
		try {
			$book = $this->books->getBook($uid, (int)$bookId);
			// The file must be linked to this book for this user.
			$allowed = false;
			$format = (string)$book['format'];
			foreach ($this->bookFiles->listForBook($uid, (int)$bookId) as $linked) {
				if ($linked['fileId'] === (int)$fileId) {
					$allowed = true;
					$format = $linked['format'];
					break;
				}
			}
			if (!$allowed) {
				return $this->opdsDenied();
			}
			$file = $this->files->resolveReadableFile($uid, (int)$fileId, true);
			$response = $this->streamFactory->createFromFile(
				$file,
				$this->request->getHeader('Range') !== '' ? $this->request->getHeader('Range') : null,
				$this->request->getHeader('If-None-Match') !== '' ? $this->request->getHeader('If-None-Match') : null,
				$this->request->getHeader('If-Range') !== '' ? $this->request->getHeader('If-Range') : null,
			);
			$name = $this->safeFilename((string)$book['title'], 'book') . '.' . ($format !== '' ? $format : 'bin');
			$response->addHeader('Content-Disposition', 'attachment; filename*=UTF-8\'\'' . rawurlencode($name));
			$response->addHeader('Content-Type', $this->opds->acquisitionMime($format));
			return $response;
		} catch (\Throwable) {
			return $this->opdsDenied();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'opds', userLimit: 120, ipLimit: 240)]
	public function cover(string $bookId): Response
	{
		$uid = $this->authorize();
		if ($uid === null) {
			return $this->opdsDenied();
		}
		if (!ctype_digit($bookId)) {
			return $this->opdsDenied();
		}
		try {
			$book = $this->books->getBook($uid, (int)$bookId);
			$file = $this->files->resolveReadableFile($uid, (int)$book['fileId'], true);
			$cover = $this->metadata->coverFor($uid, $file, (string)$book['format']);
			if ($cover === null) {
				return $this->opdsDenied();
			}
			return new DataDisplayResponse($cover['bytes'], Http::STATUS_OK, [
				'Content-Type' => $cover['mime'],
				'Cache-Control' => 'private, max-age=300',
				'X-Content-Type-Options' => 'nosniff',
			]);
		} catch (\Throwable) {
			return $this->opdsDenied();
		}
	}

	/**
	 * Global toggle (default OFF) + access door + authenticated Basic auth.
	 * Returns null when any check fails (uniform failure).
	 */
	private function authorize(): ?string
	{
		if (!$this->settings->getBool('opds_enabled', false)) {
			return null;
		}
		$uid = $this->userSession->getUser()?->getUID();
		if ($uid === null || $uid === '' || !$this->access->canUseApp($uid)) {
			return null;
		}
		return $uid;
	}

	private function opdsDenied(): Response
	{
		return new DataDisplayResponse('Not found.', Http::STATUS_NOT_FOUND, [
			'Content-Type' => 'text/plain; charset=utf-8',
			'X-Content-Type-Options' => 'nosniff',
		]);
	}

	private function xml(string $xml, bool $navigation): Response
	{
		return new DataDisplayResponse($xml, Http::STATUS_OK, [
			'Content-Type' => $this->opds->feedType($navigation),
			'X-Content-Type-Options' => 'nosniff',
			'Cache-Control' => 'private, no-store',
		]);
	}

	private function page(): int
	{
		$raw = $this->request->getParam('page', '1');
		if (!is_string($raw) || !ctype_digit($raw)) {
			return 1;
		}
		return max(1, min(10000, (int)$raw));
	}

	private function bookList(string $uid, ?int $libraryId, string $query, int $page, string $title = 'All Books'): Response
	{
		$offset = ($page - 1) * self::PAGE_SIZE;
		$books = $this->books->listBooks($uid, $libraryId, $query, self::PAGE_SIZE, $offset);
		$total = $this->books->countBooks($uid, $libraryId, $query);
		$base = $this->opds->opdsBase();
		$selfUrl = $base . ($libraryId !== null ? '/libraries/' . $libraryId : ($query !== '' ? '/search?q=' . rawurlencode($query) : '/all')) . '?page=' . $page;
		$formats = $this->bookFiles->formatsForBooks($uid, array_column($books, 'id'));
		$entries = array_map(fn(array $b): array => $this->entryFor($b, $base, $formats[(int)$b['id']] ?? []), $books);

		$links = [];
		$lastPage = max(1, (int)ceil($total / self::PAGE_SIZE));
		if ($page < $lastPage) {
			$links[] = ['rel' => 'next', 'href' => preg_replace('/page=\d+/', 'page=' . ($page + 1), $selfUrl) ?: $selfUrl, 'type' => $this->opds->feedType(false)];
		}
		if ($page > 1) {
			$links[] = ['rel' => 'previous', 'href' => preg_replace('/page=\d+/', 'page=' . ($page - 1), $selfUrl) ?: $selfUrl, 'type' => $this->opds->feedType(false)];
		}
		$links[] = ['rel' => 'first', 'href' => preg_replace('/page=\d+/', 'page=1', $selfUrl) ?: $selfUrl, 'type' => $this->opds->feedType(false)];
		$links[] = ['rel' => 'last', 'href' => preg_replace('/page=\d+/', 'page=' . $lastPage, $selfUrl) ?: $selfUrl, 'type' => $this->opds->feedType(false)];

		$xml = $this->opds->feed('urn:bookcheck:opds:list:' . md5($selfUrl), $title, $selfUrl, $entries, $links);
		return $this->xml($xml, false);
	}

	/**
	 * @param array<string,mixed> $book
	 * @param list<array{fileId:int,format:string,role:string,isPrimary:bool}> $formats
	 */
	private function entryFor(array $book, string $base, array $formats = []): array
	{
		$bookUrl = $base . '/books/' . (int)$book['id'];
		$links = [];
		$seen = [];
		foreach ($formats as $format) {
			$mime = $this->opds->acquisitionMime($format['format']);
			if (isset($seen[$format['fileId']])) {
				continue;
			}
			$seen[$format['fileId']] = true;
			$links[] = [
				'rel' => OpdsService::REL_ACQUISITION,
				'href' => $bookUrl . '/download/' . $format['fileId'],
				'type' => $mime,
			];
		}
		if ($links === []) {
			$links[] = [
				'rel' => OpdsService::REL_ACQUISITION,
				'href' => $bookUrl . '/download',
				'type' => $this->opds->acquisitionMime((string)$book['format']),
			];
		}
		return $this->opds->bookEntry([
			'id' => (int)$book['id'],
			'title' => (string)$book['title'],
			'updated' => (int)$book['updatedAt'],
			'authors' => array_values($book['authors']),
			'links' => $links,
		], $bookUrl);
	}

	private function safeFilename(string $name, string $fallback): string
	{
		$name = str_replace(["\r", "\n", "\0", '"', '\\', '/'], '', $name);
		$name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
		return $name !== '' ? mb_substr($name, 0, 120) : $fallback;
	}
}
