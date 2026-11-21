<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\Outcome;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Enums\ScoringHorizon;
use App\Domain\Validation\Models\Influencer;
use App\Domain\Validation\Models\InfluencerCall;
use App\Domain\Validation\Services\CallScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\SeedsCanonicalBars;
use Tests\TestCase;

/**
 * End-to-end Mode-B scoring through the SSOT: a stored call + candles in market_candles,
 * read via DatasetGateway, scored into a CallOutcome. No gateway internals are touched.
 */
class CallScoringServiceTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalBars;

    private function candle(string $ts, float $close, float $high, float $low, float $open): void
    {
        $this->canonicalBarFromLegacyRow([
            'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
            'granularity' => 'd1', 'contract_expiry' => '', 'ts' => $ts,
            'open' => $open, 'high' => $high, 'low' => $low, 'close' => $close, 'volume' => 1, 'oi' => null,
        ]);
    }

    private function bullCall(): InfluencerCall
    {
        $influencer = Influencer::create(['handle' => 'guru', 'name' => 'Guru']);

        return $influencer->calls()->create([
            'instrument' => 'NIFTY', 'direction' => Direction::Bull, 'timeframe' => '1d',
            'called_at' => '2026-06-10 00:00:00', 'source_url' => 'https://youtu.be/x',
        ]);
    }

    public function test_scores_a_call_through_the_gateway(): void
    {
        // Rising NIFTY over the window → bull call is Correct, trending up.
        $this->candle('2026-06-10 00:00:00', 100, 101, 99, 100);
        $this->candle('2026-06-11 00:00:00', 103, 104, 100, 100);
        $this->candle('2026-06-12 00:00:00', 106, 107, 103, 103);

        $outcome = app(CallScoringService::class)->scoreCall($this->bullCall(), ScoringHorizon::FiveDays->days());

        $this->assertSame(Outcome::Correct, $outcome->outcome);
        $this->assertSame(Regime::TrendingUp, $outcome->regime);
        $this->assertSame(100.0, $outcome->priceAt);
        $this->assertSame(6.0, $outcome->retClose);   // (106-100)/100
        $this->assertSame(3, $outcome->holdingBars);
    }

    public function test_configurable_window_limits_the_bars_scored(): void
    {
        // Two in-window days, then a later spike that a 1-day window must exclude.
        $this->candle('2026-06-10 00:00:00', 100, 100, 100, 100);
        $this->candle('2026-06-15 00:00:00', 130, 130, 130, 130); // outside a 1-day window

        $outcome = app(CallScoringService::class)->scoreCall($this->bullCall(), ScoringHorizon::OneDay->days());

        $this->assertSame(1, $outcome->holdingBars);   // only the call-day bar
    }
}
