<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\SpoilerContext;
use OCA\BookCheck\Util\StoryGuideSchema;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;

/**
 * FM-20: AI story guides, constellations, recaps and reading help.
 *
 * All generation goes through Nextcloud TaskProcessing - BookCheck ships no AI
 * provider credentials and never calls a provider directly. Every read builds
 * its context with the spoiler firewall (pages up to the reader's locator) and
 * every stored guide is filtered again at view time. Budgets are reserved
 * before scheduling and released on failure/cancel.
 */
class AiService
{
	public const ACK_VERSION = '2026-12-22-v1';
	public const CONSENT_KEY = 'ai_consent';
	public const TEXT_TASK_TYPE = 'core:text2text';
	public const MAX_INPUT_CHARS = 120_000;
	public const MAX_CHAPTERS = 200;
	public const DEFAULT_COST_PER_1K_MILLI = 2;

	/** @var array<string,bool> */
	public const DEFAULT_FEATURES = [
		'guide' => true,
		'constellations' => true,
		'recap' => true,
		'ask' => true,
		'photoScan' => false,
	];

	public function __construct(
		private IDBConnection $db,
		private BookService $books,
		private ProgressService $progress,
		private ReflowableReaderService $reader,
		private ITaskProcessingManager $taskProcessing,
		private PreferenceService $preferences,
		private SettingsService $settings,
		private AccessControlService $access,
		private IntegrationPermissionService $permissions,
		private AuditService $audit,
		private FileAccessService $files,
		private IURLGenerator $urlGenerator,
	) {
	}

	// ------------------------------------------------------------ availability

	/** @return array<string,mixed> */
	public function availability(string $userId): array
	{
		$providerText = $this->hasTaskType(self::TEXT_TASK_TYPE, $userId);
		$providerSpeech = $this->hasTaskType('core:text2speech', $userId);
		$enabled = $this->settings->getBool('ai_enabled', false);
		$ack = $this->ackStatus();
		$features = $this->features();
		$budget = $this->budgetStatus($userId);
		$aiReady = $enabled && $providerText && $ack['acknowledged'] && $budget['serverRemainingMilli'] > 0 && $budget['userRemainingMilli'] > 0;
		return [
			'ai' => $aiReady,
			'tts' => $this->settings->getBool('tts_enabled', false) && $providerSpeech,
			'providerText' => $providerText,
			'providerSpeech' => $providerSpeech,
			'enabled' => $enabled,
			'features' => $features,
			'ack' => $ack,
			'consent' => $this->consent($userId),
			'budget' => $budget,
			'permission' => $this->permissions->isAllowed($userId, IntegrationPermissionService::AI_BUILD),
			'reason' => match (true) {
				!$enabled => 'disabled',
				!$providerText => 'no_provider',
				!$ack['acknowledged'] => 'notice_not_acknowledged',
				$budget['serverRemainingMilli'] <= 0 => 'server_budget',
				$budget['userRemainingMilli'] <= 0 => 'reader_allowance',
				default => 'available',
			},
		];
	}

	private function hasTaskType(string $taskTypeId, string $userId): bool
	{
		try {
			$types = $this->taskProcessing->getAvailableTaskTypes(false, $userId);
			return isset($types[$taskTypeId]);
		} catch (\Throwable) {
			return false;
		}
	}

	/** @return array<string,bool> */
	public function features(): array
	{
		$raw = $this->settings->getString('ai_features_json', '');
		$stored = $raw !== '' ? json_decode($raw, true) : [];
		$out = self::DEFAULT_FEATURES;
		if (is_array($stored)) {
			foreach (self::DEFAULT_FEATURES as $key => $default) {
				if (array_key_exists($key, $stored)) {
					$out[$key] = (bool)$stored[$key];
				}
			}
		}
		return $out;
	}

	/** @param array<string,mixed> $input @return array<string,bool> */
	public function saveFeatures(string $adminId, array $input): array
	{
		$this->requireAppAdmin($adminId);
		$features = $this->features();
		foreach (self::DEFAULT_FEATURES as $key => $default) {
			if (array_key_exists($key, $input)) {
				$value = $input[$key];
				$features[$key] = is_bool($value) ? $value : in_array(strtolower((string)$value), ['1', 'true', 'yes', 'on'], true);
			}
		}
		$this->settings->setString('ai_features_json', (string)json_encode($features));
		$this->audit->log($adminId, 'ai.features_changed', 'settings', 'ai', ['features' => $features]);
		return $features;
	}

	// ------------------------------------------------------ ack & consent

	/** @return array{version:string,acknowledged:bool,acknowledgedBy:?string,acknowledgedAt:?int} */
	public function ackStatus(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::AI_ACKS)
			->where($qb->expr()->eq('notice_version', $qb->createNamedParameter(self::ACK_VERSION)))
			->orderBy('acknowledged_at', 'DESC')->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return [
			'version' => self::ACK_VERSION,
			'acknowledged' => $row !== false,
			'acknowledgedBy' => $row !== false ? (string)$row['user_id'] : null,
			'acknowledgedAt' => $row !== false ? (int)$row['acknowledged_at'] : null,
		];
	}

	public function acknowledge(string $adminId): array
	{
		$this->requireAppAdmin($adminId);
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::AI_ACKS)->values([
				'user_id' => $qb->createNamedParameter($adminId),
				'notice_version' => $qb->createNamedParameter(self::ACK_VERSION),
				'acknowledged_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
		}
		$this->settings->setString('ai_ack_version', self::ACK_VERSION);
		$this->audit->log($adminId, 'ai.notice_acknowledged', 'settings', 'ai', ['version' => self::ACK_VERSION]);
		return $this->ackStatus();
	}

	/** @return array<string,string> feature → notice version */
	public function consent(string $userId): array
	{
		$stored = $this->preferences->getJson($userId, self::CONSENT_KEY) ?? [];
		$out = [];
		foreach (array_keys(self::DEFAULT_FEATURES) as $feature) {
			if (isset($stored[$feature]) && is_string($stored[$feature])) {
				$out[$feature] = $stored[$feature];
			}
		}
		return $out;
	}

	public function giveConsent(string $userId, string $feature): array
	{
		if (!array_key_exists($feature, self::DEFAULT_FEATURES)) {
			throw new ValidationException('Unknown AI feature.', ['feature' => 'invalid']);
		}
		$consent = $this->consent($userId);
		$consent[$feature] = self::ACK_VERSION;
		$this->preferences->saveJson($userId, self::CONSENT_KEY, $consent);
		$this->audit->log($userId, 'ai.consent_given', 'user', $userId, ['feature' => $feature, 'version' => self::ACK_VERSION]);
		return $consent;
	}

	private function requireConsent(string $userId, string $feature): void
	{
		$consent = $this->consent($userId);
		if (($consent[$feature] ?? '') !== self::ACK_VERSION) {
			throw new ForbiddenException('Confirm what is sent to the AI provider first.', ['consent' => 'required']);
		}
	}

	// ---------------------------------------------------------------- budget

	/** @return array<string,mixed> */
	public function budgetStatus(string $userId): array
	{
		$month = gmdate('Y-m');
		$serverBudget = (int)$this->settings->getString('ai_monthly_budget_milli', '1000');
		$allowance = (int)$this->settings->getString('ai_reader_allowance_milli', '250');
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('cost_milli'))->from(Schema::AI_USAGE)
			->where($qb->expr()->eq('month', $qb->createNamedParameter($month)));
		$result = $qb->executeQuery();
		$serverUsed = (int)$result->fetchOne();
		$result->closeCursor();
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('cost_milli'))->from(Schema::AI_USAGE)
			->where($qb->expr()->eq('month', $qb->createNamedParameter($month)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$userUsed = (int)$result->fetchOne();
		$result->closeCursor();
		$reserved = $this->reservedCosts($userId);
		return [
			'month' => $month,
			'monthlyBudgetMilli' => $serverBudget,
			'serverUsedMilli' => $serverUsed,
			'serverRemainingMilli' => max(0, $serverBudget - $serverUsed - $reserved['server']),
			'readerAllowanceMilli' => $allowance,
			'userUsedMilli' => $userUsed,
			'userRemainingMilli' => max(0, $allowance - $userUsed - $reserved['user']),
		];
	}

	/** @return array{server:int,user:int} */
	private function reservedCosts(string $userId): array
	{
		$server = $this->sumReserved(null);
		return ['server' => $server, 'user' => $this->sumReserved($userId)];
	}

	private function sumReserved(?string $userId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('reserved_cost'))->from(Schema::AI_JOBS)
			->where($qb->expr()->in('status', $qb->createNamedParameter(['queued', 'running'], IQueryBuilder::PARAM_STR_ARRAY)));
		if ($userId !== null) {
			$qb->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		}
		$result = $qb->executeQuery();
		$value = (int)$result->fetchOne();
		$result->closeCursor();
		return $value;
	}

	private function reserve(string $userId, int $bookId, int $fileId, ?string $etag, string $feature, int $estimate, string $inputHash): int
	{
		$budget = $this->budgetStatus($userId);
		if ($estimate > $budget['serverRemainingMilli'] || $estimate > $budget['userRemainingMilli']) {
			throw new ForbiddenException('AI budget is exhausted for this month.', ['budget' => 'exhausted']);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from(Schema::AI_JOBS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter(['queued', 'running'], IQueryBuilder::PARAM_STR_ARRAY)));
		$result = $qb->executeQuery();
		$active = (int)$result->fetchOne();
		$result->closeCursor();
		if ($active >= 2) {
			throw new ForbiddenException('You already have AI work running. Wait for it to finish.', ['concurrency' => 'limit']);
		}
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::AI_JOBS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
			'file_id' => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
			'file_etag' => $qb->createNamedParameter($etag),
			'feature' => $qb->createNamedParameter($feature),
			'status' => $qb->createNamedParameter('queued'),
			'input_hash' => $qb->createNamedParameter($inputHash),
			'reserved_cost' => $qb->createNamedParameter($estimate, IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		return (int)$qb->getLastInsertId();
	}

	private function recordUsage(string $userId, string $feature, int $inputTokens, int $outputTokens, int $costMilli): void
	{
		$month = gmdate('Y-m');
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$updated = $qb->update(Schema::AI_USAGE)
			->set('requests', $qb->createFunction('requests + 1'))
			->set('input_tokens', $qb->createFunction('input_tokens + ' . $inputTokens))
			->set('output_tokens', $qb->createFunction('output_tokens + ' . $outputTokens))
			->set('cost_milli', $qb->createFunction('cost_milli + ' . $costMilli))
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('month', $qb->createNamedParameter($month)))
			->andWhere($qb->expr()->eq('feature', $qb->createNamedParameter($feature)))
			->executeStatement();
		if ($updated === 0) {
			try {
				$qb = $this->db->getQueryBuilder();
				$qb->insert(Schema::AI_USAGE)->values([
					'user_id' => $qb->createNamedParameter($userId),
					'month' => $qb->createNamedParameter($month),
					'feature' => $qb->createNamedParameter($feature),
					'requests' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
					'input_tokens' => $qb->createNamedParameter($inputTokens, IQueryBuilder::PARAM_INT),
					'output_tokens' => $qb->createNamedParameter($outputTokens, IQueryBuilder::PARAM_INT),
					'cost_milli' => $qb->createNamedParameter($costMilli, IQueryBuilder::PARAM_INT),
					'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				])->executeStatement();
			} catch (\OCP\DB\Exception $e) {
				if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
					throw $e;
				}
			}
		}
	}

	/** @return list<array<string,mixed>> */
	public function usage(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::AI_USAGE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('month', 'DESC')->addOrderBy('feature', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(static fn(array $row): array => [
			'month' => (string)$row['month'],
			'feature' => (string)$row['feature'],
			'requests' => (int)$row['requests'],
			'inputTokens' => (int)$row['input_tokens'],
			'outputTokens' => (int)$row['output_tokens'],
			'costMilli' => (int)$row['cost_milli'],
		], $rows);
	}

	// ------------------------------------------------------------ guide build

	/**
	 * @return array<string,mixed> estimate or, with confirm, the queued job
	 */
	public function buildGuide(string $userId, int $bookId, bool $confirm): array
	{
		$availability = $this->availability($userId);
		if (!$availability['ai'] || !$availability['features']['guide']) {
			throw new ForbiddenException('AI story guides are not available.', ['ai' => 'unavailable']);
		}
		if (!$this->permissions->isAllowed($userId, IntegrationPermissionService::AI_BUILD)) {
			throw new ForbiddenException('You are not allowed to build story guides.', ['permission' => 'denied']);
		}
		$this->requireConsent($userId, 'guide');
		$book = $this->books->getBook($userId, $bookId);
		$chapters = $this->chapterTexts($userId, $bookId);
		$context = SpoilerContext::upTo($chapters, 100.0, self::MAX_INPUT_CHARS);
		$chars = mb_strlen($context['text']);
		$tokens = (int)ceil($chars / 4);
		$costPer1k = (int)$this->settings->getString('ai_cost_per_1k_milli', (string)self::DEFAULT_COST_PER_1K_MILLI);
		$estimate = (int)ceil(($tokens / 1000) * $costPer1k) + 10;
		$estimatePayload = [
			'chars' => $chars,
			'chapters' => count($chapters),
			'estimatedInputTokens' => $tokens,
			'estimatedCostMilli' => $estimate,
			'budget' => $this->budgetStatus($userId),
			'confirmRequired' => true,
		];
		if (!$confirm) {
			return $estimatePayload;
		}
		$etag = (string)($book['etag'] ?? '');
		$inputHash = hash('sha256', $userId . ':' . $bookId . ':' . $etag . ':' . $chars);
		$jobId = $this->reserve($userId, $bookId, (int)$book['fileId'], $etag, 'guide', $estimate, $inputHash);
		$prompt = $this->guidePrompt($context['text']);
		$task = new Task(self::TEXT_TASK_TYPE, ['input' => $prompt], 'bookcheck', $userId, 'ai-job-' . $jobId);
		$this->taskProcessing->scheduleTask($task);
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::AI_JOBS)
			->set('task_id', $qb->createNamedParameter($task->getId(), $task->getId() === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
			->set('status', $qb->createNamedParameter('running'))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		return array_merge($estimatePayload, ['jobId' => $jobId, 'status' => 'running']);
	}

	private function guidePrompt(string $text): string
	{
		return "You are building a spoiler-safe story guide for a book.\n"
			. "Return ONLY strict JSON with this shape:\n"
			. '{"characters":[{"name","description","firstAppearanceChapter"}],"places":[...],"terms":[...],'
			. '"relationships":[{"from","to","description","firstAppearanceChapter"}],'
			. '"chapterSummaries":[{"chapter","summary"}],"chapterFacts":[{"chapter","facts":["..."]}]}' . "\n"
			. "firstAppearanceChapter and chapter are 0-based chapter indexes. Do not invent facts outside the text.\n\n"
			. "BOOK TEXT:\n" . $text;
	}

	/**
	 * Advance queued/running jobs. Safe to call from cron and from an explicit
	 * "process now"; a job that the provider finished stores a validated guide
	 * or fails with no partial guide.
	 *
	 * @return array{processed:int,succeeded:int,failed:int,cancelled:int}
	 */
	public function processJobs(string $userId, ?int $jobId = null, int $limit = 5): array
	{
		$out = ['processed' => 0, 'succeeded' => 0, 'failed' => 0, 'cancelled' => 0];
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::AI_JOBS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter(['queued', 'running'], IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('id', 'ASC')->setMaxResults($limit);
		if ($jobId !== null) {
			$qb->andWhere($qb->expr()->eq('id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)));
		}
		$result = $qb->executeQuery();
		$jobs = $result->fetchAll();
		$result->closeCursor();
		foreach ($jobs as $job) {
			$out['processed']++;
			if ($job['task_id'] === null) {
				$this->finishJob((int)$job['id'], 'failed', 'task_missing', 0, 0, 0);
				$out['failed']++;
				continue;
			}
			try {
				$task = $this->taskProcessing->getTask((int)$job['task_id']);
			} catch (\Throwable) {
				$this->finishJob((int)$job['id'], 'failed', 'task_missing', 0, 0, 0);
				$out['failed']++;
				continue;
			}
			$status = $task->getStatus();
			if ($status === Task::STATUS_CANCELLED) {
				$this->finishJob((int)$job['id'], 'cancelled', 'cancelled', 0, 0, 0);
				$out['cancelled']++;
				continue;
			}
			if ($status === Task::STATUS_FAILED) {
				$this->finishJob((int)$job['id'], 'failed', 'provider_failed', 0, 0, 0);
				$out['failed']++;
				continue;
			}
			if ($status !== Task::STATUS_SUCCESSFUL) {
				continue;
			}
			$output = $task->getOutput();
			$raw = is_array($output) && is_scalar($output['output'] ?? null) ? (string)$output['output'] : '';
			$decoded = $this->decodeGuideJson($raw);
			$validated = StoryGuideSchema::validate($decoded);
			if (!$validated['ok']) {
				$this->finishJob((int)$job['id'], 'failed', 'invalid_output', 0, 0, 0);
				$out['failed']++;
				continue;
			}
			$promptText = $task->getInput()['input'] ?? '';
			$inputTokens = is_string($promptText) ? (int)ceil(mb_strlen($promptText) / 4) : 0;
			$outputTokens = (int)ceil(mb_strlen($raw) / 4);
			$costPer1k = (int)$this->settings->getString('ai_cost_per_1k_milli', (string)self::DEFAULT_COST_PER_1K_MILLI);
			$cost = (int)ceil((($inputTokens + $outputTokens) / 1000) * $costPer1k);
			$this->storeGuide($userId, $job, $validated['guide']);
			$this->recordUsage($userId, 'guide', $inputTokens, $outputTokens, $cost);
			$this->finishJob((int)$job['id'], 'succeeded', null, $inputTokens + $outputTokens, $cost, 1);
			$out['succeeded']++;
		}
		return $out;
	}

	public function cancelJob(string $userId, int $jobId): array
	{
		$job = $this->job($userId, $jobId);
		if (in_array((string)$job['status'], ['succeeded', 'failed', 'cancelled'], true)) {
			return $this->serializeJob($job);
		}
		if ($job['task_id'] !== null) {
			try {
				$this->taskProcessing->cancelTask((int)$job['task_id']);
			} catch (\Throwable) {
			}
		}
		$this->finishJob($jobId, 'cancelled', 'cancelled', 0, 0, 0);
		return $this->serializeJob($this->job($userId, $jobId));
	}

	/** @return array<string,mixed> */
	public function jobStatus(string $userId, int $jobId): array
	{
		return $this->serializeJob($this->job($userId, $jobId));
	}

	/** @param array<string,mixed> $job */
	private function storeGuide(string $userId, array $job, array $guide): void
	{
		$json = (string)json_encode($guide, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$existing = $qb->select('id')->from(Schema::STORY_GUIDES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter((int)$job['book_id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('file_etag', $qb->createNamedParameter((string)($job['file_etag'] ?? ''))));
		$result = $qb->executeQuery();
		$id = $result->fetchOne();
		$result->closeCursor();
		if ($id !== false && $id !== null) {
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::STORY_GUIDES)
				->set('guide_json', $qb->createNamedParameter($json))
				->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$id, IQueryBuilder::PARAM_INT)))
				->executeStatement();
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::STORY_GUIDES)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'book_id' => $qb->createNamedParameter((int)$job['book_id'], IQueryBuilder::PARAM_INT),
			'file_id' => $qb->createNamedParameter((int)$job['file_id'], IQueryBuilder::PARAM_INT),
			'file_etag' => $qb->createNamedParameter((string)($job['file_etag'] ?? '')),
			'guide_json' => $qb->createNamedParameter($json),
			'schema_version' => $qb->createNamedParameter(StoryGuideSchema::VERSION, IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
	}

	private function finishJob(int $jobId, string $status, ?string $error, int $tokens, int $cost, int $released): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::AI_JOBS)
			->set('status', $qb->createNamedParameter($status))
			->set('error_code', $qb->createNamedParameter($error))
			->set('actual_tokens', $qb->createNamedParameter($tokens, IQueryBuilder::PARAM_INT))
			->set('reserved_cost', $qb->createNamedParameter($released === 1 ? $cost : 0, IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->set('ended_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	// -------------------------------------------------------------- guide reads

	/** @return array<string,mixed> */
	public function guide(string $userId, int $bookId): array
	{
		$book = $this->books->getBook($userId, $bookId);
		$row = $this->guideRow($userId, $bookId);
		$guide = json_decode((string)$row['guide_json'], true);
		if (!is_array($guide)) {
			throw new NotFoundException();
		}
		$percent = (float)($this->progress->getProgress($userId, $bookId)['percent'] ?? 0);
		$chapterCount = max(1, min(self::MAX_CHAPTERS, count($this->reader->toc($userId, $bookId))));
		$visible = StoryGuideSchema::visibleAt($guide, $percent, $chapterCount);
		$visible['bookId'] = $bookId;
		$visible['title'] = $book['title'];
		$visible['authors'] = $book['authors'];
		return $visible;
	}

	/**
	 * Recap / "where you stopped" from guide facts up to progress.
	 *
	 * @return array<string,mixed>
	 */
	public function recap(string $userId, int $bookId): array
	{
		$book = $this->books->getBook($userId, $bookId);
		$percent = (float)($this->progress->getProgress($userId, $bookId)['percent'] ?? 0);
		$chapters = $this->chapterTexts($userId, $bookId);
		$context = SpoilerContext::upTo($chapters, $percent, 40_000);
		try {
			$guide = $this->guide($userId, $bookId);
			$facts = [];
			foreach ($guide['chapterFacts'] as $entry) {
				foreach ($entry['facts'] as $fact) {
					$facts[] = $fact;
				}
			}
			return ['whereYouStopped' => $guide['chapterSummaries'] !== [] ? end($guide['chapterSummaries'])['summary'] : '', 'storySoFar' => implode(' ', array_slice($facts, -10)), 'basedOnPagesRead' => true, 'percent' => $percent, 'title' => $book['title']];
		} catch (NotFoundException) {
			// No guide: honest empty recap, never a future-chapter summary.
			return ['whereYouStopped' => '', 'storySoFar' => '', 'basedOnPagesRead' => true, 'percent' => $percent, 'title' => $book['title'], 'contextChars' => mb_strlen($context['text'])];
		}
	}

	/**
	 * Ask about the story so far. The model only ever sees excerpts up to the
	 * reader's current locator and the answer cites the chapters sent.
	 *
	 * @return array<string,mixed>
	 */
	public function ask(string $userId, int $bookId, string $question): array
	{
		$question = trim($question);
		if ($question === '' || mb_strlen($question) > 2000) {
			throw new ValidationException('Enter a question (up to 2000 characters).', ['question' => 'invalid']);
		}
		$availability = $this->availability($userId);
		if (!$availability['ai'] || !$availability['features']['ask']) {
			throw new ForbiddenException('AI reading help is not available.', ['ai' => 'unavailable']);
		}
		$this->requireConsent($userId, 'ask');
		$book = $this->books->getBook($userId, $bookId);
		$percent = (float)($this->progress->getProgress($userId, $bookId)['percent'] ?? 0);
		$context = SpoilerContext::upTo($this->chapterTexts($userId, $bookId), $percent, 60_000);
		if ($context['text'] === '') {
			throw new ValidationException('Read a page first - there is no text up to your position yet.', ['question' => 'no_context']);
		}
		$prompt = "Answer only from the excerpts below, which are the pages the reader has already read. "
			. "Never mention anything from later chapters. Cite chapter titles you used.\n\n"
			. "QUESTION: " . $question . "\n\nEXCERPTS:\n" . $context['text'];
		$task = new Task(self::TEXT_TASK_TYPE, ['input' => $prompt], 'bookcheck', $userId);
		$result = $this->taskProcessing->runTask($task);
		$output = $result->getOutput();
		$answer = is_array($output) && is_scalar($output['output'] ?? null) ? (string)$output['output'] : '';
		if ($answer === '') {
			throw new \RuntimeException('The AI provider returned no answer.');
		}
		$inputTokens = (int)ceil(mb_strlen($prompt) / 4);
		$outputTokens = (int)ceil(mb_strlen($answer) / 4);
		$costPer1k = (int)$this->settings->getString('ai_cost_per_1k_milli', (string)self::DEFAULT_COST_PER_1K_MILLI);
		$cost = (int)ceil((($inputTokens + $outputTokens) / 1000) * $costPer1k);
		$budget = $this->budgetStatus($userId);
		if ($cost > $budget['serverRemainingMilli'] || $cost > $budget['userRemainingMilli']) {
			throw new ForbiddenException('AI budget is exhausted for this month.', ['budget' => 'exhausted']);
		}
		$this->recordUsage($userId, 'ask', $inputTokens, $outputTokens, $cost);
		$titles = array_map(static fn(array $chapter): string => $chapter['title'], $context['read']);
		return ['answer' => $answer, 'sources' => $titles, 'basedOnPagesRead' => true, 'percent' => $percent, 'title' => $book['title'], 'aiGenerated' => true];
	}

	// --------------------------------------------------------------- sharing

	/** @return array{shareId:int,token:string,url:string,expiresAt:int} */
	public function shareGuide(string $userId, int $bookId, int $expiryDays = 30): array
	{
		$guide = $this->guide($userId, $bookId);
		$guideRow = $this->guideRow($userId, $bookId);
		$days = max(1, min(90, $expiryDays));
		$token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::GUIDE_SHARES)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'guide_id' => $qb->createNamedParameter((int)$guideRow['id'], IQueryBuilder::PARAM_INT),
			'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
			'token_hash' => $qb->createNamedParameter(hash('sha256', $token)),
			'snapshot_json' => $qb->createNamedParameter((string)json_encode($guide, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
			'expires_at' => $qb->createNamedParameter($now + $days * 86400, IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$id = (int)$qb->getLastInsertId();
		$this->audit->log($userId, 'ai.guide_shared', 'share', (string)$id, ['days' => $days]);
		return [
			'shareId' => $id,
			'token' => $token,
			'url' => $this->urlGenerator->linkToRouteAbsolute('bookcheck.ai.guideShare', ['token' => $token]),
			'expiresAt' => $now + $days * 86400,
		];
	}

	public function revokeShare(string $userId, int $shareId): void
	{
		$qb = $this->db->getQueryBuilder();
		$updated = $qb->update(Schema::GUIDE_SHARES)
			->set('revoked_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($shareId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('revoked_at'))
			->executeStatement();
		if ($updated === 0) {
			throw new NotFoundException();
		}
		$this->audit->log($userId, 'ai.guide_share_revoked', 'share', (string)$shareId, []);
	}

	/**
	 * Guest read: uniform null for unknown, expired, revoked, or when the owner
	 * lost access to the source book. Token-bearing values are never logged.
	 *
	 * @return array<string,mixed>|null
	 */
	public function resolveShare(string $token): ?array
	{
		if ($token === '' || strlen($token) > 128) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::GUIDE_SHARES)
			->where($qb->expr()->eq('token_hash', $qb->createNamedParameter(hash('sha256', $token))))
			->andWhere($qb->expr()->isNull('revoked_at'))
			->andWhere($qb->expr()->gt('expires_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			return null;
		}
		$owner = (string)$row['user_id'];
		$bookId = (int)$row['book_id'];
		try {
			$book = $this->books->getBook($owner, $bookId);
			$this->files->resolveReadableFile($owner, (int)$book['fileId'], true);
		} catch (NotFoundException) {
			// Owner lost the source: revoke and hide.
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::GUIDE_SHARES)
				->set('revoked_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
				->executeStatement();
			return null;
		}
		$snapshot = json_decode((string)$row['snapshot_json'], true);
		if (!is_array($snapshot)) {
			return null;
		}
		return ['guide' => $snapshot, 'expiresAt' => (int)$row['expires_at'], 'title' => $book['title'], 'authors' => $book['authors']];
	}

	/** @return array<string,mixed> the guide row for the book's current etag */
	private function guideRow(string $userId, int $bookId): array
	{
		$book = $this->books->getBook($userId, $bookId);
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::STORY_GUIDES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->orderBy('updated_at', 'DESC')->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false || (string)$row['file_etag'] !== (string)($book['etag'] ?? '')) {
			// A guide for an older file version is never served.
			throw new NotFoundException();
		}
		return $row;
	}

	// --------------------------------------------------------------- context

	/**
	 * Readable chapter texts for the book (sanitized reader HTML → plain text).
	 *
	 * @return list<array{index:int,title:string,text:string}>
	 */
	public function chapterTexts(string $userId, int $bookId, int $maxChapters = self::MAX_CHAPTERS): array
	{
		$toc = $this->reader->toc($userId, $bookId);
		$out = [];
		$index = 0;
		foreach (array_slice($toc, 0, max(1, min(self::MAX_CHAPTERS, $maxChapters))) as $entry) {
			$href = (string)($entry['href'] ?? '');
			if ($href === '') {
				continue;
			}
			try {
				$chapter = $this->reader->chapter($userId, $bookId, $href);
			} catch (\Throwable) {
				continue;
			}
			$text = trim(html_entity_decode(strip_tags((string)($chapter['html'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			if ($text === '') {
				continue;
			}
			$out[] = ['index' => $index, 'title' => (string)($entry['label'] ?? ('Chapter ' . ($index + 1))), 'text' => $text];
			$index++;
		}
		return $out;
	}

	// --------------------------------------------------------------- helpers

	private function decodeGuideJson(string $raw): mixed
	{
		$text = trim($raw);
		if (preg_match('/```(?:json)?\s*(.*?)```/s', $text, $m) === 1) {
			$text = trim($m[1]);
		}
		$start = strpos($text, '{');
		$end = strrpos($text, '}');
		if ($start !== false && $end !== false && $end > $start) {
			$text = substr($text, $start, $end - $start + 1);
		}
		return json_decode($text, true);
	}

	/** @return array<string,mixed> */
	private function job(string $userId, int $jobId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::AI_JOBS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($jobId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function serializeJob(array $row): array
	{
		return [
			'id' => (int)$row['id'],
			'bookId' => (int)$row['book_id'],
			'feature' => (string)$row['feature'],
			'status' => (string)$row['status'],
			'errorCode' => $row['error_code'] ?? null,
			'reservedCost' => (int)$row['reserved_cost'],
			'actualTokens' => (int)$row['actual_tokens'],
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}

	private function requireAppAdmin(string $userId): void
	{
		if (!$this->access->isAppAdmin($userId)) {
			throw new ForbiddenException('BookCheck app admin access is required.');
		}
	}
}
