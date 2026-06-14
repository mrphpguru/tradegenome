<?php

namespace App\Livewire\Lab;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\DTOs\BacktestSummary;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\DTOs\SimulationReport;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\LabBacktestService;
use App\Domain\Validation\Services\StrategyCoverageProbe;
use Carbon\CarbonImmutable;
use Livewire\Component;

/**
 * Strategy Lab — Backtest workspace (step 3), opened from the Detail page's Backtest tab.
 * Config panel (window / capital / costs / granularity) → Run → headline metrics, capital
 * curve, trade table, and a Claim-vs-Actual verdict. Metrics are derived from the engine's
 * existing per-trade outcomes (LabBacktestService); no new engine analytics. Derive-on-read:
 * a run recomputes the pure pipeline, nothing is persisted.
 */
class BacktestWorkspace extends Component
{
    public StrategyDefinition $strategy;

    public string $from = '';
    public string $to = '';
    public string $granularity = 'm1';
    public float $capital = 100000;
    public float $brokerage = 20;
    public float $exchangeBps = 0.5;
    public float $sttBps = 1.25;
    public float $slippageBps = 1.0;

    public bool $hasRun = false;
    public ?string $error = null;

    public function mount(StrategyDefinition $strategy, StrategyCoverageProbe $coverage): void
    {
        abort_unless($strategy->created_by === null || $strategy->created_by === auth()->id(), 403);
        $this->strategy = $strategy;
        $this->granularity = (string) ($strategy->timeframe ?: 'm1');

        // Default the window to the available candle coverage (so the first run has data).
        $instrument = strtoupper((string) ($strategy->instrument_scope[0] ?? ''));
        $g = Granularity::tryFrom($this->granularity) ?? Granularity::M1;
        $cov = $coverage->probe($instrument, $g);
        $this->to = $cov['end'] ?? CarbonImmutable::now()->toDateString();
        $this->from = $cov['start'] ?? CarbonImmutable::now()->subDays(30)->toDateString();
    }

    public function run(): void
    {
        $this->error = null;
        $this->hasRun = true;
    }

    public function render(LabBacktestService $service)
    {
        $result = null;
        $claim = null;

        if ($this->hasRun) {
            $granularity = Granularity::tryFrom($this->granularity) ?? Granularity::M1;
            try {
                $from = CarbonImmutable::parse($this->from)->startOfDay();
                $to = CarbonImmutable::parse($this->to)->endOfDay(); // inclusive of intraday bars on the end date
                if ($from->greaterThan($to)) {
                    $this->error = 'Start date must be on or before end date.';
                } else {
                    $result = $service->run(
                        $this->strategy, $from, $to, $granularity, $this->capital,
                        new CostModel($this->brokerage, $this->exchangeBps, $this->sttBps, $this->slippageBps),
                    );
                    if ($result === null) {
                        $this->error = 'No candles for this instrument and window — ingest data first.';
                    } else {
                        $claim = $this->claimVsActual($result->summary);
                    }
                }
            } catch (\Throwable $e) {
                $this->error = 'Could not run the backtest for this configuration.';
            }
        }

        return view('livewire.lab.backtest-workspace', [
            'result' => $result,
            'metrics' => $result ? $this->metricCards($result->summary) : [],
            'chart' => $result ? $this->chart($result->simulation) : null,
            'claim' => $claim,
            'positionCard' => $result ? $this->positionCard($result) : null,
            'legRows' => $result ? $this->legRows($result) : [],
            'pnlPts' => $result ? $this->pnlPoints($result) : [],
        ]);
    }

    /**
     * Per-trade profit in price points, keyed by outcome index. With a position plan this is the
     * qty-weighted total across the trade's legs (e.g. 2×20 + 1×15 = 55); without one it's the
     * direction-adjusted per-unit move — the price analogue of Return %.
     *
     * @return array<int, float>
     */
    private function pnlPoints(\App\Domain\Validation\DTOs\LabBacktestResult $result): array
    {
        $out = [];
        foreach ($result->report->outcomes as $i => $o) {
            $legs = $result->legsByTrade[$i] ?? [];
            if ($legs !== []) {
                $out[$i] = array_sum(array_map(fn ($leg) => $leg->pnlPoints(), $legs));
            } else {
                $out[$i] = ($o->exitPrice - $o->entryPrice) * $o->direction->sign();
            }
        }

        return $out;
    }

    /**
     * Per-trade lot-leg rows for the trade table, keyed by outcome index. Only trades that split
     * (partial + runner) get rows; single-leg trades are omitted. Pre-formatted to keep the blade
     * free of compute.
     *
     * @return array<int, array<int, array{qty:string,exitAt:string,exitPrice:string,pnl:string,reason:string}>>
     */
    private function legRows(\App\Domain\Validation\DTOs\LabBacktestResult $result): array
    {
        if ($result->positionPlan === null) {
            return [];
        }
        $unit = $result->positionPlan->entryUnit;

        $rows = [];
        foreach ($result->legsByTrade as $i => $legs) {
            if (count($legs) <= 1) {
                continue;
            }
            $rows[$i] = array_map(fn ($leg) => [
                'qty' => $leg->quantity.' '.$unit,
                'exitAt' => $leg->exitAt->format('m-d H:i'),
                'exitPrice' => number_format($leg->exitPrice, 2),
                'pnl' => number_format($leg->pnlPoints(), 1).' pts',
                'reason' => $leg->exitReason->label(),
            ], $legs);
        }

        return $rows;
    }

    /**
     * Trader-facing position-plan summary (entry / partial / runner), pre-formatted here so the
     * blade stays free of fragile compute. Null when the strategy has no plan.
     *
     * @return array{entry:string,partial:?string,runner:string}|null
     */
    private function positionCard(\App\Domain\Validation\DTOs\LabBacktestResult $result): ?array
    {
        $plan = $result->positionPlan;
        if ($plan === null) {
            return null;
        }

        $unit = $plan->entryUnit;
        $partial = null;
        if ($plan->hasPartial()) {
            $points = rtrim(rtrim(number_format($plan->partial->points, 1), '0'), '.');
            $partial = $plan->partial->quantity.' '.$unit.' @ +'.$points.' pts';
        }

        return [
            'entry' => $plan->entryQuantity.' '.$unit,
            'partial' => $partial,
            'runner' => $plan->runnerQuantity().' '.$unit.' · signal exit',
        ];
    }

    /** @return array<int, array{label:string,value:string,tone:string}> */
    private function metricCards(BacktestSummary $s): array
    {
        $net = $s->netReturnPct;

        return [
            ['label' => 'Win Rate', 'value' => $s->winRatePct === null ? '—' : number_format($s->winRatePct, 1).'%', 'tone' => 'slate'],
            ['label' => 'Profit Factor', 'value' => $s->profitFactor === null ? '—' : number_format($s->profitFactor, 2), 'tone' => 'slate'],
            ['label' => 'Expectancy / trade', 'value' => number_format($s->expectancyPct, 3).'%', 'tone' => 'slate'],
            ['label' => 'Max Drawdown', 'value' => number_format($s->netMaxDrawdownPct, 2).'%', 'tone' => 'rose'],
            ['label' => 'Net Return', 'value' => ($net >= 0 ? '+' : '').number_format($net, 2).'%', 'tone' => $net >= 0 ? 'emerald' : 'rose'],
            ['label' => 'Trade Count', 'value' => number_format($s->tradeCount), 'tone' => 'slate'],
        ];
    }

    /** @return array{w:int,h:int,netPts:string,grossPts:string,startY:float,start:float,netFinal:float} */
    private function chart(SimulationReport $sim): array
    {
        $net = $sim->netCurve;
        $gross = $sim->grossCurve;
        $all = array_merge($net, $gross);
        $lo = min($all);
        $rng = max(max($all) - $lo, 0.0001);
        $w = 800;
        $h = 180;
        $count = count($net);
        $step = $count > 1 ? $w / ($count - 1) : 0.0;
        $point = fn ($v, $i) => round($i * $step, 1).','.round($h - (($v - $lo) / $rng) * $h, 1);

        return [
            'w' => $w,
            'h' => $h,
            'netPts' => implode(' ', array_map($point, $net, array_keys($net))),
            'grossPts' => implode(' ', array_map($point, $gross, array_keys($gross))),
            'startY' => round($h - (($sim->startingCapital - $lo) / $rng) * $h, 1),
            'start' => $sim->startingCapital,
            'netFinal' => $sim->netFinalCapital,
        ];
    }

    /**
     * Compare a quantified win-rate claim against the realized win rate.
     *
     * @return array{min:?int,max:?int,actual:float,supported:bool}|null
     */
    private function claimVsActual(BacktestSummary $summary): ?array
    {
        $claim = $this->strategy->metadata_json['claim'] ?? null;
        if (! is_array($claim) || ($claim['metric'] ?? null) !== 'win_rate' || $summary->winRatePct === null) {
            return null;
        }

        $min = isset($claim['min']) ? (int) $claim['min'] : null;

        return [
            'min' => $min,
            'max' => isset($claim['max']) ? (int) $claim['max'] : null,
            'actual' => $summary->winRatePct,
            'supported' => $min === null || $summary->winRatePct >= $min,
        ];
    }
}
