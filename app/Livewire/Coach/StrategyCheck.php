<?php

namespace App\Livewire\Coach;

use App\Domain\MarketData\Structure\Strategy\Live\LiveStrategyEvaluator;
use App\Domain\MarketData\Structure\Strategy\StructureStrategy;
use App\Domain\Validation\Models\StrategyDefinition;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Is my strategy valid right now?" — the Strategy Evaluation surface. Picks one of the trader's own
 * saved strategies and evaluates its entry conditions against the latest facts, showing which hold.
 * Evidence for the trader's rules; never a market call (see LiveStrategyEvaluator). User-scoped.
 */
#[Layout('components.app-layout')]
class StrategyCheck extends Component
{
    public ?int $strategyId = null;

    public function mount(): void
    {
        $this->strategyId = $this->strategies()->first()?->id;
    }

    /** @return Collection<int,StrategyDefinition> the user's (or global) fact-based strategies */
    public function strategies()
    {
        return StrategyDefinition::query()
            ->where(fn ($q) => $q->where('created_by', auth()->id())->orWhereNull('created_by'))
            ->orderByDesc('id')
            ->get()
            ->filter(fn (StrategyDefinition $d) => ! empty($d->metadata_json['structure'] ?? null))
            ->values();
    }

    public function render(LiveStrategyEvaluator $evaluator)
    {
        $strategy = $this->strategyId
            ? $this->strategies()->firstWhere('id', $this->strategyId)
            : null;

        $evaluation = null;
        $symbol = '';
        $timeframe = '';

        if ($strategy && ! empty($strategy->metadata_json['structure'])) {
            $symbol = strtoupper((string) ($strategy->instrument_scope[0] ?? ''));
            $timeframe = (string) $strategy->timeframe;
            $evaluation = $evaluator->evaluate(
                StructureStrategy::fromArray($strategy->metadata_json['structure']),
                $symbol,
                $timeframe,
            );
        }

        $freshness = $evaluation
            ? $evaluation->freshness($this->timeframeMinutes($timeframe))
            : ['state' => 'none', 'ago' => ''];

        return view('livewire.coach.strategy-check', [
            'strategies' => $this->strategies(),
            'strategy' => $strategy,
            'evaluation' => $evaluation,
            'symbol' => $symbol,
            'timeframe' => $timeframe,
            'freshness' => $freshness,
        ]);
    }

    /** Parse a timeframe label (m5, 5m, 15m, 1h, 1d) to minutes, for the freshness threshold. */
    private function timeframeMinutes(string $timeframe): int
    {
        $tf = strtolower($timeframe);
        preg_match('/\d+/', $tf, $m);
        $n = (int) ($m[0] ?? 0);
        $mult = str_contains($tf, 'h') ? 60 : (str_contains($tf, 'd') ? 1440 : 1);

        return max(1, $n * $mult);
    }
}
