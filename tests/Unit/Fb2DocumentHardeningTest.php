<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\Fb2Document;
use PHPUnit\Framework\TestCase;

/**
 * Hostile-input pass over the FB2 parser: XXE/entities, external DTDs,
 * extreme nesting, oversized structures and malformed encodings.
 */
final class Fb2DocumentHardeningTest extends TestCase
{
	private const HEAD = '<?xml version="1.0" encoding="UTF-8"?><FictionBook xmlns="http://gribuser.ru/xml/fictionbook/2.0" xmlns:l="http://www.w3.org/1999/xlink">';
	private const TAIL = '</FictionBook>';

	public function testExternalEntityIsNeverResolved(): void
	{
		$xml = '<?xml version="1.0"?><!DOCTYPE FictionBook [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
			. '<FictionBook xmlns="http://gribuser.ru/xml/fictionbook/2.0"><body><section><p>&xxe;</p></section></body></FictionBook>';
		try {
			$doc = Fb2Document::open($xml);
			$html = $doc->chapter($doc->toc()[0]['href'])['html'];
			$this->assertStringNotContainsString('root:', $html);
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('entity_unsafe', $e->getMessage());
		}
	}

	public function testExternalDtdIsNotFetched(): void
	{
		$xml = '<?xml version="1.0"?><!DOCTYPE FictionBook SYSTEM "file:///etc/passwd">'
			. '<FictionBook xmlns="http://gribuser.ru/xml/fictionbook/2.0"><body><section><p>ok</p></section></body></FictionBook>';
		try {
			$doc = Fb2Document::open($xml);
			$html = $doc->chapter($doc->toc()[0]['href'])['html'];
			$this->assertStringContainsString('ok', $html);
			$this->assertStringNotContainsString('root:', $html);
		} catch (\InvalidArgumentException $e) {
			// Rejecting is also safe.
			$this->assertContains($e->getMessage(), ['invalid', 'entity_unsafe']);
		}
	}

	public function testExtremeNestingDoesNotEscapeTheDepthCap(): void
	{
		$depth = 5000;
		$xml = self::HEAD . '<body><section>' . str_repeat('<section><p>', $depth) . 'deep'
			. str_repeat('</p></section>', $depth) . '</section></body>' . self::TAIL;
		try {
			$doc = Fb2Document::open($xml);
			$toc = $doc->toc();
			$this->assertNotEmpty($toc);
			$html = $doc->chapter($toc[0]['href'])['html'];
			$this->assertLessThanOrEqual(Fb2Document::MAX_CHAPTER_BYTES + 512, strlen($html));
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('invalid', $e->getMessage());
		}
	}

	public function testChapterCountIsCapped(): void
	{
		$sections = str_repeat('<section><p>x</p></section>', Fb2Document::MAX_CHAPTERS + 200);
		$doc = Fb2Document::open(self::HEAD . '<body>' . $sections . '</body>' . self::TAIL);
		$this->assertLessThanOrEqual(Fb2Document::MAX_CHAPTERS, count($doc->toc()));
	}

	public function testMalformedUtf8DoesNotBreakTheDocument(): void
	{
		$xml = self::HEAD . "<body><section><p>bad \xC3\x28 bytes</p></section></body>" . self::TAIL;
		try {
			$doc = Fb2Document::open($xml);
			$html = $doc->chapter($doc->toc()[0]['href'])['html'];
			$this->assertStringContainsString('bad', $html);
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('invalid', $e->getMessage());
		}
	}

	public function testOversizedDocumentIsRejectedBeforeParsing(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('too_large');
		Fb2Document::open(str_repeat(' ', Fb2Document::MAX_FILE_BYTES + 1));
	}
}
