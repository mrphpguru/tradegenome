<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Enums\MarketState;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\Support\MarketData\EngineTestHelpers;
use Tests\TestCase;

class MarketStateEngineHysteresisTest extends TestCase
{
    use EngineTestHelpers;

    public function test_a_stable_trend_reports_no_pending_transition(): void
    {
        $r = $this->classify(CandleSeriesFactory::uptrend(40));

        $this->assertSame(MarketState::Trending, $r->primary->state);
        $this->assertNull($r->pendingState);
        $this->assertNull($r->previousState);
    }

    public function test_a_sustained_shift_commits_and_records_the_previous_state(): void
    {
        $candles = $this->fromCloses($this->trendThenRange());
        $profile = $this->tinyProfile();

        $r = $this->engine()->classifyFromCandles($candles, $profile, $candles[count($candles) - 1]->timestamp, 'TST');

        // The market started trending and ended in a range; a transition was committed
        // and a prior state recorded. (The change realistically passes through an
        // expansion spike, so previousState is the immediate prior committed state.)
        $this->assertSame(MarketState::RangeBound, $r->primary->state);
        $this->assertNotNull($r->previousState);
        $this->assertNull($r->pendingState); // the shift has completed
    }

    public function test_a_transition_in_progress_is_reported_as_pending_before_it_commits(): void
    {
        $closes = $this->trendThenRange();
        $candles = $this->fromCloses($closes);
        $profile = $this->tinyProfile();
        $trendBars = 14;

        $pendingSeen = false;
        for ($k = $trendBars; $k <= count($candles); $k++) {
            $slice = array_slice($candles, 0, $k);
            $r = $this->engine()->classifyFromCandles($slice, $profile, $slice[$k - 1]->timestamp, 'TST');
            if ($r->primary->state === MarketState::Trending && $r->pendingState !== null) {
                $this->assertLessThan(1.0, $r->transitionProgress);
                $pendingSeen = true;
                break;
            }
        }

        $this->assertTrue($pendingSeen, 'Expected a bar where the trend still holds but a transition is pending.');
    }

    public function test_a_single_bar_blip_does_not_flip_the_state(): void
    {
        // strong uptrend with one minor single-bar dip — must not change the state.
        $closes = [];
        for ($i = 0; $i < 24; $i++) {
            $closes[] = 100 + $i;          // 100..123, +1 each
        }
        $closes[11] -= 1.2;                 // a single small dip inside the trend

        $candles = $this->fromCloses($closes);
        $profile = $this->tinyProfile();
        $r = $this->engine()->classifyFromCandles($candles, $profile, $candles[count($candles) - 1]->timestamp, 'TST');

        $this->assertSame(MarketState::Trending, $r->primary->state);
        $this->assertNull($r->pendingState);
    }

    /** 14 strong up bars, then a sustained oscillating range. */
    private function trendThenRange(): array
    {
        $closes = [];
        for ($i = 0; $i < 14; $i++) {
            $closes[] = 100 + $i;            // 100..113 strong up
        }
        for ($i = 0; $i < 14; $i++) {
            $closes[] = ($i % 2 === 0) ? 111 : 114; // oscillate ±1.5 around ~112.5
        }

        return $closes;
    }
}
