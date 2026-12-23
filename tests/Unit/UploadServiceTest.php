<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\AuditService;
use OCA\BookCheck\Service\FileAccessService;
use OCA\BookCheck\Service\SettingsService;
use OCA\BookCheck\Service\UploadService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Upload path normalization is security-relevant: the client path/name is
 * re-serialized server-side and traversal is rejected, never flattened.
 */
final class UploadServiceTest extends TestCase
{
	private function service(): UploadService
	{
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getString')->willReturn('4096');
		return new UploadService(
			$this->createMock(FileAccessService::class),
			$settings,
			$this->createMock(AuditService::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testRelativePathIsSplitIntoCleanSegments(): void
	{
		$this->assertSame(['Comics', 'Saga', 'Vol 1'], $this->service()->relativeSegments('Comics/Saga/Vol 1'));
		$this->assertSame(['a', 'b'], $this->service()->relativeSegments('/a//./b/'));
		$this->assertSame([], $this->service()->relativeSegments('   '));
	}

	public function testTraversalRejectsTheWholeUpload(): void
	{
		$this->expectException(ValidationException::class);
		$this->service()->relativeSegments('Comics/../../etc');
	}

	public function testSegmentsDropControlAndBidiCharacters(): void
	{
		$segments = $this->service()->relativeSegments("Com\x00ics/\u{202E}evil");
		$this->assertSame(['Comics', 'evil'], $segments);
	}

	public function testRelativeDepthIsCapped(): void
	{
		$deep = implode('/', array_fill(0, UploadService::MAX_RELATIVE_DEPTH + 1, 'd'));
		$this->expectException(ValidationException::class);
		$this->service()->relativeSegments($deep);
	}

	public function testFilenameIsNormalized(): void
	{
		$svc = $this->service();
		$this->assertSame('book.epub', $svc->normalizeFilename('../../book.epub'));
		$this->assertSame('a b.epub', $svc->normalizeFilename("a\n b.epub"));
		$this->assertSame('evil.epub', $svc->normalizeFilename("\u{202E}evil.epub"));
		$this->assertSame('', $svc->normalizeFilename('   '));
		$this->assertSame('chapter.kepub.epub', $svc->normalizeFilename('chapter.kepub.epub'));
	}

	public function testLongFilenameKeepsItsExtensionAndIsBounded(): void
	{
		$name = str_repeat('x', 400) . '.epub';
		$normalized = $this->service()->normalizeFilename($name);
		$this->assertLessThanOrEqual(UploadService::MAX_NAME_LENGTH, strlen($normalized));
		$this->assertStringEndsWith('.epub', $normalized);
	}

	public function testMaxUploadBytesIsPositiveAndBounded(): void
	{
		$max = $this->service()->maxUploadBytes();
		$this->assertGreaterThan(0, $max);
		$this->assertLessThanOrEqual(4096 * 1024 * 1024, $max);
	}
}
