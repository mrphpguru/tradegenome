<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Slice\Projection;

use App\Domain\StrategyCompiler\Slice\Parser\MockStrategyParser;
use App\Domain\StrategyCompiler\Slice\Projection\ExplainProjection;
use App\Domain\StrategyCompiler\Slice\Resolution\SliceReferenceResolver;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class ExplainProjectionTest extends TestCase
{
    /**
     * @return array<int, string>
     */
    private function fragments(): array
    {
        $ast = (new MockStrategyParser)->parse('Buy when Close > EMA(5)', new DateTimeImmutable('2026-07-12T00:00:00+00:00'));
        $resolution = (new SliceReferenceResolver)->resolve($ast);

        return (new ExplainProjection)->project('Buy when Close > EMA(5)', $ast, $resolution);
    }

    public function test_produces_ordered_descriptive_fragments(): void
    {
        $fragments = $this->fragments();

        $this->assertNotEmpty($fragments);
        $this->assertStringContainsString('Parsed "Buy when Close > EMA(5)"', $fragments[0]);
        $joined = implode(' ', $fragments);
        $this->assertStringContainsString('entry "buy"', $joined);
        $this->assertStringContainsString('Close (market field)', $joined);
        $this->assertStringContainsString('EMA(5) (indicator, period 5)', $joined);
        $this->assertStringContainsString('market:close', $joined);
        $this->assertStringContainsString('indicator:ema(5)', $joined);
    }

    public function test_uses_descriptive_language_only(): void
    {
        $joined = strtolower(implode(' ', $this->fragments()));

        foreach (['because', 'should', 'must', 'recommend', 'causes', 'better', 'best'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $joined, "forbidden word: $forbidden");
        }
    }

    public function test_is_deterministic(): void
    {
        $this->assertSame($this->fragments(), $this->fragments());
    }
}
