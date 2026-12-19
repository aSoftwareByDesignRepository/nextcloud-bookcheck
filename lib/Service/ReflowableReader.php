<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

/**
 * Contract shared by every reflowable web reader (EPUB/KEPUB, FB2, MOBI/AZW).
 *
 * Implementations resolve the file for the requesting user on every call and
 * return sanitized, sandbox-ready chapter HTML.
 */
interface ReflowableReader
{
	/** @return list<array{href:string,label:string,level:int,spineIndex:int}> */
	public function toc(string $userId, int $bookId): array;

	/**
	 * @return array{href:string,html:string,nextHref:?string,prevHref:?string,progression:float}
	 */
	public function chapter(
		string $userId,
		int $bookId,
		string $href,
		string $theme = 'light',
		int $fontSize = 18,
		float $lineHeight = 1.6,
		string $fontFamily = 'serif',
		bool $justify = false,
	): array;
}
