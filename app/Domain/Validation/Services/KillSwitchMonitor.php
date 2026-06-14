<?php

namespace App\Domain\Validation\Services;

use App\Domain\Validation\DTOs\KillSwitchStatus;
use App\Domain\Validation\Models\ForwardTest;

/**
 * Checks a live forward test against the trader's pre-registered kill-switches (the locked
 * thesis FailureCriteria) — the join the watch surface was missing. Reads the latest snapshot
 * only; descriptive, sample-size gated. Strategies created before the wizard have no thesis, so
 * they simply aren't monitored (not an error).
 *
 * `beatFd` uses an FD hurdle (~7% p.a.) prorated to the elapsed forward window.
 */
final class KillSwitchMonitor
{
    private const MIN_TRADES = 10;
    private const FD_ANNUAL_PCT = 7.0;

    public function evaluate(ForwardTest $test): KillSwitchStatus
    {
        $thesis = $test->strategy?->thesis;
        $latest = $test->latestSnapshot();

        if ($thesis === null || $latest === null) {
            return new KillSwitchStatus($thesis !== null, $latest !== null, false, 0, self::MIN_TRADES, [], false);
        }

        $fc = $thesis->failureCriteria();
        $trades = (int) $latest->trades_completed;
        $sufficient = $trades >= self::MIN_TRADES;
        $switches = [];

        if ($fc->maxDrawdownPct !== null) {
            $dd = (float) $latest->net_max_drawdown_pct;
            $switches[] = $this->row('Max drawdown', "≤ {$fc->maxDrawdownPct}%", number_format($dd, 1).'%', $dd > $fc->maxDrawdownPct);
        }
        if ($fc->minWinRatePct !== null && $latest->win_rate_pct !== null) {
            $wr = (float) $latest->win_rate_pct;
            $switches[] = $this->row('Min win rate', "≥ {$fc->minWinRatePct}%", number_format($wr, 1).'%', $wr < $fc->minWinRatePct);
        }
        if ($fc->minProfitFactor !== null && $latest->profit_factor !== null) {
            $pf = (float) $latest->profit_factor;
            $switches[] = $this->row('Min profit factor', "≥ {$fc->minProfitFactor}", number_format($pf, 2), $pf < $fc->minProfitFactor);
        }
        if ($fc->beatFd) {
            $net = (float) $latest->net_return_pct;
            $days = max(1, (int) $test->deployedAt()->diffInDays($latest->as_of_date));
            $hurdle = round(self::FD_ANNUAL_PCT * $days / 365, 2);
            $switches[] = $this->row('Beat FD', "net > {$hurdle}%", number_format($net, 2).'%', $net < $hurdle);
        }
        if ($fc->maxForwardDeviationPct !== null) {
            $dev = $this->forwardDeviation($latest->deviation);
            $switches[] = $this->row('Fwd vs backtest', "≤ {$fc->maxForwardDeviationPct} pp", $dev === null ? '—' : number_format($dev, 1).' pp', $dev !== null && $dev > $fc->maxForwardDeviationPct);
        }

        $anyBreached = $sufficient && collect($switches)->contains('breached', true);

        return new KillSwitchStatus(true, true, $sufficient, $trades, self::MIN_TRADES, $switches, $anyBreached);
    }

    private function forwardDeviation(?array $deviation): ?float
    {
        $live = $deviation['live']['netReturnPct'] ?? null;
        $expected = $deviation['expected']['netReturnPct'] ?? null;

        return ($live === null || $expected === null) ? null : abs((float) $live - (float) $expected);
    }

    private function row(string $label, string $threshold, string $actual, bool $breached): array
    {
        return ['label' => $label, 'threshold' => $threshold, 'actual' => $actual, 'breached' => $breached];
    }
}
