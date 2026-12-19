<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\ConversionMatrix;
use OCA\BookCheck\Util\DrmDetector;
use OCA\BookCheck\Util\EbookConvertAdapter;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * FM-29 / AC-29-3/4 / NN-19: matrix, fixed argv/env and DRM refusal.
 */
final class ConversionMatrixTest extends TestCase
{
	private ConversionMatrix $m;
	/** @var list<string> */
	private array $tmp = [];

	protected function setUp(): void
	{
		$this->m = new ConversionMatrix();
	}

	protected function tearDown(): void
	{
		foreach ($this->tmp as $path) {
			@unlink($path);
		}
		$this->tmp = [];
	}

	private function tmp(string $suffix, string $data = ''): string
	{
		$path = sys_get_temp_dir() . '/bkc-conv-' . bin2hex(random_bytes(5)) . $suffix;
		file_put_contents($path, $data);
		$this->tmp[] = $path;
		return $path;
	}

	private function epub(array $entries): string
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

	public function testBuiltInEpubToKepubAlwaysExecutable(): void
	{
		self::assertTrue($this->m->isExecutable('epub', 'kepub', false));
		self::assertContains('kepub', $this->m->executableTargets('epub', false));
	}

	public function testCrossFormatRequiresBackend(): void
	{
		self::assertFalse($this->m->isExecutable('epub', 'mobi', false));
		self::assertTrue($this->m->isExecutable('epub', 'mobi', true));
		self::assertSame(['epub', 'azw3', 'fb2', 'pdf'], $this->m->executableTargets('mobi', true), 'same-format target is a no-op, not an entry');
	}

	public function testNonEpubCannotBecomeKepub(): void
	{
		foreach (['mobi', 'azw3', 'fb2', 'kepub'] as $source) {
			self::assertFalse($this->m->isExecutable($source, 'kepub', true), $source);
		}
	}

	public function testOutOfMatrixSourcesAreRejected(): void
	{
		foreach (['azw', 'pdf', 'djvu', 'cbz', 'cbr', 'cb7', 'mp3'] as $source) {
			self::assertFalse($this->m->isExecutable($source, 'epub', true), $source);
		}
	}

	public function testSameFormatIsNoOp(): void
	{
		self::assertTrue($this->m->isNoOp('epub', 'epub'));
		self::assertTrue($this->m->isNoOp('kepub', 'kepub'));
		self::assertFalse($this->m->isExecutable('epub', 'epub', true));
	}

	public function testUnsupportedTargetsRejected(): void
	{
		foreach (['docx', 'txt', 'html', 'markdown', 'mp3', 'zip'] as $target) {
			self::assertFalse($this->m->isExecutable('epub', $target, true), $target);
		}
	}

	public function testPdfTargetCarriesFixedLayoutWarning(): void
	{
		self::assertNotEmpty($this->m->warningsFor('pdf'));
		self::assertSame([], $this->m->warningsFor('epub'));
	}

	public function testPresetsAreFixedAndKnown(): void
	{
		self::assertSame(['--output-profile=tablet', '--no-default-epub-cover'], $this->m->presetFor('epub'));
		self::assertSame(['--output-profile=kindle', '--no-inline-toc'], $this->m->presetFor('mobi'));
		self::assertSame([], $this->m->presetFor('fb2'));
		self::assertNotEmpty($this->m->presetFor('pdf'));
		$this->expectException(\InvalidArgumentException::class);
		$this->m->presetFor('kepub');
	}

	public function testAdapterBuildsExactArgvAndClosedEnvironment(): void
	{
		$adapter = new EbookConvertAdapter();
		$invocation = $adapter->buildInvocation('/usr/bin/ebook-convert', '/tmp/j/in.epub', '/tmp/j/out.mobi', 'mobi', '/tmp/j', $this->m);
		self::assertSame(
			['/usr/bin/ebook-convert', '/tmp/j/in.epub', '/tmp/j/out.mobi', '--output-profile=kindle', '--no-inline-toc'],
			$invocation['argv'],
		);
		self::assertSame(EbookConvertAdapter::ENV_ALLOWLIST, array_keys($invocation['env']));
		self::assertSame('/tmp/j/calibre-config', $invocation['env']['CALIBRE_CONFIG_DIRECTORY']);
		self::assertArrayNotHasKey('HTTP_PROXY', $invocation['env']);
		self::assertArrayNotHasKey('HTTPS_PROXY', $invocation['env']);
		foreach ($invocation['env'] as $value) {
			self::assertDoesNotMatchRegularExpression('/secret|password|token/i', $value);
		}
	}

	public function testAdapterRejectsRelativeBinaryAndTempDir(): void
	{
		$adapter = new EbookConvertAdapter();
		try {
			$adapter->buildInvocation('ebook-convert', '/tmp/i', '/tmp/o', 'epub', '/tmp/j', $this->m);
			self::fail('relative binary must be rejected');
		} catch (\InvalidArgumentException) {
		}
		$this->expectException(\InvalidArgumentException::class);
		$adapter->buildInvocation('/usr/bin/ebook-convert', '/tmp/i', '/tmp/o', 'epub', 'relative', $this->m);
	}

	public function testCleanEpubIsNotBlocked(): void
	{
		$path = $this->epub(['mimetype' => 'application/epub+zip', 'OEBPS/ch1.xhtml' => '<html/>']);
		$result = (new DrmDetector())->detect($path, 'epub');
		self::assertFalse($result['blocked']);
	}

	public function testEpubRightsXmlIsDrm(): void
	{
		$path = $this->epub(['META-INF/rights.xml' => '<rights/>']);
		$result = (new DrmDetector())->detect($path, 'epub');
		self::assertTrue($result['blocked']);
		self::assertSame(DrmDetector::CODE_DRM, $result['code']);
	}

	public function testEpubFontObfuscationIsNotDrm(): void
	{
		$path = $this->epub([
			'META-INF/encryption.xml' => '<encryption><EncryptedData><CipherData><CipherReference URI="OEBPS/fonts/x.ttf"/></CipherData></EncryptedData></encryption>',
		]);
		self::assertFalse((new DrmDetector())->detect($path, 'epub')['blocked']);
	}

	public function testEpubContentEncryptionIsDrm(): void
	{
		$path = $this->epub([
			'META-INF/encryption.xml' => '<encryption><EncryptedData><CipherData><CipherReference URI="OEBPS/ch1.xhtml"/></CipherData></EncryptedData></encryption>',
		]);
		$result = (new DrmDetector())->detect($path, 'epub');
		self::assertTrue($result['blocked']);
		self::assertSame(DrmDetector::CODE_DRM, $result['code']);
	}

	public function testMobiDrmFlagIsBlocked(): void
	{
		$palmDoc = pack('n', 1) . pack('n', 0) . pack('N', 100) . pack('n', 1) . pack('n', 4096) . pack('n', 2) . pack('n', 0);
		$header = str_pad('x', 32, "\0") . pack('n', 0) . pack('n', 0) . str_repeat(pack('N', 0), 6) . 'BOOK' . 'MOBI' . pack('N', 1) . pack('N', 0) . pack('n', 1);
		$recordOffset = strlen($header) + 8;
		$recordInfo = pack('N', $recordOffset) . "\0\0\0\0";
		$path = $this->tmp('.mobi', $header . $recordInfo . $palmDoc);
		$result = (new DrmDetector())->detect($path, 'mobi');
		self::assertTrue($result['blocked']);
		self::assertSame(DrmDetector::CODE_DRM, $result['code']);
	}

	public function testEncryptedPdfIsBlocked(): void
	{
		$path = $this->tmp('.pdf', "%PDF-1.4\ntrailer<</Encrypt 5 0 R>>\n%%EOF");
		$result = (new DrmDetector())->detect($path, 'pdf');
		self::assertTrue($result['blocked']);
		self::assertSame(DrmDetector::CODE_ENCRYPTED, $result['code']);
	}

	public function testCorruptContainerIsRefused(): void
	{
		$path = $this->tmp('.epub', 'not a zip');
		self::assertTrue((new DrmDetector())->detect($path, 'epub')['blocked']);
	}
}
