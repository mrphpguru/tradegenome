<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Slice\Projection;

use App\Domain\StrategyCompiler\Slice\SliceCompiler;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class CompilationReportTest extends TestCase
{
    public function test_summarises_the_compilation(): void
    {
        $report = (new SliceCompiler)
            ->compile('Buy when Close > EMA(5)', new DateTimeImmutable('2026-07-12T00:00:00+00:00'))
            ->report();

        $this->assertNotNull($report);
        $this->assertSame('Buy when Close > EMA(5)', $report->input());
        $this->assertTrue($report->fullyResolved());
        $this->assertSame(2, $report->referenceCount());
        $this->assertSame(2, $report->symbolCount());
        $this->assertSame(0, $report->diagnosticCount());
        $this->assertStringStartsWith('ast_', $report->astId());
        $this->assertStringStartsWith('sha256:', $report->canonicalHash());
    }

    public function test_report_is_deterministic(): void
    {
        $compiler = new SliceCompiler;
        $clock = new DateTimeImmutable('2026-07-12T00:00:00+00:00');

        $a = $compiler->compile('Buy when Close > EMA(5)', $clock)->report();
        $b = $compiler->compile('Buy when Close > EMA(5)', $clock)->report();

        $this->assertNotNull($a);
        $this->assertNotNull($b);
        $this->assertSame($a->toArray(), $b->toArray());
    }
}
