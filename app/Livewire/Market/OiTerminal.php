<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Contracts\CommentaryEngine;
use App\Domain\MarketData\Services\OptionChainMigration;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * MD-3 Phase 3 — the institutional OI-migration terminal. Dark, dense, polling read
 * surface assembled from the migration engine + commentary engine. Desktop-first.
 */
#[Layout('layouts.terminal')]
class OiTerminal extends Component
{
    public string $instrument = 'NIFTY';
    public string $sort = 'strike';
    public string $dir = 'asc';
    public string $search = '';

    private const SORTABLE = ['strike', 'ceDelta', 'peDelta', 'curCe', 'curPe'];

    public function setInstrument(string $i): void
    {
        $this->instrument = $i;
        $this->search = '';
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
            $this->dir = $col === 'strike' ? 'asc' : 'desc';
        }
    }

    public function render(OptionChainMigration $migration, CommentaryEngine $engine)
    {
        $instruments = collect(config('marketdata.capture.underlyings', []))->pluck('name');
        if ($instruments->isNotEmpty() && ! $instruments->contains($this->instrument)) {
            $this->instrument = (string) $instruments->first();
        }

        $view = $migration->today($this->instrument);
        $commentary = $view ? $engine->generate($view) : null;

        return view('livewire.market.oi-terminal', [
            'instruments' => $instruments,
            'view' => $view,
            'commentary' => $commentary,
            'tableRows' => $view ? $this->tableRows($view) : [],
            'tone' => $view ? $this->tone($view->structure->classification) : 'neutral',
        ]);
    }

    private function tableRows($view): array
    {
        $strikes = $view->strikes;

        if (strlen($this->search) > 0) {
            $strikes = $strikes->filter(fn ($s) => str_contains((string) (int) $s->strike, $this->search));
        } elseif ($this->sort === 'strike') {
            // Default view: focus the ATM ±20 band (deep-OTM strikes are mostly zero).
            // Sorting by a Δ column instead spans the full chain (top movers).
            $sorted = $view->strikes->sortBy('strike')->values();
            $atmIdx = $sorted->search(fn ($s) => $s->isCurAtm);
            if ($atmIdx !== false) {
                $strikes = $sorted->slice(max(0, $atmIdx - 20), 41);
            }
        }

        $strikes = $this->dir === 'asc' ? $strikes->sortBy($this->sort) : $strikes->sortByDesc($this->sort);

        $max = max(1, (int) $view->strikes->flatMap(fn ($s) => [abs($s->ceDelta), abs($s->peDelta)])->max());
        $callWall = $view->structure->callWall->curStrike;
        $putWall = $view->structure->putWall->curStrike;

        return $strikes->values()->map(fn ($s) => [
            'strike' => $s->strike,
            'openCe' => $this->n($s->openCe), 'curCe' => $this->n($s->curCe),
            'ceDelta' => $this->signed($s->ceDelta), 'ceSignal' => $s->ceSignal,
            'ceHeat' => $this->heat($s->ceDelta, true, $max), 'ceTone' => $this->tone2($s->ceDelta, true),
            'openPe' => $this->n($s->openPe), 'curPe' => $this->n($s->curPe),
            'peDelta' => $this->signed($s->peDelta), 'peSignal' => $s->peSignal,
            'peHeat' => $this->heat($s->peDelta, false, $max), 'peTone' => $this->tone2($s->peDelta, false),
            'isAtm' => $s->isCurAtm,
            'isCallWall' => $s->strike === $callWall,
            'isPutWall' => $s->strike === $putWall,
        ])->all();
    }

    /** Bull/bear tone of a side's ΔOI (for colouring the delta number). */
    private function tone2(int $delta, bool $isCe): string
    {
        if ($delta === 0) {
            return 'flat';
        }

        return (($isCe && $delta < 0) || (! $isCe && $delta > 0)) ? 'bull' : 'bear';
    }

    /** Subtle heat tint as an inline style (avoids Tailwind dynamic-class purging). */
    private function heat(int $delta, bool $isCe, float $max): string
    {
        if ($delta === 0) {
            return '';
        }
        $bull = ($isCe && $delta < 0) || (! $isCe && $delta > 0);
        $rgb = $bull ? '16,185,129' : '244,63,94';
        $alpha = round(min(0.26, abs($delta) / $max * 0.26), 3);

        return "background-color:rgba({$rgb},{$alpha})";
    }

    private function tone(string $classification): string
    {
        return str_contains($classification, 'Bullish') ? 'bull'
            : (str_contains($classification, 'Bearish') ? 'bear' : 'neutral');
    }

    private function n(int $v): string
    {
        $a = abs($v);

        return match (true) {
            $a >= 1_000_000 => number_format($v / 1_000_000, 2).'M',
            $a >= 1_000     => number_format($v / 1_000, 1).'K',
            default         => (string) $v,
        };
    }

    private function signed(int $v): string
    {
        return ($v > 0 ? '+' : ($v < 0 ? '−' : '')).$this->n(abs($v));
    }
}
