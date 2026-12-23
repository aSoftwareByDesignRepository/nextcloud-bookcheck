<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Service\HardcoverClient;
use OCA\BookCheck\Service\OutboundHttpClient;
use PHPUnit\Framework\TestCase;

final class HardcoverClientTest extends TestCase
{
	/** @param array{status:int,body:string} $response */
	private function client(array $response, ?array &$captured = null): HardcoverClient
	{
		$http = $this->createMock(OutboundHttpClient::class);
		$http->method('request')->willReturnCallback(
			function (string $method, string $url, array $hosts, array $headers, ?string $body) use ($response, &$captured): array {
				$captured = compact('method', 'url', 'hosts', 'headers', 'body');
				return $response + ['headers' => []];
			},
		);
		return new HardcoverClient($http);
	}

	public function testValidateTokenParsesTheUser(): void
	{
		$captured = null;
		$client = $this->client(['status' => 200, 'body' => json_encode(['data' => ['me' => ['id' => 7, 'username' => 'reader']]])], $captured);
		$result = $client->validateToken('secret-token');
		self::assertTrue($result['ok']);
		self::assertSame(7, $result['userId']);
		self::assertSame('reader', $result['username']);
		self::assertSame('POST', $captured['method']);
		self::assertSame(HardcoverClient::ENDPOINT, $captured['url']);
		self::assertSame(HardcoverClient::HOSTS, $captured['hosts']);
		self::assertSame('Bearer secret-token', $captured['headers']['Authorization']);
		self::assertStringNotContainsString('secret-token', (string)$captured['body']);
	}

	public function testValidateTokenRejectsGraphqlErrors(): void
	{
		$client = $this->client(['status' => 200, 'body' => json_encode(['data' => [], 'errors' => [['message' => 'unauthorized']]])]);
		$result = $client->validateToken('bad');
		self::assertFalse($result['ok']);
		self::assertNull($result['userId']);
	}

	public function testValidateTokenFailsClosedOnTransportError(): void
	{
		$http = $this->createMock(OutboundHttpClient::class);
		$http->method('request')->willThrowException(new \RuntimeException('dns'));
		$result = (new HardcoverClient($http))->validateToken('bad');
		self::assertFalse($result['ok']);
	}

	public function testSearchParsesHitsAndClampsToFive(): void
	{
		$hits = [];
		for ($i = 1; $i <= 7; $i++) {
			$hits[] = ['document' => ['id' => $i, 'title' => 'Book ' . $i, 'author_names' => ['Author ' . $i], 'isbn_13' => '978000000000' . $i, 'pages' => 100 + $i]];
		}
		$client = $this->client(['status' => 200, 'body' => json_encode(['data' => ['search' => ['results' => ['hits' => $hits]]]])]);
		$results = $client->search('token', 'Book');
		self::assertCount(5, $results);
		self::assertSame(1, $results[0]['id']);
		self::assertSame(['Author 1'], $results[0]['authors']);
		self::assertSame(101, $results[0]['pageCount']);
	}

	public function testPullParsesUserBooks(): void
	{
		$body = json_encode(['data' => ['me' => ['user_books' => [
			['id' => 11, 'status_id' => 3, 'rating' => 4.5, 'book' => ['id' => 21, 'title' => 'Pulled', 'isbn_13' => '9783161484100', 'pages' => 300]],
		]]]]);
		$rows = $this->client(['status' => 200, 'body' => $body])->pullUserBooks('token');
		self::assertCount(1, $rows);
		self::assertSame(21, $rows[0]['hardcoverBookId']);
		self::assertSame('read', $rows[0]['status']);
		self::assertSame(4.5, $rows[0]['rating']);
	}

	public function testSyncUserBookReportsApiError(): void
	{
		$client = $this->client(['status' => 200, 'body' => json_encode(['data' => ['insert_user_book' => ['user_book' => null, 'error' => 'conflict']]])]);
		self::assertSame(['ok' => false, 'error' => 'api_error'], $client->syncUserBook('token', ['status' => 'reading']));
	}

	public function testHttpErrorYieldsNoData(): void
	{
		$client = $this->client(['status' => 429, 'body' => 'slow down']);
		self::assertSame([], $client->search('token', 'Book'));
		self::assertSame([], $client->pullUserBooks('token'));
	}
}
