<?php

namespace App\Livewire\Lab;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\Inspector\DefinitionToDraft;
use App\Domain\Validation\Inspector\InspectableTrade;
use App\Domain\Validation\Inspector\TradeInspectorAssembler;
use App\Domain\Validation\Inspector\TradeInspectorView;
use App\Domain\Validation\Models\ForwardTest;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\ForwardTestAdvancer;
use App\Domain\Validation\Services\ForwardTestDeployer;
use App\Domain\Validation\Services\KillSwitchMonitor;
use App\Domain\Validation\Services\StrategyCoverageProbe;
use App\Domain\Validation\Strategy\StrategyExpressibility;
use App\Models\User;
use Carbon\CarbonImmutable;
use Livewire\Component;

/**
 * Strategy Lab — Forward Test tab (FT-1 UI). Surfaces a strategy's forward test: a deploy
 * workflow when none exists (for runnable strategies), and the live view otherwise —
 * baseline-vs-forward comparison, equity curve, open position, and the snapshot ledger.
 * Read-only over the FT-1 engine; no new metrics, no engine changes.
 */
class ForwardTestPanel extends Component
{
    public StrategyDefinition $strategy;

    public float $capital = 100000;

    public float $brokerage = 20;

    public float $exchangeBps = 0.5;

    public float $sttBps = 1.25;

    public float $slippageBps = 1.0;

    public string $deployDate = '';

    public bool $inspectOpen = false;

    public int $cursor = 0;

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

    /** From the inspector: clone this strategy into a fresh draft and jump to the wizard's rules step. */
    public function adjustRules(DefinitionToDraft $cloner)
    {
        $draft = $cloner->clone($this->strategy, (int) auth()->id());

        return $this->redirectRoute('lab.wizard', ['draft' => $draft->id], navigate: true);
    }

    public function mount(StrategyDefinition $strategy): void
    {
        abort_unless($strategy->created_by === null || $strategy->created_by === auth()->id(), 403);
        $this->strategy = $strategy;
        $this->deployDate = CarbonImmutable::now()->toDateString();
    }

    public function pause(): void
    {
        $this->lifecycle(fn (ForwardTest $t) => $t->pause());
    }

    public function resume(): void
    {
        $this->lifecycle(fn (ForwardTest $t) => $t->resume());
    }

    public function stopTest(): void
    {
        $this->lifecycle(fn (ForwardTest $t) => $t->stop());
    }

    private function lifecycle(callable $action): void
    {
        $test = ForwardTest::query()
            ->where('strategy_definition_id', $this->strategy->id)
            ->where('user_id', auth()->id())
            ->latest('deployed_at')
            ->first();
        if ($test !== null) {
            $action($test);
        }
    }

    public function deploy(ForwardTestDeployer $deployer, ForwardTestAdvancer $advancer): void
    {
        $deployedAt = CarbonImmutable::parse($this->deployDate)->startOfDay();
        $test = $deployer->deploy(
            $this->strategy,
            User::find(auth()->id()),
            $this->capital,
            new CostModel($this->brokerage, $this->exchangeBps, $this->sttBps, $this->slippageBps),
            $deployedAt,
        );
        $advancer->advance($test); // seed the first snapshot immediately
    }

    public function render(StrategyCoverageProbe $coverage, StrategyExpressibility $expressibility, KillSwitchMonitor $monitor, ForwardTestAdvancer $advancer, TradeInspectorAssembler $inspector)
    {
        $test = ForwardTest::query()
            ->where('strategy_definition_id', $this->strategy->id)
            ->where('user_id', auth()->id())
            ->latest('deployed_at')
            ->first();

        $instrument = strtoupper((string) ($this->strategy->instrument_scope[0] ?? ''));
        $granularity = Granularity::tryFrom((string) $this->strategy->timeframe) ?? Granularity::M1;
        // A Process (Strategy-Builder) strategy is expressible by construction — it lives in
        // process_json, not the flat ruleset — so don't gate it on the ruleset expressibility check.
        $expressible = ! empty($this->strategy->process_json)
            || $expressibility->check($this->strategy->ruleset ?? [])->ok;
        $runnable = $expressible && $coverage->probe($instrument, $granularity) !== null;

        $view = [
            'test' => $test,
            'runnable' => $runnable,
        ];

        if ($test !== null) {
            $snapshots = $test->snapshots()->get();
            $latest = $snapshots->last();
            $completed = $advancer->forwardTrades($test)['completed'];
            $view += [
                'snapshots' => $snapshots,
                'latest' => $latest,
                'baseline' => $test->baseline,
                'comparison' => $this->comparison($test, $latest),
                'equity' => $this->equity($snapshots, (float) $test->starting_capital),
                'killSwitches' => $monitor->evaluate($test),
                'tradeRows' => $this->tradeRows($completed),
                'inspector' => $this->inspectorView($test, $completed, $inspector),
                'inspectorNav' => ['pos' => $completed === [] ? 0 : min($this->cursor, count($completed) - 1) + 1, 'count' => count($completed)],
            ];
        }

        return view('livewire.lab.forward-test-panel', $view);
    }

    /** The Trade Inspector (chart + entry/exit + conditions) for the clicked forward trade — the
     *  same modal the backtest uses, fed a forward TradeEvent. Null unless a trade is open. */
    private function inspectorView(ForwardTest $test, array $completed, TradeInspectorAssembler $assembler): ?TradeInspectorView
    {
        if (! $this->inspectOpen || $completed === []) {
            return null;
        }
        $event = $completed[min($this->cursor, count($completed) - 1)];

        return $assembler->assemble(InspectableTrade::fromForward($test->strategy, $event));
    }

    /**
     * The completed forward trades, recomputed read-only, pre-formatted for the table. Points are
     * direction-adjusted (the price analogue of the trade's return); the cumulative column lets the
     * trader read the running result down the list.
     *
     * @return array<int, array{direction:string,entryAt:string,entryPrice:string,exitAt:string,exitPrice:string,bars:int,pts:float,cumPts:float,reason:string}>
     */
    private function tradeRows(array $completed): array
    {
        $rows = [];
        $cum = 0.0;
        foreach ($completed as $t) {
            $pts = ($t->exitPrice - $t->entryPrice) * $t->direction->sign();
            $cum += $pts;
            $rows[] = [
                'direction' => $t->direction->value,
                'entryAt' => $t->entryAt->format('m-d H:i'),
                'entryPrice' => number_format($t->entryPrice, 2),
                'exitAt' => $t->exitAt->format('m-d H:i'),
                'exitPrice' => number_format($t->exitPrice, 2),
                'bars' => $t->barsHeld,
                'pts' => round($pts, 2),
                'cumPts' => round($cum, 2),
                'reason' => $t->exitReason->label(),
            ];
        }

        return $rows;
    }

    /** Backtest baseline vs realized forward — using FT-1 values only. */
    private function comparison(ForwardTest $test, $latest): array
    {
        $b = $test->baseline;
        $dev = $latest?->deviation;

        return [
            'winRate' => ['baseline' => $b['winRatePct'] ?? null, 'forward' => $dev['live']['winRatePct'] ?? null],
            'netReturn' => ['baseline' => $b['netReturnPct'] ?? null, 'forward' => $latest !== null ? (float) $latest->net_return_pct : null],
            'tradeCount' => ['baseline' => $b['tradeCount'] ?? null, 'forward' => $latest?->trades_completed],
        ];
    }

    /** Net-capital equity curve across the snapshot ledger. */
    private function equity($snapshots, float $start): array
    {
        $values = $snapshots->map(fn ($s) => (float) $s->net_capital)->all();
        $all = array_merge([$start], $values);
        $lo = min($all);
        $rng = max(max($all) - $lo, 0.0001);
        $w = 760;
        $h = 150;
        $count = count($all);
        $step = $count > 1 ? $w / ($count - 1) : 0.0;
        $pts = [];
        foreach ($all as $i => $v) {
            $pts[] = round($i * $step, 1).','.round($h - (($v - $lo) / $rng) * $h, 1);
        }

        return [
            'w' => $w, 'h' => $h,
            'points' => implode(' ', $pts),
            'startY' => round($h - (($start - $lo) / $rng) * $h, 1),
            'hasCurve' => count($all) >= 2,
        ];
    }
}
