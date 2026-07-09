<?php

namespace App\Livewire\Structure;

use App\Domain\MarketData\Structure\Models\FactReview;
use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Models\StructureFactEdge;
use App\Domain\MarketData\Structure\Query\StateResolver;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The Validation Lab (docs/smc-engine-clasic/27, 37) — the engineering workbench for proving a
 * detection engine on real data before anything consumes it. Fact Inspector (Priority 1), human
 * review → canonical dataset (Priority 2), and detector accuracy stats (Priority 3). Built generically
 * on the fact envelope so the same lab will later validate Option Structure, Behavior, Opportunity,
 * Market State and Risk — Price Structure is the first engine through it.
 */
class ValidationLab extends Component
{
    use WithPagination;

    #[Url]
    public string $symbol = 'NIFTY';

    #[Url]
    public string $timeframe = 'm5';

    #[Url]
    public string $typeFilter = '';

    #[Url]
    public string $verdictFilter = '';

    public ?string $selectedFactId = null;

    public string $comment = '';

    public array $symbols = ['NIFTY', 'BANKNIFTY', 'SENSEX', 'CRUDEOIL', 'GOLD', 'NATURALGAS', 'SILVER'];

    public array $timeframes = ['m1', 'm3', 'm5', 'm15', 'm30', 'h1', 'd1'];

    public function mount(): void
    {
        Gate::authorize('manage-learning-assets'); // super-admin gate (reused)
    }

    public function updated($prop): void
    {
        if (in_array($prop, ['symbol', 'timeframe', 'typeFilter', 'verdictFilter'], true)) {
            $this->resetPage();
            $this->selectedFactId = null;
            if (in_array($prop, ['symbol', 'timeframe'], true)) {
                $this->dispatch('structure-reload', symbol: $this->symbol, timeframe: $this->timeframe);
            }
        }
    }

    public function selectFact(string $factId): void
    {
        $this->selectedFactId = $factId;
        $this->comment = optional($this->reviewFor($factId))->comment ?? '';
        $fact = StructureFact::query()->where('fact_id', $factId)->first();
        if ($fact !== null) {
            $this->dispatch('fact-focus', time: $fact->formed_at_ts?->getTimestamp(), top: $fact->price_ref['values']['top'] ?? ($fact->price_ref['values']['price'] ?? null), bottom: $fact->price_ref['values']['bottom'] ?? null);
        }
    }

    public function review(string $verdict): void
    {
        Gate::authorize('manage-learning-assets');
        if ($this->selectedFactId === null || ! in_array($verdict, FactReview::VERDICTS, true)) {
            return;
        }
        $fact = StructureFact::query()->where('fact_id', $this->selectedFactId)->firstOrFail();

        FactReview::query()->updateOrCreate(
            ['fact_id' => $fact->fact_id],
            [
                'engine' => 'price_structure',
                'fact_type' => $fact->fact_type->value,
                'detector' => $fact->detector,
                'detector_version' => $fact->detector_version,
                'params_version' => $fact->params_version,
                'symbol' => $fact->symbol,
                'timeframe' => $fact->timeframe,
                'verdict' => $verdict,
                'comment' => trim($this->comment) ?: null,
                'reviewer_id' => auth()->id(),
                'reviewed_at' => now(),
            ],
        );
        $this->dispatch('reviewed');
    }

    private function reviewFor(string $factId): ?FactReview
    {
        return FactReview::query()->where('fact_id', $factId)->first();
    }

    public function render()
    {
        $base = StructureFact::query()->where('symbol', $this->symbol)->where('timeframe', $this->timeframe);

        $facts = (clone $base)
            ->when($this->typeFilter !== '', fn ($q) => $q->where('fact_type', $this->typeFilter))
            ->when($this->verdictFilter === 'pending', fn ($q) => $q->whereNotIn('fact_id', FactReview::query()->select('fact_id')))
            ->when(in_array($this->verdictFilter, FactReview::VERDICTS, true), fn ($q) => $q->whereIn('fact_id', FactReview::query()->where('verdict', $this->verdictFilter)->select('fact_id')))
            ->orderBy('confirmed_at_index')->orderBy('id')
            ->paginate(20);

        // Review verdicts for the visible page.
        $reviews = FactReview::query()->whereIn('fact_id', $facts->pluck('fact_id'))->get()->keyBy('fact_id');

        return view('livewire.structure.validation-lab', [
            'facts' => $facts,
            'reviews' => $reviews,
            'types' => (clone $base)->select('fact_type')->distinct()->pluck('fact_type'),
            'inspector' => $this->selectedFactId ? $this->inspect($this->selectedFactId) : null,
            'stats' => $this->stats(),
            'dataUrl' => "/admin/structure/data/{$this->symbol}/{$this->timeframe}",
        ]);
    }

    /** Fact Inspector payload — the fact, its graph neighbours, its lifecycle + current state, review. */
    private function inspect(string $factId): ?array
    {
        $fact = StructureFact::query()->where('fact_id', $factId)->first();
        if ($fact === null) {
            return null;
        }

        $downIds = StructureFactEdge::query()->where('from_fact_id', $factId)->pluck('to_fact_id');
        $upIds = StructureFactEdge::query()->where('to_fact_id', $factId)->pluck('from_fact_id');

        return [
            'fact' => $fact,
            'derivedFrom' => StructureFact::query()->whereIn('fact_id', $downIds)->get(),
            'derivedFacts' => StructureFact::query()->whereIn('fact_id', $upIds)->get(),
            'lifecycle' => StructureFact::query()->where('lifecycle_of', $factId)->orderBy('confirmed_at_index')->get(),
            'state' => app(StateResolver::class)->state($fact, PHP_INT_MAX),
            'review' => $this->reviewFor($factId),
        ];
    }

    /** Priority 3 — per detector/type: generated · reviewed · correct · incorrect · accuracy · pending. */
    private function stats(): array
    {
        $generated = StructureFact::query()->where('symbol', $this->symbol)->where('timeframe', $this->timeframe)
            ->selectRaw('fact_type, detector_version, COUNT(*) n')->groupBy('fact_type', 'detector_version')->get();

        $reviews = FactReview::query()->where('symbol', $this->symbol)->where('timeframe', $this->timeframe)
            ->selectRaw('fact_type, detector_version, verdict, COUNT(*) n')->groupBy('fact_type', 'detector_version', 'verdict')->get()
            ->groupBy(fn ($r) => $r->fact_type.'|'.$r->detector_version);

        return $generated->map(function ($g) use ($reviews) {
            $type = $g->fact_type->value;
            $key = $type.'|'.$g->detector_version;
            $r = $reviews->get($key, collect());
            $correct = (int) $r->firstWhere('verdict', 'correct')?->n;
            $incorrect = (int) $r->firstWhere('verdict', 'incorrect')?->n;
            $borderline = (int) $r->firstWhere('verdict', 'borderline')?->n;
            $reviewed = $correct + $incorrect + $borderline;

            return [
                'type' => $type, 'version' => $g->detector_version,
                'generated' => (int) $g->n, 'reviewed' => $reviewed,
                'correct' => $correct, 'incorrect' => $incorrect, 'borderline' => $borderline,
                'pending' => (int) $g->n - $reviewed,
                'accuracy' => $reviewed > 0 ? round($correct / $reviewed * 100) : null,
            ];
        })->sortBy('type')->values()->all();
    }
}
