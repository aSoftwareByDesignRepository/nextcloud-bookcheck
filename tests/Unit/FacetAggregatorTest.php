<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\FacetAggregator;
use PHPUnit\Framework\TestCase;

final class FacetAggregatorTest extends TestCase {
	public function testCountsAuthorsFormatsAndStatuses(): void {
		$rows = [
			['format' => 'epub', 'status' => 'unread', 'authors_json' => '["Anna","Ben"]', 'series' => 'Saga'],
			['format' => 'EPUB', 'status' => 'reading', 'authors_json' => '["Anna"]', 'series' => 'Saga'],
			['format' => 'cbz', 'status' => 'unread', 'authors_json' => null],
			['format' => 'pdf', 'status' => 'read', 'authors_json' => 'not-json'],
		];
		$out = FacetAggregator::aggregate($rows);
		$this->assertSame([['value' => 'epub', 'count' => 2], ['value' => 'cbz', 'count' => 1], ['value' => 'pdf', 'count' => 1]], $out['formats']);
		$this->assertSame([['value' => 'unread', 'count' => 2], ['value' => 'read', 'count' => 1], ['value' => 'reading', 'count' => 1]], $out['statuses']);
		$this->assertSame([['value' => 'Anna', 'count' => 2], ['value' => 'Ben', 'count' => 1]], $out['authors']);
		$this->assertSame([['value' => 'Saga', 'count' => 2]], $out['series']);
	}

	public function testAuthorCapAndDeterministicOrder(): void {
		$rows = [];
		for ($i = 0; $i < 70; $i++) {
			$rows[] = ['format' => 'epub', 'status' => 'unread', 'authors_json' => json_encode(['Author ' . $i])];
		}
		$rows[] = ['format' => 'epub', 'status' => 'unread', 'authors_json' => json_encode(['Favourite'])];
		$rows[] = ['format' => 'epub', 'status' => 'unread', 'authors_json' => json_encode(['Favourite'])];
		$out = FacetAggregator::aggregate($rows, 5);
		$this->assertCount(5, $out['authors']);
		$this->assertSame('Favourite', $out['authors'][0]['value']);
		$this->assertSame(2, $out['authors'][0]['count']);
	}

	public function testEmptyRowsYieldEmptyFacets(): void {
		$this->assertSame(['authors' => [], 'formats' => [], 'statuses' => [], 'series' => []], FacetAggregator::aggregate([]));
	}
}
