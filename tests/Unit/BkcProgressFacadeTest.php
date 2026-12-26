<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Public\BkcProgressFacade;
use OCA\BookCheck\Service\BookService;
use OCA\BookCheck\Service\ProgressService;
use OCA\BookCheck\Util\ReadingProofMapper;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class BkcProgressFacadeTest extends TestCase
{
	private function facade(BookService $books, ProgressService $progress): BkcProgressFacade
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('secret');
		$logger = $this->createMock(LoggerInterface::class);
		return new BkcProgressFacade($books, $progress, new ReadingProofMapper(), $config, $logger);
	}

	public function testEmptyUserReturnsNull(): void
	{
		$books = $this->createMock(BookService::class);
		$progress = $this->createMock(ProgressService::class);
		$f = $this->facade($books, $progress);
		self::assertNull($f->progressFor('', 'bkc1.a.b'));
	}
}
