<?php

namespace Tests\Feature\Domain\MarketData\OptionStructure;

use App\Domain\MarketData\DTOs\PrimitiveSet;
use App\Domain\MarketData\OptionStructure\Emitters\EmitContext;
use App\Domain\MarketData\OptionStructure\Enums\OptionFactType;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;
use App\Domain\MarketData\OptionStructure\Pipeline\OptionStructurePipeline;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The one canonical detector chain (docs/option-structure-engine/12). One pipeline runs
 * Primary → Dynamics → Archetype and persists the graph; live capture and backfill both call it, so
 * there is no alternate code path. Thin coordinator, idempotent.
 */
class OptionStructurePipelineTest extends TestCase
{
    use RefreshDatabase;

    private function primitiveSet(int $index): PrimitiveSet
    {
        $callWall = $index === 0 ? 22200.0 : 22400.0;
        $spot = $index === 0 ? 22150.0 : 22450.0;

        return new PrimitiveSet(
            underlying: 'NIFTY', captureId: $index, capturedAt: CarbonImmutable::parse('2026-06-12 10:'.(30 + $index * 5).':00'),
            spot: $spot,
            callWall: $callWall, callWallOi: 150000, putWall: 22000.0, putWallOi: 120000,
            bandLow: 21900.0, bandHigh: 22500.0, bandCallStrikes: 4, bandPutStrikes: 4, bandReason: 'target',
            concentrationCall: 0.62, concentrationPut: 0.55, clarity: 0.62,
            spotPos: 0.5, spotOutOfBand: false,
            gap: 400.0, gapMoneyness: 0.018, gapTrendIntraday: 'flat',
            callWallIntent: 'defending', callWallDeltaOiRel: 0.12, putWallIntent: 'neutral', putWallDeltaOiRel: 0.03,
            baselinePresent: true, dte: 2, maxPain: 22100.0, maxPainDistance: 0.002, pcr: 0.85,
            primitivesVersion: '1', bandConfigVersion: '1', reasons: [],
        );
    }

    private function ctx(int $index): EmitContext
    {
        return new EmitContext('NIFTY', null, 'oc5m', $index, '2026-06-12 10:'.(30 + $index * 5).':00', '1', '1', '1');
    }

    public function test_one_pipeline_runs_the_whole_chain_and_persists_every_layer(): void
    {
        $pipeline = app(OptionStructurePipeline::class);

        $r0 = $pipeline->run($this->primitiveSet(0), $this->ctx(0));
        $r1 = $pipeline->run($this->primitiveSet(1), $this->ctx(1));

        // Capture 0: primary facts + an archetype, no dynamics (no prior capture).
        $this->assertGreaterThan(0, $r0['primary']);
        $this->assertSame(0, $r0['dynamics']);
        $this->assertSame(1, $r0['archetype']);

        // Capture 1: primary + dynamics (wall migrated, spot crossed) + an archetype.
        $this->assertSame(2, $r1['dynamics']);
        $this->assertSame(1, $r1['archetype']);

        // The full graph is present across all three layers.
        $this->assertSame(2, OptionStructureFact::query()->where('fact_type', OptionFactType::Archetype->value)->count());
        $this->assertSame(1, OptionStructureFact::query()->where('fact_type', OptionFactType::WallMigration->value)->count());
        $this->assertSame(1, OptionStructureFact::query()->where('fact_type', OptionFactType::SpotCross->value)->count());
    }

    public function test_pipeline_is_idempotent(): void
    {
        $pipeline = app(OptionStructurePipeline::class);
        $pipeline->run($this->primitiveSet(0), $this->ctx(0));
        $pipeline->run($this->primitiveSet(1), $this->ctx(1));
        $count = OptionStructureFact::query()->count();

        // Re-running the same captures writes nothing new (content-hash ids).
        $r = $pipeline->run($this->primitiveSet(1), $this->ctx(1));
        $this->assertSame(['primary' => 0, 'dynamics' => 0, 'archetype' => 0], $r);
        $this->assertSame($count, OptionStructureFact::query()->count());
    }
}
