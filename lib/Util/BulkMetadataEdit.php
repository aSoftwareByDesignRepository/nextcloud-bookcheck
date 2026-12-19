<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * Bulk metadata operations for a selected set of books.
 *
 * Pure domain logic (no OCP) so it is unit-testable on the host. Operations
 * are literal (no regex: no ReDoS surface), bounded by the caller, and only
 * return fields that actually changed.
 */
final class BulkMetadataEdit {
	/**
	 * @param list<string> $authors
	 * @param array{titleFind?:string,titleReplace?:string,addAuthor?:string,replaceAuthorFrom?:string,replaceAuthorTo?:string,status?:string} $ops
	 * @return array{title:?string,authors:?list<string>,status:?string,changed:list<string>}
	 */
	public static function apply(string $title, array $authors, string $status, array $ops): array {
		$out = ['title' => null, 'authors' => null, 'status' => null, 'changed' => []];

		$find = isset($ops['titleFind']) ? (string)$ops['titleFind'] : '';
		if ($find !== '') {
			$replace = isset($ops['titleReplace']) ? (string)$ops['titleReplace'] : '';
			$newTitle = str_ireplace($find, $replace, $title);
			if ($newTitle !== $title) {
				$out['title'] = $newTitle;
				$out['changed'][] = 'title';
			}
		}

		$normalized = [];
		foreach ($authors as $author) {
			if (is_string($author) && trim($author) !== '') {
				$normalized[] = trim($author);
			}
		}
		$newAuthors = $normalized;
		$add = isset($ops['addAuthor']) ? trim((string)$ops['addAuthor']) : '';
		if ($add !== '') {
			$exists = false;
			foreach ($newAuthors as $author) {
				if (mb_strtolower($author) === mb_strtolower($add)) {
					$exists = true;
					break;
				}
			}
			if (!$exists && count($newAuthors) < 100) {
				$newAuthors[] = $add;
			}
		}
		$from = isset($ops['replaceAuthorFrom']) ? trim((string)$ops['replaceAuthorFrom']) : '';
		if ($from !== '') {
			$to = isset($ops['replaceAuthorTo']) ? trim((string)$ops['replaceAuthorTo']) : '';
			$replaced = [];
			foreach ($newAuthors as $author) {
				if (mb_strtolower($author) === mb_strtolower($from)) {
					if ($to !== '') {
						$replaced[] = $to;
					}
					continue;
				}
				$replaced[] = $author;
			}
			// de-duplicate after replacement, preserving order
			$seen = [];
			$deduped = [];
			foreach ($replaced as $author) {
				$key = mb_strtolower($author);
				if (!isset($seen[$key])) {
					$seen[$key] = true;
					$deduped[] = $author;
				}
			}
			$newAuthors = $deduped;
		}
		if ($newAuthors !== $normalized) {
			$out['authors'] = $newAuthors;
			$out['changed'][] = 'authors';
		}

		$newStatus = isset($ops['status']) ? (string)$ops['status'] : '';
		if ($newStatus !== '' && $newStatus !== $status && ReadingStatus::isValid($newStatus)) {
			$out['status'] = $newStatus;
			$out['changed'][] = 'status';
		}
		return $out;
	}
}
