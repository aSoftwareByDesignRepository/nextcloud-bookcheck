<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-20 spoiler firewall (pure).
 *
 * Context shown to a reader, or to a model answering for a reader, is only the
 * part of the book before the reader's current locator. Story-guide entries
 * carry a first-appearance chapter and are filtered by the same cutoff, so a
 * fully built guide can never leak a future name through a UI view.
 */
final class SpoilerContext
{
	public const DEFAULT_MAX_CHARS = 120_000;

	/**
	 * @param list<array{index:int,title:string,text:string}> $chapters
	 * @return array{read:list<array{index:int,title:string,text:string}>,cutoffChapter:int,text:string,truncated:bool}
	 */
	public static function upTo(array $chapters, float $percent, int $maxChars = self::DEFAULT_MAX_CHARS): array
	{
		$count = count($chapters);
		if ($count === 0) {
			return ['read' => [], 'cutoffChapter' => 0, 'text' => '', 'truncated' => false];
		}
		$percent = max(0.0, min(100.0, $percent));
		// The chapter that contains the locator is partially read; only its
		// read fraction is sent, never the rest.
		$exact = ($percent / 100) * $count;
		$fullyRead = (int)floor($exact);
		$fraction = $exact - $fullyRead;
		$read = [];
		$text = '';
		$truncated = false;
		foreach ($chapters as $position => $chapter) {
			if ($position < $fullyRead) {
				$read[] = $chapter;
				$text .= "\n\n## " . $chapter['title'] . "\n" . $chapter['text'];
			} elseif ($position === $fullyRead && $fraction > 0 && $percent < 100) {
				$partial = mb_substr($chapter['text'], 0, (int)max(1, floor(mb_strlen($chapter['text']) * $fraction)));
				$read[] = ['index' => $chapter['index'], 'title' => $chapter['title'], 'text' => $partial];
				$text .= "\n\n## " . $chapter['title'] . "\n" . $partial;
			}
			if (mb_strlen($text) > $maxChars) {
				$truncated = true;
				break;
			}
		}
		if ($percent >= 100) {
			$read = $chapters;
			$text = '';
			foreach ($chapters as $chapter) {
				$text .= "\n\n## " . $chapter['title'] . "\n" . $chapter['text'];
			}
		}
		$text = mb_substr(trim($text), 0, $maxChars);
		$cutoff = $percent >= 100 ? $count - 1 : min($count - 1, $fullyRead);
		return ['read' => $read, 'cutoffChapter' => $cutoff, 'text' => $text, 'truncated' => $truncated];
	}

	/** Chapter index (0-based) that is visible at the given percentage. */
	public static function cutoffChapter(int $chapterCount, float $percent): int
	{
		if ($chapterCount <= 0) {
			return -1;
		}
		$percent = max(0.0, min(100.0, $percent));
		if ($percent >= 100) {
			return $chapterCount - 1;
		}
		return min($chapterCount - 1, (int)floor(($percent / 100) * $chapterCount));
	}
}
