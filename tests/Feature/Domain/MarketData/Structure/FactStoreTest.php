<?php

namespace Tests\Feature\Domain\MarketData\Structure;

use App\Domain\MarketData\Structure\Detectors\SwingDetector;
use App\Domain\MarketData\Structure\Detectors\SwingFactBuilder;
use App\Domain\MarketData\Structure\Enums\FactType;
use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Query\StructureQueryEngine;
use App\Domain\MarketData\Structure\Store\FactWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Phase-0 gate (docs/smc-engine-clasic/27): a fact writes idempotently and reads back as-of-T
 * with no look-ahead — proven end-to-end on a Layer-1 swing.
 */
class FactStoreTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<int,array{ts:string,high:float,low:float}> */
    private function bars(array $highs, array $lows): array
    {
        $bars = [];
        foreach ($highs as $i => $h) {
            $bars[] = ['ts' => (string) $i, 'high' => (float) $h, 'low' => (float) $lows[$i]];
        }

        return $bars;
    }

    private function writeSwingFacts(): void
    {
        // One clean swing high at index 3 (confirmed at 5 with strength 2).
        $bars = $this->bars(
            highs: [10, 11, 12, 15, 12, 11, 10],
            lows: [9, 8, 7, 6, 5, 4, 3],
        );
        $swings = (new SwingDetector)->detect($bars, internalStrength: 2, externalStrength: 4);
        $facts = (new SwingFactBuilder)->build($swings, 'NIFTY', 'm5');
        app(FactWriter::class)->write($facts);
    }

    public function test_facts_are_written_and_are_idempotent(): void
    {
        $this->writeSwingFacts();
        $this->assertSame(1, StructureFact::query()->count());

        $fact = StructureFact::query()->first();
        $this->assertSame(FactType::SwingHigh, $fact->fact_type);
        $this->assertSame(3, $fact->formed_at_index);
        $this->assertSame(5, $fact->confirmed_at_index);
        $this->assertSame('level', $fact->price_ref['shape']);
        $this->assertSame('internal', $fact->attributes['scope'] ?? null); // external (±4) can't confirm in 7 bars
        $this->assertSame(15.0, (float) $fact->price_ref['values']['price']);

        // Re-running the exact detection writes nothing new (deterministic content-hash id).
        $idBefore = $fact->fact_id;
        $this->writeSwingFacts();
        $this->assertSame(1, StructureFact::query()->count());
        $this->assertSame($idBefore, StructureFact::query()->first()->fact_id);
    }

    public function test_query_enforces_as_of_t_no_look_ahead(): void
    {
        $this->writeSwingFacts();
        $engine = app(StructureQueryEngine::class);

        // The swing confirms at index 5. As of bar 4 it is not yet knowable.
        $this->assertCount(0, $engine->asOf('NIFTY', 'm5', 4));
        $this->assertFalse($engine->exists('NIFTY', 'm5', 4, FactType::SwingHigh));

        // As of bar 5 (and later) it is visible.
        $this->assertCount(1, $engine->asOf('NIFTY', 'm5', 5));
        $this->assertTrue($engine->exists('NIFTY', 'm5', 6, FactType::SwingHigh));
        $this->assertNotNull($engine->latest('NIFTY', 'm5', 6, FactType::SwingHigh));

        // Scope isolation: another instrument sees nothing.
        $this->assertCount(0, $engine->asOf('BANKNIFTY', 'm5', 99));
    }
}
