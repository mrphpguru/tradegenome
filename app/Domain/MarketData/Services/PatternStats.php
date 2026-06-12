<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Models\OptionChainPatternOccurrence;
use Illuminate\Support\Collection;

/**
 * Aggregates recorded pattern occurrences into per-pattern statistics (MD-3 Phase 4C):
 * occurrences, direction-aware win rates (+30 min / close), average returns, and the
 * favorable/adverse excursions — the "what usually happens" evidence.
 */
final class PatternStats
{
    /** @return Collection<int, array<string, mixed>> per-pattern summary */
    public function summary(?string $instrument = null): Collection
    {
        return OptionChainPatternOccurrence::query()
            ->when($instrument, fn ($q) => $q->where('instrument', $instrument))
            ->get()
            ->groupBy('pattern_name')
            ->map(function (Collection $occ, string $name) {
                $dir = $occ->first()->direction;

                return [
                    'name' => $name,
                    'direction' => $dir,
                    'occurrences' => $occ->count(),
                    'win30' => $this->winRate($occ, 'ret_30m', $dir),
                    'winClose' => $this->winRate($occ, 'ret_close', $dir),
                    'avg30' => $this->avg($occ, 'ret_30m'),
                    'avgClose' => $this->avg($occ, 'ret_close'),
                    'avgMfe' => $this->avg($occ, 'mfe'),
                    'avgMae' => $this->avg($occ, 'mae'),
                    'lastSeen' => $occ->max('captured_at'),
                ];
            })
            ->values();
    }

    /** @return Collection<int, OptionChainPatternOccurrence> */
    public function occurrences(string $name, ?string $instrument = null, int $limit = 25): Collection
    {
        return OptionChainPatternOccurrence::with('capture')
            ->where('pattern_name', $name)
            ->when($instrument, fn ($q) => $q->where('instrument', $instrument))
            ->orderByDesc('captured_at')->limit($limit)->get();
    }

    /** Direction-aware win rate: bull wins on a positive move, bear on a negative one. */
    private function winRate(Collection $occ, string $field, string $dir): ?int
    {
        $scored = $occ->filter(fn ($o) => $o->{$field} !== null);
        if ($scored->isEmpty()) {
            return null;
        }
        $wins = $scored->filter(function ($o) use ($field, $dir) {
            $v = (float) $o->{$field};

            return $dir === 'bull' ? $v > 0 : ($dir === 'bear' ? $v < 0 : abs($v) <= 0.1);
        })->count();

        return (int) round($wins / $scored->count() * 100);
    }

    private function avg(Collection $occ, string $field): ?float
    {
        $vals = $occ->filter(fn ($o) => $o->{$field} !== null)->map(fn ($o) => (float) $o->{$field});

        return $vals->isEmpty() ? null : round($vals->avg(), 2);
    }
}
