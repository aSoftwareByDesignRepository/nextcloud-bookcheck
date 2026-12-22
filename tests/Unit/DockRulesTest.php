<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\DockRules;
use PHPUnit\Framework\TestCase;

/** FM-03: dock hold reasons and layered metadata precedence. */
final class DockRulesTest extends TestCase
{
	public function testMetadataModesAreAnAllowlist(): void
	{
		self::assertSame('safe_merge', DockRules::metadataMode(''));
		self::assertSame('safe_merge', DockRules::metadataMode('merge-everything'));
		self::assertSame('fetched_only', DockRules::metadataMode('fetched_only'));
		self::assertSame('embedded_only', DockRules::metadataMode('embedded_only'));
		self::assertSame(['safe_merge', 'fetched_only', 'embedded_only'], DockRules::METADATA_MODES);
	}

	public function testThresholdIsClamped(): void
	{
		self::assertSame(85, DockRules::threshold(null));
		self::assertSame(50, DockRules::threshold(10));
		self::assertSame(100, DockRules::threshold(500));
		self::assertSame(72, DockRules::threshold('72'));
	}

	public function testSafeMergeFillsGapsAndSelectedWins(): void
	{
		$merged = DockRules::mergeMetadata(
			'safe_merge',
			['title' => 'Embedded title', 'authors' => ['A'], 'publisher' => ''],
			['publisher' => 'Local publisher', 'language' => 'en'],
			['title' => 'Fetched title', 'language' => 'de'],
			['title' => 'Chosen title'],
		);
		self::assertSame('Chosen title', $merged['title']);
		self::assertSame(['A'], $merged['authors']);
		self::assertSame('Local publisher', $merged['publisher']);
		self::assertSame('de', $merged['language'], 'fetched fills over local');
	}

	public function testFetchedOnlyNeverUsesEmbedded(): void
	{
		$merged = DockRules::mergeMetadata('fetched_only', ['title' => 'Embedded', 'series' => 'S'], [], ['title' => 'Fetched'], []);
		self::assertSame('Fetched', $merged['title']);
		self::assertArrayNotHasKey('series', $merged);
	}

	public function testEmbeddedOnlyNeverUsesFetched(): void
	{
		$merged = DockRules::mergeMetadata('embedded_only', ['title' => 'Embedded'], [], ['title' => 'Fetched'], []);
		self::assertSame('Embedded', $merged['title']);
	}

	public function testHoldReasonPrecedence(): void
	{
		self::assertSame('folder_removed', DockRules::holdReason(['folderRemoved' => true, 'noDestination' => true]));
		self::assertSame('no_destination', DockRules::holdReason(['noDestination' => true, 'parserError' => true]));
		self::assertSame('parser_error', DockRules::holdReason(['parserError' => true, 'formatAllowed' => false]));
		self::assertSame('format_not_allowed', DockRules::holdReason(['formatAllowed' => false]));
		self::assertSame('path_taken', DockRules::holdReason(['pathTaken' => true]));
		self::assertSame('waiting_for_manager', DockRules::holdReason(['waitingForManager' => true]));
		self::assertSame('already_in_library', DockRules::holdReason(['alreadyInLibrary' => true]));
		self::assertSame('low_match', DockRules::holdReason(['score' => 65, 'threshold' => 85]));
		self::assertNull(DockRules::holdReason(['score' => 90, 'threshold' => 85]));
		self::assertNull(DockRules::holdReason([]));
	}

	public function testStatusDerivation(): void
	{
		self::assertSame('ready', DockRules::statusFor(null));
		self::assertSame('hold', DockRules::statusFor('low_match'));
		self::assertSame('error', DockRules::statusFor('parser_error'));
		self::assertSame('error', DockRules::statusFor('folder_removed'));
	}
}
