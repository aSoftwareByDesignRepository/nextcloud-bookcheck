<?php

declare(strict_types=1);

namespace OCA\BookCheck\Public;

use OCA\BookCheck\Service\BookService;
use OCA\BookCheck\Util\BookRefCodec;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * FM-18 / FM-28: book picker facade for LearnCheck trainers.
 *
 * Searches only the trainer's accessible BookCheck books and returns an
 * opaque `bookRef` (signed book+file+user token) instead of foreign file ids.
 */
class BkcBookPickerFacade
{
	public const VERSION = '1.0';
	public const FACADE_VERSION = 1;

	public function __construct(
		private BookService $books,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Alias matching the FM-18 contract name (`searchForPicker`).
	 *
	 * @return list<array{bookRef:string,title:string,authors:list<string>,format:string}>
	 */
	public function searchForPicker(string $userId, string $query, int $limit = 20): array
	{
		return $this->search($userId, $query, $limit);
	}

	/**
	 * @return list<array{bookRef:string,title:string,authors:list<string>,format:string}>
	 */
	public function search(string $userId, string $term, int $limit = 20): array
	{
		if ($userId === '') {
			return [];
		}
		try {
			$codec = new BookRefCodec($this->config->getSystemValueString('secret', ''));
			$out = [];
			foreach ($this->books->searchForPicker($userId, $term, $limit) as $book) {
				$out[] = [
					'bookRef' => $codec->encode($book['id'], $book['fileId'], $userId),
					'title' => $book['title'],
					'authors' => $book['authors'],
					'format' => $book['format'],
				];
			}
			return $out;
		} catch (\Throwable $e) {
			// Fail closed (and never leak whether books exist) without the secret.
			$this->logger->warning('BookCheck book-picker facade unavailable', ['errorClass' => $e::class]);
			return [];
		}
	}
}
