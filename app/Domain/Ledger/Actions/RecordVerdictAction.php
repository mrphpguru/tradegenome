<?php

namespace App\Domain\Ledger\Actions;

use App\Domain\Ledger\Models\LearningLedgerRecord;
use App\Domain\Validation\DTOs\BacktestSummary;
use App\Domain\Validation\DTOs\ThesisVsRealityReport;
use App\Domain\Validation\DTOs\VerdictRow;
use App\Domain\Validation\Models\StrategyDefinition;

/**
 * The Journal bridge (Phase 3A §4): freezes a study's Thesis-vs-Reality verdict into one immutable
 * Learning-Ledger record — the durable behavioural record Pillar 1 accumulates. Append-only and
 * idempotent: one record per locked study, so re-recording is a no-op that returns the existing
 * record (the FIRST committed verdict is canonical, mirroring the immutable thesis). Only gradeable
 * verdicts (a locked thesis + real evidence) are recorded. Nothing is invented — declared fields
 * come from the thesis, actuals from the verdict's engine outputs.
 */
final class RecordVerdictAction
{
    public function record(StrategyDefinition $strategy, ThesisVsRealityReport $report, BacktestSummary $summary): ?LearningLedgerRecord
    {
        $thesis = $strategy->thesis;
        if ($thesis === null || ! $report->hasThesis || ! $report->hasEvidence) {
            return null; // nothing graded yet — don't write a record
        }

        $existing = LearningLedgerRecord::query()->where('strategy_definition_id', $strategy->id)->first();
        if ($existing !== null) {
            return $existing; // append-only: one per study
        }

        return LearningLedgerRecord::create([
            'strategy_definition_id' => $strategy->id,
            'strategy_thesis_id' => $thesis->id,
            'user_id' => $thesis->user_id,
            'edge_thesis' => $thesis->edge_thesis->value,
            'overall' => $report->overall->value,
            'confidence_before' => $report->confidenceBefore,
            'confidence_after' => $report->confidenceAfter,
            'trade_count' => $report->tradeCount,
            'net_return_pct' => $summary->netReturnPct,
            'win_rate_pct' => $summary->winRatePct,
            'profit_factor' => $summary->profitFactor,
            'declared' => $this->declaredSnapshot($thesis),
            'actual' => $this->actualSnapshot($report, $summary),
            'rows' => $this->rowsSnapshot($report->rows),
            'recorded_at' => now(),
        ]);
    }

    /** @return array<string,mixed> */
    private function declaredSnapshot(\App\Domain\Validation\Models\StrategyThesis $thesis): array
    {
        return [
            'intent' => $thesis->intent->value,
            'edge_thesis' => $thesis->edge_thesis->value,
            'frequency' => $thesis->frequency_expectation->value,
            'holding' => $thesis->holding_expectation->value,
            'regime' => $thesis->regime()->toArray(),
            'failure_criteria' => $thesis->failureCriteria()->toArray(),
            'expectations' => $thesis->expectations()->toArray(),
            'predicted_failure' => $thesis->predicted_failure->value,
            'confidence' => $thesis->confidence,
        ];
    }

    /** @return array<string,mixed> */
    private function actualSnapshot(ThesisVsRealityReport $report, BacktestSummary $s): array
    {
        return [
            'win_rate_pct' => $s->winRatePct,
            'profit_factor' => $s->profitFactor,
            'expectancy_pct' => $s->expectancyPct,
            'net_return_pct' => $s->netReturnPct,
            'net_max_drawdown_pct' => $s->netMaxDrawdownPct,
            'gross_return_pct' => $s->grossReturnPct,
            'trade_count' => $s->tradeCount,
            'overall' => $report->overall->value,
            'confidence_after' => $report->confidenceAfter,
        ];
    }

    /**
     * @param  VerdictRow[]  $rows
     * @return array<int,array<string,mixed>>
     */
    private function rowsSnapshot(array $rows): array
    {
        return array_map(fn (VerdictRow $r) => [
            'category' => $r->category,
            'declared' => $r->declared,
            'actual' => $r->actual,
            'outcome' => $r->outcome->value,
            'note' => $r->note,
        ], $rows);
    }
}
