<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-15 / AC-15-1/2/8 / D-BKC-018: Send-to-Kindle preflight.
 *
 * Amazon accepts many document types, but among BookCheck's book formats only
 * EPUB and PDF are Kindle-compatible. Resolution is deterministic:
 * dialog override (restricted to compatible formats) → recipient preferred if
 * compatible → EPUB → PDF → first compatible accessible format.
 *
 * KEPUB is never preferred over EPUB (KEPUB is not Kindle-compatible at all).
 * The compatibility table is versioned constants updated by release tests, not
 * user-editable, and Amazon behavior is never probed live.
 */
final class KindleDeliveryPreflight
{
	public const TABLE_VERSION = '2026-12-17';
	public const KINDLE_SUBJECT = 'convert';
	public const KINDLE_MAX_ATTACHMENT_BYTES = 50 * 1024 * 1024; // 50 MB
	public const ONE_ATTACHMENT = true;

	/** BookCheck formats Amazon accepts for Kindle delivery. */
	public const KINDLE_COMPATIBLE = ['epub', 'pdf'];

	/** All formats BookCheck can hold, with Kindle compatibility documented. */
	public const COMPATIBILITY = [
		'epub' => true,
		'pdf' => true,
		'txt' => false,
		'rtf' => false,
		'kepub' => false,
		'mobi' => false,
		'azw3' => false,
		'azw' => false,
		'fb2' => false,
		'djvu' => false,
		'cbz' => false,
		'cbr' => false,
		'cb7' => false,
	];

	/**
	 * @param list<array{format:string,fileId:int,size:int,accessible:bool}> $formats all accessible format files of the book
	 * @return array{
	 *   ok:bool,format:?string,fileId:?int,size:?int,subject:string,
	 *   reason:?string,recovery:list<string>,
	 *   senderHintRequired:bool,maxAttachmentMb:int,tableVersion:string
	 * }
	 */
	public function resolve(
		string $recipientDeviceType,
		array $formats,
		?string $dialogOverride = null,
		?string $recipientPreferred = null,
		int $providerCapBytes = PHP_INT_MAX,
		int $appCapBytes = self::KINDLE_MAX_ATTACHMENT_BYTES,
		bool $conversionCapability = false,
		string $genericSubject = 'Your book',
	): array {
		$kindle = strtolower($recipientDeviceType) === 'kindle';
		$maxBytes = min(self::KINDLE_MAX_ATTACHMENT_BYTES, max(0, $providerCapBytes), max(0, $appCapBytes));
		$accessible = array_values(array_filter($formats, static fn(array $f): bool => !empty($f['accessible'])));
		$byFormat = [];
		foreach ($accessible as $candidate) {
			$format = strtolower((string)$candidate['format']);
			// First accessible file per format wins; keep deterministic order.
			$byFormat[$format] ??= $candidate;
		}

		if (!$kindle) {
			$preferred = $recipientPreferred !== null ? strtolower($recipientPreferred) : null;
			$chosen = $preferred !== null && isset($byFormat[$preferred]) ? $byFormat[$preferred] : ($accessible[0] ?? null);
			if ($chosen === null) {
				return $this->fail('no_accessible_format', ['add_epub_pdf'], $kindle, $maxBytes);
			}
			if ((int)$chosen['size'] > $maxBytes) {
				return $this->fail('attachment_too_large', ['send_smaller_file', 'download_and_sideload'], $kindle, $maxBytes);
			}
			return $this->ok($chosen, $genericSubject, $kindle, $maxBytes);
		}

		$compatible = array_values(array_filter($accessible, static fn(array $f): bool => in_array(strtolower((string)$f['format']), self::KINDLE_COMPATIBLE, true)));
		$compatibleByFormat = [];
		foreach ($compatible as $candidate) {
			$compatibleByFormat[strtolower((string)$candidate['format'])] ??= $candidate;
		}

		$chosen = null;
		if ($dialogOverride !== null && $dialogOverride !== '') {
			$override = strtolower($dialogOverride);
			if (!in_array($override, self::KINDLE_COMPATIBLE, true)) {
				return $this->fail('format_not_kindle_compatible', $this->recoveryFor($conversionCapability), $kindle, $maxBytes);
			}
			$chosen = $compatibleByFormat[$override] ?? null;
			if ($chosen === null) {
				return $this->fail('format_not_available', $this->recoveryFor($conversionCapability), $kindle, $maxBytes);
			}
		}
		if ($chosen === null && $recipientPreferred !== null) {
			$preferred = strtolower($recipientPreferred);
			if (in_array($preferred, self::KINDLE_COMPATIBLE, true)) {
				$chosen = $compatibleByFormat[$preferred] ?? null;
			}
		}
		if ($chosen === null) {
			$chosen = $compatibleByFormat['epub'] ?? null;
		}
		if ($chosen === null) {
			$chosen = $compatibleByFormat['pdf'] ?? null;
		}
		if ($chosen === null) {
			$chosen = $compatible[0] ?? null;
		}
		if ($chosen === null) {
			return $this->fail('no_kindle_compatible_format', $this->recoveryFor($conversionCapability), $kindle, $maxBytes);
		}
		if ((int)$chosen['size'] > $maxBytes) {
			return $this->fail('attachment_too_large', ['send_smaller_file', 'download_and_sideload', 'send_to_generic_recipient'], $kindle, $maxBytes);
		}
		return $this->ok($chosen, self::KINDLE_SUBJECT, $kindle, $maxBytes);
	}

	/** @return array<string,bool> */
	public function compatibilityTable(): array
	{
		return self::COMPATIBILITY;
	}

	/** @return list<string> */
	private function recoveryFor(bool $conversionCapability): array
	{
		$recovery = ['download_and_sideload', 'add_epub_pdf', 'send_to_generic_recipient'];
		if ($conversionCapability) {
			$recovery[] = 'convert_if_capable';
		}
		return $recovery;
	}

	/**
	 * @param array{format:string,fileId:int,size:int,accessible:bool} $chosen
	 * @return array{ok:bool,format:string,fileId:int,size:int,subject:string,reason:null,recovery:list<string>,senderHintRequired:bool,maxAttachmentMb:int,tableVersion:string}
	 */
	private function ok(array $chosen, string $subject, bool $kindle, int $maxBytes): array
	{
		return [
			'ok' => true,
			'format' => strtolower((string)$chosen['format']),
			'fileId' => (int)$chosen['fileId'],
			'size' => (int)$chosen['size'],
			'subject' => $subject,
			'reason' => null,
			'recovery' => [],
			'senderHintRequired' => $kindle,
			'maxAttachmentMb' => (int)floor($maxBytes / (1024 * 1024)),
			'tableVersion' => self::TABLE_VERSION,
		];
	}

	/**
	 * @param list<string> $recovery
	 * @return array{ok:bool,format:null,fileId:null,size:null,subject:string,reason:string,recovery:list<string>,senderHintRequired:bool,maxAttachmentMb:int,tableVersion:string}
	 */
	private function fail(string $reason, array $recovery, bool $kindle, int $maxBytes): array
	{
		return [
			'ok' => false,
			'format' => null,
			'fileId' => null,
			'size' => null,
			'subject' => $kindle ? self::KINDLE_SUBJECT : '',
			'reason' => $reason,
			'recovery' => $recovery,
			'senderHintRequired' => $kindle,
			'maxAttachmentMb' => (int)floor($maxBytes / (1024 * 1024)),
			'tableVersion' => self::TABLE_VERSION,
		];
	}
}
