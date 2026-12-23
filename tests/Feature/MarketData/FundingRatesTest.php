<?php

namespace Tests\Feature\MarketData;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FundingRatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_collected_perpetual_gets_its_funding_rate_once_a_minute(): void
    {
        Http::fake(['*' => Http::response(['ts' => 1, 'prices' => [
            'B-XAU_USDT' => ['fr' => 0.0001, 'efr' => 0.00012, 'mp' => 2650.5, 'ls' => 2650.4],
            'B-XAG_USDT' => ['fr' => -0.00005, 'mp' => 31.2],
            'B-CL_USDT' => ['ls' => 70.1],  // no funding field: reported, nothing stored
            'B-DOGE_USDT' => ['fr' => 0.0003],  // not ours: ignored
        ]])]);
        CarbonImmutable::setTestNow('2026-12-23 02:15:40');
        $this->artisan('market:funding-rates')->assertSuccessful()
            ->expectsOutputToContain('2 pairs recorded; no funding rate for B-CL_USDT, B-NATGAS_USDT, B-BTC_USDT, B-ETH_USDT');
        $this->artisan('market:funding-rates')->assertSuccessful()->expectsOutputToContain('0 pairs recorded');  // same minute: kept once
        $rows = DB::table('market_funding_rates')->orderBy('pair')->get();
        $this->assertSame(['B-XAG_USDT', 'B-XAU_USDT'], $rows->pluck('pair')->all());
        $this->assertSame('2026-12-23 02:15:00', (string) $rows[1]->captured_at);
        $this->assertEqualsWithDelta(0.0001, (float) $rows[1]->rate, 1e-12);
        $this->assertEqualsWithDelta(-0.00005, (float) $rows[0]->rate, 1e-12);
        $this->assertNull($rows[0]->estimated_rate);
        CarbonImmutable::setTestNow();
    }

    public function test_an_unreachable_venue_fails_the_run_and_writes_nothing(): void
    {
        Http::fake(['*' => Http::response('down', 503)]);
        $this->artisan('market:funding-rates')->assertFailed();
        $this->assertSame(0, DB::table('market_funding_rates')->count());
    }
}
