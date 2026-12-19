<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-08 / INV-5 / SEC-31: annotation export builders.
 *
 * Markdown escapes HTML/script, JSON is re-encoded from typed arrays, CSV is
 * formula-injection-safe. Filenames are sanitized by the caller through
 * ExportSanitizer before they reach Content-Disposition.
 */
final class AnnotationExporter
{
	public function __construct(private ExportSanitizer $sanitizer)
	{
	}

	/**
	 * @param list<array<string,mixed>> $annotations
	 * @return array{filename:string,contentType:string,body:string}
	 */
	public function markdown(string $bookTitle, array $annotations, string $format = 'md'): array
	{
		$lines = ['# ' . $this->md($bookTitle), ''];
		foreach ($annotations as $annotation) {
			$kind = ucfirst((string)($annotation['kind'] ?? 'highlight'));
			$lines[] = '## ' . $kind;
			$quote = trim((string)($annotation['quote'] ?? ''));
			if ($quote !== '') {
				foreach (explode("\n", $this->md($quote)) as $quoteLine) {
					$lines[] = '> ' . $quoteLine;
				}
			}
			$note = trim((string)($annotation['note'] ?? ''));
			if ($note !== '') {
				$lines[] = '';
				$lines[] = $this->md($note);
			}
			$lines[] = '';
		}
		return [
			'filename' => $this->sanitizer->safeFilename($bookTitle, 'book') . '-annotations.' . $format,
			'contentType' => 'text/markdown; charset=utf-8',
			'body' => implode("\n", $lines),
		];
	}

	/** Escape HTML so a rendered Markdown export can never execute book/note content. */
	private function md(string $value): string
	{
		return htmlspecialchars($this->sanitizer->markdownText($value), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	/**
	 * @param list<array<string,mixed>> $annotations
	 * @return array{filename:string,contentType:string,body:string}
	 */
	public function json(string $bookTitle, array $annotations): array
	{
		$rows = [];
		foreach ($annotations as $annotation) {
			$rows[] = [
				'id' => (int)($annotation['id'] ?? 0),
				'bookId' => (int)($annotation['bookId'] ?? 0),
				'kind' => (string)($annotation['kind'] ?? ''),
				'color' => $annotation['color'] ?? null,
				'locator' => $annotation['locator'] ?? null,
				'quote' => $annotation['quote'] ?? null,
				'note' => $annotation['note'] ?? null,
				'source' => (string)($annotation['source'] ?? ''),
				'createdAt' => (int)($annotation['createdAt'] ?? 0),
				'updatedAt' => (int)($annotation['updatedAt'] ?? 0),
			];
		}
		return [
			'filename' => $this->sanitizer->safeFilename($bookTitle, 'book') . '-annotations.json',
			'contentType' => 'application/json; charset=utf-8',
			'body' => json_encode(['book' => $bookTitle, 'annotations' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{"annotations":[]}',
		];
	}

	/**
	 * @param list<array<string,mixed>> $annotations
	 * @return array{filename:string,contentType:string,body:string}
	 */
	public function csv(string $bookTitle, array $annotations): array
	{
		$body = $this->sanitizer->csvRow(['id', 'book', 'kind', 'color', 'quote', 'note', 'source', 'created_at', 'updated_at', 'locator']);
		foreach ($annotations as $annotation) {
			$locator = $annotation['locator'] ?? null;
			$body .= $this->sanitizer->csvRow([
				(int)($annotation['id'] ?? 0),
				$bookTitle,
				(string)($annotation['kind'] ?? ''),
				(string)($annotation['color'] ?? ''),
				(string)($annotation['quote'] ?? ''),
				(string)($annotation['note'] ?? ''),
				(string)($annotation['source'] ?? ''),
				(int)($annotation['createdAt'] ?? 0),
				(int)($annotation['updatedAt'] ?? 0),
				is_array($locator) ? json_encode($locator, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '',
			]);
		}
		return [
			'filename' => $this->sanitizer->safeFilename($bookTitle, 'book') . '-annotations.csv',
			'contentType' => 'text/csv; charset=utf-8',
			'body' => $body,
		];
	}
}
