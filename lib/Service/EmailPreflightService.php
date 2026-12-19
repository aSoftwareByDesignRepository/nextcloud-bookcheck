<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\KindleDeliveryPreflight;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * FM-15 / AC-15-1/2/8: resolve the sendable attachment for one book.
 *
 * Format candidates come from the user's own `bkc_book_files` links, with
 * sizes from the shared metadata cache; nothing is trusted from the client
 * beyond the optional dialog override. No email is sent here.
 */
class EmailPreflightService
{
	public function __construct(
		private IDBConnection $db,
		private BookService $books,
		private BookFileService $bookFiles,
		private ConversionService $conversions,
		private KindleDeliveryPreflight $preflight,
	) {
	}

	/**
	 * @return array<string,mixed>
	 */
	public function resolve(
		string $userId,
		int $bookId,
		string $recipientDeviceType = 'kindle',
		?string $dialogOverride = null,
		?string $recipientPreferred = null,
		string $genericSubject = 'Your book',
	): array {
		$book = $this->books->getBook($userId, $bookId);
		$formats = [];
		foreach ($this->bookFiles->listForBook($userId, $bookId) as $linked) {
			$size = $this->sizeForFile($linked['fileId']);
			if ($size === null) {
				continue;
			}
			$formats[] = [
				'format' => $linked['format'],
				'fileId' => $linked['fileId'],
				'size' => $size,
				// Access is re-resolved by the send/download path; the index row
				// is the caller's own, so it is a candidate here.
				'accessible' => true,
			];
		}
		if ($formats === []) {
			// Fall back to the primary row so a pre-book_files library still works.
			$formats[] = [
				'format' => strtolower((string)$book['format']),
				'fileId' => (int)$book['fileId'],
				'size' => (int)($book['size'] ?? 0),
				'accessible' => true,
			];
		}

		$capability = $this->conversions->capability();
		$result = $this->preflight->resolve(
			$recipientDeviceType,
			$formats,
			$dialogOverride,
			$recipientPreferred,
			PHP_INT_MAX,
			KindleDeliveryPreflight::KINDLE_MAX_ATTACHMENT_BYTES,
			// Kindle conversion recovery needs a backend that can output EPUB/PDF;
			// the built-in EPUB→KEPUB engine cannot.
			(bool)$capability['backendAvailable'],
			$genericSubject,
		);
		$result['bookId'] = $bookId;
		$result['bookTitle'] = $book['title'];
		$result['availableFormats'] = array_values(array_map(static fn(array $f): string => $f['format'], $formats));
		return $result;
	}

	private function sizeForFile(int $fileId): ?int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('size')->from(Schema::FILE_META)
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->orderBy('scanned_at', 'DESC')
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$size = $result->fetchOne();
		$result->closeCursor();
		return $size === false ? null : (int)$size;
	}
}
