<?php

namespace App\Livewire\Lab;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Strategy\StrategyExpressibility;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;

/**
 * Strategy Lab — Home (Pillar 3). The registry over a user's strategy definitions, each shown
 * with its data-coverage and expressibility screen (so blocked strategies are visible before a
 * wasted run), plus any active forward tests. Read-only; every cell is backed by a real engine
 * surface (StrategyDefinition / DatasetGateway / StrategyExpressibility). See
 * docs/STRATEGY_LAB_UX.md §4.
 */
class StrategyLabHome extends Component
{
    /** @var array<int, bool> strategy id => selected (for the future Compare page) */
    public array $selected = [];

    public function toggle(int $id): void
    {
        $this->selected[$id] = ! ($this->selected[$id] ?? false);
    }

    public function render(DatasetGateway $gateway, StrategyExpressibility $expressibility)
    {
        $strategies = StrategyDefinition::query()
            ->where(fn ($q) => $q->where('created_by', auth()->id())->orWhereNull('created_by'))
            ->orderBy('name')
            ->get();

        $rows = $strategies->map(function (StrategyDefinition $s) use ($gateway, $expressibility) {
            $instrument = strtoupper((string) ($s->instrument_scope[0] ?? ''));
            $granularity = Granularity::tryFrom((string) $s->timeframe) ?? Granularity::M1;

            $expr = $expressibility->check($s->ruleset ?? []);
            $coverage = $instrument === '' ? null : $this->coverage($gateway, $instrument, $granularity);

            return [
                'id' => $s->id,
                'name' => $s->name,
                'instrument' => $instrument,
                'granularity' => $granularity->value,
                'style' => $s->style?->label() ?? '—',
                'status' => $s->status?->value ?? 'draft',
                'expressibility' => $expr,
                'coverage' => $coverage,
                'runnable' => $expr->ok && $coverage !== null,
            ];
        });

        $forwardTests = $this->activeForwardTests();
        $ready = $rows->where('runnable', true)->values();

        return view('livewire.lab.strategy-lab-home', [
            'rows' => $rows,
            'ready' => $ready,
            'stats' => [
                'total' => $rows->count(),
                'runnable' => $ready->count(),
                'activeForward' => count($forwardTests),
                'blocked' => $rows->count() - $ready->count(),
            ],
            'selectedCount' => count(array_filter($this->selected)),
        ]);
    }

    /**
     * Live candle coverage for a strategy's scope, computed from storage by the coverage
     * scanner (not the registry, which doesn't index candles). Uses the source the Mode-A
     * pipeline reads (`SmartApiHistorical`) over a wide window; completeness is density within
     * observed sessions, so the window breadth doesn't distort it.
     *
     * @return array{points:int,completeness:float,start:?string,end:?string}|null
     */
    private function coverage(DatasetGateway $gateway, string $instrument, Granularity $granularity): ?array
    {
        $window = new TimeWindow(CarbonImmutable::parse('2015-01-01'), CarbonImmutable::now()->addDay(), $granularity);
        $coverage = $gateway->coverage(
            new DatasetId(DatasetKind::Candle, $instrument, DataSource::SmartApiHistorical, $granularity),
            $window,
        );
        if ($coverage->isEmpty()) {
            return null;
        }

        return [
            'points' => $coverage->actualPoints,
            'completeness' => $coverage->completeness,
            'start' => $coverage->start?->toDateString(),
            'end' => $coverage->end?->toDateString(),
        ];
    }

    /**
     * Active forward tests — the only durable results. The FT-1 table is designed but not yet
     * built; until it ships (implementation step 4) this is an explicit empty state, never a
     * fabricated row.
     *
     * @return array<int, mixed>
     */
    private function activeForwardTests(): array
    {
        if (! Schema::hasTable('forward_tests')) {
            return [];
        }

        return [];
    }
}
