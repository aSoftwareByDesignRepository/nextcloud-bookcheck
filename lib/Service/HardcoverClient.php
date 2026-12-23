<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Util\HardcoverMapper;

/**
 * FM-14: minimal Hardcover GraphQL adapter.
 *
 * The host is fixed; the token travels only in the Authorization header and
 * is never embedded in errors. GraphQL response shapes are parsed defensively
 * because Hardcover's schema is external and evolves.
 */
class HardcoverClient
{
	public const ENDPOINT = 'https://api.hardcover.app/v1/graphql';
	public const HOSTS = ['api.hardcover.app'];
	public const TIMEOUT_SECONDS = 20;

	public function __construct(private OutboundHttpClient $http)
	{
	}

	/**
	 * @return array{ok:bool,userId:?int,username:?string,message:string}
	 */
	public function validateToken(#[\SensitiveParameter] string $token): array
	{
		$parsed = $this->query($token, 'query { me { id username } }');
		if ($parsed['errors'] !== []) {
			return ['ok' => false, 'userId' => null, 'username' => null, 'message' => 'The token was rejected.'];
		}
		$me = $parsed['data']['me'] ?? null;
		if (is_array($me) && array_is_list($me)) {
			$me = $me[0] ?? null;
		}
		if (!is_array($me) || !isset($me['id'])) {
			return ['ok' => false, 'userId' => null, 'username' => null, 'message' => 'The token was rejected.'];
		}
		return ['ok' => true, 'userId' => (int)$me['id'], 'username' => is_scalar($me['username'] ?? null) ? (string)$me['username'] : null, 'message' => 'Connected.'];
	}

	/**
	 * @return list<array{id:int,slug:?string,title:string,authors:list<string>,isbn13:?string,pageCount:?int}>
	 */
	public function search(#[\SensitiveParameter] string $token, string $query): array
	{
		$parsed = $this->query(
			$token,
			'query SearchBook($query: String!) { search(query: $query, query_type: "Book", per_page: 5) { results } }',
			['query' => mb_substr($query, 0, 200)],
		);
		if ($parsed['errors'] !== []) {
			return [];
		}
		$raw = $parsed['data']['search']['results'] ?? [];
		if (is_string($raw)) {
			$decoded = json_decode($raw, true);
			$raw = is_array($decoded) ? $decoded : [];
		}
		$hits = is_array($raw) && isset($raw['hits']) && is_array($raw['hits']) ? $raw['hits'] : (is_array($raw) ? $raw : []);
		$out = [];
		foreach (array_slice($hits, 0, 5) as $hit) {
			$doc = is_array($hit['document'] ?? null) ? $hit['document'] : (is_array($hit) ? $hit : []);
			if (!isset($doc['id']) || !is_numeric($doc['id'])) {
				continue;
			}
			$authors = [];
			foreach ((array)($doc['author_names'] ?? $doc['authors'] ?? []) as $author) {
				if (is_string($author)) {
					$authors[] = $author;
				} elseif (is_array($author) && is_scalar($author['name'] ?? null)) {
					$authors[] = (string)$author['name'];
				}
			}
			$out[] = [
				'id' => (int)$doc['id'],
				'slug' => is_scalar($doc['slug'] ?? null) ? (string)$doc['slug'] : null,
				'title' => is_scalar($doc['title'] ?? null) ? (string)$doc['title'] : '',
				'authors' => $authors,
				'isbn13' => is_scalar($doc['isbn_13'] ?? null) ? (string)$doc['isbn_13'] : null,
				'pageCount' => is_numeric($doc['pages'] ?? null) ? (int)$doc['pages'] : null,
			];
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{ok:bool,error:?string}
	 */
	public function syncUserBook(#[\SensitiveParameter] string $token, array $input): array
	{
		$parsed = $this->query(
			$token,
			'mutation UpsertUserBook($input: UserBookInput!) { insert_user_book(input: $input) { user_book { id } error } }',
			['input' => $input],
		);
		if ($parsed['errors'] !== []) {
			return ['ok' => false, 'error' => 'api_error'];
		}
		$result = $parsed['data']['insert_user_book'] ?? null;
		if (is_array($result) && !empty($result['error'])) {
			return ['ok' => false, 'error' => 'api_error'];
		}
		return ['ok' => true, 'error' => null];
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public function pullUserBooks(#[\SensitiveParameter] string $token): array
	{
		$parsed = $this->query(
			$token,
			'query { me { user_books { id status_id rating book { id title isbn_13 pages } } } }',
		);
		if ($parsed['errors'] !== []) {
			return [];
		}
		$me = $parsed['data']['me'] ?? null;
		if (is_array($me) && array_is_list($me)) {
			$me = $me[0] ?? null;
		}
		$rows = is_array($me) && is_array($me['user_books'] ?? null) ? $me['user_books'] : [];
		$out = [];
		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}
			$book = is_array($row['book'] ?? null) ? $row['book'] : [];
			$out[] = [
				'hardcoverId' => isset($row['id']) && is_numeric($row['id']) ? (int)$row['id'] : null,
				'hardcoverBookId' => isset($book['id']) && is_numeric($book['id']) ? (int)$book['id'] : null,
				'title' => is_scalar($book['title'] ?? null) ? (string)$book['title'] : '',
				'isbn13' => is_scalar($book['isbn_13'] ?? null) ? (string)$book['isbn_13'] : null,
				'pageCount' => is_numeric($book['pages'] ?? null) ? (int)$book['pages'] : null,
				'status' => $this->statusName($row['status_id'] ?? null),
				'progressPages' => is_numeric($row['progress_pages'] ?? null) ? (int)$row['progress_pages'] : null,
				'rating' => is_numeric($row['rating'] ?? null) ? (float)$row['rating'] : null,
			];
		}
		return $out;
	}

	private function statusName(mixed $statusId): ?string
	{
		// Hardcover status ids are an external enum; unknown ids stay null and
		// therefore classify as skipped rather than guessed.
		return match (is_numeric($statusId) ? (int)$statusId : null) {
			1 => 'want_to_read',
			2 => 'reading',
			3 => 'read',
			default => null,
		};
	}

	/**
	 * @param array<string,mixed> $variables
	 * @return array{data:array<string,mixed>,errors:list<string>}
	 */
	private function query(#[\SensitiveParameter] string $token, string $query, array $variables = []): array
	{
		if ($token === '') {
			return ['data' => [], 'errors' => ['missing_token']];
		}
		try {
			$response = $this->http->request(
				'POST',
				self::ENDPOINT,
				self::HOSTS,
				[
					'Authorization' => 'Bearer ' . $token,
					'Content-Type' => 'application/json',
					'Accept' => 'application/json',
				],
				(string)json_encode(['query' => $query, 'variables' => $variables ?: new \stdClass()]),
			);
		} catch (\Throwable) {
			return ['data' => [], 'errors' => ['transport_error']];
		}
		if ($response['status'] < 200 || $response['status'] >= 300) {
			return ['data' => [], 'errors' => ['http_' . $response['status']]];
		}
		$decoded = json_decode($response['body'], true);
		return is_array($decoded) ? HardcoverMapper::parseGraphql($decoded) : ['data' => [], 'errors' => ['invalid_json']];
	}
}
