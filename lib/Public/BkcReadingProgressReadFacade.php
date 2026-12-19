<?php

declare(strict_types=1);

namespace OCA\BookCheck\Public;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Service\BookService;
use OCA\BookCheck\Service\ProgressService;
use OCA\BookCheck\Util\BookRefCodec;
use OCA\BookCheck\Util\ReadingProofMapper;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * FM-18 / FM-28: producer facade LearnCheck consumes.
 *
 * Stable DTOs with the minimal proof fields only (C4): progress percent,
 * completed flag, completion timestamp, assignment reference. It never exposes
 * annotations, session timestamps, devices or full history, and every lookup
 * is resolved for the requesting user through the normal book authority.
 *
 * Versioned contract: VERSION is part of the facade name in docs; adding
 * fields is backward compatible, removing/renaming is a breaking change.
 */
class BkcReadingProgressReadFacade
{
	public const VERSION = '1.0';

	public function __construct(
		private BookService $books,
		private ProgressService $progress,
		private ReadingProofMapper $proofMapper,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{bookRef:string,progressPercent:float,status:string}|null
	 */
	public function progressFor(string $userId, string $bookRef): ?array
	{
		$resolved = $this->resolve($userId, $bookRef);
		if ($resolved === null) {
			return null;
		}
		[$bookRef, $book, $progress] = $resolved;
		return [
			'bookRef' => $bookRef,
			'progressPercent' => $progress !== null && $progress['percent'] !== null ? (float)$progress['percent'] : 0.0,
			'status' => $progress['status'] ?? 'unread',
		];
	}

	/**
	 * Minimal completion proof for one assignment.
	 *
	 * @return array{bookRef:string,assignmentRef:?string,progressPercent:float,completed:bool,completedAt:?string,status:string}|null
	 */
	public function completionFor(string $userId, string $bookRef, float $threshold = ReadingProofMapper::DEFAULT_THRESHOLD, ?string $assignmentRef = null): ?array
	{
		$resolved = $this->resolve($userId, $bookRef);
		if ($resolved === null) {
			return null;
		}
		[$bookRef, $book, $progress] = $resolved;
		$assignment = $assignmentRef !== null ? ['id' => $assignmentRef] : null;
		return $this->proofMapper->map($bookRef, $progress, $assignment, $threshold);
	}

	/**
	 * @return array{bookRef:string,title:string,authors:list<string>,format:string}|null
	 */
	public function bookSummaryFor(string $userId, string $bookRef): ?array
	{
		$resolved = $this->resolve($userId, $bookRef);
		if ($resolved === null) {
			return null;
		}
		[$bookRef, $book, $progress] = $resolved;
		return [
			'bookRef' => $bookRef,
			'title' => (string)$book['title'],
			'authors' => array_values($book['authors']),
			'format' => (string)$book['format'],
		];
	}

	/**
	 * @return array{0:string,1:array<string,mixed>,2:array<string,mixed>|null}|null
	 */
	private function resolve(string $userId, string $bookRef): ?array
	{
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
				// Stale reference: the book now points at a different file.
				return null;
			}
			$progress = $this->progress->getProgress($userId, $decoded['bookId']);
			return [$bookRef, $book, $progress];
		} catch (NotFoundException) {
			return null;
		} catch (\Throwable $e) {
			// Missing/rotated server secret or any failure → fail closed.
			$this->logger->warning('BookCheck reading-proof facade unavailable', ['errorClass' => $e::class]);
			return null;
		}
	}
}
