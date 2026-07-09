<?php

namespace Tests\Feature\Domain\MarketData\Structure;

use App\Domain\MarketData\Structure\Detectors\FvgDetector;
use App\Domain\MarketData\Structure\Detectors\FvgFillDetector;
use App\Domain\MarketData\Structure\Enums\Direction;
use App\Domain\MarketData\Structure\Enums\FactType;
use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Query\StateResolver;
use App\Domain\MarketData\Structure\Store\FactWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Layer 4 (docs/smc-engine-clasic/12): a three-bar bullish gap (high[i-1] < low[i+1]) emits an FVG
 * confirmed on the third bar; a later bar trading back through the zone emits a fill, and the FVG's
 * state projects live → mitigated as-of-T.
 */
class ImbalanceEngineTest extends TestCase
{
    use RefreshDatabase;

    /** Bullish FVG at middle bar 1 (zone 10→12), then a full fill at bar 4 (low 9 ≤ 10). */
    private function bars(): array
    {
        $high = [10, 15, 16, 14, 12];
        $low = [8, 11, 12, 13, 9];
        $close = [9, 14, 15, 13, 10];

        $bars = [];
        foreach ($high as $i => $h) {
            $bars[] = ['ts' => (string) $i, 'high' => (float) $h, 'low' => (float) $low[$i], 'close' => (float) $close[$i]];
        }

        return $bars;
    }

    public function test_detects_a_bullish_fvg_confirmed_on_the_third_bar(): void
    {
        $fvgs = (new FvgDetector)->detect($this->bars(), 'NIFTY', 'm5');

        $this->assertCount(1, $fvgs);
        $this->assertSame(FactType::ImbalanceFvg, $fvgs[0]->factType);
        $this->assertSame(Direction::Bullish, $fvgs[0]->direction);
        $this->assertSame(1, $fvgs[0]->formedAtIndex);
        $this->assertSame(2, $fvgs[0]->confirmedAtIndex);            // third bar
        $this->assertSame(12.0, $fvgs[0]->priceRef->values['top']);
        $this->assertSame(10.0, $fvgs[0]->priceRef->values['bottom']);
    }

    public function test_min_gap_filter_rejects_a_sub_size_gap(): void
    {
        config()->set('structure.detectors.fvg.min_gap', 5.0); // gap is 2 → filtered out

        $this->assertCount(0, (new FvgDetector)->detect($this->bars(), 'NIFTY', 'm5'));
    }

    public function test_fill_lifecycle_projects_live_then_mitigated(): void
    {
        $bars = $this->bars();
        $fvgs = (new FvgDetector)->detect($bars, 'NIFTY', 'm5');
        $fills = (new FvgFillDetector)->detect($fvgs, $bars, 'NIFTY', 'm5');
        app(FactWriter::class)->write([...$fvgs, ...$fills]);

        $this->assertCount(1, $fills);
        $this->assertSame(4, $fills[0]->confirmedAtIndex);
        $this->assertSame($fvgs[0]->factId, $fills[0]->lifecycleOf);

        $fvg = StructureFact::query()->where('fact_type', FactType::ImbalanceFvg->value)->first();
        $state = app(StateResolver::class);

        // Live before the fill bar, mitigated from it — same fact, no mutation.
        $this->assertSame('live', $state->state($fvg, 3));
        $this->assertSame('mitigated', $state->state($fvg, 4));
    }
}
