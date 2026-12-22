<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-15 / AC-15-6: template variable rendering.
 *
 * `{{variable}}` placeholders are resolved against a documented lexicon.
 * Missing and unknown variables render blank (never the raw placeholder).
 * Subjects are header-safe: CR/LF/NUL are stripped so a book title can never
 * inject a header. Bodies are plain text (no HTML is ever sent).
 */
final class MailTemplateRenderer
{
	public const VARIABLES = [
		'title', 'subtitle', 'author', 'authors', 'series', 'seriesName', 'seriesIndex',
		'format', 'fileSize', 'pageCount', 'publisher', 'publishedYear', 'isbn', 'tags',
		'language', 'senderName', 'appUrl', 'coverUrl',
	];

	/**
	 * @param array<string,mixed> $values
	 */
	public static function render(string $template, array $values): string
	{
		return (string)preg_replace_callback(
			'/\{\{\s*([a-zA-Z][a-zA-Z0-9_]*)\s*\}\}/',
			static function (array $match) use ($values): string {
				$key = strtolower($match[1]);
				if (!in_array($key, self::VARIABLES, true)) {
					return '';
				}
				$value = $values[$key] ?? '';
				if (is_array($value)) {
					return implode(', ', array_map(static fn($v): string => (string)$v, $value));
				}
				return is_scalar($value) ? (string)$value : '';
			},
			$template,
		);
	}

	/** Strip header-breaking characters from anything that becomes a header. */
	public static function headerSafe(string $value): string
	{
		$value = str_replace(["\r", "\n", "\0"], ' ', $value);
		return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
	}

	/**
	 * @param array<string,mixed> $values
	 */
	public static function subject(string $template, array $values): string
	{
		$rendered = self::headerSafe(self::render($template, $values));
		return mb_substr($rendered, 0, 200);
	}

	/**
	 * @param array<string,mixed> $values
	 */
	public static function body(string $template, array $values): string
	{
		return mb_substr(self::render($template, $values), 0, 20000);
	}
}
