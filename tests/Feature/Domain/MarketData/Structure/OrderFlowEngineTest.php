<?php

namespace Tests\Feature\Domain\MarketData\Structure;

use App\Domain\MarketData\Structure\Detectors\OrderBlockDetector;
use App\Domain\MarketData\Structure\Detectors\OrderBlockLifecycleDetector;
use App\Domain\MarketData\Structure\DTOs\Fact;
use App\Domain\MarketData\Structure\DTOs\PriceRef;
use App\Domain\MarketData\Structure\Enums\Direction;
use App\Domain\MarketData\Structure\Enums\FactType;
use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Query\StateResolver;
use App\Domain\MarketData\Structure\Store\FactWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Layer 5 (docs/smc-engine-clasic/13): a bullish BOS anchors an order block to the nearest prior
 * DOWN candle; price returning into the zone mitigates it; a close below the zone invalidates it —
 * all as immutable lifecycle facts, with state projected as-of-T.
 */
class OrderFlowEngineTest extends TestCase
{
    use RefreshDatabase;

    /** open/high/low/close. Bar 4 is the last bearish candle before the BOS at bar 6. */
    private function bars(): array
    {
        $o = [10, 10, 13, 11, 13, 11, 16, 19, 15, 13];
        $h = [11, 12, 13, 14, 13, 17, 20, 19, 15, 13];
        $l = [9, 9, 10, 11, 10, 11, 16, 14, 12, 8];
        $c = [10, 11, 11, 13, 11, 16, 19, 15, 13, 9];

        $bars = [];
        foreach ($o as $i => $open) {
            $bars[] = ['ts' => (string) $i, 'open' => (float) $open, 'high' => (float) $h[$i], 'low' => (float) $l[$i], 'close' => (float) $c[$i]];
        }

        return $bars;
    }

    private function bullishBos(): Fact
    {
        // A bullish BOS confirmed at bar 6 (the detector only reads its index/direction/id).
        return new Fact(
            factId: 'bos-test-id',
            factType: FactType::StructureBos,
            symbol: 'NIFTY', timeframe: 'm5',
            formedAtIndex: 6, formedAtTs: '6', confirmedAtIndex: 6, confirmedAtTs: '6',
            direction: Direction::Bullish,
            priceRef: PriceRef::level(18.0),
            attributes: [], detector: 'structure', detectorVersion: '1', paramsVersion: '1', schemaVersion: '1',
        );
    }

    public function test_bullish_bos_anchors_an_order_block_to_the_prior_down_candle(): void
    {
        $obs = (new OrderBlockDetector)->detect([$this->bullishBos()], $this->bars(), 'NIFTY', 'm5');

        $this->assertCount(1, $obs);
        $this->assertSame(FactType::OrderflowOrderBlock, $obs[0]->factType);
        $this->assertSame(Direction::Bullish, $obs[0]->direction);
        $this->assertSame(4, $obs[0]->formedAtIndex);           // last down candle before the BOS
        $this->assertSame(6, $obs[0]->confirmedAtIndex);        // known only when the BOS confirms
        $this->assertSame(13.0, $obs[0]->priceRef->values['top']);
        $this->assertSame(10.0, $obs[0]->priceRef->values['bottom']);
        $this->assertSame(['bos-test-id'], $obs[0]->derivedFrom);
    }

    public function test_mitigation_then_invalidation_project_as_of_t(): void
    {
        $bars = $this->bars();
        $obs = (new OrderBlockDetector)->detect([$this->bullishBos()], $bars, 'NIFTY', 'm5');
        $lifecycle = (new OrderBlockLifecycleDetector)->detect($obs, $bars, 'NIFTY', 'm5');
        app(FactWriter::class)->write([...$obs, ...$lifecycle]);

        // Bar 8 (low 12 ≤ top 13) re-enters the zone → mitigation. Bar 9 closes 9 < bottom 10 → invalidation.
        $mitigation = StructureFact::query()->where('fact_type', FactType::OrderflowMitigation->value)->first();
        $invalidation = StructureFact::query()->where('fact_type', FactType::OrderflowInvalidation->value)->first();
        $this->assertSame(8, $mitigation->confirmed_at_index);
        $this->assertSame(9, $invalidation->confirmed_at_index);

        $ob = StructureFact::query()->where('fact_type', FactType::OrderflowOrderBlock->value)->first();
        $state = app(StateResolver::class);

        $this->assertSame('live', $state->state($ob, 7));         // before mitigation
        $this->assertSame('mitigated', $state->state($ob, 8));    // touched
        $this->assertSame('invalidated', $state->state($ob, 9));  // closed through — invalidation wins
    }
}
