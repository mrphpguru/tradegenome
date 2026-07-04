<?php

namespace Tests\Feature\Domain\MarketData\Structure;

use App\Domain\MarketData\Structure\Analysis\DetectorComparison;
use App\Domain\MarketData\Structure\Models\FactReview;
use App\Domain\MarketData\Structure\Models\StructureFact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Priority 4 (docs/smc-engine-clasic/27): comparing two params versions reports added/removed/kept,
 * and scores each version against the reviewed dataset so a noise-reducing change is provably better.
 */
class DetectorComparisonTest extends TestCase
{
    use RefreshDatabase;

    private function fvg(int $formed, string $version, float $top = 12, float $bottom = 10): StructureFact
    {
        return StructureFact::create([
            'fact_id' => hash('sha256', 'fvg'.$formed.$version.$top), 'fact_type' => 'imbalance.fvg',
            'symbol' => 'NIFTY', 'timeframe' => 'm5', 'formed_at_index' => $formed, 'confirmed_at_index' => $formed + 1,
            'direction' => 'bullish', 'price_ref' => ['shape' => 'zone', 'values' => ['top' => $top, 'bottom' => $bottom]],
            'attributes' => [], 'layer' => 4, 'detector' => 'fvg', 'detector_version' => '1',
            'params_version' => $version, 'schema_version' => '1',
        ]);
    }

    public function test_diff_reports_added_removed_and_kept(): void
    {
        // v1: FVGs at bars 3, 5, 7.  v2 (tighter min_gap): only bar 3 survives; a new one at bar 9.
        foreach ([3, 5, 7] as $i) {
            $this->fvg($i, '1');
        }
        $this->fvg(3, '2');
        $this->fvg(9, '2');

        $r = app(DetectorComparison::class)->compare('NIFTY', 'm5', 'imbalance.fvg', '1', '2');

        $this->assertSame(3, $r['a']['count']);
        $this->assertSame(2, $r['b']['count']);
        $this->assertSame(1, $r['added']);    // bar 9
        $this->assertSame(2, $r['removed']);  // bars 5, 7
        $this->assertSame(1, $r['kept']);     // bar 3
    }

    public function test_accuracy_rewards_dropping_facts_reviewed_incorrect(): void
    {
        // v1 has bars 3 (correct) and 5,7 (incorrect noise). v2 keeps only bar 3.
        $a3 = $this->fvg(3, '1');
        $a5 = $this->fvg(5, '1');
        $a7 = $this->fvg(7, '1');
        $this->fvg(3, '2');

        $this->review($a3, 'correct');
        $this->review($a5, 'incorrect');
        $this->review($a7, 'incorrect');

        $acc = app(DetectorComparison::class)->compare('NIFTY', 'm5', 'imbalance.fvg', '1', '2')['accuracy'];

        $this->assertSame(3, $acc['reviewed']);
        // v1 keeps two incorrect facts → 1/3 = 33.3%. v2 drops both → 3/3 = 100%.
        $this->assertEqualsWithDelta(33.3, $acc['a'], 0.1);
        $this->assertSame(100.0, $acc['b']);
        $this->assertGreaterThan(0, $acc['delta']);
        $this->assertSame(2, $acc['good_drops']);
        $this->assertSame(0, $acc['bad_drops']);
    }

    private function review(StructureFact $f, string $verdict): void
    {
        FactReview::create([
            'fact_id' => $f->fact_id, 'engine' => 'price_structure', 'fact_type' => $f->fact_type->value,
            'detector' => $f->detector, 'detector_version' => $f->detector_version, 'params_version' => $f->params_version,
            'symbol' => $f->symbol, 'timeframe' => $f->timeframe, 'verdict' => $verdict, 'reviewed_at' => now(),
        ]);
    }
}
