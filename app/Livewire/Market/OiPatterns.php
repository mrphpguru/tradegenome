<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Patterns\PatternLibrary;
use App\Domain\MarketData\Services\PatternStats;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * MD-3 Phase 4C — OI Pattern Library. Per-pattern historical statistics (occurrences,
 * win rates, average returns/excursions) with a detail view linking back into Replay.
 */
#[Layout('layouts.terminal')]
class OiPatterns extends Component
{
    #[Url]
    public string $instrument = '';

    #[Url]
    public ?string $selected = null;

    public string $sort = 'occurrences';

    public string $dir = 'desc';

    private const SORTABLE = ['name', 'occurrences', 'winClose', 'win30', 'avgClose', 'lastSeen'];

    public function setInstrument(string $i): void
    {
        $this->instrument = $i;
    }

    public function select(string $name): void
    {
        $this->selected = $this->selected === $name ? null : $name;
    }

    public function sortBy(string $col): void
    {
        if (! in_array($col, self::SORTABLE, true)) {
            return;
        }
        if ($this->sort === $col) {
            $this->dir = $this->dir === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sort = $col;
            $this->dir = $col === 'name' ? 'asc' : 'desc';
        }
    }

    public function render(PatternStats $stats, PatternLibrary $library)
    {
        $instruments = collect(config('marketdata.capture.underlyings', []))->pluck('name');
        $filter = $this->instrument ?: null;

        $summary = $stats->summary($filter);
        $summary = $this->dir === 'asc'
            ? $summary->sortBy($this->sort, SORT_REGULAR)->values()
            : $summary->sortByDesc($this->sort, SORT_REGULAR)->values();

        $detail = null;
        if ($this->selected && ($def = $library->find($this->selected))) {
            $detail = [
                'def' => $def,
                'stat' => $summary->firstWhere('name', $this->selected),
                'occurrences' => $stats->occurrences($this->selected, $filter),
            ];
        }

        return view('livewire.market.oi-patterns', [
            'instruments' => $instruments,
            'summary' => $summary,
            'detail' => $detail,
        ]);
    }
}
