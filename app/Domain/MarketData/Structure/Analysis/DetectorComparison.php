<?php

namespace App\Domain\MarketData\Structure\Analysis;

use App\Domain\MarketData\Structure\Models\FactReview;
use App\Domain\MarketData\Structure\Models\StructureFact;
use Illuminate\Support\Collection;

/**
 * Detector version comparison (docs/smc-engine-clasic/27 Validation-Lab Priority 4, 14 Versioning).
 * Two params versions of a detector coexist in the store (their facts have different content-hash ids),
 * so evolving a detector is: bump params_version → rebuild → compare here. Reports what changed
 * (added / removed / changed / kept) and — cross-referenced with the human-reviewed dataset — whether
 * the change was an improvement (dropped facts that were marked incorrect, kept the correct ones).
 *
 * Identity across versions is (fact_type, formed_at_index, direction) — the structure's place, not
 * its version-stamped hash — so "the same detection under two versions" lines up.
 */
final class DetectorComparison
{
    /**
     * @return array{
     *   a: array{version:string,count:int}, b: array{version:string,count:int},
     *   added:int, removed:int, changed:int, kept:int,
     *   samples: array{added:array,removed:array,changed:array},
     *   accuracy: array{a:?float,b:?float,delta:?float,reviewed:int,good_drops:int,bad_drops:int,bad_keeps:int}
     * }
     */
    public function compare(string $symbol, string $timeframe, string $factType, string $versionA, string $versionB): array
    {
        $a = $this->facts($symbol, $timeframe, $factType, $versionA);
        $b = $this->facts($symbol, $timeframe, $factType, $versionB);

        $aKeys = $a->keys();
        $bKeys = $b->keys();

        $addedKeys = $bKeys->diff($aKeys)->values();
        $removedKeys = $aKeys->diff($bKeys)->values();
        $bothKeys = $aKeys->intersect($bKeys)->values();

        $changed = $bothKeys->filter(fn ($k) => $a[$k]['price_ref'] != $b[$k]['price_ref'])->values();
        $kept = $bothKeys->count() - $changed->count();

        return [
            'a' => ['version' => $versionA, 'count' => $a->count()],
            'b' => ['version' => $versionB, 'count' => $b->count()],
            'added' => $addedKeys->count(),
            'removed' => $removedKeys->count(),
            'changed' => $changed->count(),
            'kept' => $kept,
            'samples' => [
                'added' => $addedKeys->take(8)->map(fn ($k) => $b[$k])->values()->all(),
                'removed' => $removedKeys->take(8)->map(fn ($k) => $a[$k])->values()->all(),
                'changed' => $changed->take(8)->map(fn ($k) => ['a' => $a[$k], 'b' => $b[$k]])->values()->all(),
            ],
            'accuracy' => $this->accuracy($symbol, $timeframe, $factType, $a, $b),
        ];
    }

    /** @return Collection<string,array{key:string,price_ref:mixed,formed:int,dir:?string}> keyed by identity */
    private function facts(string $symbol, string $timeframe, string $factType, string $version): Collection
    {
        return StructureFact::query()
            ->where('symbol', strtoupper($symbol))->where('timeframe', $timeframe)
            ->where('fact_type', $factType)->where('params_version', $version)
            ->get(['formed_at_index', 'direction', 'price_ref'])
            ->keyBy(fn (StructureFact $f) => $this->key($factType, $f->formed_at_index, $f->direction?->value))
            ->map(fn (StructureFact $f) => ['formed' => $f->formed_at_index, 'dir' => $f->direction?->value, 'price_ref' => $f->price_ref]);
    }

    private function key(string $type, int $formed, ?string $dir): string
    {
        return $type.'|'.$formed.'|'.($dir ?? 'none');
    }

    /**
     * Score each version against the reviewed dataset. A version is "better" when it keeps facts a
     * human marked correct and drops the ones marked incorrect. Reviews map to the identity key, so a
     * verdict transfers across versions. Borderline reviews are excluded from the score.
     *
     * @param  Collection<string,mixed>  $a
     * @param  Collection<string,mixed>  $b
     */
    private function accuracy(string $symbol, string $timeframe, string $factType, Collection $a, Collection $b): array
    {
        // reviewed identity key => verdict (join reviews to their fact for formed_at_index/direction).
        $reviews = FactReview::query()
            ->where('symbol', strtoupper($symbol))->where('timeframe', $timeframe)->where('fact_type', $factType)
            ->whereIn('verdict', ['correct', 'incorrect'])
            ->pluck('verdict', 'fact_id');

        $facts = StructureFact::query()->whereIn('fact_id', $reviews->keys())->get(['fact_id', 'fact_type', 'formed_at_index', 'direction']);
        $reviewed = [];
        foreach ($facts as $f) {
            $reviewed[$this->key($factType, $f->formed_at_index, $f->direction?->value)] = $reviews[$f->fact_id];
        }

        if ($reviewed === []) {
            return ['a' => null, 'b' => null, 'delta' => null, 'reviewed' => 0, 'good_drops' => 0, 'bad_drops' => 0, 'bad_keeps' => 0];
        }

        $score = function (Collection $set) use ($reviewed) {
            $points = 0;
            foreach ($reviewed as $k => $verdict) {
                $has = $set->has($k);
                if (($verdict === 'correct' && $has) || ($verdict === 'incorrect' && ! $has)) {
                    $points++;
                }
            }

            return round($points / count($reviewed) * 100, 1);
        };

        // Improvement breakdown of B relative to the verdicts.
        $goodDrops = $badDrops = $badKeeps = 0;
        foreach ($reviewed as $k => $verdict) {
            $has = $b->has($k);
            if ($verdict === 'incorrect' && ! $has) {
                $goodDrops++;
            }
            if ($verdict === 'correct' && ! $has) {
                $badDrops++;
            }
            if ($verdict === 'incorrect' && $has) {
                $badKeeps++;
            }
        }

        $sa = $score($a);
        $sb = $score($b);

        return ['a' => $sa, 'b' => $sb, 'delta' => round($sb - $sa, 1), 'reviewed' => count($reviewed), 'good_drops' => $goodDrops, 'bad_drops' => $badDrops, 'bad_keeps' => $badKeeps];
    }

    /** Params versions present for a (symbol, timeframe, fact_type), for the comparison pickers. */
    public function versions(string $symbol, string $timeframe, string $factType): array
    {
        return StructureFact::query()
            ->where('symbol', strtoupper($symbol))->where('timeframe', $timeframe)->where('fact_type', $factType)
            ->select('params_version')->distinct()->orderBy('params_version')->pluck('params_version')->all();
    }
}
