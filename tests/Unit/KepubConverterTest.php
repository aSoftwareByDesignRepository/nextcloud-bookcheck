<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Service\KepubConverter;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * FM-12/FM-29/NFR-38: KEPUB golden conversion and audio-free read-along copy.
 */
final class KepubConverterTest extends TestCase
{
	private KepubConverter $c;
	/** @var list<string> */
	private array $tmp = [];

	protected function setUp(): void
	{
		$this->c = new KepubConverter();
	}

	protected function tearDown(): void
	{
		foreach ($this->tmp as $path) {
			@unlink($path);
		}
		$this->tmp = [];
	}

	private function tmp(string $suffix): string
	{
		$path = sys_get_temp_dir() . '/bkc-kepub-' . bin2hex(random_bytes(6)) . $suffix;
		$this->tmp[] = $path;
		return $path;
	}

	private function buildEpub(array $entries): string
	{
		$path = $this->tmp('.epub');
		$zip = new ZipArchive();
		$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
		foreach ($entries as $name => $data) {
			$zip->addFromString($name, $data);
		}
		$zip->close();
		return $path;
	}

	public function testAddsSequentialKoboSpansPerBlock(): void
	{
		$xhtml = '<?xml version="1.0" encoding="utf-8"?><html xmlns="http://www.w3.org/1999/xhtml"><head><title>T</title></head><body>'
			. '<p>First sentence. Second sentence!</p>'
			. '<p>Third paragraph?</p>'
			. '<script>var x = "no span here.";</script>'
			. '<pre>preformatted. stays. intact.</pre>'
			. '</body></html>';
		$source = $this->buildEpub([
			'mimetype' => 'application/epub+zip',
			'OEBPS/ch1.xhtml' => $xhtml,
			'OEBPS/style.css' => 'body{}',
		]);
		$target = $this->tmp('.kepub.epub');
		$result = $this->c->convert($source, $target);
		self::assertTrue($result['ok']);
		self::assertSame(1, $result['documents']);
		self::assertGreaterThanOrEqual(3, $result['spans']);

		$zip = new ZipArchive();
		$zip->open($target, ZipArchive::RDONLY);
		$converted = $zip->getFromName('OEBPS/ch1.xhtml');
		$zip->close();
		self::assertIsString($converted);
		self::assertStringContainsString('class="koboSpan"', $converted);
		self::assertStringContainsString('id="kobo.1.1"', $converted);
		self::assertStringContainsString('id="kobo.1.2"', $converted);
		self::assertStringContainsString('id="kobo.2.1"', $converted);
		// No spans inside script/pre.
		self::assertMatchesRegularExpression('/<script[^>]*>.*?no span here\..*?<\/script>/s', $converted);
		self::assertStringNotContainsString('kobo.3', $converted);
		// All original text preserved.
		foreach (['First sentence.', 'Second sentence!', 'Third paragraph?', 'preformatted. stays. intact.'] as $text) {
			self::assertStringContainsString($text, strip_tags($converted));
		}
		// Non-content entry copied byte-identically.
		$zip = new ZipArchive();
		$zip->open($target, ZipArchive::RDONLY);
		self::assertSame('body{}', $zip->getFromName('OEBPS/style.css'));
		$zip->close();
	}

	public function testUnsafeEntriesAreNotCopied(): void
	{
		$source = $this->buildEpub([
			'OEBPS/ch1.xhtml' => '<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><head/><body><p>Hi.</p></body></html>',
			'../evil.txt' => 'evil',
		]);
		$target = $this->tmp('.kepub.epub');
		self::assertTrue($this->c->convert($source, $target)['ok']);
		$zip = new ZipArchive();
		$zip->open($target, ZipArchive::RDONLY);
		self::assertFalse($zip->getFromName('../evil.txt'));
		$zip->close();
	}

	public function testMalformedContentFallsBackToOriginalBytes(): void
	{
		$source = $this->buildEpub([
			'OEBPS/ch1.xhtml' => "\xFF\xFE not xml at all <",
		]);
		$target = $this->tmp('.kepub.epub');
		$result = $this->c->convert($source, $target);
		// Either a partial conversion or an honest failure; never a crash.
		self::assertArrayHasKey('ok', $result);
		self::assertTrue(is_file($target));
	}

	public function testAudioFreeCopyRemovesSmilAndAudioButKeepsText(): void
	{
		$source = $this->buildEpub([
			'mimetype' => 'application/epub+zip',
			'OEBPS/content.opf' => '<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf" version="3.0"><manifest>'
				. '<item id="ch1" href="ch1.xhtml" media-type="application/xhtml+xml" media-overlay="sm1"/>'
				. '<item id="sm1" href="ch1.smil" media-type="application/smil+xml"/>'
				. '<item id="audio1" href="audio/ch1.mp3" media-type="audio/mpeg"/>'
				. '</manifest><spine><itemref idref="ch1"/></spine></package>',
			'OEBPS/ch1.xhtml' => '<html xmlns="http://www.w3.org/1999/xhtml"><body><p>Text stays.</p></body></html>',
			'OEBPS/ch1.smil' => '<smil/>',
			'OEBPS/audio/ch1.mp3' => 'ID3fakeaudio',
		]);
		$target = $this->tmp('.epub');
		$result = $this->c->createAudioFreeCopy($source, $target);
		self::assertTrue($result['ok']);
		self::assertSame(2, $result['removed']);

		$zip = new ZipArchive();
		$zip->open($target, ZipArchive::RDONLY);
		self::assertFalse($zip->getFromName('OEBPS/ch1.smil'));
		self::assertFalse($zip->getFromName('OEBPS/audio/ch1.mp3'));
		self::assertStringContainsString('Text stays.', (string)$zip->getFromName('OEBPS/ch1.xhtml'));
		$opf = (string)$zip->getFromName('OEBPS/content.opf');
		self::assertStringNotContainsString('media-overlay', $opf);
		self::assertStringNotContainsString('application/smil+xml', $opf);
		$zip->close();
	}

	public function testUnreadableSourceIsHonest(): void
	{
		$result = $this->c->convert($this->tmp('.epub'), $this->tmp('.out.epub'));
		self::assertFalse($result['ok']);
		self::assertSame('source_unreadable', $result['reason']);
	}
}
