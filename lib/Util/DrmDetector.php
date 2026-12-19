<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

use ZipArchive;

/**
 * FM-29 / AC-29-4 / NN-02: DRM / password / encryption detection before any
 * converter process receives bytes.
 *
 * Detection is by container markers, never by attempting decryption:
 * - EPUB/KEPUB: META-INF/rights.xml (DRM) or encryption.xml whose resources
 *   are not merely obfuscated fonts.
 * - MOBI/AZW3/AZW: PalmDOC encryption field in record 0.
 * - PDF: /Encrypt dictionary.
 */
final class DrmDetector
{
	public const CODE_DRM = 'conversion_drm_blocked';
	public const CODE_ENCRYPTED = 'conversion_encrypted';

	/**
	 * @return array{blocked:bool,code:?string}
	 */
	public function detect(string $path, string $format): array
	{
		$format = strtolower($format);
		try {
			return match ($format) {
				'epub', 'kepub' => $this->detectEpub($path),
				'mobi', 'azw3', 'azw' => $this->detectMobi($path),
				'pdf' => $this->detectPdf($path),
				default => ['blocked' => false, 'code' => null],
			};
		} catch (\Throwable) {
			// Unknown/corrupt containers are refused honestly rather than sent
			// to a converter that might choke on protected bytes.
			return ['blocked' => true, 'code' => self::CODE_ENCRYPTED];
		}
	}

	/** @return array{blocked:bool,code:?string} */
	private function detectEpub(string $path): array
	{
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::RDONLY) !== true) {
			return ['blocked' => true, 'code' => self::CODE_ENCRYPTED];
		}
		try {
			if ($zip->locateName('META-INF/rights.xml') !== false) {
				return ['blocked' => true, 'code' => self::CODE_DRM];
			}
			$encryption = $zip->getFromName('META-INF/encryption.xml');
			if (is_string($encryption) && trim($encryption) !== '') {
				$doc = @simplexml_load_string($encryption, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
				$nonFontResources = 0;
				if ($doc !== false) {
					foreach ($doc->xpath('//*[local-name()="CipherReference"]') ?: [] as $reference) {
						$uri = (string)($reference['URI'] ?? '');
						// Font obfuscation is not DRM; anything else (content resources) is.
						if (preg_match('/\.(ttf|otf|woff2?)$/i', $uri) !== 1) {
							$nonFontResources++;
						}
					}
				}
				if ($nonFontResources > 0 || $doc === false) {
					return ['blocked' => true, 'code' => self::CODE_DRM];
				}
			}
			return ['blocked' => false, 'code' => null];
		} finally {
			$zip->close();
		}
	}

	/** @return array{blocked:bool,code:?string} */
	private function detectMobi(string $path): array
	{
		$handle = fopen($path, 'rb');
		if ($handle === false) {
			return ['blocked' => true, 'code' => self::CODE_ENCRYPTED];
		}
		try {
			$header = fread($handle, 78);
			if ($header === false || strlen($header) < 78 || substr($header, 60, 8) !== 'BOOKMOBI') {
				return ['blocked' => true, 'code' => self::CODE_ENCRYPTED];
			}
			$numRecords = unpack('n', substr($header, 76, 2))[1] ?? 0;
			if ($numRecords < 1) {
				return ['blocked' => true, 'code' => self::CODE_ENCRYPTED];
			}
			$recordInfo = fread($handle, 8);
			if ($recordInfo === false || strlen($recordInfo) < 8) {
				return ['blocked' => true, 'code' => self::CODE_ENCRYPTED];
			}
			$offset = unpack('N', substr($recordInfo, 0, 4))[1] ?? 0;
			fseek($handle, $offset);
			$record0 = fread($handle, 16);
			if ($record0 === false || strlen($record0) < 16) {
				return ['blocked' => true, 'code' => self::CODE_ENCRYPTED];
			}
			$encryption = unpack('n', substr($record0, 12, 2))[1] ?? 0;
			if ($encryption !== 0) {
				return ['blocked' => true, 'code' => self::CODE_DRM];
			}
			return ['blocked' => false, 'code' => null];
		} finally {
			fclose($handle);
		}
	}

	/** @return array{blocked:bool,code:?string} */
	private function detectPdf(string $path): array
	{
		$handle = fopen($path, 'rb');
		if ($handle === false) {
			return ['blocked' => true, 'code' => self::CODE_ENCRYPTED];
		}
		try {
			$head = (string)fread($handle, 8 * 1024 * 1024);
			if (!str_starts_with($head, '%PDF-')) {
				return ['blocked' => true, 'code' => self::CODE_ENCRYPTED];
			}
			if (preg_match('/\/Encrypt\b/', $head) === 1) {
				return ['blocked' => true, 'code' => self::CODE_ENCRYPTED];
			}
			return ['blocked' => false, 'code' => null];
		} finally {
			fclose($handle);
		}
	}
}
