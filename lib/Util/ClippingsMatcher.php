<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-08 / AC-08-7: match parsed Kindle clippings to the user's accessible
 * books only by normalized title + author. Never creates books, never matches
 * by path, never considers another user's library (the caller supplies only
 * the requester's own index rows).
 */
final class ClippingsMatcher
{
	public function normalize(string $value): string
	{
		$value = mb_strtolower(trim($value), 'UTF-8');
		$value = preg_replace('/\s+/u', ' ', $value) ?? $value;
		return trim(preg_replace('/[^\p{L}\p{N} ]+/u', '', $value) ?? $value);
	}

	private function effectiveAuthor(string $author): string
	{
		$normalized = $this->normalize($author);
		// Kindle writes "Unknown" (localized) when it cannot read the author;
		// treat it as absent rather than as a literal author name.
		return in_array($normalized, ['unknown', 'unbekannt'], true) ? '' : $normalized;
	}

	/**
	 * @param list<array<string,mixed>> $entries parsed entries
	 * @param list<array{id:int,title:string,authors:list<string>}> $candidates the requester's accessible books
	 * @return array{
	 *   matched:list<array{bookId:int,title:string,author:string,entries:list<array<string,mixed>>}>,
	 *   ambiguous:list<array{title:string,author:string,entries:list<array<string,mixed>>,candidateBookIds:list<int>}>,
	 *   unmatched:list<array{title:string,author:string,entries:list<array<string,mixed>>}>
	 * }
	 */
	public function match(array $entries, array $candidates): array
	{
		$byTitleAuthor = [];
		$byTitle = [];
		foreach ($candidates as $candidate) {
			$title = $this->normalize($candidate['title']);
			if ($title === '') {
				continue;
			}
			$author = $this->effectiveAuthor($candidate['authors'][0] ?? '');
			$byTitleAuthor[$title . "\0" . $author][] = (int)$candidate['id'];
			$byTitle[$title][] = (int)$candidate['id'];
		}

		$groups = [];
		foreach ($entries as $entry) {
			$key = $this->normalize((string)$entry['title']) . "\0" . $this->effectiveAuthor((string)$entry['author']);
			$groups[$key]['title'] = (string)$entry['title'];
			$groups[$key]['author'] = (string)$entry['author'];
			$groups[$key]['entries'][] = $entry;
		}

		$matched = [];
		$ambiguous = [];
		$unmatched = [];
		foreach ($groups as $key => $group) {
			$title = $this->normalize($group['title']);
			$author = $this->effectiveAuthor($group['author']);
			$ids = [];
			if ($author !== '') {
				$ids = $byTitleAuthor[$title . "\0" . $author] ?? [];
			}
			if ($ids === [] && $author === '') {
				// Missing/Unknown author header: title-only, still ambiguous when multiple.
				$ids = $byTitle[$title] ?? [];
			}
			$ids = array_values(array_unique($ids));
			if (count($ids) === 1) {
				$matched[] = [
					'bookId' => $ids[0],
					'title' => $group['title'],
					'author' => $group['author'],
					'entries' => $group['entries'],
				];
			} elseif (count($ids) > 1) {
				$ambiguous[] = [
					'title' => $group['title'],
					'author' => $group['author'],
					'entries' => $group['entries'],
					'candidateBookIds' => $ids,
				];
			} else {
				$unmatched[] = [
					'title' => $group['title'],
					'author' => $group['author'],
					'entries' => $group['entries'],
				];
			}
		}

		return ['matched' => $matched, 'ambiguous' => $ambiguous, 'unmatched' => $unmatched];
	}
}
