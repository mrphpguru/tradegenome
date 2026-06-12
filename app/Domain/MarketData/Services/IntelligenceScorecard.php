<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Models\OptionChainPatternOccurrence;
use App\Domain\MarketData\Patterns\PatternLibrary;
use Illuminate\Support\Collection;

/**
 * MD-3 Phase 4D — the Research Scorecard. Aggregates the accuracy of TradeGenome's own
 * intelligence systems (commentary, patterns, alerts, market structure) into a single
 * transparent Intelligence Score, plus confidence calibration and a monthly trend.
 * Derive-on-read from the validated commentary + pattern-occurrence datasets.
 */
final class IntelligenceScorecard
{
    /** Transparent Intelligence Score weights (sum 100). */
    public const WEIGHTS = ['commentary' => 30, 'pattern' => 30, 'alert' => 20, 'structure' => 20];

    private const MIN_SAMPLE = 5;

    public function __construct(
        private readonly CommentaryValidation $validation,
        private readonly PatternStats $patternStats,
        private readonly PatternLibrary $library,
    ) {}

    public function build(?string $instrument = null): array
    {
        $outcomes = $this->commentaryOutcomes($instrument);
        $commentary = $this->validation->accuracy($outcomes);

        $byCategory = collect($this->library->all())->groupBy('category')
            ->map(fn ($defs) => $defs->pluck('name')->all());

        $structure = $this->categoryAccuracy($byCategory->get('structure', []), $instrument);
        $pattern = $this->categoryAccuracy($byCategory->get('flow', []), $instrument);
        $alert = $this->categoryAccuracy($byCategory->get('alert', []), $instrument);

        $components = [
            'commentary' => $commentary['accuracy'],
            'pattern' => $pattern,
            'alert' => $alert,
            'structure' => $structure,
        ];

        $summary = $this->patternStats->summary($instrument)
            ->map(fn ($p) => $p + ['expectancy' => $this->expectancy($p)]);

        return [
            'components' => $components,
            'overall' => $this->overall($components),
            'weights' => self::WEIGHTS,
            'commentary' => $commentary,
            'confidenceBuckets' => $this->confidenceBuckets($outcomes),
            'patternRows' => $summary->filter(fn ($p) => in_array($p['name'], $byCategory->get('flow', []), true) && $p['occurrences'] >= self::MIN_SAMPLE)
                ->sortByDesc('winClose')->values(),
            'alertRows' => $summary->filter(fn ($p) => in_array($p['name'], $byCategory->get('alert', []), true))->sortByDesc('occurrences')->values(),
            'structureRows' => $summary->filter(fn ($p) => in_array($p['name'], $byCategory->get('structure', []), true))->sortByDesc('occurrences')->values(),
            'trend' => $this->trend($outcomes),
            'minSample' => self::MIN_SAMPLE,
        ];
    }

    /** @return Collection<int, \App\Domain\MarketData\DTOs\ValidationOutcome> */
    private function commentaryOutcomes(?string $instrument): Collection
    {
        $instruments = $instrument
            ? collect([$instrument])
            : collect(config('marketdata.capture.underlyings', []))->pluck('name');

        return $instruments->flatMap(fn ($i) => $this->validation->series($i))->values();
    }

    /** Directional accuracy (Correct ÷ scored) across a category's pattern occurrences. */
    private function categoryAccuracy(array $names, ?string $instrument): ?int
    {
        if ($names === []) {
            return null;
        }
        $rows = OptionChainPatternOccurrence::query()
            ->whereIn('pattern_name', $names)
            ->when($instrument, fn ($q) => $q->where('instrument', $instrument))
            ->whereIn('result', ['Correct', 'Incorrect'])->get(['result']);

        return $rows->isEmpty() ? null : (int) round($rows->where('result', 'Correct')->count() / $rows->count() * 100);
    }

    private function overall(array $components): ?int
    {
        $num = 0;
        $den = 0;
        foreach ($components as $key => $acc) {
            if ($acc !== null) {
                $num += $acc * self::WEIGHTS[$key];
                $den += self::WEIGHTS[$key];
            }
        }

        return $den > 0 ? (int) round($num / $den) : null;
    }

    /** @param Collection<int, \App\Domain\MarketData\DTOs\ValidationOutcome> $outcomes */
    private function confidenceBuckets(Collection $outcomes): array
    {
        $buckets = [];
        foreach ([[50, 60], [60, 70], [70, 80], [80, 90], [90, 101]] as [$lo, $hi]) {
            $inBucket = $outcomes->filter(fn ($o) => $o->confidence >= $lo && $o->confidence < $hi);
            $scored = $inBucket->filter(fn ($o) => $o->scored());
            $buckets[] = [
                'label' => $lo.'–'.($hi === 101 ? '100' : $hi),
                'count' => $inBucket->count(),
                'scored' => $scored->count(),
                'accuracy' => $scored->count() ? (int) round($scored->where('result', 'Correct')->count() / $scored->count() * 100) : null,
            ];
        }

        return $buckets;
    }

    private function expectancy(array $p): ?float
    {
        if ($p['avgClose'] === null) {
            return null;
        }

        return $p['direction'] === 'bear' ? round(-$p['avgClose'], 2) : round($p['avgClose'], 2);
    }

    /** @param Collection<int, \App\Domain\MarketData\DTOs\ValidationOutcome> $outcomes */
    private function trend(Collection $outcomes): array
    {
        return $outcomes->groupBy(fn ($o) => substr($o->date, 0, 7))
            ->map(function (Collection $month, string $ym) {
                $scored = $month->filter(fn ($o) => $o->scored());

                return [
                    'month' => $ym,
                    'signals' => $month->count(),
                    'accuracy' => $scored->count() ? (int) round($scored->where('result', 'Correct')->count() / $scored->count() * 100) : null,
                ];
            })->values()->sortBy('month')->values()->all();
    }
}
