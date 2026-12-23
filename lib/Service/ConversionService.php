<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ConversionException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\ConversionMatrix;
use OCA\BookCheck\Util\DrmDetector;
use OCA\BookCheck\Util\EbookConvertAdapter;
use OCA\BookCheck\Util\FixedArgvProcessRunner;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IAppData;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * FM-29 / AC-29-1…10 / NFR-38 / NN-19: ebook conversion pipeline.
 *
 * Originals are never modified. The source is re-resolved through
 * FileAccessService at creation, in the worker and on every
 * status/download/save, and its etag must match the job's snapshot.
 * Converted bytes live only in the bounded appdata cache or an explicit
 * user-saved Nextcloud copy.
 */
class ConversionService
{
	public const QUEUE_CAP = 100;
	public const ACTIVE_PER_USER = 1;
	public const CACHE_TTL_SECONDS = 7 * 86400;
	public const CACHE_FOLDER = 'conversion';

	public const STATUS_QUEUED = 'queued';
	public const STATUS_RUNNING = 'running';
	public const STATUS_DONE = 'done';
	public const STATUS_FAILED = 'failed';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUS_EXPIRED = 'expired';

	public function __construct(
		private IDBConnection $db,
		private FileAccessService $files,
		private BookService $books,
		private ConversionMatrix $matrix,
		private DrmDetector $drm,
		private EbookConvertAdapter $adapter,
		private FixedArgvProcessRunner $runner,
		private KepubConverter $kepub,
		private BookFileService $bookFiles,
		private SettingsService $settings,
		private IAppData $appData,
		private AuditService $audit,
		private LoggerInterface $logger,
	) {
	}

	/** @return array<string,mixed> */
	public function capability(): array
	{
		$enabled = $this->settings->getBool('conversion_enabled', false);
		$binary = $this->settings->getString('converter_binary_path', '');
		$engineVersion = $this->settings->getString('conversion_engine_version', '');
		$backendAvailable = $enabled
			&& str_starts_with($binary, '/')
			&& is_file($binary)
			&& is_executable($binary)
			&& $engineVersion !== '';

		return [
			'enabled' => $enabled,
			'builtinKepub' => true,
			'backendAvailable' => $backendAvailable,
			'targets' => $backendAvailable ? ConversionMatrix::BACKEND_TARGETS : [],
			'maxSourceMb' => $this->maxSourceMb(),
			'engineVersion' => $engineVersion !== '' ? $engineVersion : null,
			'timeoutSeconds' => $this->timeoutSeconds(),
		];
	}

	/**
	 * Probe the configured binary and persist its version (admin Test converter).
	 *
	 * @return array{ok:bool,engineVersion:?string,error:?string}
	 */
	public function probeBackend(): array
	{
		$binary = $this->settings->getString('converter_binary_path', '');
		if ($binary === '' || !str_starts_with($binary, '/') || !is_file($binary) || !is_executable($binary)) {
			return ['ok' => false, 'engineVersion' => null, 'error' => 'binary_invalid'];
		}
		$tmp = $this->makeTempDir();
		try {
			@mkdir($tmp . '/calibre-config', 0700, true);
			$version = $this->adapter->probeVersion($binary, $this->runner, $tmp);
		} finally {
			$this->removeTempDir($tmp);
		}
		if ($version === null) {
			$this->settings->setString('conversion_engine_version', '');
			return ['ok' => false, 'engineVersion' => null, 'error' => 'probe_failed'];
		}
		$this->settings->setString('conversion_engine_version', $version);
		return ['ok' => true, 'engineVersion' => $version, 'error' => null];
	}

	/**
	 * @return array<string,mixed> normalized job
	 */
	public function createJob(string $userId, int $bookId, string $target, ?string $clientRequestId = null): array
	{
		$book = $this->books->getBook($userId, $bookId);
		$sourceFormat = strtolower((string)$book['format']);
		$target = strtolower(trim($target));
		$capability = $this->capability();

		if (!$this->matrix->isSupportedTarget($target)) {
			throw new ConversionException('conversion_format_unsupported');
		}
		if ($this->matrix->isNoOp($sourceFormat, $target)) {
			throw new ValidationException('This book already is in that format.', ['target' => 'noop']);
		}
		if (!$this->matrix->isExecutable($sourceFormat, $target, $capability['backendAvailable'])) {
			throw new ConversionException('conversion_unavailable');
		}

		$file = $this->files->resolveReadableFile($userId, (int)$book['fileId'], true);
		$etag = (string)$file->getEtag();
		$size = (int)$file->getSize();
		if ($size > $this->maxSourceMb() * 1024 * 1024) {
			throw new ConversionException('conversion_source_too_large');
		}

		// DRM/encryption refusal happens before any job row or process.
		$drm = $this->files->withLocalCopy($file, fn(string $path): array => $this->drm->detect($path, $sourceFormat), $this->maxSourceBytes());
		if ($drm['blocked']) {
			throw new ConversionException((string)$drm['code']);
		}

		if ($clientRequestId !== null) {
			$existing = $this->findByClientRequest($userId, $clientRequestId);
			if ($existing !== null) {
				return $existing;
			}
		}

		$engine = $target === 'kepub' ? ConversionMatrix::ENGINE_BUILTIN_KEPUB : ConversionMatrix::ENGINE_LOCAL_EBOOK_CONVERT;
		$engineVersion = $engine === ConversionMatrix::ENGINE_BUILTIN_KEPUB ? KepubConverter::VERSION : (string)($capability['engineVersion'] ?? '');
		$cacheKey = hash('sha256', implode('|', [(string)$book['fileId'], $etag, $target, 'fixed-v1', $engineVersion]));

		$existing = $this->findByCacheKey($userId, $cacheKey);
		if ($existing !== null) {
			return $existing;
		}

		$this->assertQueueRoom($userId);

		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::CONVERSION_JOBS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
			'source_file_id' => $qb->createNamedParameter((int)$book['fileId'], IQueryBuilder::PARAM_INT),
			'source_etag' => $qb->createNamedParameter($etag),
			'source_format' => $qb->createNamedParameter($sourceFormat),
			'target_format' => $qb->createNamedParameter($target),
			'preset' => $qb->createNamedParameter('fixed-v1'),
			'engine' => $qb->createNamedParameter($engine),
			'engine_version' => $qb->createNamedParameter($engineVersion),
			'cache_key' => $qb->createNamedParameter($cacheKey),
			'status' => $qb->createNamedParameter(self::STATUS_QUEUED),
			'client_request_id' => $qb->createNamedParameter($clientRequestId),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$jobId = (int)$qb->getLastInsertId();
		$this->audit->log($userId, 'conversion.created', 'conversion', (string)$jobId, [
			'sourceFormat' => $sourceFormat,
			'targetFormat' => $target,
			'engine' => $engine,
		]);
		return $this->getJob($userId, $jobId);
	}

	/** @return list<array<string,mixed>> */
	public function listForBook(string $userId, int $bookId): array
	{
		$this->books->getBook($userId, $bookId);
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::CONVERSION_JOBS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')
			->setMaxResults(20);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => $this->normalize($row), $rows);
	}

	/** @return array<string,mixed> */
	public function getJob(string $userId, int $jobId): array
	{
		$row = $this->jobRow($userId, $jobId);
		if ($row['status'] === self::STATUS_DONE && !$this->sourceStillValid($userId, $row)) {
			$this->setStatus((int)$row['id'], self::STATUS_EXPIRED, 'conversion_source_changed');
			$row = $this->jobRow($userId, $jobId);
		}
		return $this->normalize($row);
	}

	/** @return array<string,mixed> */
	public function cancel(string $userId, int $jobId): array
	{
		$row = $this->jobRow($userId, $jobId);
		$status = (string)$row['status'];
		if ($status === self::STATUS_RUNNING && $row['worker_pid'] !== null && function_exists('posix_kill')) {
			@posix_kill(-(int)$row['worker_pid'], 9);
		}
		if (in_array($status, [self::STATUS_QUEUED, self::STATUS_RUNNING], true)) {
			$this->setStatus($jobId, self::STATUS_CANCELLED, null);
			$this->audit->log($userId, 'conversion.cancelled', 'conversion', (string)$jobId, []);
		} elseif ($status === self::STATUS_DONE) {
			$this->deleteCacheFile((string)$row['cache_key'], (string)$row['target_format']);
			$this->setStatus($jobId, self::STATUS_EXPIRED, null);
		}
		return $this->getJob($userId, $jobId);
	}

	/**
	 * Cache download. Re-checks current source access and etag first.
	 *
	 * @return array{simpleFile:\OCP\Files\SimpleFS\ISimpleFile,mime:string,filename:string,size:int}
	 */
	public function download(string $userId, int $jobId): array
	{
		$row = $this->jobRow($userId, $jobId);
		if ((string)$row['status'] !== self::STATUS_DONE || !$this->sourceStillValid($userId, $row)) {
			throw new NotFoundException();
		}
		$file = $this->cacheFile((string)$row['cache_key'], (string)$row['target_format']);
		if ($file === null) {
			$this->setStatus($jobId, self::STATUS_EXPIRED, null);
			throw new NotFoundException();
		}
		$filename = (string)($row['output_filename'] ?? ('converted.' . $this->matrix->outputExtension((string)$row['target_format'])));
		return [
			'simpleFile' => $file,
			'mime' => ConversionMatrix::TARGET_MIMES[(string)$row['target_format']] ?? 'application/octet-stream',
			'filename' => $filename,
			'size' => (int)$file->getSize(),
		];
	}

	/**
	 * Explicitly save a new copy into a user-chosen writable folder.
	 *
	 * @return array{fileId:int,name:string}
	 */
	public function saveCopy(string $userId, int $jobId, int $folderFileId): array
	{
		$row = $this->jobRow($userId, $jobId);
		if ((string)$row['status'] !== self::STATUS_DONE || !$this->sourceStillValid($userId, $row)) {
			throw new NotFoundException();
		}
		$cache = $this->cacheFile((string)$row['cache_key'], (string)$row['target_format']);
		if ($cache === null) {
			throw new NotFoundException();
		}
		$folder = $this->files->resolveReadableFolder($userId, $folderFileId);
		if (!$folder->isUpdateable()) {
			throw new ConversionException('conversion_destination_not_writable');
		}
		if ($this->isCalibreManaged($folder)) {
			throw new ConversionException('conversion_calibre_folder_blocked');
		}

		$book = $this->books->getBook($userId, (int)$row['book_id']);
		$ext = $this->matrix->outputExtension((string)$row['target_format']);
		$base = $this->sanitizeName(((string)$book['title']) . ' - ' . (implode(', ', $book['authors']) !== '' ? implode(', ', $book['authors']) : 'Unknown') . ' - converted');
		$name = $this->uniqueName($folder, $base, $ext);

		$created = null;
		try {
			$created = $folder->newFile($name);
			$in = $cache->read();
			if (!is_resource($in)) {
				throw new ConversionException('conversion_failed');
			}
			// putContent(resource) streams through the Files view, updates the
			// file cache and closes the source stream itself.
			$created->putContent($in);
			if ((int)$created->getSize() !== (int)$cache->getSize()) {
				throw new ConversionException('conversion_failed');
			}
		} catch (\Throwable $e) {
			if ($created !== null) {
				try {
					$created->delete();
				} catch (\Throwable $cleanupError) {
					// best-effort: the conversion error is rethrown; the partial
					// copy is logged for operator cleanup.
					$this->logger->debug('BookCheck conversion copy cleanup failed', ['errorClass' => $cleanupError::class]);
				}
			}
			throw $e;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::CONVERSION_JOBS)
			->set('destination_file_id', $qb->createNamedParameter($created->getId(), IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$this->bookFiles->attachDerived($userId, (int)$row['book_id'], (int)$created->getId(), (string)$row['target_format'], $row['output_sha256'] !== null ? (string)$row['output_sha256'] : null);
		$this->audit->log($userId, 'conversion.saved_copy', 'conversion', (string)$jobId, ['fileId' => $created->getId()]);
		return ['fileId' => (int)$created->getId(), 'name' => $created->getName()];
	}

	/**
	 * Claim and run queued jobs (called by the background job / occ worker).
	 *
	 * @return array{claimed:int,done:int,failed:int}
	 */
	public function runQueued(int $max = 2): array
	{
		$max = max(1, min(5, $max));
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(Schema::CONVERSION_JOBS)
			->where($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_QUEUED)))
			->orderBy('id', 'ASC')
			->setMaxResults($max);
		$result = $qb->executeQuery();
		$ids = array_map(static fn(array $r): int => (int)$r['id'], $result->fetchAll());
		$result->closeCursor();

		$stats = ['claimed' => 0, 'done' => 0, 'failed' => 0];
		foreach ($ids as $jobId) {
			$outcome = $this->runJob($jobId);
			if ($outcome === null) {
				continue;
			}
			$stats['claimed']++;
			if ($outcome === self::STATUS_DONE) {
				$stats['done']++;
			} else {
				$stats['failed']++;
			}
		}
		return $stats;
	}

	/**
	 * @return string|null final status, or null when another worker won the claim
	 */
	public function runJob(int $jobId): ?string
	{
		$now = time();
		$pid = function_exists('posix_getpid') ? posix_getpid() : null;
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::CONVERSION_JOBS)
			->set('status', $qb->createNamedParameter(self::STATUS_RUNNING))
			->set('started_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->set('worker_pid', $qb->createNamedParameter($pid, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_QUEUED)));
		if ($qb->executeStatement() !== 1) {
			return null; // lost the claim race
		}

		$row = $this->jobRowById($jobId);
		$tempDir = null;
		try {
			$tempDir = $this->makeTempDir();
			@mkdir($tempDir . '/calibre-config', 0700, true);
			$output = $this->execute($row, $tempDir);

			$current = $this->jobRowById($jobId);
			if ((string)$current['status'] === self::STATUS_CANCELLED) {
				@unlink($output);
				return self::STATUS_CANCELLED;
			}

			$size = (int)filesize($output);
			$sha = hash_file('sha256', $output) ?: '';
			$ext = $this->matrix->outputExtension((string)$row['target_format']);
			$filename = $this->sanitizeName((string)$row['book_title'] ?: 'book') . '-converted.' . $ext;
			$this->storeCacheFile((string)$row['cache_key'], (string)$row['target_format'], $output);

			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::CONVERSION_JOBS)
				->set('status', $qb->createNamedParameter(self::STATUS_DONE))
				->set('output_filename', $qb->createNamedParameter($filename))
				->set('output_size', $qb->createNamedParameter($size, IQueryBuilder::PARAM_INT))
				->set('output_sha256', $qb->createNamedParameter($sha))
				->set('error_code', $qb->createNamedParameter(null))
				->set('worker_pid', $qb->createNamedParameter(null, IQueryBuilder::PARAM_INT))
				->set('finished_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
				->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
				->executeStatement();
			return self::STATUS_DONE;
		} catch (ConversionException $e) {
			$this->failJob($jobId, $e->getConversionCode());
			return self::STATUS_FAILED;
		} catch (\Throwable $e) {
			// Sanitized: ids/class only, never book text/paths.
			$this->logger->warning('BookCheck conversion failed', ['jobId' => $jobId, 'errorClass' => $e::class]);
			$this->failJob($jobId, 'conversion_failed');
			return self::STATUS_FAILED;
		} finally {
			if ($tempDir !== null) {
				$this->removeTempDir($tempDir);
			}
		}
	}

	/**
	 * Execute one job into a temp output path and validate it.
	 *
	 * @param array<string,mixed> $row
	 */
	private function execute(array $row, string $tempDir): string
	{
		$userId = (string)$row['user_id'];
		$sourceFileId = (int)$row['source_file_id'];
		$sourceFormat = strtolower((string)$row['source_format']);
		$target = strtolower((string)$row['target_format']);
		$ext = $this->matrix->outputExtension($target);
		$input = $tempDir . '/input.' . ($sourceFormat !== '' ? $sourceFormat : 'bin');
		$output = $tempDir . '/output.' . $ext;

		$file = $this->files->resolveReadableFile($userId, $sourceFileId, true);
		if ((string)$file->getEtag() !== (string)$row['source_etag']) {
			throw new ConversionException('conversion_source_changed', 409);
		}
		$maxBytes = $this->maxSourceBytes();
		if ((int)$file->getSize() > $maxBytes) {
			throw new ConversionException('conversion_source_too_large');
		}

		$in = $this->files->openReadStream($file);
		$out = fopen($input, 'wb');
		if ($out === false) {
			fclose($in);
			throw new ConversionException('conversion_failed');
		}
		try {
			$copied = stream_copy_to_stream($in, $out, $maxBytes + 1);
		} finally {
			fclose($in);
			fclose($out);
		}
		if ($copied === false || $copied > $maxBytes) {
			throw new ConversionException('conversion_source_too_large');
		}
		@chmod($input, 0600);

		$drm = $this->drm->detect($input, $sourceFormat);
		if ($drm['blocked']) {
			throw new ConversionException((string)$drm['code']);
		}

		if ((string)$row['engine'] === ConversionMatrix::ENGINE_BUILTIN_KEPUB) {
			$result = $this->kepub->convert($input, $output);
			if (!$result['ok']) {
				throw new ConversionException('conversion_failed');
			}
		} else {
			$binary = $this->settings->getString('converter_binary_path', '');
			$invocation = $this->adapter->buildInvocation($binary, $input, $output, $target, $tempDir, $this->matrix);
			$run = $this->runner->run($invocation['argv'], $tempDir, $invocation['env'], $this->timeoutSeconds());
			if ($run['timedOut']) {
				throw new ConversionException('conversion_timeout');
			}
			if ($run['exitCode'] !== 0) {
				throw new ConversionException('conversion_failed');
			}
		}

		$this->validateOutput($output, $target);
		return $output;
	}

	private function validateOutput(string $path, string $target): void
	{
		if (!is_file($path) || (int)filesize($path) <= 0) {
			throw new ConversionException('conversion_output_invalid');
		}
		$handle = fopen($path, 'rb');
		if ($handle === false) {
			throw new ConversionException('conversion_output_invalid');
		}
		try {
			$head = (string)fread($handle, 8);
		} finally {
			fclose($handle);
		}
		$valid = match ($target) {
			'epub', 'kepub' => str_starts_with($head, "PK\x03\x04"),
			'mobi', 'azw3' => $this->hasMobiMagic($path),
			'fb2' => str_starts_with(ltrim($head), '<'),
			'pdf' => str_starts_with($head, '%PDF'),
			default => false,
		};
		if (!$valid) {
			throw new ConversionException('conversion_output_invalid');
		}
		if ($target === 'fb2') {
			$content = (string)file_get_contents($path, false, null, 0, 4096);
			if (!str_contains($content, 'FictionBook')) {
				throw new ConversionException('conversion_output_invalid');
			}
		}
	}

	private function hasMobiMagic(string $path): bool
	{
		$handle = fopen($path, 'rb');
		if ($handle === false) {
			return false;
		}
		try {
			$header = (string)fread($handle, 68);
		} finally {
			fclose($handle);
		}
		return strlen($header) >= 68 && substr($header, 60, 8) === 'BOOKMOBI';
	}

	private function failJob(int $jobId, string $code): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::CONVERSION_JOBS)
			->set('status', $qb->createNamedParameter(self::STATUS_FAILED))
			->set('error_code', $qb->createNamedParameter($code))
			->set('worker_pid', $qb->createNamedParameter(null, IQueryBuilder::PARAM_INT))
			->set('finished_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	private function setStatus(int $jobId, string $status, ?string $errorCode): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::CONVERSION_JOBS)
			->set('status', $qb->createNamedParameter($status))
			->set('error_code', $qb->createNamedParameter($errorCode))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	private function assertQueueRoom(string $userId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from(Schema::CONVERSION_JOBS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter([self::STATUS_QUEUED, self::STATUS_RUNNING], IQueryBuilder::PARAM_STR_ARRAY)));
		$result = $qb->executeQuery();
		$active = (int)$result->fetchOne();
		$result->closeCursor();
		if ($active >= self::ACTIVE_PER_USER) {
			throw new ConversionException('conversion_queue_full', 429);
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from(Schema::CONVERSION_JOBS)
			->where($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_QUEUED)));
		$result = $qb->executeQuery();
		$queued = (int)$result->fetchOne();
		$result->closeCursor();
		if ($queued >= self::QUEUE_CAP) {
			throw new ConversionException('conversion_queue_full', 429);
		}
	}

	private function sourceStillValid(string $userId, array $row): bool
	{
		try {
			$file = $this->files->resolveReadableFile($userId, (int)$row['source_file_id'], true);
		} catch (NotFoundException) {
			return false;
		}
		if ((string)$file->getEtag() !== (string)$row['source_etag']) {
			return false;
		}
		return $this->cacheFile((string)$row['cache_key'], (string)$row['target_format']) !== null;
	}

	private function isCalibreManaged(Folder $folder): bool
	{
		$current = $folder;
		for ($depth = 0; $depth < 10; $depth++) {
			try {
				if ($current->nodeExists('metadata.db') || $current->nodeExists('metadata.opf')) {
					return true;
				}
				$parent = $current->getParent();
			} catch (\Throwable) {
				return false;
			}
			if (!$parent instanceof Folder || $parent->getId() === $current->getId()) {
				return false;
			}
			$current = $parent;
		}
		return false;
	}

	private function uniqueName(Folder $folder, string $base, string $ext): string
	{
		$base = mb_substr($base, 0, 150);
		$candidate = $base . '.' . $ext;
		for ($i = 2; $i < 50; $i++) {
			if (!$folder->nodeExists($candidate)) {
				return $candidate;
			}
			$candidate = $base . ' (' . $i . ').' . $ext;
		}
		return $base . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
	}

	private function sanitizeName(string $name): string
	{
		$name = str_replace(["\r", "\n", "\0", '/', '\\', '"'], ' ', $name);
		$name = preg_replace('/\s+/u', ' ', $name) ?? $name;
		$name = trim($name, " .");
		return $name !== '' ? $name : 'book';
	}

	private function storeCacheFile(string $cacheKey, string $target, string $sourcePath): void
	{
		$folder = $this->cacheFolder();
		$name = $cacheKey . '.' . $this->matrix->outputExtension($target);
		try {
			$entry = $folder->getFile($name);
		} catch (\Throwable) {
			$entry = $folder->newFile($name);
		}
		$in = fopen($sourcePath, 'rb');
		$out = $entry->write();
		if ($in === false || !is_resource($out)) {
			if (is_resource($in)) {
				fclose($in);
			}
			throw new ConversionException('conversion_failed');
		}
		try {
			stream_copy_to_stream($in, $out);
		} finally {
			fclose($in);
			fclose($out);
		}
		$this->enforceCacheBudget();
	}

	private function cacheFile(string $cacheKey, string $target): ?\OCP\Files\SimpleFS\ISimpleFile
	{
		$name = $cacheKey . '.' . $this->matrix->outputExtension($target);
		try {
			$file = $this->cacheFolder()->getFile($name);
		} catch (\Throwable) {
			return null;
		}
		if (time() - $file->getMTime() > self::CACHE_TTL_SECONDS) {
			try {
				$file->delete();
			} catch (\Throwable $e) {
				// best-effort: an expired cache entry is also evicted by the budget pass.
				$this->logger->debug('BookCheck expired conversion cache kept', ['errorClass' => $e::class]);
			}
			return null;
		}
		return $file;
	}

	private function deleteCacheFile(string $cacheKey, string $target): void
	{
		$name = $cacheKey . '.' . $this->matrix->outputExtension($target);
		try {
			$this->cacheFolder()->getFile($name)->delete();
		} catch (\Throwable $e) {
			// best-effort: the cache folder is swept by the budget pass.
			$this->logger->debug('BookCheck conversion cache file kept', ['errorClass' => $e::class]);
		}
	}

	private function enforceCacheBudget(): void
	{
		$folder = $this->cacheFolder();
		$budgetBytes = $this->cacheGb() * 1024 * 1024 * 1024;
		$entries = [];
		$total = 0;
		foreach ($folder->getDirectoryListing() as $entry) {
			$size = (int)$entry->getSize();
			$total += $size;
			$entries[] = ['file' => $entry, 'mtime' => $entry->getMTime(), 'size' => $size];
		}
		if ($total <= $budgetBytes) {
			return;
		}
		usort($entries, static fn(array $a, array $b): int => $a['mtime'] <=> $b['mtime']);
		foreach ($entries as $entry) {
			if ($total <= $budgetBytes) {
				break;
			}
			try {
				$entry['file']->delete();
				$total -= $entry['size'];
			} catch (\Throwable $e) {
				// best-effort: the budget is re-checked before the next write.
				$this->logger->debug('BookCheck conversion cache eviction failed', ['errorClass' => $e::class]);
			}
		}
	}

	private function cacheFolder(): \OCP\Files\SimpleFS\ISimpleFolder
	{
		try {
			return $this->appData->getFolder(self::CACHE_FOLDER);
		} catch (\Throwable) {
			return $this->appData->newFolder(self::CACHE_FOLDER);
		}
	}

	/** @return array<string,mixed> */
	private function jobRow(string $userId, int $jobId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('j.*')->from(Schema::CONVERSION_JOBS, 'j')
			->where($qb->expr()->eq('j.id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('j.user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}

	/** @return array<string,mixed> */
	private function jobRowById(int $jobId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('j.*')->selectAlias('b.title', 'book_title')
			->from(Schema::CONVERSION_JOBS, 'j')
			->leftJoin('j', Schema::USER_BOOKS, 'b', $qb->expr()->andX(
				$qb->expr()->eq('j.book_id', 'b.id'),
				$qb->expr()->eq('b.user_id', 'j.user_id'),
			))
			->where($qb->expr()->eq('j.id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}

	private function findByClientRequest(string $userId, string $clientRequestId): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::CONVERSION_JOBS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('client_request_id', $qb->createNamedParameter($clientRequestId)))
			->orderBy('id', 'DESC')->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $this->normalize($row);
	}

	private function findByCacheKey(string $userId, string $cacheKey): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::CONVERSION_JOBS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('cache_key', $qb->createNamedParameter($cacheKey)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter([self::STATUS_QUEUED, self::STATUS_RUNNING, self::STATUS_DONE], IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('id', 'DESC')->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $this->normalize($row);
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function normalize(array $row): array
	{
		return [
			'id' => (int)$row['id'],
			'bookId' => (int)$row['book_id'],
			'sourceFormat' => (string)$row['source_format'],
			'targetFormat' => (string)$row['target_format'],
			'engine' => (string)$row['engine'],
			'engineVersion' => $row['engine_version'] ?? null,
			'status' => (string)$row['status'],
			'errorCode' => $row['error_code'] ?? null,
			'outputFilename' => $row['output_filename'] ?? null,
			'outputSize' => $row['output_size'] !== null ? (int)$row['output_size'] : null,
			'destinationFileId' => $row['destination_file_id'] !== null ? (int)$row['destination_file_id'] : null,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
			'startedAt' => $row['started_at'] !== null ? (int)$row['started_at'] : null,
			'finishedAt' => $row['finished_at'] !== null ? (int)$row['finished_at'] : null,
		];
	}

	private function maxSourceMb(): int
	{
		$raw = (int)$this->settings->getString('conversion_max_source_mb', '200');
		return max(1, min(512, $raw > 0 ? $raw : 200));
	}

	private function maxSourceBytes(): int
	{
		return $this->maxSourceMb() * 1024 * 1024;
	}

	private function timeoutSeconds(): int
	{
		$raw = (int)$this->settings->getString('conversion_timeout_seconds', '300');
		return max(60, min(600, $raw > 0 ? $raw : 300));
	}

	private function cacheGb(): int
	{
		$raw = (int)$this->settings->getString('conversion_cache_gb', '5');
		return max(1, min(20, $raw > 0 ? $raw : 5));
	}

	private function makeTempDir(): string
	{
		$dir = sys_get_temp_dir() . '/bkc-conv-' . bin2hex(random_bytes(8));
		if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
			throw new \RuntimeException('temp_unavailable');
		}
		return $dir;
	}

	private function removeTempDir(string $dir): void
	{
		if (!is_dir($dir)) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $item) {
			if ($item->isDir()) {
				@rmdir($item->getPathname());
			} else {
				@unlink($item->getPathname());
			}
		}
		@rmdir($dir);
	}
}
