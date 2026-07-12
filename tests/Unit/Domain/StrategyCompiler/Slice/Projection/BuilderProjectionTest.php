<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Slice\Projection;

use App\Domain\StrategyCompiler\Slice\Parser\MockStrategyParser;
use App\Domain\StrategyCompiler\Slice\Projection\BuilderProjection;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class BuilderProjectionTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function projection(): array
    {
        $ast = (new MockStrategyParser)->parse('Buy when Close > EMA(5)', new DateTimeImmutable('2026-07-12T00:00:00+00:00'));

        return (new BuilderProjection)->project($ast)->toArray();
    }

    public function test_projects_a_human_labelled_block_tree(): void
    {
        $strategy = $this->projection();

        $this->assertSame('strategy', $strategy['type']);
        $this->assertSame('Strategy', $strategy['label']);

        $entry = $strategy['children'][0];
        $this->assertSame('entry', $entry['type']);
        $this->assertSame('Buy', $entry['label']);
        $this->assertSame(['side' => 'long'], $entry['attributes']);

        $condition = $entry['children'][0];
        $this->assertSame('condition', $condition['type']);
        $this->assertSame('When', $condition['label']);

        $comparison = $condition['children'][0];
        $this->assertSame('comparison', $comparison['type']);
        $this->assertSame('>', $comparison['label']);

        $this->assertSame('field', $comparison['children'][0]['type']);
        $this->assertSame('Close', $comparison['children'][0]['label']);
        $this->assertSame('indicator', $comparison['children'][1]['type']);
        $this->assertSame('EMA(5)', $comparison['children'][1]['label']);
    }

    public function test_is_deterministic(): void
    {
        $this->assertSame($this->projection(), $this->projection());
    }
}
