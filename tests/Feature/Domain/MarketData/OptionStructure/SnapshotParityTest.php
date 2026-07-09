<?php

namespace Tests\Feature\Domain\MarketData\OptionStructure;

use App\Domain\MarketData\DTOs\PrimitiveSet;
use App\Domain\MarketData\OptionStructure\Emitters\EmitContext;
use App\Domain\MarketData\OptionStructure\Emitters\PrimitiveFactEmission;
use App\Domain\MarketData\OptionStructure\Facts\PrimitiveSnapshot;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;
use App\Domain\MarketData\OptionStructure\Store\OptionFactWriter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The mandatory Snapshot Parity Test (docs/option-structure-engine; Rule 19 · Zero Mathematical Drift).
 * PrimitiveBuilder → Primitive Snapshot → Fact Emitters → option.* facts → reconstruct the snapshot →
 * assert Original == Reconstructed, byte-for-byte. If anyone changes PrimitiveBuilder without updating
 * the emitters (or vice versa), this fails immediately.
 */
class SnapshotParityTest extends TestCase
{
    use RefreshDatabase;

    private function fullPrimitiveSet(): PrimitiveSet
    {
        return new PrimitiveSet(
            underlying: 'NIFTY', captureId: 1, capturedAt: CarbonImmutable::parse('2026-06-12 10:35:00'),
            spot: 22100.0,
            callWall: 22200.0, callWallOi: 150000, putWall: 22000.0, putWallOi: 120000,
            bandLow: 21900.0, bandHigh: 22300.0, bandCallStrikes: 4, bandPutStrikes: 4, bandReason: 'target',
            concentrationCall: 0.62, concentrationPut: 0.55, clarity: 0.62,
            spotPos: 0.5, spotOutOfBand: false,
            gap: 200.0, gapMoneyness: 0.00905, gapTrendIntraday: 'flat',
            callWallIntent: 'defending', callWallDeltaOiRel: 0.12, putWallIntent: 'neutral', putWallDeltaOiRel: 0.03,
            baselinePresent: true, dte: 2, maxPain: 22100.0, maxPainDistance: 0.0, pcr: 0.85,
            primitivesVersion: '1', bandConfigVersion: '1', reasons: [],
        );
    }

    private function roundTrip(PrimitiveSet $ps): array
    {
        $snapA = PrimitiveSnapshot::fromPrimitiveSet($ps);

        $ctx = new EmitContext('NIFTY', '2026-06-26', 'oc5m', 0, '2026-06-12 10:35:00', '1', '1', '1');
        $facts = app(PrimitiveFactEmission::class)->emit($snapA, $ctx);
        $written = app(OptionFactWriter::class)->write($facts);

        $byType = OptionStructureFact::query()->where('underlying', 'NIFTY')->get()
            ->keyBy(fn ($f) => $f->fact_type->value)
            ->map(fn ($f) => ['price_ref' => $f->price_ref, 'attributes' => $f->attributes])
            ->all();
        $snapB = PrimitiveSnapshot::fromFacts($byType);

        return [$snapA, $snapB, $facts, $written];
    }

    public function test_full_snapshot_round_trips_byte_for_byte(): void
    {
        [$snapA, $snapB] = $this->roundTrip($this->fullPrimitiveSet());

        // Byte-for-byte: no rounding, no reordering, no conversion (Rule 19).
        $this->assertSame($snapA->toArray(), $snapB->toArray());
        $this->assertTrue($snapA->equals($snapB));
    }

    public function test_degraded_snapshot_round_trips_with_honest_nulls(): void
    {
        // Everything nullable is null (a degraded capture); only band + spot are always present.
        $degraded = new PrimitiveSet(
            underlying: 'NIFTY', captureId: 2, capturedAt: CarbonImmutable::parse('2026-06-12 10:40:00'),
            spot: 22100.0,
            callWall: null, callWallOi: null, putWall: null, putWallOi: null,
            bandLow: 21900.0, bandHigh: 22300.0, bandCallStrikes: 4, bandPutStrikes: 4, bandReason: 'target',
            concentrationCall: null, concentrationPut: null, clarity: null,
            spotPos: null, spotOutOfBand: false,
            gap: null, gapMoneyness: null, gapTrendIntraday: null,
            callWallIntent: null, callWallDeltaOiRel: null, putWallIntent: null, putWallDeltaOiRel: null,
            baselinePresent: false, dte: null, maxPain: null, maxPainDistance: null, pcr: null,
            primitivesVersion: '1', bandConfigVersion: '1', reasons: ['spot' => 'no_strikes'],
        );

        [$snapA, $snapB] = $this->roundTrip($degraded);
        $this->assertSame($snapA->toArray(), $snapB->toArray());
    }

    public function test_emission_is_deterministic_and_idempotent(): void
    {
        $this->roundTrip($this->fullPrimitiveSet());
        $count = OptionStructureFact::query()->count();

        // Re-emit the same capture at the same versions → no new facts (content-hash ids).
        [, , , $written] = $this->roundTrip($this->fullPrimitiveSet());
        $this->assertSame(0, $written);
        $this->assertSame($count, OptionStructureFact::query()->count());
    }
}
