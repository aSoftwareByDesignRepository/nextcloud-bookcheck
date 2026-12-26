<?php

declare(strict_types=1);

namespace OCA\BookCheck\Public;

use OCA\BookCheck\Service\BookService;
use OCA\BookCheck\Service\ProgressService;
use OCA\BookCheck\Util\BookRefCodec;
use OCA\BookCheck\Util\ReadingProofMapper;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * FM-18: minimal progress facade for LearnCheck (and other siblings).
 *
 * Returns only progress %, completed flag and completion time — never
 * annotations, highlights, notes or sessions (AC-18-4).
 */
class BkcProgressFacade
{
	public const VERSION = '1.0';
	public const FACADE_VERSION = 1;

	public function __construct(
		private BookService $books,
		private ProgressService $progress,
		private ReadingProofMapper $proofMapper,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{percent:float,completed:bool,completedAt:?string}|null
	 */
	public function progressFor(string $a, string $b): ?array
	{
		// Accept either (bookRef, userId) or (userId, bookRef) argument order.
		if (str_starts_with($a, BookRefCodec::PREFIX . '.')) {
			$bookRef = $a;
			$userId = $b;
		} else {
			$userId = $a;
			$bookRef = $b;
		}
		if ($userId === '' || $bookRef === '') {
			return null;
		}
		try {
			$codec = new BookRefCodec($this->config->getSystemValueString('secret', ''));
			$decoded = $codec->decode($bookRef, $userId);
			if ($decoded === null) {
				return null;
			}
			$book = $this->books->getBook($userId, $decoded['bookId']);
			if ((int)$book['fileId'] !== $decoded['fileId']) {
				return null;
			}
			$progress = $this->progress->getProgress($userId, $decoded['bookId']);
			$proof = $this->proofMapper->map($bookRef, $progress, null, ReadingProofMapper::DEFAULT_THRESHOLD);
			return [
				'percent' => $proof['progressPercent'],
				'completed' => $proof['completed'],
				'completedAt' => $proof['completedAt'],
			];
		} catch (\Throwable $e) {
			$this->logger->warning('BookCheck progress facade unavailable', ['errorClass' => $e::class]);
			return null;
		}
	}
}
