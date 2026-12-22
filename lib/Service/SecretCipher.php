<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\SecretUnavailableException;
use OCP\Security\ICrypto;

/**
 * FM-15 / INV-3 / SEC-34: one place for integration secrets (SMTP passwords,
 * provider keys, webhook signing secrets).
 *
 * Backed by Nextcloud's ICrypto (server `secret`, Encrypt-Then-MAC), never a
 * home-grown cipher. Fail closed: a missing or rotated server secret surfaces
 * as a clear "re-enter it" state - never a plaintext fallback and never an
 * empty string that would look like "no password".
 */
class SecretCipher
{
	public function __construct(private readonly ICrypto $crypto) {
	}

	public function encrypt(#[\SensitiveParameter] string $plaintext): string
	{
		if ($plaintext === '') {
			throw new \InvalidArgumentException('empty_secret');
		}
		return $this->crypto->encrypt($plaintext);
	}

	/**
	 * @throws SecretUnavailableException when the value cannot be decrypted
	 */
	public function decrypt(#[\SensitiveParameter] string $ciphertext): string
	{
		if ($ciphertext === '') {
			throw new SecretUnavailableException('No secret is stored. Enter it again.');
		}
		try {
			return $this->crypto->decrypt($ciphertext);
		} catch (\Throwable) {
			// Never leak the ciphertext or a partial plaintext.
			throw new SecretUnavailableException('The stored secret can no longer be read. Ask an administrator to enter it again.');
		}
	}

	/** Write-only UI helper: only the last hint of the plaintext is ever shown. */
	public function mask(#[\SensitiveParameter] string $plaintext): string
	{
		$length = mb_strlen($plaintext);
		if ($length === 0) {
			return '';
		}
		return str_repeat('•', min(12, $length));
	}
}
