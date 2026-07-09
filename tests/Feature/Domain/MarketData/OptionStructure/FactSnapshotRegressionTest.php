<?php

namespace Tests\Feature\Domain\MarketData\OptionStructure;

use App\Domain\MarketData\DTOs\PrimitiveSet;
use App\Domain\MarketData\OptionStructure\Archetype\ArchetypeDetector;
use App\Domain\MarketData\OptionStructure\Dynamics\DynamicsDetector;
use App\Domain\MarketData\OptionStructure\Emitters\EmitContext;
use App\Domain\MarketData\OptionStructure\Emitters\PrimitiveFactEmission;
use App\Domain\MarketData\OptionStructure\Facts\PrimitiveSnapshot;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFactEdge;
use App\Domain\MarketData\OptionStructure\Store\OptionFactWriter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The fact graph is an API contract for the reasoning engine. This runs the full pipeline
 * (Primary → Dynamics → Archetype) over a fixed two-capture fixture and asserts every emitted fact is
 * byte-for-byte identical to a committed golden snapshot. If a detector's output changes, this fails
 * until the golden is explicitly regenerated (delete the file, re-run) and reviewed — no silent drift.
 */
class FactSnapshotRegressionTest extends TestCase
{
    use RefreshDatabase;

    private string $golden;

    protected function setUp(): void
    {
        parent::setUp();
        $this->golden = __DIR__.'/__snapshots__/fact_graph.json';
    }

    private function primitiveSet(int $index): PrimitiveSet
    {
        // Capture 0 → 1: call wall migrates 22200→22400 and spot (22150→22450) crosses above it.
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

    private function runPipeline(): void
    {
        $writer = app(OptionFactWriter::class);
        $emission = app(PrimitiveFactEmission::class);

        foreach ([0, 1] as $i) {
            $writer->write($emission->emit(PrimitiveSnapshot::fromPrimitiveSet($this->primitiveSet($i)), $this->ctx($i)));
        }
        $writer->write(app(DynamicsDetector::class)->detect($this->ctx(1)));
        foreach ([0, 1] as $i) {
            $writer->write(array_filter([app(ArchetypeDetector::class)->detect($this->ctx($i))]));
        }
    }

    /** A stable, readable projection of the whole fact graph (no volatile ids/timestamps). */
    private function snapshot(): string
    {
        $edgeTypes = OptionStructureFact::query()->pluck('fact_type', 'fact_id')
            ->map(fn ($t) => $t instanceof \BackedEnum ? $t->value : $t);

        $facts = OptionStructureFact::query()->orderBy('formed_at_index')->orderBy('layer')->orderBy('fact_type')->orderBy('direction')->get()
            ->map(function ($f) use ($edgeTypes) {
                $derived = OptionStructureFactEdge::query()->where('from_fact_id', $f->fact_id)->pluck('to_fact_id')
                    ->map(fn ($id) => $edgeTypes[$id] ?? $id)->sort()->values()->all();

                return [
                    'fact_type' => $f->fact_type->value,
                    'layer' => $f->layer,
                    'formed_at_index' => $f->formed_at_index,
                    'confirmed_at_index' => $f->confirmed_at_index,
                    'direction' => $f->direction,
                    'price_ref' => $f->price_ref,
                    'attributes' => $f->attributes,
                    'derived_from' => $derived,
                    'versions' => [$f->primitives_version, $f->band_config_version, $f->schema_version],
                ];
            })->all();

        return json_encode($facts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public function test_fact_graph_matches_the_committed_golden_snapshot(): void
    {
        $this->runPipeline();
        $actual = $this->snapshot();

        if (! file_exists($this->golden)) {
            @mkdir(dirname($this->golden), 0777, true);
            file_put_contents($this->golden, $actual);
            $this->markTestIncomplete('Golden snapshot generated — re-run to lock the contract.');
        }

        $this->assertSame(file_get_contents($this->golden), $actual, 'The option fact graph changed. If intended, delete '.basename($this->golden).', re-run to regenerate, and review the diff.');
    }
}
