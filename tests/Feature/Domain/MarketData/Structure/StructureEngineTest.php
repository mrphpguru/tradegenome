<?php

namespace Tests\Feature\Domain\MarketData\Structure;

use App\Domain\MarketData\Structure\Detection\DetectionOrchestrator;
use App\Domain\MarketData\Structure\Enums\Direction;
use App\Domain\MarketData\Structure\Enums\FactType;
use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Models\StructureFactEdge;
use App\Domain\MarketData\Structure\Query\StructureQueryEngine;
use App\Domain\MarketData\Structure\Query\TrendProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Layer 2 (docs/smc-engine-clasic/10): from External swing facts + closes, a close above the last
 * swing high is a bullish BOS (from neutral); a later close below the last swing low, while trend is
 * up, is a bearish CHoCH that flips the trend projection.
 */
class StructureEngineTest extends TestCase
{
    use RefreshDatabase;

    /** A fixture with an External swing high (idx3=18) broken at idx6 (BOS↑), then an External swing
     *  low (idx5=9) broken at idx10 (CHoCH↓). Uses internal=1/external=2 so externals confirm. */
    private function runFixture(): void
    {
        config()->set('structure.detectors.swing.internal_strength', 1);
        config()->set('structure.detectors.swing.external_strength', 2);

        $high = [11, 13, 12, 18, 14, 13, 19, 16, 15, 14, 10, 9, 8];
        $low = [9, 10, 8, 14, 11, 9, 17, 13, 12, 11, 6, 5, 4];
        $close = [10, 12, 9, 17, 12, 11, 19, 15, 14, 12, 7, 6, 5];

        $bars = [];
        foreach ($high as $i => $h) {
            $bars[] = ['ts' => (string) $i, 'high' => (float) $h, 'low' => (float) $low[$i], 'close' => (float) $close[$i]];
        }

        app(DetectionOrchestrator::class)->run('NIFTY', 'm5', $bars);
    }

    public function test_detects_bos_then_choch_and_flips_trend(): void
    {
        $this->runFixture();

        $bos = StructureFact::query()->where('fact_type', FactType::StructureBos->value)->get();
        $choch = StructureFact::query()->where('fact_type', FactType::StructureChoch->value)->get();

        $this->assertCount(1, $bos);
        $this->assertSame(Direction::Bullish, $bos[0]->direction);
        $this->assertSame(6, $bos[0]->confirmed_at_index);
        $this->assertSame(18.0, (float) $bos[0]->attributes['broken_level']);

        $this->assertCount(1, $choch);
        $this->assertSame(Direction::Bearish, $choch[0]->direction);
        $this->assertSame(10, $choch[0]->confirmed_at_index);

        // BOS derives from the broken swing-high fact (graph edge written).
        $this->assertSame(1, StructureFactEdge::query()->where('from_fact_id', $bos[0]->fact_id)->count());
    }

    public function test_trend_projection_is_as_of_t(): void
    {
        $this->runFixture();
        $trend = app(TrendProjection::class);

        $this->assertSame('neutral', $trend->asOf('NIFTY', 'm5', 5));  // before the BOS
        $this->assertSame('up', $trend->asOf('NIFTY', 'm5', 6));       // BOS↑ confirmed
        $this->assertSame('up', $trend->asOf('NIFTY', 'm5', 9));       // still up
        $this->assertSame('down', $trend->asOf('NIFTY', 'm5', 10));    // CHoCH↓ flips it
    }

    public function test_structure_facts_respect_no_look_ahead(): void
    {
        $this->runFixture();
        $engine = app(StructureQueryEngine::class);

        // The BOS confirms at 6; as of bar 5 no structure break is visible.
        $this->assertFalse($engine->exists('NIFTY', 'm5', 5, FactType::StructureBos));
        $this->assertTrue($engine->exists('NIFTY', 'm5', 6, FactType::StructureBos));
    }
}
