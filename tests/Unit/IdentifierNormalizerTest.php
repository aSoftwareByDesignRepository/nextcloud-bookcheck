<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\IdentifierNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * AC-04-7 / NFR-36 / D-BKC-016: identifier fixture matrix.
 */
final class IdentifierNormalizerTest extends TestCase
{
	private IdentifierNormalizer $n;

	protected function setUp(): void
	{
		$this->n = new IdentifierNormalizer();
	}

	public function testValidIsbn13IsCanonical(): void
	{
		$record = $this->n->normalize('isbn13', '978-3-16-148410-0', 'embedded-opf');
		self::assertTrue($record['verified']);
		self::assertSame('9783161484100', $record['normalizedValue']);
		self::assertSame('9783161484100', $record['canonicalIsbn13']);
		self::assertSame('embedded-opf', $record['provenance']);
		self::assertSame('978-3-16-148410-0', $record['rawValue'], 'raw value is retained');
	}

	public function testValidIsbn10ConvertsToIsbn13(): void
	{
		$record = $this->n->normalize('isbn10', '0-306-40615-2', 'manual');
		self::assertTrue($record['verified']);
		self::assertSame('0306406152', $record['normalizedValue']);
		self::assertSame('9780306406157', $record['canonicalIsbn13']);
	}

	public function testIsbn10EndingInXConverts(): void
	{
		// 097522980X is a valid ISBN-10 (check digit X).
		$record = $this->n->normalize('isbn10', '097522980X', 'filename');
		self::assertTrue($record['verified']);
		self::assertSame('9780975229804', $record['canonicalIsbn13']);
	}

	public function test979IsbnHasNoIsbn10Conversion(): void
	{
		// Valid 979 ISBN-13; there is no ISBN-10 equivalent.
		$isbn13 = '9791090636071';
		$record = $this->n->normalize('isbn13', $isbn13, 'pdf-xmp');
		self::assertTrue($record['verified']);
		self::assertSame($isbn13, $record['canonicalIsbn13']);
		self::assertNull($this->n->isbn10ToIsbn13($isbn13));
	}

	public function testInvalidCheckDigitIsUnverifiedAndNeverCanonical(): void
	{
		$record = $this->n->normalize('isbn13', '9783161484101', 'embedded-opf');
		self::assertFalse($record['verified']);
		self::assertNull($record['canonicalIsbn13']);
		self::assertSame('9783161484101', $record['normalizedValue'], 'normalized digits retained for display');
		self::assertNull($this->n->canonicalIsbn13([$record]));
	}

	public function testMalformedLengthIsUnverified(): void
	{
		foreach (['978316148410', '97831614841000', 'abc', ''] as $raw) {
			$record = $this->n->normalize('isbn13', $raw, 'manual');
			self::assertFalse($record['verified'], 'raw=' . $raw);
			self::assertNull($record['canonicalIsbn13'], 'raw=' . $raw);
		}
	}

	public function testAsinIsOnlyStoredWhenExplicitlyTyped(): void
	{
		$asin = $this->n->normalize('asin', 'b000fc0sim', 'manual');
		self::assertSame('asin', $asin['type']);
		self::assertSame('B000FC0SIM', $asin['normalizedValue']);
		self::assertTrue($asin['verified']);
		self::assertNull($asin['canonicalIsbn13'], 'ASIN never becomes an ISBN anchor');

		// A checksum-valid ISBN-10 is not an ASIN and never produces one.
		$isbn = $this->n->normalize('isbn10', '0306406152', 'embedded-opf');
		self::assertSame('isbn10', $isbn['type']);
		self::assertNull($this->n->canonicalIsbn13([$asin]), 'ASIN alone cannot anchor ISBN matching');
		self::assertSame('9780306406157', $this->n->canonicalIsbn13([$isbn]));
	}

	public function testConflictingIsbnsRequireDisambiguation(): void
	{
		$a = $this->n->normalize('isbn13', '9783161484100', 'embedded-opf');
		$b = $this->n->normalize('isbn13', '9780306406157', 'pdf-xmp');
		self::assertTrue($this->n->hasConflictingIsbn([$a, $b]));
		self::assertNull($this->n->canonicalIsbn13([$a, $b]));
		self::assertFalse($this->n->hasConflictingIsbn([$a, $a]));
	}

	public function testDuplicateSameIsbnIsNotAConflict(): void
	{
		$a = $this->n->normalize('isbn13', '9783161484100', 'embedded-opf');
		$b = $this->n->normalize('isbn10', '316148410X', 'filename');
		self::assertTrue($b['verified']);
		self::assertSame('9783161484100', $b['canonicalIsbn13']);
		self::assertFalse($this->n->hasConflictingIsbn([$a, $b]));
		self::assertSame('9783161484100', $this->n->canonicalIsbn13([$a, $b]));
	}

	public function testStandaloneValidIsbn13IsDetectedFromFilename(): void
	{
		$found = $this->n->detectFromText('Some Book (9783161484100).epub');
		self::assertCount(1, $found);
		self::assertSame('9783161484100', $found[0]['canonicalIsbn13']);
		self::assertSame('filename', $found[0]['provenance']);
	}

	public function testStandaloneInvalidIsbn13IsNotDetected(): void
	{
		self::assertSame([], $this->n->detectFromText('Some Book (9783161484101).epub'));
	}

	public function testBareTenDigitTokenIsNeverAutoDetected(): void
	{
		// Valid ISBN-10 but no isbn context: could be an ASIN/numeric collision.
		self::assertSame([], $this->n->detectFromText('Book 0306406152.epub'));
	}

	public function testTenDigitTokenWithExplicitContextIsDetected(): void
	{
		$found = $this->n->detectFromText('Book isbn 0-306-40615-2.epub');
		self::assertCount(1, $found);
		self::assertSame('9780306406157', $found[0]['canonicalIsbn13']);
	}

	public function testUrnIsbnFromOpfIsDetectedWithContext(): void
	{
		$found = $this->n->detectFromText('urn:isbn:9783161484100', 'embedded-opf');
		self::assertCount(1, $found);
		self::assertSame('embedded-opf', $found[0]['provenance']);
	}

	public function testIssnValidation(): void
	{
		$valid = $this->n->normalize('issn', '0378-5955', 'filename');
		self::assertTrue($valid['verified']);
		$invalid = $this->n->normalize('issn', '0378-5956', 'filename');
		self::assertFalse($invalid['verified']);
	}

	public function testProvenanceIsConstrainedToKnownSources(): void
	{
		$record = $this->n->normalize('isbn13', '9783161484100', 'made-up-source');
		self::assertSame('manual', $record['provenance']);
	}
}
