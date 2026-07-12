<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Slice\Projection;

use App\Domain\StrategyCompiler\Slice\Parser\MockStrategyParser;
use App\Domain\StrategyCompiler\Slice\Projection\CanonicalProjection;
use App\Domain\StrategyCompiler\Slice\Resolution\SliceReferenceResolver;
use App\Domain\StrategyCompiler\StrategyCompilerConsts;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class CanonicalProjectionTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function canonical(): array
    {
        $ast = (new MockStrategyParser)->parse('Buy when Close > EMA(5)', new DateTimeImmutable('2026-07-12T00:00:00+00:00'));
        $resolution = (new SliceReferenceResolver)->resolve($ast);

        return (new CanonicalProjection)->project($ast, $resolution);
    }

    public function test_projects_the_execution_shaped_payload(): void
    {
        $payload = $this->canonical();

        $this->assertSame(StrategyCompilerConsts::COMPILER_VERSION, $payload['compiler_version']);
        $this->assertStringStartsWith('ast_', $payload['ast_id']);

        $entry = $payload['entries'][0];
        $this->assertSame('buy', $entry['id']);
        $this->assertSame('long', $entry['side']);
        $this->assertSame('>', $entry['when']['op']);

        $left = $entry['when']['left'];
        $right = $entry['when']['right'];
        $this->assertSame('market:close', $left['ref']);
        $this->assertStringStartsWith('sym_', $left['symbol_id']);
        $this->assertSame('indicator:ema(5)', $right['ref']);
        $this->assertStringStartsWith('sym_', $right['symbol_id']);
        $this->assertSame(['period' => 5], $right['params']);
    }

    public function test_is_deterministic(): void
    {
        $this->assertSame($this->canonical(), $this->canonical());
    }
}
