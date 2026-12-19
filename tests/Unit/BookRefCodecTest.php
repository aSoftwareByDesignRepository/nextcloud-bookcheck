<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\BookRefCodec;
use PHPUnit\Framework\TestCase;

/**
 * FM-18 / AC-18-4: opaque user-bound book reference.
 */
final class BookRefCodecTest extends TestCase
{
	private BookRefCodec $codec;

	protected function setUp(): void
	{
		$this->codec = new BookRefCodec('test-server-secret');
	}

	public function testRoundTrip(): void
	{
		$token = $this->codec->encode(12, 345, 'alice');
		self::assertStringStartsWith('bkc1.', $token);
		self::assertSame(['bookId' => 12, 'fileId' => 345], $this->codec->decode($token, 'alice'));
	}

	public function testTokenCarriesNoTitleOrMetadata(): void
	{
		$token = $this->codec->encode(12, 345, 'alice');
		$payload = base64_decode(strtr(explode('.', $token)[1], '-_', '+/'), true);
		self::assertIsString($payload);
		self::assertSame(['v', 'b', 'f', 'u'], array_keys(json_decode($payload, true)));
	}

	public function testForeignUserCannotReplay(): void
	{
		$token = $this->codec->encode(12, 345, 'alice');
		self::assertNull($this->codec->decode($token, 'bob'));
	}

	public function testTamperedPayloadIsRejected(): void
	{
		$token = $this->codec->encode(12, 345, 'alice');
		[$prefix, , $signature] = explode('.', $token);
		$forged = json_encode(['v' => 1, 'b' => 99, 'f' => 999, 'u' => substr(hash_hmac('sha256', 'user:alice', 'test-server-secret'), 0, 16)]);
		$tampered = $prefix . '.' . rtrim(strtr(base64_encode((string)$forged), '+/', '-_'), '=') . '.' . $signature;
		self::assertNull($this->codec->decode($tampered, 'alice'));
	}

	public function testDifferentSecretCannotVerify(): void
	{
		$token = $this->codec->encode(12, 345, 'alice');
		self::assertNull((new BookRefCodec('other-secret'))->decode($token, 'alice'));
	}

	public function testMalformedTokens(): void
	{
		foreach (['', 'bkc1', 'bkc1.abc', 'bkc2.abc.def', 'bkc1.!!!!.????', 'bkc1..'] as $bad) {
			self::assertNull($this->codec->decode($bad, 'alice'), $bad);
		}
	}

	public function testEmptySecretIsRejected(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		new BookRefCodec('   ');
	}
}
