<?php

namespace App\Livewire\Lab;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\Enums\ForwardTestStatus;
use App\Domain\Validation\Models\ForwardTest;
use App\Domain\Validation\Library\Capability\CapabilityResolver;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\StrategyCoverageProbe;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;

/**
 * Strategy Lab — Home (Pillar 3). The registry over a user's strategy definitions, each shown
 * with its data-coverage and expressibility screen (so blocked strategies are visible before a
 * wasted run), plus any active forward tests. Read-only; every cell is backed by a real engine
 * surface (StrategyDefinition / StrategyCoverageProbe / StrategyExpressibility). See
 * docs/strategy-lab/STRATEGY_LAB_UX.md §4.
 */
class StrategyLabHome extends Component
{
    /** @var array<int, bool> strategy id => selected (for the future Compare page) */
    public array $selected = [];

    private ?\App\Domain\Validation\Services\KillSwitchMonitor $killSwitchMonitor = null;

    public function toggle(int $id): void
    {
        $this->selected[$id] = ! ($this->selected[$id] ?? false);
    }

    public function render(StrategyCoverageProbe $probe, CapabilityResolver $resolver, \App\Domain\Validation\Services\KillSwitchMonitor $monitor)
    {
        $this->killSwitchMonitor = $monitor;

        $strategies = StrategyDefinition::query()
            ->where(fn ($q) => $q->where('created_by', auth()->id())->orWhereNull('created_by'))
            ->orderBy('name')
            ->get();

        $rows = $strategies->map(function (StrategyDefinition $s) use ($probe, $resolver) {
            $instrument = strtoupper((string) ($s->instrument_scope[0] ?? ''));
            $granularity = Granularity::tryFrom((string) $s->timeframe) ?? Granularity::M1;

            // Expressibility comes from the shared CapabilityResolver (family-aware — flat ruleset,
            // Process, or a future family) so the Lab and the Library never disagree on "runnable".
            // Coverage is still probed here for the bars/completeness display; runnable = both.
            $verdict = $resolver->verdict($s);
            $coverage = $probe->probe($instrument, $granularity);

            return [
                'id' => $s->id,
                'name' => $s->name,
                'instrument' => $instrument,
                'granularity' => $granularity->value,
                'style' => $s->style?->label() ?? '—',
                'status' => $s->status?->value ?? 'draft',
                'expressibility' => $verdict,
                'expressible' => $verdict->executable,
                'coverage' => $coverage,
                'runnable' => $verdict->executable && $coverage !== null,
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
            'forwardTests' => $forwardTests,
        ]);
    }

    /**
     * Active forward tests — the only durable results, drawn from FT-1's snapshot ledger.
     * Each row is the latest snapshot's live numbers plus its delta vs the frozen baseline.
     *
     * @return array<int, array<string, mixed>>
     */
    private function activeForwardTests(): array
    {
        if (! Schema::hasTable('forward_tests')) {
            return [];
        }

        return ForwardTest::query()
            ->where('user_id', auth()->id())
            ->where('status', '!=', ForwardTestStatus::Stopped)
            ->with('strategy')
            ->latest('deployed_at')
            ->get()
            ->map(function (ForwardTest $t) {
                $snap = $t->latestSnapshot();
                $baselineNet = $t->baseline['netReturnPct'] ?? null;
                $forwardNet = $snap !== null ? (float) $snap->net_return_pct : null;

                return [
                    'strategyId' => $t->strategy_definition_id,
                    'name' => $t->strategy?->name ?? '—',
                    'instrument' => $t->instrument,
                    'granularity' => $t->granularity,
                    'status' => $t->status->label(),
                    'deployedAt' => $t->deployedAt()->toDateString(),
                    'trades' => $snap?->trades_completed ?? 0,
                    'netReturn' => $forwardNet,
                    'maxDd' => $snap !== null ? (float) $snap->net_max_drawdown_pct : null,
                    'delta' => ($baselineNet !== null && $forwardNet !== null) ? round($forwardNet - (float) $baselineNet, 2) : null,
                    'breached' => $this->killSwitchMonitor?->evaluate($t)->anyBreached ?? false,
                ];
            })
            ->all();
    }
}
