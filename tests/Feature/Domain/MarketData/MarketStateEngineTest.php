<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Enums\MarketState;
use App\Domain\MarketData\Enums\StateConfidenceTier;
use App\Domain\MarketData\Enums\StateDirection;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\Support\MarketData\EngineTestHelpers;
use Tests\TestCase;

class MarketStateEngineTest extends TestCase
{
    use EngineTestHelpers;

    public function test_uptrend_classifies_as_trending_up_with_high_confidence(): void
    {
        $r = $this->classify(CandleSeriesFactory::uptrend(30));

        $this->assertSame(MarketState::Trending, $r->primary->state);
        $this->assertSame(StateDirection::Up, $r->primary->direction);
        $this->assertSame(StateConfidenceTier::High, $r->primary->tier);
        $this->assertNull($r->reason);
    }

    public function test_downtrend_classifies_as_trending_down(): void
    {
        $r = $this->classify(CandleSeriesFactory::downtrend(30));

        $this->assertSame(MarketState::Trending, $r->primary->state);
        $this->assertSame(StateDirection::Down, $r->primary->direction);
    }

    public function test_range_classifies_as_range_bound(): void
    {
        $r = $this->classify(CandleSeriesFactory::range(32));

        $this->assertSame(MarketState::RangeBound, $r->primary->state);
        $this->assertGreaterThanOrEqual(0.45, $r->primary->confidence);
    }

    public function test_squeeze_classifies_as_compression(): void
    {
        $r = $this->classify(CandleSeriesFactory::squeeze(40));

        $this->assertSame(MarketState::Compression, $r->primary->state);
        $this->assertNotSame(StateConfidenceTier::Insufficient, $r->primary->tier);
    }

    public function test_burst_classifies_as_expansion(): void
    {
        $r = $this->classify(CandleSeriesFactory::burst(40));

        $this->assertSame(MarketState::Expansion, $r->primary->state);
    }

    public function test_choppy_market_is_not_high_confidence(): void
    {
        $r = $this->classify(CandleSeriesFactory::choppy(30));

        $this->assertNotSame(StateConfidenceTier::High, $r->primary->tier);
    }

    public function test_too_few_bars_is_unknown_warmup(): void
    {
        $r = $this->classify(CandleSeriesFactory::warmup(5));

        $this->assertSame(MarketState::Unknown, $r->primary->state);
        $this->assertSame('WARMUP', $r->reason);
    }

    public function test_stale_feed_is_unknown(): void
    {
        // last bar is 60 minutes before asOf → beyond the staleAfter window.
        $r = $this->classify(CandleSeriesFactory::uptrend(30), 'NIFTY', 60);

        $this->assertSame(MarketState::Unknown, $r->primary->state);
        $this->assertSame('STALE_DATA', $r->reason);
    }

    public function test_no_candles_is_unknown(): void
    {
        $profile = (new \App\Domain\MarketData\Services\InstrumentProfileRegistry)->for('NIFTY');
        $r = $this->engine()->classifyFromCandles([], $profile, CandleSeriesFactory::start(), 'NIFTY');

        $this->assertSame(MarketState::Unknown, $r->primary->state);
        $this->assertSame('NO_PRICE_DATA', $r->reason);
    }

    public function test_classify_reads_through_the_provider(): void
    {
        $candles = CandleSeriesFactory::uptrend(30);
        $asOf = $candles[count($candles) - 1]->timestamp;

        $r = $this->engine($candles)->classify('NIFTY', $asOf);

        $this->assertSame(MarketState::Trending, $r->primary->state);
        $this->assertSame('mse-1a', $r->engineVersion);
    }
}
