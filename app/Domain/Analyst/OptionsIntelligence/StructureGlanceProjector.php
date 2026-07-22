<?php

namespace App\Domain\Analyst\OptionsIntelligence;

use App\Domain\Analyst\OptionsIntelligence\DTOs\AnalystUtterance;
use App\Domain\Analyst\OptionsIntelligence\DTOs\CurrentStructure;
use App\Domain\Analyst\OptionsIntelligence\DTOs\StructureSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Projects a session's minute-by-minute snapshots (+ the analyst's utterances) into the single
 * "where are we right now" read the redesigned page leads with. Pure derive-on-read: it reads the
 * last snapshot for the current picture and walks the history for age, migration, and counts. It
 * states structure as fact and never predicts, grades, or assigns a probability.
 */
final class StructureGlanceProjector
{
    /**
     * @param  Collection<int, StructureSnapshot>  $snapshots  chronological, one per captured minute
     * @param  list<AnalystUtterance>  $utterances
     */
    public function project(Collection $snapshots, array $utterances, string $underlying): ?CurrentStructure
    {
        $now = $snapshots->last();
        if (! $now instanceof StructureSnapshot) {
            return null;
        }

        $support = $now->putLeader();
        $resistance = $now->callLeader();
        $spot = $now->spot;

        $supportDistance = $spot !== null && $support !== null ? (int) round($spot - $support['strike']) : null;
        $resistanceDistance = $spot !== null && $resistance !== null ? (int) round($resistance['strike'] - $spot) : null;

        $rangeWidth = $support !== null && $resistance !== null
            ? (int) round($resistance['strike'] - $support['strike'])
            : null;

        $positionPct = null;
        if ($spot !== null && $support !== null && $resistance !== null && $resistance['strike'] > $support['strike']) {
            $raw = ($spot - $support['strike']) / ($resistance['strike'] - $support['strike']) * 100;
            $positionPct = max(0.0, min(100.0, $raw));
        }

        $putRuns = $this->leaderRuns($snapshots, 'put');
        $callRuns = $this->leaderRuns($snapshots, 'call');

        $floorFrom = $putRuns[0]['strike'] ?? null;
        $ceilingFrom = $callRuns[0]['strike'] ?? null;
        $floorTrend = $this->trend($floorFrom, $support['strike'] ?? null);
        $ceilingTrend = $this->trend($ceilingFrom, $resistance['strike'] ?? null);

        $broke = $this->latestBreak($utterances);

        return new CurrentStructure(
            asOf: $now->at,
            spot: $spot,
            atm: $now->atm,
            support: $support,
            resistance: $resistance,
            supportDistance: $supportDistance,
            resistanceDistance: $resistanceDistance,
            supportMultiple: $this->multiple($now->putWalls),
            resistanceMultiple: $this->multiple($now->callWalls),
            positionPct: $positionPct,
            rangeWidth: $rangeWidth,
            ceilingTrend: $ceilingTrend,
            floorTrend: $floorTrend,
            ceilingFrom: $ceilingTrend === 'unchanged' ? null : $ceilingFrom,
            floorFrom: $floorTrend === 'unchanged' ? null : $floorFrom,
            supportAgeMinutes: $this->leaderAge($snapshots, 'put'),
            resistanceAgeMinutes: $this->leaderAge($snapshots, 'call'),
            counters: $this->counters($utterances),
            putLeadership: array_slice($putRuns, -5),
            callLeadership: array_slice($callRuns, -5),
            broke: $broke,
            take: $this->take($underlying, $now, $support, $resistance, $positionPct, $ceilingTrend, $floorTrend, $ceilingFrom, $floorFrom, $broke),
            mapRows: $this->mapRows($now),
        );
    }

    /** support/resistance strength as the OI multiple over the next wall on the same side (a fact, not a rating). */
    private function multiple(array $walls): ?float
    {
        if (count($walls) < 2 || ($walls[1]['oi'] ?? 0) <= 0) {
            return null;
        }

        return round($walls[0]['oi'] / $walls[1]['oi'], 1);
    }

    private function trend(?float $from, ?float $to): string
    {
        if ($from === null || $to === null) {
            return 'unchanged';
        }
        if ($to < $from) {
            return 'lower';
        }
        if ($to > $from) {
            return 'higher';
        }

        return 'unchanged';
    }

    /**
     * Collapsed runs of the dominant strike on one side, so the migration reads as a short trail
     * ("82,500 → 82,000 → 81,500") rather than one row per minute.
     *
     * @param  Collection<int, StructureSnapshot>  $snapshots
     * @return list<array{strike: float, from: CarbonImmutable, to: CarbonImmutable}>
     */
    private function leaderRuns(Collection $snapshots, string $side): array
    {
        $runs = [];
        foreach ($snapshots as $snap) {
            $leader = $side === 'put' ? $snap->putLeader() : $snap->callLeader();
            if ($leader === null) {
                continue;
            }
            $strike = $leader['strike'];
            $last = $runs[count($runs) - 1] ?? null;
            if ($last !== null && $last['strike'] === $strike) {
                $runs[count($runs) - 1]['to'] = $snap->at;
            } else {
                $runs[] = ['strike' => $strike, 'from' => $snap->at, 'to' => $snap->at];
            }
        }

        return $runs;
    }

    /**
     * How long the current dominant wall has held — the trailing run of unchanged leadership, in
     * minutes. Factual "age", kept for the trader who weights an old wall over a fresh one.
     *
     * @param  Collection<int, StructureSnapshot>  $snapshots
     */
    private function leaderAge(Collection $snapshots, string $side): int
    {
        $now = $snapshots->last();
        $leader = $side === 'put' ? $now?->putLeader() : $now?->callLeader();
        if ($now === null || $leader === null) {
            return 0;
        }

        $start = $now->at;
        foreach ($snapshots->reverse() as $snap) {
            $s = $side === 'put' ? $snap->putLeader() : $snap->callLeader();
            if ($s === null || $s['strike'] !== $leader['strike']) {
                break;
            }
            $start = $snap->at;
        }

        return (int) $start->diffInMinutes($now->at);
    }

    /**
     * @param  list<AnalystUtterance>  $utterances
     * @return array{support: int, resistance: int, atm: int, breaks: int}
     */
    private function counters(array $utterances): array
    {
        $by = fn (string $event) => count(array_filter($utterances, fn (AnalystUtterance $u) => $u->event === $event));

        // The first wall_change on a side is the establishing line, not a change of an existing wall.
        return [
            'support' => max(0, $by('put_wall_change') - 1),
            'resistance' => max(0, $by('call_wall_change') - 1),
            'atm' => $by('atm_shift'),
            'breaks' => $by('spot_cross_put') + $by('spot_cross_call'),
        ];
    }

    /** @param  list<AnalystUtterance>  $utterances */
    private function latestBreak(array $utterances): ?string
    {
        $break = null;
        foreach ($utterances as $u) {
            if ($u->event === 'spot_cross_put') {
                $break = str_contains($u->sentence, 'above') ? 'support' : null;
            } elseif ($u->event === 'spot_cross_call') {
                $break = str_contains($u->sentence, 'above') ? 'resistance' : null;
            }
        }

        return $break;
    }

    /**
     * The to-scale ladder: current walls on each side plus spot and ATM, positioned on a shared
     * strike axis so vertical distance means the same thing everywhere. Bar length encodes OI.
     *
     * @return list<array{kind: string, strike: float, oi: int|null, topPct: float, lenPct: float, isLeader: bool, label: string}>
     */
    private function mapRows(StructureSnapshot $now): array
    {
        $puts = array_slice($now->putWalls, 0, 4);
        $calls = array_slice($now->callWalls, 0, 4);

        $strikes = array_merge(
            array_column($puts, 'strike'),
            array_column($calls, 'strike'),
            array_filter([$now->spot, $now->atm], fn ($v) => $v !== null),
        );
        if ($strikes === []) {
            return [];
        }

        $min = min($strikes);
        $max = max($strikes);
        $span = max($max - $min, $now->strikeStep ?? 1);
        $pad = $span * 0.12;
        $axisMin = $min - $pad;
        $axisMax = $max + $pad;
        $axisSpan = $axisMax - $axisMin;

        $maxOi = max(1, ...array_map(fn ($w) => $w['oi'], array_merge($puts, $calls) ?: [['oi' => 1]]));
        $topPct = fn (float $strike) => round(($axisMax - $strike) / $axisSpan * 100, 2);
        $lenPct = fn (int $oi) => round(max(6, $oi / $maxOi * 100), 2);

        $rows = [];
        $putLeaderStrike = $now->putLeader()['strike'] ?? null;
        $callLeaderStrike = $now->callLeader()['strike'] ?? null;

        foreach ($puts as $w) {
            $rows[] = ['kind' => 'put', 'strike' => $w['strike'], 'oi' => $w['oi'], 'topPct' => $topPct($w['strike']), 'lenPct' => $lenPct($w['oi']), 'isLeader' => $w['strike'] === $putLeaderStrike, 'label' => $this->strike($w['strike'])];
        }
        foreach ($calls as $w) {
            $rows[] = ['kind' => 'call', 'strike' => $w['strike'], 'oi' => $w['oi'], 'topPct' => $topPct($w['strike']), 'lenPct' => $lenPct($w['oi']), 'isLeader' => $w['strike'] === $callLeaderStrike, 'label' => $this->strike($w['strike'])];
        }
        if ($now->atm !== null) {
            $rows[] = ['kind' => 'atm', 'strike' => $now->atm, 'oi' => null, 'topPct' => $topPct($now->atm), 'lenPct' => 0, 'isLeader' => false, 'label' => $this->strike($now->atm)];
        }
        if ($now->spot !== null) {
            $rows[] = ['kind' => 'spot', 'strike' => $now->spot, 'oi' => null, 'topPct' => $topPct($now->spot), 'lenPct' => 0, 'isLeader' => false, 'label' => $this->strike($now->spot)];
        }

        return $rows;
    }

    private function take(
        string $underlying,
        StructureSnapshot $now,
        ?array $support,
        ?array $resistance,
        ?float $positionPct,
        string $ceilingTrend,
        string $floorTrend,
        ?float $ceilingFrom,
        ?float $floorFrom,
        ?string $broke,
    ): string {
        $parts = [];

        if ($support !== null && $resistance !== null) {
            $parts[] = sprintf('%s is boxed between %s (put wall) and %s (call wall).',
                $underlying, $this->strike($support['strike']), $this->strike($resistance['strike']));

            if ($now->spot !== null && $positionPct !== null) {
                $parts[] = sprintf('Spot %s sits %s.', $this->strike($now->spot), $this->positionWord($positionPct));
            }
        } elseif ($resistance !== null) {
            $parts[] = sprintf('%s shows its heaviest call OI at %s; no comparable put wall is set.', $underlying, $this->strike($resistance['strike']));
        } elseif ($support !== null) {
            $parts[] = sprintf('%s shows its heaviest put OI at %s; no comparable call wall is set.', $underlying, $this->strike($support['strike']));
        }

        $parts[] = $this->trendSentence($support, $resistance, $ceilingTrend, $floorTrend, $ceilingFrom, $floorFrom, $now->at);

        if ($broke === 'resistance' && $resistance !== null) {
            $parts[] = sprintf('Spot has cleared above the %s wall.', $this->strike($resistance['strike']));
        } elseif ($broke === 'support' && $support !== null) {
            $parts[] = sprintf('Spot has cleared below the %s wall.', $this->strike($support['strike']));
        } else {
            $parts[] = 'No boundary has broken this session.';
        }

        return implode(' ', array_filter($parts));
    }

    private function trendSentence(?array $support, ?array $resistance, string $ceilingTrend, string $floorTrend, ?float $ceilingFrom, ?float $floorFrom, CarbonImmutable $at): string
    {
        $ceilingMoved = $ceilingTrend !== 'unchanged' && $resistance !== null && $ceilingFrom !== null;
        $floorMoved = $floorTrend !== 'unchanged' && $support !== null && $floorFrom !== null;

        if ($ceilingMoved && $floorMoved) {
            if ($ceilingTrend === 'lower' && $floorTrend === 'higher') {
                return 'Both boundaries have migrated toward spot since the open.';
            }
            if ($ceilingTrend === 'higher' && $floorTrend === 'lower') {
                return 'Both boundaries have migrated away from spot since the open.';
            }
        }
        if ($ceilingMoved) {
            return sprintf('The upper boundary has migrated %s, from %s to %s; %s.',
                $ceilingTrend, $this->strike($ceilingFrom), $this->strike($resistance['strike']),
                $floorMoved ? sprintf('the floor moved %s to %s', $floorTrend, $this->strike($support['strike'])) : ($support !== null ? sprintf('support at %s has held', $this->strike($support['strike'])) : 'no put wall is set'));
        }
        if ($floorMoved) {
            return sprintf('The floor has migrated %s, from %s to %s; %s.',
                $floorTrend, $this->strike($floorFrom), $this->strike($support['strike']),
                $resistance !== null ? sprintf('resistance at %s has held', $this->strike($resistance['strike'])) : 'no call wall is set');
        }

        return sprintf('Both boundaries have held since %s IST.', $at->timezone('Asia/Kolkata')->format('H:i'));
    }

    private function positionWord(float $pct): string
    {
        return match (true) {
            $pct < 20 => 'just above support',
            $pct < 40 => 'in the lower half of the range',
            $pct <= 60 => 'mid-range',
            $pct <= 80 => 'in the upper half of the range',
            default => 'just below resistance',
        };
    }

    private function strike(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ','), '0'), '.');
    }
}
