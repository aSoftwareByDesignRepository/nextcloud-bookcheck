<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Exception\SecretUnavailableException;
use OCA\BookCheck\Service\SecretCipher;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

/** FM-15 / INV-3 / SEC-34: secrets fail closed and never come back to the UI. */
final class SecretCipherTest extends TestCase
{
	public function testEncryptDecryptRoundTripThroughNextcloudCrypto(): void
	{
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->with('smtp-password')->willReturn('ciphertext');
		$crypto->method('decrypt')->with('ciphertext')->willReturn('smtp-password');
		$cipher = new SecretCipher($crypto);
		self::assertSame('ciphertext', $cipher->encrypt('smtp-password'));
		self::assertSame('smtp-password', $cipher->decrypt('ciphertext'));
	}

	public function testEmptySecretIsRejectedOnWrite(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		(new SecretCipher($this->createMock(ICrypto::class)))->encrypt('');
	}

	public function testMissingSecretFailsClosed(): void
	{
		$this->expectException(SecretUnavailableException::class);
		(new SecretCipher($this->createMock(ICrypto::class)))->decrypt('');
	}

	public function testRotatedSecretFailsClosedWithoutLeakingTheCiphertext(): void
	{
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('decrypt')->willThrowException(new \Exception('HMAC does not match'));
		try {
			(new SecretCipher($crypto))->decrypt('top-secret-ciphertext');
			self::fail('must throw');
		} catch (SecretUnavailableException $e) {
			self::assertStringNotContainsString('top-secret-ciphertext', $e->getMessage());
			self::assertStringContainsString('enter it again', $e->getMessage());
		}
	}

	public function testMaskNeverRevealsCharacters(): void
	{
		$cipher = new SecretCipher($this->createMock(ICrypto::class));
		self::assertSame('', $cipher->mask(''));
		$masked = $cipher->mask('super-secret-password');
		self::assertStringNotContainsString('s', $masked);
		self::assertSame(str_repeat('•', 12), $masked);
	}
}
