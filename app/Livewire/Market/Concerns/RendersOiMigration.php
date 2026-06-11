<?php

namespace App\Livewire\Market\Concerns;

use App\Domain\MarketData\DTOs\OiMigrationView;

/**
 * Shared OI-migration table logic for the live terminal and the replay page — sort
 * state, the ATM-band default, the display rows (heat tint + bull/bear tone), and
 * formatting. Lets both surfaces use the same panels partial.
 */
trait RendersOiMigration
{
    public string $sort = 'strike';
    public string $dir = 'asc';
    public string $search = '';

    /** @var array<int, string> */
    private array $sortable = ['strike', 'ceDelta', 'peDelta', 'curCe', 'curPe'];

    public function sortBy(string $col): void
    {
        if (! in_array($col, $this->sortable, true)) {
            return;
        }
        if ($this->sort === $col) {
            $this->dir = $this->dir === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sort = $col;
            $this->dir = $col === 'strike' ? 'asc' : 'desc';
        }
    }

    /** @return array<int, array<string, mixed>> */
    protected function tableRows(OiMigrationView $view): array
    {
        $strikes = $view->strikes;

        if (strlen($this->search) > 0) {
            $strikes = $strikes->filter(fn ($s) => str_contains((string) (int) $s->strike, $this->search));
        } elseif ($this->sort === 'strike') {
            // Default view: focus the ATM ±20 band (deep-OTM strikes are mostly zero).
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

    protected function tone(string $classification): string
    {
        return str_contains($classification, 'Bullish') ? 'bull'
            : (str_contains($classification, 'Bearish') ? 'bear' : 'neutral');
    }

    private function tone2(int $delta, bool $isCe): string
    {
        if ($delta === 0) {
            return 'flat';
        }

        return (($isCe && $delta < 0) || (! $isCe && $delta > 0)) ? 'bull' : 'bear';
    }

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
