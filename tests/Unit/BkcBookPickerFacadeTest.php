<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Public\BkcBookPickerFacade;
use OCA\BookCheck\Service\BookService;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class BkcBookPickerFacadeTest extends TestCase
{
	public function testEmptyUserReturnsEmpty(): void
	{
		$books = $this->createMock(BookService::class);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('secret');
		$logger = $this->createMock(LoggerInterface::class);
		$f = new BkcBookPickerFacade($books, $config, $logger);
		self::assertSame([], $f->searchForPicker('', 'q', 5));
		self::assertSame([], $f->search('', 'q', 5));
	}
}
