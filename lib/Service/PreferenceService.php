<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\ReaderPreferences;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * FM-05 / AC-05-6: per-user preferences in `bkc_preferences`.
 * The server value is the source of truth for web and companion.
 */
class PreferenceService
{
	public const KEY_READER = 'reader';

	public function __construct(
		private IDBConnection $db,
		private ReaderPreferences $readerPreferences,
	) {
	}

	/** @return array{theme:string,fontSize:int,lineHeight:float,fontFamily:string,justify:bool} */
	public function getReader(string $userId): array
	{
		return $this->readerPreferences->fromStored($this->read($userId, self::KEY_READER) ?? []);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{theme:string,fontSize:int,lineHeight:float,fontFamily:string,justify:bool}
	 */
	public function saveReader(string $userId, array $input): array
	{
		try {
			$merged = $this->readerPreferences->validate(array_merge($this->getReader($userId), $input));
		} catch (\InvalidArgumentException $e) {
			throw new ValidationException('That setting is not supported.', [$e->getMessage() => 'invalid']);
		}
		$this->write($userId, self::KEY_READER, $merged);
		return $merged;
	}

	/**
	 * Generic per-user JSON preference used by integration settings
	 * (Kobo/KOReader/Hardcover). Same table and authority as reader prefs.
	 *
	 * @return array<string,mixed>|null
	 */
	public function getJson(string $userId, string $key): ?array
	{
		return $this->read($userId, $key);
	}

	/**
	 * @param array<string,mixed> $value
	 * @return array<string,mixed>
	 */
	public function saveJson(string $userId, string $key, array $value): array
	{
		$this->write($userId, $key, $value);
		return $value;
	}

	/** @return array<string,mixed>|null */
	private function read(string $userId, string $key): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('value_json')->from(Schema::PREFERENCES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('key', $qb->createNamedParameter($key)));
		$result = $qb->executeQuery();
		$raw = $result->fetchOne();
		$result->closeCursor();
		if (!is_string($raw) || $raw === '') {
			return null;
		}
		$decoded = json_decode($raw, true);
		return is_array($decoded) ? $decoded : null;
	}

	/** @param array<string,mixed> $value */
	private function write(string $userId, string $key, array $value): void
	{
		$json = (string)json_encode($value, JSON_UNESCAPED_UNICODE);
		$qb = $this->db->getQueryBuilder();
		$updated = $qb->update(Schema::PREFERENCES)
			->set('value_json', $qb->createNamedParameter($json))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('key', $qb->createNamedParameter($key)))
			->executeStatement();
		if ($updated !== 0 || $this->read($userId, $key) !== null) {
			return;
		}
		try {
			$insert = $this->db->getQueryBuilder();
			$insert->insert(Schema::PREFERENCES)->values([
				'user_id' => $insert->createNamedParameter($userId),
				'key' => $insert->createNamedParameter($key),
				'value_json' => $insert->createNamedParameter($json),
				'updated_at' => $insert->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			// Concurrent write: retry the update once.
			$retry = $this->db->getQueryBuilder();
			$retry->update(Schema::PREFERENCES)
				->set('value_json', $retry->createNamedParameter($json))
				->set('updated_at', $retry->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
				->where($retry->expr()->eq('user_id', $retry->createNamedParameter($userId)))
				->andWhere($retry->expr()->eq('key', $retry->createNamedParameter($key)))
				->executeStatement();
		}
	}
}
