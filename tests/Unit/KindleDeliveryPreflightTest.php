<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\KindleDeliveryPreflight;
use PHPUnit\Framework\TestCase;

/**
 * FM-15 / AC-15-1/2/8: Send-to-Kindle preflight matrix.
 */
final class KindleDeliveryPreflightTest extends TestCase
{
	private KindleDeliveryPreflight $p;

	protected function setUp(): void
	{
		$this->p = new KindleDeliveryPreflight();
	}

	private function formats(array $list): array
	{
		$out = [];
		$id = 100;
		foreach ($list as $format => $size) {
			$out[] = ['format' => $format, 'fileId' => $id++, 'size' => $size, 'accessible' => true];
		}
		return $out;
	}

	public function testEpubPreferredOverPdfAndKepubNeverChosen(): void
	{
		$r = $this->p->resolve('kindle', $this->formats(['kepub' => 10, 'pdf' => 10, 'epub' => 10]));
		self::assertTrue($r['ok']);
		self::assertSame('epub', $r['format']);
		self::assertSame('convert', $r['subject']);
		self::assertTrue($r['senderHintRequired']);
	}

	public function testPdfUsedWhenNoEpub(): void
	{
		$r = $this->p->resolve('kindle', $this->formats(['mobi' => 10, 'pdf' => 10]));
		self::assertTrue($r['ok']);
		self::assertSame('pdf', $r['format']);
	}

	public function testRecipientPreferenceWinsWhenCompatible(): void
	{
		$r = $this->p->resolve('kindle', $this->formats(['epub' => 10, 'pdf' => 10]), null, 'pdf');
		self::assertSame('pdf', $r['format']);
	}

	public function testIncompatiblePreferenceIsNotConversion(): void
	{
		$r = $this->p->resolve('kindle', $this->formats(['pdf' => 10]), null, 'mobi');
		self::assertTrue($r['ok']);
		self::assertSame('pdf', $r['format'], 'preference falls back honestly, no conversion');
	}

	public function testDialogOverrideIsRestrictedToCompatibleFormats(): void
	{
		$r = $this->p->resolve('kindle', $this->formats(['epub' => 10]), 'mobi');
		self::assertFalse($r['ok']);
		self::assertSame('format_not_kindle_compatible', $r['reason']);
		self::assertNotContains('convert_if_capable', $r['recovery'], 'no Convert action when capability absent');
	}

	public function testConversionRecoveryOnlyWhenCapabilityExists(): void
	{
		$with = $this->p->resolve('kindle', $this->formats(['mobi' => 10]), null, null, PHP_INT_MAX, KindleDeliveryPreflight::KINDLE_MAX_ATTACHMENT_BYTES, true);
		self::assertContains('convert_if_capable', $with['recovery']);
		$without = $this->p->resolve('kindle', $this->formats(['mobi' => 10]));
		self::assertNotContains('convert_if_capable', $without['recovery']);
	}

	public function testNoCompatibleFormatIsRejectedBeforeQueue(): void
	{
		foreach (['kepub', 'mobi', 'azw3', 'azw', 'fb2', 'djvu', 'cbz', 'cbr', 'cb7'] as $format) {
			$r = $this->p->resolve('kindle', $this->formats([$format => 10]));
			self::assertFalse($r['ok'], $format);
			self::assertSame('no_kindle_compatible_format', $r['reason'], $format);
			self::assertNull($r['fileId'], $format);
		}
	}

	public function testFiftyMegabyteBoundary(): void
	{
		$atLimit = $this->p->resolve('kindle', $this->formats(['epub' => KindleDeliveryPreflight::KINDLE_MAX_ATTACHMENT_BYTES]));
		self::assertTrue($atLimit['ok']);
		$over = $this->p->resolve('kindle', $this->formats(['epub' => KindleDeliveryPreflight::KINDLE_MAX_ATTACHMENT_BYTES + 1]));
		self::assertFalse($over['ok']);
		self::assertSame('attachment_too_large', $over['reason']);
		self::assertSame(50, $over['maxAttachmentMb']);
	}

	public function testProviderCapLowersEffectiveLimit(): void
	{
		$r = $this->p->resolve('kindle', $this->formats(['epub' => 5 * 1024 * 1024]), null, null, 2 * 1024 * 1024);
		self::assertFalse($r['ok']);
		self::assertSame('attachment_too_large', $r['reason']);
		self::assertSame(2, $r['maxAttachmentMb']);
	}

	public function testGenericRecipientUsesPreferredOrFirstAndNoConvertSubject(): void
	{
		$r = $this->p->resolve('generic', $this->formats(['mobi' => 10, 'epub' => 10]), null, 'mobi', PHP_INT_MAX, KindleDeliveryPreflight::KINDLE_MAX_ATTACHMENT_BYTES, false, 'Reading: Dune');
		self::assertTrue($r['ok']);
		self::assertSame('mobi', $r['format']);
		self::assertSame('Reading: Dune', $r['subject']);
		self::assertFalse($r['senderHintRequired']);

		$first = $this->p->resolve('generic', $this->formats(['fb2' => 10, 'epub' => 10]));
		self::assertSame('fb2', $first['format']);
	}

	public function testInaccessibleFormatsAreIgnored(): void
	{
		$formats = [
			['format' => 'epub', 'fileId' => 1, 'size' => 10, 'accessible' => false],
			['format' => 'pdf', 'fileId' => 2, 'size' => 10, 'accessible' => true],
		];
		$r = $this->p->resolve('kindle', $formats);
		self::assertSame('pdf', $r['format']);
	}

	public function testCompatibilityTableIsVersionedAndExplicit(): void
	{
		$table = $this->p->compatibilityTable();
		self::assertTrue($table['epub']);
		self::assertTrue($table['pdf']);
		self::assertFalse($table['kepub']);
		self::assertFalse($table['azw3']);
		self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', KindleDeliveryPreflight::TABLE_VERSION);
	}
}
