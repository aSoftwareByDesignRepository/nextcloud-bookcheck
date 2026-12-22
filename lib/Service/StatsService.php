<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\ExportSanitizer;
use OCA\BookCheck\Util\ReadingStatsCalculator;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;

/**
 * FM-10 / AC-10-1…6: dashboard, goals, statistics, reading log and Year in
 * Review, computed locally with no telemetry. Daily aggregates are persisted
 * in `bkc_daily_stats` and recomputed from sessions (late events safe).
 */
class StatsService
{
	public function __construct(
		private IDBConnection $db,
		private ReadingStatsCalculator $calculator,
		private ExportSanitizer $sanitizer,
		private IConfig $config,
	) {
	}

	public function timezoneFor(string $userId): string
	{
		$tz = (string)$this->config->getUserValue($userId, 'core', 'timezone', '');
		return $tz !== '' ? $tz : date_default_timezone_get();
	}

	/**
	 * Rebuild daily aggregates from sessions. Idempotent; call after session
	 * writes and from the background job.
	 */
	public function recompute(string $userId, int $daysBack = 400): void
	{
		$daysBack = max(1, min(3650, $daysBack));
		$from = time() - $daysBack * 86400;
		$tz = $this->timezoneFor($userId);

		$qb = $this->db->getQueryBuilder();
		$qb->select('started_at', 'seconds')->from(Schema::SESSIONS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gte('started_at', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$sessions = $result->fetchAll();
		$result->closeCursor();

		$daily = $this->calculator->dailySeconds($sessions, $tz);

		$this->db->beginTransaction();
		try {
			$delete = $this->db->getQueryBuilder();
			$delete->delete(Schema::DAILY_STATS)
				->where($delete->expr()->eq('user_id', $delete->createNamedParameter($userId)))
				->andWhere($delete->expr()->gte('day', $delete->createNamedParameter($this->calculator->localDay($from, $tz))));
			$delete->executeStatement();

			$now = time();
			foreach ($daily as $day => $seconds) {
				$insert = $this->db->getQueryBuilder();
				$insert->insert(Schema::DAILY_STATS)->values([
					'user_id' => $insert->createNamedParameter($userId),
					'day' => $insert->createNamedParameter($day),
					'seconds' => $insert->createNamedParameter($seconds, IQueryBuilder::PARAM_INT),
					'pages' => $insert->createNamedParameter(0, IQueryBuilder::PARAM_INT),
					'updated_at' => $insert->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				])->executeStatement();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/** @return array<string,mixed> */
	public function summary(string $userId): array
	{
		$this->recompute($userId, 45);
		$tz = $this->timezoneFor($userId);
		$today = $this->calculator->localDay(time(), $tz);
		$daily = $this->dailyMap($userId, 365);
		$goals = $this->getGoals($userId);

		$todaySeconds = $daily[$today] ?? 0;
		$streak = $this->calculator->streak($daily, $today, $tz);

		$yearStart = (new \DateTimeImmutable($today, new \DateTimeZone($tz)))->setDate((int)substr($today, 0, 4), 1, 1)->setTime(0, 0)->getTimestamp();
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('p.id'))->from(Schema::PROGRESS, 'p')
			->where($qb->expr()->eq('p.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gte('p.finished_at', $qb->createNamedParameter($yearStart, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$finishedThisYear = (int)$result->fetchOne();
		$result->closeCursor();

		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('b.id'))->from(Schema::USER_BOOKS, 'b')
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('b.status', $qb->createNamedParameter('reading')));
		$result = $qb->executeQuery();
		$inProgress = (int)$result->fetchOne();
		$result->closeCursor();

		$annualGoal = (int)$goals['annualBooks'];
		return [
			'today' => $today,
			'todaySeconds' => $todaySeconds,
			'todayMinutes' => (int)round($todaySeconds / 60),
			'dailyMinutesGoal' => (int)$goals['dailyMinutes'],
			'streak' => $streak,
			'heatmap' => $this->heatmap($daily, 365),
			'rhythm' => $this->calculator->weekdayRhythm(array_slice($daily, -90, null, true), $tz),
			'booksInProgress' => $inProgress,
			'booksFinishedThisYear' => $finishedThisYear,
			'annualBooksGoal' => $annualGoal,
			'yearProjection' => $this->calculator->yearProjection([
				'booksFinishedThisYear' => $finishedThisYear,
				'pagesThisYear' => 0,
			], $today),
			'diversityScore' => $this->diversity($userId),
			'totalSeconds365' => array_sum($daily),
		];
	}

	/** @return array{dailyMinutes:int,dailyPages:int,annualBooks:int,updatedAt:int} */
	public function getGoals(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::GOALS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			return ['dailyMinutes' => 0, 'dailyPages' => 0, 'annualBooks' => 0, 'updatedAt' => 0];
		}
		return [
			'dailyMinutes' => (int)$row['daily_minutes'],
			'dailyPages' => (int)$row['daily_pages'],
			'annualBooks' => (int)$row['annual_books'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}

	/**
	 * @param array{dailyMinutes?:int,dailyPages?:int,annualBooks?:int} $fields
	 * @return array<string,mixed>
	 */
	public function saveGoals(string $userId, array $fields): array
	{
		$bounds = ['dailyMinutes' => [0, 1440], 'dailyPages' => [0, 10000], 'annualBooks' => [0, 10000]];
		$current = $this->getGoals($userId);
		foreach ($bounds as $key => [$min, $max]) {
			if (!array_key_exists($key, $fields)) {
				continue;
			}
			if (!is_numeric($fields[$key]) || (int)$fields[$key] < $min || (int)$fields[$key] > $max) {
				throw new ValidationException('Enter a value between ' . $min . ' and ' . $max . '.', [$key => 'invalid']);
			}
			$current[$key] = (int)$fields[$key];
		}
		$now = time();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::GOALS)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'daily_minutes' => $qb->createNamedParameter($current['dailyMinutes'], IQueryBuilder::PARAM_INT),
				'daily_pages' => $qb->createNamedParameter($current['dailyPages'], IQueryBuilder::PARAM_INT),
				'annual_books' => $qb->createNamedParameter($current['annualBooks'], IQueryBuilder::PARAM_INT),
				'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::GOALS)
				->set('daily_minutes', $qb->createNamedParameter($current['dailyMinutes'], IQueryBuilder::PARAM_INT))
				->set('daily_pages', $qb->createNamedParameter($current['dailyPages'], IQueryBuilder::PARAM_INT))
				->set('annual_books', $qb->createNamedParameter($current['annualBooks'], IQueryBuilder::PARAM_INT))
				->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->executeStatement();
		}
		return $this->getGoals($userId);
	}

	/**
	 * Reading log, newest first.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function log(string $userId, ?int $from = null, ?int $to = null, int $limit = 100): array
	{
		$limit = max(1, min(500, $limit));
		$qb = $this->db->getQueryBuilder();
		$qb->select('s.*')->selectAlias('b.title', 'book_title')
			->from(Schema::SESSIONS, 's')
			->leftJoin('s', Schema::USER_BOOKS, 'b', $qb->expr()->andX(
				$qb->expr()->eq('s.book_id', 'b.id'),
				$qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)),
			))
			->where($qb->expr()->eq('s.user_id', $qb->createNamedParameter($userId)))
			->orderBy('s.started_at', 'DESC')
			->setMaxResults($limit);
		if ($from !== null) {
			$qb->andWhere($qb->expr()->gte('s.started_at', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)));
		}
		if ($to !== null) {
			$qb->andWhere($qb->expr()->lte('s.started_at', $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT)));
		}
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => [
			'id' => (int)$row['id'],
			'bookId' => (int)$row['book_id'],
			'bookTitle' => (string)($row['book_title'] ?? ''),
			'startedAt' => (int)$row['started_at'],
			'endedAt' => $row['ended_at'] !== null ? (int)$row['ended_at'] : null,
			'seconds' => (int)$row['seconds'],
			'source' => (string)($row['client'] ?? 'web'),
		], $rows);
	}

	/** @return array<string,mixed> */
	public function addManualSession(string $userId, int $bookId, int $startedAt, int $seconds): array
	{
		$book = $this->bookForUser($userId, $bookId);
		if ($seconds < 1 || $seconds > 86400) {
			throw new ValidationException('Enter a duration between 1 second and 24 hours.', ['seconds' => 'invalid']);
		}
		if ($startedAt < 1 || $startedAt > time() + 300) {
			throw new ValidationException('Choose a valid start time.', ['startedAt' => 'invalid']);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::SESSIONS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
			'client' => $qb->createNamedParameter('manual'),
			'started_at' => $qb->createNamedParameter($startedAt, IQueryBuilder::PARAM_INT),
			'ended_at' => $qb->createNamedParameter($startedAt + $seconds, IQueryBuilder::PARAM_INT),
			'seconds' => $qb->createNamedParameter($seconds, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$id = (int)$qb->getLastInsertId();
		$this->recompute($userId, 400);
		return $this->sessionForUser($userId, $id);
	}

	/** @return array<string,mixed> */
	public function updateSession(string $userId, int $sessionId, array $fields): array
	{
		$this->sessionForUser($userId, $sessionId);
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::SESSIONS);
		if (array_key_exists('seconds', $fields)) {
			if (!is_numeric($fields['seconds']) || (int)$fields['seconds'] < 0 || (int)$fields['seconds'] > 86400) {
				throw new ValidationException('Enter a duration between 0 and 86400 seconds.', ['seconds' => 'invalid']);
			}
			$qb->set('seconds', $qb->createNamedParameter((int)$fields['seconds'], IQueryBuilder::PARAM_INT));
		}
		if (array_key_exists('startedAt', $fields)) {
			if (!is_numeric($fields['startedAt']) || (int)$fields['startedAt'] < 1) {
				throw new ValidationException('Choose a valid start time.', ['startedAt' => 'invalid']);
			}
			$qb->set('started_at', $qb->createNamedParameter((int)$fields['startedAt'], IQueryBuilder::PARAM_INT));
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->recompute($userId, 400);
		return $this->sessionForUser($userId, $sessionId);
	}

	public function deleteSession(string $userId, int $sessionId): void
	{
		$this->sessionForUser($userId, $sessionId);
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::SESSIONS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->recompute($userId, 400);
	}

	/**
	 * Year in Review: local-only, no telemetry, with an accessible text
	 * summary and the same numbers as a data table.
	 *
	 * @return array<string,mixed>
	 */
	public function yearInReview(string $userId, int $year): array
	{
		if ($year < 1970 || $year > 3000) {
			throw new ValidationException('Choose a valid year.', ['year' => 'invalid']);
		}
		$tz = new \DateTimeZone($this->timezoneFor($userId));
		$start = (new \DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year), $tz))->getTimestamp();
		$end = (new \DateTimeImmutable(sprintf('%04d-12-31 23:59:59', $year), $tz))->getTimestamp();

		$qb = $this->db->getQueryBuilder();
		$qb->select('started_at', 'seconds', 'client')->from(Schema::SESSIONS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gte('started_at', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('started_at', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$sessions = $result->fetchAll();
		$result->closeCursor();

		$totalSeconds = 0;
		$sources = [];
		$daily = [];
		foreach ($sessions as $session) {
			$seconds = (int)$session['seconds'];
			if ($seconds < 10) {
				continue;
			}
			$totalSeconds += $seconds;
			$source = (string)($session['client'] ?? 'web');
			$sources[$source] = ($sources[$source] ?? 0) + $seconds;
			$day = $this->calculator->localDay((int)$session['started_at'], $tz->getName());
			$daily[$day] = ($daily[$day] ?? 0) + $seconds;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('p.id'))->from(Schema::PROGRESS, 'p')
			->where($qb->expr()->eq('p.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gte('p.finished_at', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('p.finished_at', $qb->createNamedParameter($end, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$booksFinished = (int)$result->fetchOne();
		$result->closeCursor();

		$bestDay = null;
		$bestSeconds = 0;
		foreach ($daily as $day => $seconds) {
			if ($seconds > $bestSeconds) {
				$bestSeconds = $seconds;
				$bestDay = $day;
			}
		}

		$dayCount = count($daily);
		return [
			'year' => $year,
			'totalSeconds' => $totalSeconds,
			'daysRead' => $dayCount,
			'booksFinished' => $booksFinished,
			'sources' => $sources,
			'bestDay' => $bestDay,
			'bestDaySeconds' => $bestSeconds,
			'months' => $this->monthTotals($daily, $year),
			// Client composes the localized sentence (no server-side English).
			'summary' => [
				'year' => $year,
				'minutes' => (int)round($totalSeconds / 60),
				'daysRead' => $dayCount,
				'booksFinished' => $booksFinished,
				'bestDay' => $bestDay,
				'bestDayMinutes' => (int)round($bestSeconds / 60),
			],
			'generatedLocally' => true,
		];
	}

	/** @return array{filename:string,contentType:string,body:string} */
	public function export(string $userId, string $format = 'csv'): array
	{
		$sessions = $this->log($userId, null, null, 500);
		if (strtolower($format) === 'json') {
			return [
				'filename' => 'bookcheck-reading-log.json',
				'contentType' => 'application/json; charset=utf-8',
				'body' => json_encode(['sessions' => $sessions], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{"sessions":[]}',
			];
		}
		$body = $this->sanitizer->csvRow(['id', 'book', 'started_at', 'ended_at', 'seconds', 'source']);
		foreach ($sessions as $session) {
			$body .= $this->sanitizer->csvRow([
				$session['id'],
				$session['bookTitle'],
				$session['startedAt'],
				$session['endedAt'] ?? '',
				$session['seconds'],
				$session['source'],
			]);
		}
		return [
			'filename' => 'bookcheck-reading-log.csv',
			'contentType' => 'text/csv; charset=utf-8',
			'body' => $body,
		];
	}

	/** @return array<string,int> day => seconds for the last N days */
	private function dailyMap(string $userId, int $days): array
	{
		$from = $this->calculator->localDay(time() - $days * 86400, $this->timezoneFor($userId));
		$qb = $this->db->getQueryBuilder();
		$qb->select('day', 'seconds')->from(Schema::DAILY_STATS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gte('day', $qb->createNamedParameter($from)))
			->orderBy('day', 'ASC');
		$result = $qb->executeQuery();
		$out = [];
		foreach ($result->fetchAll() as $row) {
			$out[(string)$row['day']] = (int)$row['seconds'];
		}
		$result->closeCursor();
		return $out;
	}

	/**
	 * @param array<string,int> $daily
	 * @return list<array{day:string,seconds:int}>
	 */
	private function heatmap(array $daily, int $days): array
	{
		$tz = new \DateTimeZone('UTC');
		$today = new \DateTimeImmutable('today', $tz);
		$out = [];
		for ($i = $days - 1; $i >= 0; $i--) {
			$day = $today->modify('-' . $i . ' day')->format('Y-m-d');
			$out[] = ['day' => $day, 'seconds' => $daily[$day] ?? 0];
		}
		return $out;
	}

	private function diversity(string $userId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.authors_json', 'm.language')->from(Schema::USER_BOOKS, 'b')
			->leftJoin('b', Schema::FILE_META, 'm', $qb->expr()->eq('b.file_meta_id', 'm.id'))
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('b.status', $qb->createNamedParameter(['read', 'skimmed'], IQueryBuilder::PARAM_STR_ARRAY)))
			->setMaxResults(500);
		$result = $qb->executeQuery();
		$books = [];
		foreach ($result->fetchAll() as $row) {
			$authors = json_decode((string)($row['authors_json'] ?? '[]'), true);
			$books[] = [
				'authors' => is_array($authors) ? array_values(array_filter($authors, 'is_string')) : [],
				'series' => null,
				'genres' => [],
				'language' => $row['language'] !== null ? (string)$row['language'] : null,
			];
		}
		$result->closeCursor();
		return $this->calculator->diversityScore($books);
	}

	/**
	 * @param array<string,int> $daily
	 * @return array<int,int> month(1-12) => seconds
	 */
	private function monthTotals(array $daily, int $year): array
	{
		$out = array_fill(1, 12, 0);
		foreach ($daily as $day => $seconds) {
			if ((int)substr($day, 0, 4) === $year) {
				$out[(int)substr($day, 5, 2)] += $seconds;
			}
		}
		// A list (January first), not a 1-based map: JSON maps become objects
		// in the client and every consumer would need the same re-index dance.
		return array_values($out);
	}

	/** @return array<string,mixed> */
	private function bookForUser(string $userId, int $bookId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(Schema::USER_BOOKS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}

	/** @return array<string,mixed> */
	private function sessionForUser(string $userId, int $sessionId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::SESSIONS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return [
			'id' => (int)$row['id'],
			'bookId' => (int)$row['book_id'],
			'startedAt' => (int)$row['started_at'],
			'endedAt' => $row['ended_at'] !== null ? (int)$row['ended_at'] : null,
			'seconds' => (int)$row['seconds'],
			'source' => (string)($row['client'] ?? 'web'),
		];
	}
}
