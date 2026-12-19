<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-29: the one fixed conversion matrix. No arbitrary source/target/flag
 * combinations, no PDF/comic/audio inputs, no DOCX/TXT/HTML/Markdown targets.
 */
final class ConversionMatrix
{
	public const ENGINE_BUILTIN_KEPUB = 'builtin-kepub';
	public const ENGINE_LOCAL_EBOOK_CONVERT = 'local-ebook-convert';

	/** Reflowable ebook inputs only (unencrypted). */
	public const SOURCE_FORMATS = ['epub', 'kepub', 'mobi', 'azw3', 'fb2'];

	/** Backend-capable outputs (KEPUB is built-in only). */
	public const BACKEND_TARGETS = ['epub', 'mobi', 'azw3', 'fb2', 'pdf'];

	/** Output MIME types used for download headers and validation. */
	public const TARGET_MIMES = [
		'epub' => 'application/epub+zip',
		'mobi' => 'application/x-mobipocket-ebook',
		'azw3' => 'application/vnd.amazon.ebook',
		'fb2' => 'application/x-fictionbook+xml',
		'pdf' => 'application/pdf',
		'kepub' => 'application/epub+zip',
	];

	public function isSupportedSource(string $source): bool
	{
		return in_array(strtolower($source), self::SOURCE_FORMATS, true);
	}

	public function isSupportedTarget(string $target): bool
	{
		return in_array(strtolower($target), array_merge(self::BACKEND_TARGETS, ['kepub']), true);
	}

	public function isNoOp(string $source, string $target): bool
	{
		$source = strtolower($source);
		$target = strtolower($target);
		return $source === $target || ($source === 'epub' && $target === 'epub') || ($source === 'kepub' && $target === 'kepub');
	}

	/**
	 * Executable pair in the current capability state.
	 */
	public function isExecutable(string $source, string $target, bool $backendAvailable): bool
	{
		$source = strtolower($source);
		$target = strtolower($target);
		if ($this->isNoOp($source, $target) || !$this->isSupportedSource($source) || !$this->isSupportedTarget($target)) {
			return false;
		}
		if ($target === 'kepub') {
			// Only EPUB → KEPUB is built in; MOBI/AZW3/FB2/KEPUB → KEPUB is not offered.
			return $source === 'epub';
		}
		return $backendAvailable;
	}

	/** @return list<string> */
	public function executableTargets(string $source, bool $backendAvailable): array
	{
		$out = [];
		foreach (array_merge(self::BACKEND_TARGETS, ['kepub']) as $target) {
			if ($this->isExecutable($source, $target, $backendAvailable)) {
				$out[] = $target;
			}
		}
		return $out;
	}

	/**
	 * Fixed, versioned preset per target. No user-controlled flags ever enter
	 * the argv; the caller appends only temp input/output paths.
	 *
	 * @return list<string>
	 */
	public function presetFor(string $target): array
	{
		return match (strtolower($target)) {
			'epub' => ['--output-profile=tablet', '--no-default-epub-cover'],
			'mobi' => ['--output-profile=kindle', '--no-inline-toc'],
			'azw3' => ['--output-profile=kindle'],
			'fb2' => [],
			'pdf' => ['--paper-size=a4', '--pdf-page-margin-left=36', '--pdf-page-margin-right=36', '--pdf-page-margin-top=36', '--pdf-page-margin-bottom=36'],
			default => throw new \InvalidArgumentException('No backend preset exists for this target.'),
		};
	}

	/**
	 * Warnings the UI must show before queueing.
	 *
	 * @return list<string>
	 */
	public function warningsFor(string $target): array
	{
		return strtolower($target) === 'pdf'
			? ['pdf_fixed_layout: PDF output keeps a fixed layout; reflow, reader features and annotations are not preserved and pages may differ.']
			: [];
	}

	public function outputExtension(string $target): string
	{
		return strtolower($target) === 'kepub' ? 'kepub.epub' : strtolower($target);
	}
}
