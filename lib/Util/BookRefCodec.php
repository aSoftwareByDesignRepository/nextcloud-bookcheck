<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-18 / AC-18-4: opaque, user-bound `bookRef` tokens for sibling facades.
 *
 * Wire: `bkc1.<payload_b64url>.<hmac_b64url>`
 * Payload: {v, b: bookId, f: fileId, u: short user hash}
 *
 * The HMAC (server secret) prevents forging, and the embedded user hash means
 * a token minted for one user cannot be replayed by another. It carries no
 * title/author/annotation data.
 */
final class BookRefCodec
{
	public const PREFIX = 'bkc1';
	public const VERSION = 1;

	public function __construct(#[\SensitiveParameter] private string $secret)
	{
		if (trim($this->secret) === '') {
			throw new \InvalidArgumentException('A server secret is required for book references.');
		}
	}

	public function encode(int $bookId, int $fileId, string $userId): string
	{
		if ($bookId < 1 || $fileId < 1 || $userId === '') {
			throw new \InvalidArgumentException('Invalid book reference.');
		}
		$payload = json_encode([
			'v' => self::VERSION,
			'b' => $bookId,
			'f' => $fileId,
			'u' => $this->userHash($userId),
		], JSON_UNESCAPED_SLASHES);
		if ($payload === false) {
			throw new \RuntimeException('Book reference could not be encoded.');
		}
		$payloadB64 = $this->b64urlEncode($payload);
		return self::PREFIX . '.' . $payloadB64 . '.' . $this->sign($payloadB64);
	}

	/** @return array{bookId:int,fileId:int}|null null for any invalid/foreign token */
	public function decode(string $token, string $userId): ?array
	{
		$parts = explode('.', trim($token));
		if (count($parts) !== 3 || $parts[0] !== self::PREFIX) {
			return null;
		}
		[, $payloadB64, $signature] = $parts;
		if (!hash_equals($this->sign($payloadB64), $signature)) {
			return null;
		}
		$payloadJson = $this->b64urlDecode($payloadB64);
		if ($payloadJson === null) {
			return null;
		}
		$payload = json_decode($payloadJson, true);
		if (!is_array($payload) || ($payload['v'] ?? null) !== self::VERSION) {
			return null;
		}
		if (($payload['u'] ?? '') !== $this->userHash($userId)) {
			return null; // minted for another user
		}
		$bookId = $payload['b'] ?? null;
		$fileId = $payload['f'] ?? null;
		if (!is_int($bookId) || !is_int($fileId) || $bookId < 1 || $fileId < 1) {
			return null;
		}
		return ['bookId' => $bookId, 'fileId' => $fileId];
	}

	private function userHash(string $userId): string
	{
		return substr(hash_hmac('sha256', 'user:' . $userId, $this->secret), 0, 16);
	}

	private function sign(string $payloadB64): string
	{
		return $this->b64urlEncode(hash_hmac('sha256', self::PREFIX . '.' . $payloadB64, $this->secret, true));
	}

	private function b64urlEncode(string $data): string
	{
		return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
	}

	private function b64urlDecode(string $value): ?string
	{
		if ($value === '' || preg_match('/^[A-Za-z0-9\-_]+$/', $value) !== 1) {
			return null;
		}
		$padded = str_pad(strtr($value, '-_', '+/'), (int)(ceil(strlen($value) / 4) * 4), '=');
		$decoded = base64_decode($padded, true);
		return $decoded === false ? null : $decoded;
	}
}
