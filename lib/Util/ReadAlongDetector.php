<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-21: detect a Storyteller-style read-along EPUB.
 *
 * A read-along needs both a media-overlay timing document (SMIL) and
 * synchronized audio resources. An ordinary EPUB that merely bundles an audio
 * file is not flagged; detection never relies on the filename.
 */
final class ReadAlongDetector
{
	/** @var list<string> */
	public const AUDIO_EXTENSIONS = ['mp3', 'm4a', 'mp4', 'aac', 'ogg', 'oga', 'opus', 'wav'];

	/**
	 * @param list<string> $zipEntries archive entry names
	 */
	public static function isReadAlong(array $zipEntries): bool
	{
		$hasSmil = false;
		$hasAudio = false;
		foreach ($zipEntries as $entry) {
			$lower = strtolower($entry);
			if (str_ends_with($lower, '.smil')) {
				$hasSmil = true;
			}
			$extension = pathinfo($lower, PATHINFO_EXTENSION);
			if (in_array($extension, self::AUDIO_EXTENSIONS, true)) {
				$hasAudio = true;
			}
			if ($hasSmil && $hasAudio) {
				return true;
			}
		}
		return false;
	}

	public static function isAudioEntry(string $entry): bool
	{
		return in_array(pathinfo(strtolower($entry), PATHINFO_EXTENSION), self::AUDIO_EXTENSIONS, true)
			|| str_ends_with(strtolower($entry), '.smil');
	}
}
