<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Models\Influencer;
use App\Domain\Validation\Services\ValidationReportBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\SeedsCanonicalBars;
use Tests\TestCase;

class ValidationReportBuilderTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalBars;

    private function candle(string $date, float $open, float $close): void
    {
        $this->canonicalBarFromLegacyRow([
            'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
            'granularity' => 'd1', 'contract_expiry' => '', 'ts' => $date.' 00:00:00',
            'open' => $open, 'high' => max($open, $close) + 1, 'low' => min($open, $close) - 1,
            'close' => $close, 'volume' => 1, 'oi' => null,
        ]);
    }

    public function test_builds_a_report_from_real_scored_calls(): void
    {
        // NIFTY rises through 06-06, then falls to 06-10.
        $this->candle('2026-06-01', 100, 101);
        $this->candle('2026-06-02', 101, 102);
        $this->candle('2026-06-03', 102, 103);
        $this->candle('2026-06-04', 103, 104);
        $this->candle('2026-06-05', 105, 105);
        $this->candle('2026-06-06', 105, 106);
        $this->candle('2026-06-07', 106, 104);
        $this->candle('2026-06-08', 104, 102);
        $this->candle('2026-06-09', 102, 100);
        $this->candle('2026-06-10', 100, 98);

        $influencer = Influencer::create(['handle' => 'abctrader', 'name' => 'ABC Trader']);
        $influencer->calls()->create([ // 06-01..06-06 rising → correct
            'instrument' => 'NIFTY', 'direction' => Direction::Bull, 'timeframe' => '1d',
            'called_at' => '2026-06-01 00:00:00', 'source_url' => 'https://youtu.be/a',
        ]);
        $influencer->calls()->create([ // 06-05..06-10 falling → incorrect for a bull
            'instrument' => 'NIFTY', 'direction' => Direction::Bull, 'timeframe' => '1d',
            'called_at' => '2026-06-05 00:00:00', 'source_url' => 'https://youtu.be/b',
        ]);

        $report = app(ValidationReportBuilder::class)->build(
            $influencer,
            CarbonImmutable::parse('2026-06-01'),
            CarbonImmutable::parse('2026-06-30'),
            5,
        );

        $this->assertSame('ABC Trader', $report->influencer);
        $this->assertSame(2, $report->totalCalls);
        $this->assertSame(2, $report->scoredCalls);
        $this->assertSame(0, $report->pendingCalls);
        $this->assertSame(2, $report->score->overall->sample);
        $this->assertSame(50.0, $report->score->overall->winRate);   // 1 of 2
        $this->assertNotEmpty($report->score->byRegime);             // regime split present
    }

    public function test_no_calls_in_window_is_an_empty_assessable_report(): void
    {
        $influencer = Influencer::create(['handle' => 'quiet', 'name' => 'Quiet One']);

        $report = app(ValidationReportBuilder::class)->build(
            $influencer,
            CarbonImmutable::parse('2026-06-01'),
            CarbonImmutable::parse('2026-06-30'),
            5,
        );

        $this->assertSame(0, $report->totalCalls);
        $this->assertSame(0, $report->score->overall->sample);
        $this->assertNull($report->score->overall->winRate);
    }
}
