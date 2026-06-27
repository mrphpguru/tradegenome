<?php

namespace App\Domain\Validation\Services;

use App\Domain\Validation\DTOs\BacktestReport;
use App\Domain\Validation\DTOs\BacktestSummary;
use App\Domain\Validation\DTOs\FailureCriteria;
use App\Domain\Validation\DTOs\LabBacktestResult;
use App\Domain\Validation\DTOs\RegimeExpectation;
use App\Domain\Validation\DTOs\ThesisExpectations;
use App\Domain\Validation\DTOs\ThesisVsRealityReport;
use App\Domain\Validation\DTOs\VerdictRow;
use App\Domain\Validation\Enums\DeployVerdict;
use App\Domain\Validation\Enums\EdgeThesis;
use App\Domain\Validation\Enums\HoldingExpectation;
use App\Domain\Validation\Enums\VerdictOutcome;
use App\Domain\Validation\Models\StrategyDefinition;

/**
 * Thesis-vs-Reality assembler (Phase 3A §1): grades a locked Strategy Thesis line by line against
 * the backtest evidence. Read-only, derive-on-read — every "actual" is an existing engine output
 * (BacktestSummary, the regime breakdown, the BacktestReport). Descriptive and sample-size gated:
 * a hard kill-switch breach forces DoNotDeploy; too few trades is Inconclusive, never a fabricated
 * go-ahead. The forward-deviation kill-switch and the cross-study edge profile are out of scope
 * here (forward / aggregate inputs) and surface as Insufficient/pending rows.
 */
final class ThesisVsRealityAssembler
{
    private const MIN_TRADES = 10;

    private const FD_ANNUAL_PCT = 7.0;

    public function assemble(StrategyDefinition $strategy, LabBacktestResult $result): ThesisVsRealityReport
    {
        return $this->assembleFrom($strategy, $result->summary, $result->report, $result->regimeBreakdown);
    }

    /**
     * @param \App\Domain\Validation\DTOs\RegimePerformance[] $regimeBreakdown
     */
    public function assembleFrom(StrategyDefinition $strategy, BacktestSummary $summary, BacktestReport $report, array $regimeBreakdown): ThesisVsRealityReport
    {
        $n = $summary->tradeCount;
        $hasEvidence = $n > 0;
        $thesis = $strategy->thesis;

        if ($thesis === null) {
            return new ThesisVsRealityReport(
                strategy: $strategy->name, hasThesis: false, hasEvidence: $hasEvidence,
                tradeCount: $n, rows: [], confidenceBefore: null, confidenceAfter: null,
                overall: DeployVerdict::Inconclusive,
                overallNote: 'No Strategy Thesis was pre-registered, so there is nothing to grade.',
            );
        }

        $rows = [];
        $this->expectationRows($rows, $thesis->expectations(), $summary);
        $this->frequencyRow($rows, $thesis->expectations(), $report);
        $this->holdingRow($rows, $thesis->holding_expectation, $report);
        $this->claimRow($rows, $strategy, $summary);
        $this->edgeRow($rows, $thesis->edge_thesis, $summary);
        $this->regimeRow($rows, $thesis->regime(), $regimeBreakdown);
        $breached = $this->killSwitchRows($rows, $thesis->failureCriteria(), $summary, $report);

        $before = (int) $thesis->confidence;
        $after = ($hasEvidence && $n >= self::MIN_TRADES) ? $this->confidenceAfter($rows) : null;
        $this->confidenceRow($rows, $before, $after);

        [$overall, $note] = $this->overall($hasEvidence, $n, $breached);

        return new ThesisVsRealityReport(
            strategy: $strategy->name, hasThesis: true, hasEvidence: $hasEvidence,
            tradeCount: $n, rows: $rows, confidenceBefore: $before, confidenceAfter: $after,
            overall: $overall, overallNote: $note,
        );
    }

    /** @param VerdictRow[] $rows */
    private function expectationRows(array &$rows, ThesisExpectations $exp, BacktestSummary $s): void
    {
        if ($exp->winRatePct !== null && $s->winRatePct !== null) {
            $delta = round($s->winRatePct - $exp->winRatePct, 1);
            $rows[] = new VerdictRow('Win rate', number_format($exp->winRatePct, 1).'%', number_format($s->winRatePct, 1).'%',
                $delta >= 0 ? VerdictOutcome::Supported : VerdictOutcome::NotSupported, $this->signed($delta).' pp');
        }

        if ($exp->profitFactor !== null) {
            $pf = $s->profitFactor;
            $rows[] = new VerdictRow('Profit factor', number_format($exp->profitFactor, 2),
                $pf === null ? '∞ (no losses)' : number_format($pf, 2),
                ($pf === null || $pf >= $exp->profitFactor) ? VerdictOutcome::Supported : VerdictOutcome::NotSupported,
                $pf === null ? null : $this->signed(round($pf - $exp->profitFactor, 2)));
        }

        if ($exp->drawdownPct !== null) {
            $dd = $s->netMaxDrawdownPct;
            $rows[] = new VerdictRow('Max drawdown', '≤ '.number_format($exp->drawdownPct, 1).'%', number_format($dd, 1).'%',
                $dd <= $exp->drawdownPct ? VerdictOutcome::Supported : VerdictOutcome::NotSupported,
                $dd <= $exp->drawdownPct ? null : $this->times($dd, $exp->drawdownPct).' worse');
        }
    }

    /** @param VerdictRow[] $rows */
    private function frequencyRow(array &$rows, ThesisExpectations $exp, BacktestReport $r): void
    {
        if ($exp->monthlyTrades === null) {
            return;
        }

        $months = max(0.1, (float) $r->from->diffInDays($r->to) / 30.4);
        $actual = round($r->tradeCount / $months, 1);
        $declared = $exp->monthlyTrades;
        $ratio = $declared > 0 ? $actual / $declared : 0.0;
        // Frequency mismatch is behavioural drift, not pass/fail. Within ±50% reads as on-plan.
        $drift = $ratio < 0.5 || $ratio > 1.5;
        $note = $actual >= $declared
            ? $this->times($actual, max(0.0001, (float) $declared)).' more than planned (cost drift)'
            : $this->times((float) $declared, max(0.0001, $actual)).' fewer than planned';

        $rows[] = new VerdictRow('Trade frequency', $declared.' / month', $actual.' / month',
            $drift ? VerdictOutcome::Caution : VerdictOutcome::Supported, $drift ? $note : null);
    }

    /** @param VerdictRow[] $rows */
    private function holdingRow(array &$rows, HoldingExpectation $declared, BacktestReport $r): void
    {
        $bars = $r->avgHoldingBars;
        $mpb = $this->minutesPerBar($r->granularity);
        $actual = number_format($bars, 1).' bars';

        if ($mpb === null) {
            $rows[] = new VerdictRow('Holding', $declared->label(), $actual, VerdictOutcome::Caution,
                'granularity unrecognised — compare holding manually');

            return;
        }

        $mins = $bars * $mpb;
        $actual .= ' (~'.$this->humanDuration($mins).')';
        $bucket = $this->holdingBucket($mins);
        $drift = $bucket !== $declared;

        $rows[] = new VerdictRow('Holding', $declared->label(), $actual,
            $drift ? VerdictOutcome::Caution : VerdictOutcome::Supported,
            $drift ? 'ran as '.$bucket->label().', planned '.$declared->label().' (holding drift)' : null);
    }

    /** @param VerdictRow[] $rows */
    private function claimRow(array &$rows, StrategyDefinition $s, BacktestSummary $sum): void
    {
        $claim = $s->metadata_json['claim'] ?? null;
        if (! is_string($claim) || trim($claim) === '') {
            return;
        }

        // Free-text source claim — surfaced beside the realized numbers, descriptive (no fabricated grade).
        $actual = ($sum->winRatePct !== null ? 'win rate '.number_format($sum->winRatePct, 1).'% · ' : '')
            .'net '.number_format($sum->netReturnPct, 2).'%';

        $rows[] = new VerdictRow('Claim', $claim, $actual, VerdictOutcome::Caution, 'source claim beside realized — compare directly');
    }

    /** @param VerdictRow[] $rows */
    private function edgeRow(array &$rows, EdgeThesis $edge, BacktestSummary $s): void
    {
        $paid = $s->netReturnPct > 0;
        $rows[] = new VerdictRow('Edge thesis', $edge->label(), 'net '.number_format($s->netReturnPct, 2).'%',
            $paid ? VerdictOutcome::Supported : VerdictOutcome::NotSupported,
            $paid ? 'edge paid net-of-cost here' : 'did not pay net-of-cost here (per-study; cross-study edge profile pending)');
    }

    /**
     * @param  VerdictRow[]  $rows
     * @param  \App\Domain\Validation\DTOs\RegimePerformance[]  $breakdown
     */
    private function regimeRow(array &$rows, RegimeExpectation $exp, array $breakdown): void
    {
        if ($exp->works === [] && $exp->avoid === []) {
            return;
        }

        $pf = [];
        foreach ($breakdown as $rp) {
            $pf[$rp->regime->value] = $rp->profitFactor; // ?float — null = no losses
        }

        $parts = [];
        $covered = false;
        $worksOk = true;
        $avoidOk = true;

        foreach ($exp->works as $regime) {
            if (array_key_exists($regime->value, $pf)) {
                $covered = true;
                $v = $pf[$regime->value];
                $parts[] = $regime->label().' PF '.($v === null ? '∞' : number_format($v, 2));
                $worksOk = $worksOk && ($v === null || $v > 1.0);
            }
        }
        foreach ($exp->avoid as $regime) {
            if (array_key_exists($regime->value, $pf)) {
                $covered = true;
                $v = $pf[$regime->value];
                $parts[] = 'avoid '.$regime->label().' PF '.($v === null ? '∞' : number_format($v, 2));
                $avoidOk = $avoidOk && ($v !== null && $v < 1.0);
            }
        }

        $declared = trim(
            ($exp->works !== [] ? 'works '.implode('/', array_map(fn ($r) => $r->label(), $exp->works)) : '')
            .($exp->avoid !== [] ? '  avoid '.implode('/', array_map(fn ($r) => $r->label(), $exp->avoid)) : '')
        );

        if (! $covered) {
            $rows[] = new VerdictRow('Regime read', $declared, '—', VerdictOutcome::Insufficient, 'no trades in the declared regimes yet');

            return;
        }

        $ok = $worksOk && $avoidOk;
        $rows[] = new VerdictRow('Regime read', $declared, implode(' · ', $parts),
            $ok ? VerdictOutcome::Supported : VerdictOutcome::NotSupported, $ok ? 'market read held' : 'market read did not hold');
    }

    /**
     * @param  VerdictRow[]  $rows
     * @return bool whether any hard kill-switch was breached
     */
    private function killSwitchRows(array &$rows, FailureCriteria $fc, BacktestSummary $s, BacktestReport $r): bool
    {
        $breached = false;
        $add = function (string $label, string $threshold, string $actual, bool $b) use (&$rows, &$breached) {
            $breached = $breached || $b;
            $rows[] = new VerdictRow('Kill: '.$label, $threshold, $actual,
                $b ? VerdictOutcome::NotSupported : VerdictOutcome::Supported, $b ? 'breached' : null);
        };

        if ($fc->maxDrawdownPct !== null) {
            $add('Max drawdown', '≤ '.number_format($fc->maxDrawdownPct, 1).'%', number_format($s->netMaxDrawdownPct, 1).'%', $s->netMaxDrawdownPct > $fc->maxDrawdownPct);
        }
        if ($fc->minWinRatePct !== null && $s->winRatePct !== null) {
            $add('Min win rate', '≥ '.number_format($fc->minWinRatePct, 1).'%', number_format($s->winRatePct, 1).'%', $s->winRatePct < $fc->minWinRatePct);
        }
        if ($fc->minProfitFactor !== null) {
            $pf = $s->profitFactor; // null = no losses → not breached
            $add('Min profit factor', '≥ '.number_format($fc->minProfitFactor, 2), $pf === null ? '∞' : number_format($pf, 2), $pf !== null && $pf < $fc->minProfitFactor);
        }
        if ($fc->beatFd) {
            $days = max(1, (int) $r->from->diffInDays($r->to));
            $hurdle = round(self::FD_ANNUAL_PCT * $days / 365, 2);
            $add('Beat FD', 'net > '.number_format($hurdle, 2).'%', number_format($s->netReturnPct, 2).'%', $s->netReturnPct < $hurdle);
        }
        if ($fc->maxForwardDeviationPct !== null) {
            // Needs the live forward test — not gradable from a backtest.
            $rows[] = new VerdictRow('Kill: Fwd deviation', '≤ '.number_format($fc->maxForwardDeviationPct, 1).' pp', '—',
                VerdictOutcome::Insufficient, 'forward-only — evaluated on the live forward test');
        }

        return $breached;
    }

    /** §3 Confidence After Evidence: a transparent, breach-dominated tally over the graded rows. */
    private function confidenceAfter(array $rows): int
    {
        $score = 5.0; // neutral
        foreach ($rows as $row) {
            if ($row->outcome === VerdictOutcome::Supported) {
                $score += 1.0;
            } elseif ($row->outcome === VerdictOutcome::NotSupported) {
                $score -= str_starts_with($row->category, 'Kill:') ? 2.0 : 1.0; // breach weighted hardest
            }
            // Caution / Insufficient / NotDeclared → neutral (descriptive, not judged)
        }

        return (int) max(1, min(10, round($score)));
    }

    /** @param VerdictRow[] $rows */
    private function confidenceRow(array &$rows, int $before, ?int $after): void
    {
        if ($after === null) {
            $rows[] = new VerdictRow('Confidence', $before.'/10', '—', VerdictOutcome::Insufficient, 'not enough trades to grade calibration');

            return;
        }

        $gap = $before - $after;
        $note = $gap >= 2 ? 'overconfident on this one' : ($gap <= -2 ? 'underconfident on this one' : 'well calibrated');
        $rows[] = new VerdictRow('Confidence', $before.'/10', $after.'/10',
            abs($gap) <= 1 ? VerdictOutcome::Supported : VerdictOutcome::Caution, $note);
    }

    /** @return array{0: DeployVerdict, 1: string} */
    private function overall(bool $hasEvidence, int $n, bool $breached): array
    {
        if (! $hasEvidence) {
            return [DeployVerdict::Inconclusive, 'No trades in the backtest window — run a backtest to grade the thesis.'];
        }
        if ($n < self::MIN_TRADES) {
            return [DeployVerdict::Inconclusive, "Only {$n} trades — too few to judge (need ".self::MIN_TRADES.'). Read as a story, not proof.'];
        }
        if ($breached) {
            return [DeployVerdict::DoNotDeploy, 'A pre-registered kill-switch was breached — do not deploy, regardless of the other lines.'];
        }

        return [DeployVerdict::Deploy, 'No kill-switch breached on a real sample — the thesis is supported by the backtest.'];
    }

    private function minutesPerBar(string $g): ?int
    {
        return match (strtolower($g)) {
            'm1', '1m' => 1,
            'm5', '5m' => 5,
            'm15', '15m' => 15,
            'm30', '30m' => 30,
            'm60', 'h1', '1h', '60m' => 60,
            'd1', '1d', 'day' => 1440,
            default => null,
        };
    }

    private function holdingBucket(float $minutes): HoldingExpectation
    {
        return match (true) {
            $minutes < 60 => HoldingExpectation::Minutes,
            $minutes < 6.5 * 60 => HoldingExpectation::Hours,
            $minutes < 1.5 * 1440 => HoldingExpectation::OneDay,
            $minutes < 7 * 1440 => HoldingExpectation::SeveralDays,
            default => HoldingExpectation::Weeks,
        };
    }

    private function humanDuration(float $minutes): string
    {
        if ($minutes < 60) {
            return round($minutes).' min';
        }
        if ($minutes < 1440) {
            return round($minutes / 60, 1).' h';
        }

        return round($minutes / 1440, 1).' d';
    }

    private function signed(float $v): string
    {
        return ($v >= 0 ? '+' : '').$v;
    }

    private function times(float $a, float $b): string
    {
        return $b == 0.0 ? '—' : round($a / $b, 1).'×';
    }
}
