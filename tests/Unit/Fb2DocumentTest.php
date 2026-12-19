<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\Fb2Document;
use PHPUnit\Framework\TestCase;

final class Fb2DocumentTest extends TestCase
{
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

	private function fixture(): string
	{
		$xml = file_get_contents(__DIR__ . '/../fixtures/sample.fb2');
		$this->assertIsString($xml);
		return $xml;
	}

	public function testReadsTocAndChaptersFromRealFile(): void
	{
		$doc = Fb2Document::open($this->fixture());
		$toc = $doc->toc();
		$this->assertCount(2, $toc);
		$this->assertSame('First Chapter', $toc[0]['label']);
		$chapter = $doc->chapter($toc[0]['href']);
		$this->assertStringContainsString('lantern of the archive', $chapter['html']);
		$this->assertNotNull($chapter['nextHref']);
		$this->assertNull($chapter['prevHref']);
	}

	public function testScriptsLinksAndExternalReferencesNeverSurvive(): void
	{
		$xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<FictionBook xmlns="http://www.gribuser.ru/xml/fictionbook/2.0" xmlns:l="http://www.w3.org/1999/xlink">
<body><section>
<title>Safe <script>alert(1)</script>Title</title>
<p>Hello <a href="https://evil.example/track">link text</a></p>
<image l:href="#pic1"/>
<image l:href="https://evil.example/pixel.png"/>
</section></body>
<binary id="pic1" content-type="image/png">%s</binary>
</FictionBook>
XML;
		$doc = Fb2Document::open(sprintf($xml, self::PNG));
		$chapter = $doc->chapter($doc->toc()[0]['href']);
		$this->assertStringNotContainsString('<script', $chapter['html']);
		$this->assertStringNotContainsString('alert(1)', $chapter['html']);
		$this->assertStringNotContainsString('evil.example', $chapter['html']);
		$this->assertStringNotContainsString('href', $chapter['html']);
		$this->assertStringContainsString('fb2-image-pic1', $chapter['html']);
		$this->assertStringContainsString('link text', $chapter['html']);
		$this->assertSame('image/png', $doc->image('pic1')['mime'] ?? null);
	}

	public function testEntityDeclarationsAreRefusedBeforeParsing(): void
	{
		$xml = '<?xml version="1.0"?><!DOCTYPE FictionBook [<!ENTITY bomb "boom">]>'
			. '<FictionBook xmlns="http://www.gribuser.ru/xml/fictionbook/2.0"><body><section><p>&bomb;</p></section></body></FictionBook>';
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('entity_unsafe');
		Fb2Document::open($xml);
	}

	public function testInvalidXmlIsRejected(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('invalid');
		Fb2Document::open('<not-xml');
	}

	public function testOversizedBinaryIsSkipped(): void
	{
		$huge = base64_encode(str_repeat('x', Fb2Document::MAX_IMAGE_BYTES + 1));
		$xml = '<?xml version="1.0"?><FictionBook xmlns="http://www.gribuser.ru/xml/fictionbook/2.0" xmlns:l="http://www.w3.org/1999/xlink">'
			. '<body><section><image l:href="#big"/></section></body>'
			. '<binary id="big" content-type="image/png">' . $huge . '</binary></FictionBook>';
		$doc = Fb2Document::open($xml);
		$this->assertNull($doc->image('big'));
	}
}
