<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * PalmDOC (LZ77) text decompression used by MOBI/AZW text records.
 *
 * Pure byte transform: no I/O, no Nextcloud dependencies. A malformed stream
 * never throws and never reads out of bounds; it stops at the first incomplete
 * opcode and returns what it could decode.
 */
final class PalmDoc
{
	/** Hard ceiling for one decompressed text stream (defends against bombs). */
	public const MAX_OUTPUT_BYTES = 64 * 1024 * 1024;

	/**
	 * @param string $data one or more compressed records, already concatenated
	 * @param int|null $expectedLength trim to this length when known
	 */
	public static function decompress(string $data, ?int $expectedLength = null): string
	{
		$in = 0;
		$length = strlen($data);
		$out = '';
		while ($in < $length) {
			$c = ord($data[$in++]);
			if ($c === 0x00) {
				$out .= "\0";
			} elseif ($c <= 0x08) {
				// Copy the next $c bytes literally.
				$take = min($c, $length - $in);
				if ($take > 0) {
					$out .= substr($data, $in, $take);
					$in += $take;
				}
			} elseif ($c <= 0x7f) {
				$out .= chr($c);
			} elseif ($c <= 0xbf) {
				if ($in >= $length) {
					break;
				}
				$c = ($c << 8) | ord($data[$in++]);
				$distance = ($c >> 3) & 0x7ff;
				$copy = ($c & 0x07) + 3;
				if ($distance === 0 || $distance > strlen($out)) {
					break;
				}
				for ($i = 0; $i < $copy; $i++) {
					// Overlapping copies are legal and intentional.
					$out .= $out[strlen($out) - $distance];
				}
			} else {
				$out .= ' ' . chr($c ^ 0x80);
			}
			if (strlen($out) > self::MAX_OUTPUT_BYTES) {
				return substr($out, 0, self::MAX_OUTPUT_BYTES);
			}
		}
		if ($expectedLength !== null && $expectedLength >= 0 && $expectedLength < strlen($out)) {
			return substr($out, 0, $expectedLength);
		}
		return $out;
	}
}
