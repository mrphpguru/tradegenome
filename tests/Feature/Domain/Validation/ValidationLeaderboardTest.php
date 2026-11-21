<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Validation\Models\Influencer;
use App\Domain\Validation\Services\ValidationLeaderboard;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\SeedsCanonicalBars;
use Tests\TestCase;

class ValidationLeaderboardTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalBars;

    private function candle(string $date, float $value): void
    {
        $this->canonicalBarFromLegacyRow([
            'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
            'granularity' => 'd1', 'contract_expiry' => '', 'ts' => $date.' 00:00:00',
            'open' => $value, 'high' => $value + 1, 'low' => $value - 1, 'close' => $value, 'volume' => 1, 'oi' => null,
        ]);
    }

    private function addCall(Influencer $influencer, string $direction, string $calledAt): void
    {
        $influencer->calls()->create([
            'instrument' => 'NIFTY', 'direction' => $direction, 'timeframe' => '1d',
            'called_at' => $calledAt.' 00:00:00', 'source_url' => 'https://youtu.be/'.$calledAt.$direction,
        ]);
    }

    private function seedMarket(): void
    {
        // Rises 100→105 through 06-06, then falls back to 99 by 06-12.
        $series = ['06-01' => 100, '06-02' => 101, '06-03' => 102, '06-04' => 103, '06-05' => 104,
            '06-06' => 105, '06-07' => 104, '06-08' => 103, '06-09' => 102, '06-10' => 101, '06-11' => 100, '06-12' => 99];
        foreach ($series as $day => $value) {
            $this->candle('2026-'.$day, $value);
        }
    }

    public function test_ranks_the_better_influencer_first(): void
    {
        $this->seedMarket();
        $winner = Influencer::create(['handle' => 'winner', 'name' => 'Winner']);
        $loser = Influencer::create(['handle' => 'loser', 'name' => 'Loser']);
        // Winner: bull calls during the rise → both correct.
        $this->addCall($winner, 'bull', '2026-06-01');
        $this->addCall($winner, 'bull', '2026-06-02');
        // Loser: bull calls during the fall → both incorrect.
        $this->addCall($loser, 'bull', '2026-06-06');
        $this->addCall($loser, 'bull', '2026-06-07');

        $rows = app(ValidationLeaderboard::class)->build(
            CarbonImmutable::parse('2026-06-01'), CarbonImmutable::parse('2026-06-30'), 5,
        );

        $this->assertCount(2, $rows);
        $this->assertSame('winner', $rows[0]->handle);   // ranked first
        $this->assertSame('loser', $rows[1]->handle);
        $this->assertSame(100.0, $rows[0]->winRate);
        $this->assertSame(0.0, $rows[1]->winRate);
    }

    public function test_min_calls_filters_thin_samples(): void
    {
        $this->seedMarket();
        $influencer = Influencer::create(['handle' => 'thin', 'name' => 'Thin']);
        $this->addCall($influencer, 'bull', '2026-06-01'); // only 1 scored call

        $rows = app(ValidationLeaderboard::class)->build(
            CarbonImmutable::parse('2026-06-01'), CarbonImmutable::parse('2026-06-30'), 5, 'pf', minScoredCalls: 3,
        );

        $this->assertSame([], $rows); // excluded — below the threshold
    }
}
