<?php

namespace App\Domain\Validation\Services;

use App\Domain\Validation\Contracts\MetricsCalculator as MetricsCalculatorContract;
use App\Domain\Validation\DTOs\ValidationMetrics;
use App\Domain\Validation\Enums\ConfidenceTier;
use App\Domain\Validation\Enums\MetricBasis;
use App\Domain\Validation\Enums\Outcome;
use App\Domain\Validation\ValueObjects\TradeResult;

/**
 * Reduces resolved outcomes into headline metrics (Validation context, V4). Mode-agnostic
 * (TradeResult[]). Pending outcomes are excluded entirely; win rate is over *scored*
 * (correct/incorrect) results; return-based metrics use the field for the chosen basis
 * (R-multiple or percent). Profit factor returns null when there are no losses (never
 * divides by zero). Drawdown is computed over the results in the order given.
 */
final class MetricsCalculator implements MetricsCalculatorContract
{
    /** Sample-size thresholds for the confidence tier (a 54% on n=11 ≠ a 54% on n=1100). */
    private const TIER_HIGH = 100;

    private const TIER_MEDIUM = 30;

    /** @param TradeResult[] $results */
    public function calculate(array $results, MetricBasis $basis): ValidationMetrics
    {
        $nonPending = array_values(array_filter($results, fn (TradeResult $r) => $r->outcome !== Outcome::Pending));
        $scored = array_values(array_filter($nonPending, fn (TradeResult $r) => $r->outcome->scored()));
        $sample = count($scored);
        $tier = $this->tier($sample);

        if ($sample === 0) {
            return new ValidationMetrics(trades: count($nonPending), sample: 0, confidence: $tier, basis: $basis);
        }

        $correct = count(array_filter($scored, fn (TradeResult $r) => $r->outcome === Outcome::Correct));
        $returns = array_values(array_filter(
            array_map(fn (TradeResult $r) => $basis === MetricBasis::RMultiple ? $r->rMultiple : $r->pct, $scored),
            fn (?float $v) => $v !== null,
        ));
        $wins = array_values(array_filter($returns, fn (float $v) => $v > 0));
        $losses = array_values(array_filter($returns, fn (float $v) => $v < 0));
        $grossWin = array_sum($wins);
        $grossLoss = abs(array_sum($losses));

        return new ValidationMetrics(
            trades: count($nonPending),
            sample: $sample,
            confidence: $tier,
            basis: $basis,
            winRate: round($correct / $sample * 100, 2),
            expectancy: $returns !== [] ? round(array_sum($returns) / count($returns), 2) : null,
            profitFactor: $grossLoss > 0.0 ? round($grossWin / $grossLoss, 2) : null,
            avgWin: $wins !== [] ? round($grossWin / count($wins), 2) : null,
            avgLoss: $losses !== [] ? round(array_sum($losses) / count($losses), 2) : null,
            maxDrawdown: $this->maxDrawdown($returns),
            avgHoldingBars: $this->avgHolding($nonPending),
        );
    }

    public function tier(int $sample): ConfidenceTier
    {
        return match (true) {
            $sample >= self::TIER_HIGH   => ConfidenceTier::High,
            $sample >= self::TIER_MEDIUM => ConfidenceTier::Medium,
            default                      => ConfidenceTier::Low,
        };
    }

    /** Worst peak-to-trough dip of the cumulative-return equity curve (≤ 0), in order given. */
    private function maxDrawdown(array $returns): ?float
    {
        if ($returns === []) {
            return null;
        }
        $cumulative = 0.0;
        $peak = 0.0;
        $maxDrop = 0.0;
        foreach ($returns as $r) {
            $cumulative += $r;
            $peak = max($peak, $cumulative);
            $maxDrop = max($maxDrop, $peak - $cumulative);
        }

        return round(-$maxDrop, 2);
    }

    /** @param TradeResult[] $results */
    private function avgHolding(array $results): ?float
    {
        $bars = array_values(array_filter(array_map(fn (TradeResult $r) => $r->holdingBars, $results), fn ($v) => $v !== null));

        return $bars === [] ? null : round(array_sum($bars) / count($bars), 2);
    }
}
