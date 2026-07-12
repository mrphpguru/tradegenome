<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Slice\Resolution;

use App\Domain\StrategyCompiler\Resolution\Reference;
use App\Domain\StrategyCompiler\Resolution\ResolutionDiagnostic;
use App\Domain\StrategyCompiler\Resolution\ResolutionResult;
use App\Domain\StrategyCompiler\Slice\Resolution\SymbolResolutionReport;
use App\Domain\StrategyCompiler\SymbolTable\Symbol;
use App\Domain\StrategyCompiler\SymbolTable\SymbolTable;
use PHPUnit\Framework\TestCase;

class SymbolResolutionReportTest extends TestCase
{
    public function test_aggregates_diagnostics_and_reports_partial_resolution(): void
    {
        $ref = new Reference('market', 'close');
        $symbol = new Symbol('sym_1', 'market', 'close', 'root');

        $resolved = ResolutionResult::resolved($ref, $symbol, 'symbol_table');
        $missing = new Reference('indicator', 'ema(5)');
        $unresolved = ResolutionResult::unresolved($missing, ResolutionDiagnostic::unresolved($missing));

        $report = new SymbolResolutionReport([$resolved, $unresolved], new SymbolTable);

        $this->assertFalse($report->isFullyResolved());
        $this->assertCount(1, $report->diagnostics());
        $this->assertSame(ResolutionDiagnostic::UNRESOLVED_REFERENCE, $report->diagnostics()[0]->code());

        $arr = $report->toArray();
        $this->assertFalse($arr['fully_resolved']);
        $this->assertCount(1, $arr['diagnostics']);
    }

    public function test_fully_resolved_when_no_diagnostics(): void
    {
        $ref = new Reference('market', 'close');
        $symbol = new Symbol('sym_1', 'market', 'close', 'root');
        $report = new SymbolResolutionReport(
            [ResolutionResult::resolved($ref, $symbol, 'symbol_table')],
            new SymbolTable,
        );

        $this->assertTrue($report->isFullyResolved());
        $this->assertSame([], $report->diagnostics());
    }
}
