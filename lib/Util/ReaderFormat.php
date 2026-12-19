<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * Canonical format → reader mode roster. The server exposes it in the page
 * boot state and the web reader dispatches from it, so the UI never keeps a
 * second hardcoded format list.
 */
final class ReaderFormat
{
	public const REFLOWABLE = 'reflowable';
	public const PDF = 'pdf';
	public const COMIC = 'comic';
	public const FALLBACK = 'fallback';

	/** @var array<string,string> */
	public const MODES = [
		'epub' => self::REFLOWABLE,
		'kepub' => self::REFLOWABLE,
		'fb2' => self::REFLOWABLE,
		'mobi' => self::REFLOWABLE,
		'azw' => self::REFLOWABLE,
		'pdf' => self::PDF,
		'cbz' => self::COMIC,
		'cbr' => self::COMIC,
		'cb7' => self::COMIC,
		// No in-app engine yet: the reader offers an honest download fallback.
		'azw3' => self::FALLBACK,
		'djvu' => self::FALLBACK,
	];

	public static function mode(string $format): string
	{
		return self::MODES[strtolower(trim($format))] ?? self::FALLBACK;
	}
}
