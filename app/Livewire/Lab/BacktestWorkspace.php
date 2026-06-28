<?php

namespace App\Livewire\Lab;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\DTOs\BacktestSummary;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\DTOs\LabBacktestResult;
use App\Domain\Validation\DTOs\SimulationReport;
use App\Domain\Validation\Inspector\DefinitionToDraft;
use App\Domain\Validation\Inspector\InspectableTrade;
use App\Domain\Validation\Inspector\TradeInspectorAssembler;
use App\Domain\Validation\Models\StrategyBacktest;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\LabBacktestService;
use App\Domain\Validation\Services\StrategyCoverageProbe;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;

/**
 * Strategy Lab — Backtest workspace (step 3), opened from the Detail page's Backtest tab.
 * Config panel (window / capital / costs / granularity) → Run → headline metrics, capital
 * curve, trade table, and a Claim-vs-Actual verdict. Metrics are derived from the engine's
 * existing per-trade outcomes (LabBacktestService); no new engine analytics. The latest run is
 * SAVED (`strategy_backtests`, keyed by a config fingerprint) so revisiting the tab shows it
 * without recomputing; the engine only re-runs when the trader clicks Run after criteria change.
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

    /** Cache key of the last completed run — so opening/navigating a trade never re-runs the backtest. */
    public ?string $runKey = null;

    public string $filter = 'all';
    public bool $inspectOpen = false;
    public int $cursor = 0;

    private const CACHE_TTL = 1800; // 30 min

    public const FILTERS = ['all', 'winners', 'losers', 'lt5', 'gt20', 'best10', 'worst10'];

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

        // A saved backtest exists → restore its exact configuration and show it without re-running.
        $saved = StrategyBacktest::where('strategy_definition_id', $strategy->id)->first();
        if ($saved !== null) {
            $this->from = $saved->from_date->toDateString();
            $this->to = $saved->to_date->toDateString();
            $this->granularity = $saved->granularity;
            $this->capital = $saved->capital;
            $this->brokerage = $saved->brokerage;
            $this->exchangeBps = $saved->exchange_bps;
            $this->sttBps = $saved->stt_bps;
            $this->slippageBps = $saved->slippage_bps;
            $this->hasRun = true;
        }
    }

    /** Run the backtest once, cache the result, and remember its key. The only compute path. */
    public function run(LabBacktestService $service): void
    {
        $this->error = null;
        $this->hasRun = true;
        $this->filter = 'all';
        $this->inspectOpen = false;
        $this->cursor = 0;

        $result = $this->compute($service);
        $this->runKey = $result !== null ? $this->cache($result) : null;
        if ($result !== null) {
            $this->persist($result);
        }
    }

    /** Save (overwrite) the latest run for this strategy so it survives across visits without recompute. */
    private function persist(LabBacktestResult $result): void
    {
        StrategyBacktest::updateOrCreate(
            ['strategy_definition_id' => $this->strategy->id],
            [
                'config_fingerprint' => $this->configKey(),
                'from_date' => $this->from,
                'to_date' => $this->to,
                'granularity' => $this->granularity,
                'capital' => $this->capital,
                'brokerage' => $this->brokerage,
                'exchange_bps' => $this->exchangeBps,
                'stt_bps' => $this->sttBps,
                'slippage_bps' => $this->slippageBps,
                'strategy_updated_at' => $this->strategy->updated_at,
                'result' => serialize($result),
                'summary_json' => [
                    'netReturnPct' => $result->summary->netReturnPct,
                    'tradeCount' => $result->summary->tradeCount,
                    'winRatePct' => $result->summary->winRatePct,
                ],
                'ran_at' => now(),
            ],
        );
    }

    /**
     * Cache the result as a serialized STRING and return its key. Laravel's database/file stores
     * unserialize object graphs without autoloading (→ __PHP_Incomplete_Class), so we serialize
     * ourselves and unserialize on read where the classes are guaranteed loaded.
     */
    private function cache(LabBacktestResult $result): string
    {
        return tap($this->configKey(), fn ($k) => Cache::put($k, serialize($result), self::CACHE_TTL));
    }

    /** Compute the pipeline; sets $this->error on failure. */
    private function compute(LabBacktestService $service): ?LabBacktestResult
    {
        $granularity = Granularity::tryFrom($this->granularity) ?? Granularity::M1;
        try {
            $from = CarbonImmutable::parse($this->from)->startOfDay();
            $to = CarbonImmutable::parse($this->to)->endOfDay();
            if ($from->greaterThan($to)) {
                $this->error = 'Start date must be on or before end date.';

                return null;
            }
            $result = $service->run(
                $this->strategy, $from, $to, $granularity, $this->capital,
                new CostModel($this->brokerage, $this->exchangeBps, $this->sttBps, $this->slippageBps),
            );
            if ($result === null) {
                $this->error = 'No candles for this instrument and window — ingest data first.';
            }

            return $result;
        } catch (\Throwable $e) {
            $this->error = 'Could not run the backtest for this configuration.';

            return null;
        }
    }

    /** Cache key = every input to the run. Changing any of them naturally misses → recompute. */
    private function configKey(): string
    {
        return 'lab_bt:'.implode(':', [
            $this->strategy->id,
            optional($this->strategy->updated_at)->timestamp,
            $this->from, $this->to, $this->granularity, $this->capital,
            md5($this->brokerage.'|'.$this->exchangeBps.'|'.$this->sttBps.'|'.$this->slippageBps),
        ]);
    }

    // ── Filters + inspection (read the cached run; never re-run the backtest) ──
    public function setFilter(string $filter): void
    {
        $this->filter = in_array($filter, self::FILTERS, true) ? $filter : 'all';
        $this->cursor = 0;
    }

    public function inspect(int $position): void
    {
        $this->cursor = max(0, $position);
        $this->inspectOpen = true;
    }

    public function closeInspector(): void
    {
        $this->inspectOpen = false;
    }

    public function nextTrade(): void
    {
        $this->cursor++;
    }

    public function prevTrade(): void
    {
        $this->cursor = max(0, $this->cursor - 1);
    }

    /** Clone this strategy into a fresh draft and jump to the wizard's rules step. */
    public function adjustRules(DefinitionToDraft $cloner)
    {
        $draft = $cloner->clone($this->strategy, (int) auth()->id());

        return $this->redirectRoute('lab.wizard', ['draft' => $draft->id], navigate: true);
    }

    public function render(LabBacktestService $service, TradeInspectorAssembler $assembler)
    {
        // Resolve the result without re-running: fast cache under the current config, else the
        // saved run from the DB. A saved run is shown even when criteria changed — flagged stale —
        // so the trader always sees their last backtest and re-runs only when they choose to.
        $currentKey = $this->configKey();
        $raw = Cache::get($currentKey);
        $result = is_string($raw) ? @unserialize($raw) : null;
        $result = $result instanceof LabBacktestResult ? $result : null;

        $saved = StrategyBacktest::where('strategy_definition_id', $this->strategy->id)->first();
        if ($result === null && $saved !== null) {
            $fromDb = @unserialize($saved->result);
            if ($fromDb instanceof LabBacktestResult) {
                $result = $fromDb;
                Cache::put($saved->config_fingerprint, $saved->result, self::CACHE_TTL);
            }
        }

        $savedInfo = null;
        if ($saved !== null) {
            $rulesChanged = $saved->strategy_updated_at !== null
                && $this->strategy->updated_at !== null
                && $saved->strategy_updated_at->ne($this->strategy->updated_at);
            $savedInfo = [
                'at' => $saved->ran_at?->format('M j, Y · H:i'),
                'stale' => $saved->config_fingerprint !== $currentKey,
                'reason' => $rulesChanged ? 'the strategy’s rules changed' : 'the window or cost settings changed',
            ];
        }
        $this->hasRun = $result !== null;

        $claim = $result ? $this->claimVsActual($result->summary) : null;
        $pnlPts = $result ? $this->pnlPoints($result) : [];
        $filtered = $result ? $this->filteredPositions($result, $pnlPts) : [];
        $legRows = $result ? $this->legRows($result) : [];

        $tradeRows = [];
        foreach ($filtered as $pos => $i) {
            $tradeRows[] = ['pos' => $pos, 'o' => $result->report->outcomes[$i], 'pnl' => $pnlPts[$i], 'legs' => $legRows[$i] ?? []];
        }

        return view('livewire.lab.backtest-workspace', [
            'result' => $result,
            'savedInfo' => $savedInfo,
            'metrics' => $result ? $this->metricCards($result->summary) : [],
            'chart' => $result ? $this->chart($result->simulation) : null,
            'claim' => $claim,
            'positionCard' => $result ? $this->positionCard($result) : null,
            'tradeRows' => $tradeRows,
            'filtered' => $filtered,
            'inspector' => $this->inspectOpen && $result ? $this->inspectorView($result, $filtered, $assembler) : null,
            'inspectorNav' => ['pos' => $filtered === [] ? 0 : min($this->cursor, count($filtered) - 1) + 1, 'count' => count($filtered)],
            'footer' => $result ? $this->tableFooter($result, $pnlPts) : null,
        ]);
    }

    /**
     * Trade-table totals row. Points come from the per-trade column; the ₹ figures come from the
     * CapitalSimulator (gross / net of costs), so the footer reconciles the price view with money.
     *
     * @param  array<int, float>  $pnlPts
     * @return array{trades:int,wins:int,losses:int,totalPts:float,grossRs:float,netRs:float,costsRs:float}
     */
    private function tableFooter(\App\Domain\Validation\DTOs\LabBacktestResult $result, array $pnlPts): array
    {
        $sim = $result->simulation;

        return [
            'trades' => count($pnlPts),
            'wins' => count(array_filter($pnlPts, fn ($p) => $p > 0)),
            'losses' => count(array_filter($pnlPts, fn ($p) => $p < 0)),
            'totalPts' => array_sum($pnlPts),
            'grossRs' => round($sim->grossFinalCapital - $sim->startingCapital, 2),
            'netRs' => round($sim->netFinalCapital - $sim->startingCapital, 2),
            'costsRs' => $sim->totalCosts(),
        ];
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

    /**
     * Outcome indices in the order the active filter presents them — drives both the table rows
     * and the inspector's Prev/Next. @param array<int,float> $pnlPts @return int[]
     */
    private function filteredPositions(LabBacktestResult $result, array $pnlPts): array
    {
        $outcomes = $result->report->outcomes;
        $all = array_keys($outcomes);

        $by = fn (callable $keep) => array_values(array_filter($all, $keep));
        $topN = function (int $dir) use ($all, $pnlPts) {
            usort($all, fn ($a, $b) => $dir * ($pnlPts[$b] <=> $pnlPts[$a]));

            return array_slice($all, 0, 10);
        };

        return match ($this->filter) {
            'winners' => $by(fn ($i) => $pnlPts[$i] > 0),
            'losers' => $by(fn ($i) => $pnlPts[$i] < 0),
            'lt5' => $by(fn ($i) => $outcomes[$i]->holdingBars < 5),
            'gt20' => $by(fn ($i) => $outcomes[$i]->holdingBars > 20),
            'best10' => $topN(1),
            'worst10' => $topN(-1),
            default => $all,
        };
    }

    /** Assemble the inspector modal for the trade at the current cursor within the filtered set. */
    private function inspectorView(LabBacktestResult $result, array $filtered, TradeInspectorAssembler $assembler): ?\App\Domain\Validation\Inspector\TradeInspectorView
    {
        if ($filtered === []) {
            return null;
        }
        $tradeIndex = $filtered[min($this->cursor, count($filtered) - 1)];
        $trade = InspectableTrade::fromBacktest(
            $this->strategy,
            $result->report->outcomes[$tradeIndex],
            $result->legsByTrade[$tradeIndex] ?? [],
            $result->positionPlan,
        );

        return $assembler->assemble($trade);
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
