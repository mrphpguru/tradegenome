<?php

namespace App\Domain\Validation\DTOs;

/**
 * Everything the Strategy Lab Backtest workspace renders for one run: the raw engine reports
 * (for the trade table + capital curves) plus the derived headline summary. Presentation
 * bundle only.
 */
final readonly class LabBacktestResult
{
    public function __construct(
        public BacktestReport $report,
        public SimulationReport $simulation,
        public BacktestSummary $summary,
    ) {}
}
