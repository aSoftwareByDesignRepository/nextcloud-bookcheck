<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Service\StatsService;
use PHPUnit\Framework\TestCase;

/**
 * FM-10 / AC-10-3/4/6: the statistics surface has an honest empty state with
 * one CTA, an accessible table alternative for the heatmap, native dialogs,
 * and no outbound-network dependency.
 */
final class StatisticsSurfaceContractTest extends TestCase
{
	private function template(): string
	{
		return (string)file_get_contents(__DIR__ . '/../../templates/pages/statistics.php');
	}

	private function script(): string
	{
		return (string)file_get_contents(__DIR__ . '/../../js/pages/statistics.js');
	}

	public function testHeatmapHasAnAccessibleTableAlternative(): void
	{
		$template = $this->template();
		self::assertMatchesRegularExpression('/<table[^>]*id="bkc-heatmap-table"/', $template);
		self::assertStringContainsString('<caption', $template);
		self::assertStringContainsString('id="bkc-heatmap-table-body"', $template);
		self::assertSame(3, substr_count($template, 'scope="col"'), 'Month, time, days');
		self::assertMatchesRegularExpression('/id="bkc-heatmap"[^>]*aria-hidden="true"/', $template, 'the visual heatmap is decorative');
		// The script fills the table with one row per month.
		self::assertStringContainsString('bkc-heatmap-table-body', $this->script());
		self::assertStringContainsString("B.el('th', { scope: 'row'", $this->script());
	}

	public function testEmptyReadingLogHasExactlyOneCta(): void
	{
		$template = $this->template();
		$start = strpos($template, 'id="bkc-log-empty"');
		self::assertNotFalse($start);
		$end = strpos($template, '</div>', $start);
		$block = substr($template, $start, $end - $start);
		self::assertSame(1, substr_count($block, '<button'), 'one CTA, not a dead end');
		self::assertStringContainsString('id="bkc-log-empty-cta"', $block);
		self::assertStringContainsString('bkc-log-empty-cta', $this->script(), 'the CTA is wired');
	}

	public function testNativeDialogsOnly(): void
	{
		$script = $this->script();
		foreach (['window.confirm', 'window.alert', 'window.prompt'] as $banned) {
			self::assertStringNotContainsString($banned, $script);
		}
		self::assertStringContainsString('<dialog', $this->template());
	}

	public function testStatsServiceHasNoOutboundNetworkDependency(): void
	{
		$constructor = (new \ReflectionClass(StatsService::class))->getConstructor();
		self::assertNotNull($constructor);
		foreach ($constructor->getParameters() as $parameter) {
			$type = (string)$parameter->getType();
			self::assertStringNotContainsString('IClientService', $type);
			self::assertStringNotContainsString('OutboundHttpClient', $type);
		}
	}
}
