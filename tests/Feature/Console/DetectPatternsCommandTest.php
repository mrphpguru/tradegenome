<?php

namespace Tests\Feature\Console;

use App\Domain\MarketData\Models\OptionChainCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The nightly run only re-reads the newest days (24 Nov 2026: the full re-scan took 7 h 50 m and 3.2 GB). */
class DetectPatternsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_days_limits_the_run_to_the_newest_trade_dates(): void
    {
        config(['marketdata.capture.underlyings' => [['name' => 'GOLD']]]);
        foreach (['2026-11-19', '2026-11-20', '2026-11-23', '2026-11-24'] as $d) {
            $c = OptionChainCapture::create(['underlying' => 'GOLD', 'exchange' => 'mcx_fo', 'expiry_date' => '2026-11-27',
                'captured_at' => "{$d} 04:00:00", 'source' => 'bhavcopy', 'leg_count' => 0, 'status' => 'ok']);
            DB::table('option_chain_daily_baselines')->insert(['instrument' => 'GOLD', 'trade_date' => $d, 'capture_id' => $c->id,
                'captured_at' => "{$d} 04:00:00", 'created_at' => now(), 'updated_at' => now()]);
        }
        $asked = function (string $cmd): array {
            $dates = [];
            DB::listen(function ($q) use (&$dates) {
                if (str_contains($q->sql, 'option_chain_captures') && str_contains($q->sql, 'captured_at')) {
                    foreach ($q->bindings as $b) {
                        if (is_string($b) && preg_match('/^2026-11-\d\d$/', $b)) {
                            $dates[] = $b;
                        }
                    }
                }
            });
            $this->artisan($cmd)->assertSuccessful();

            return array_values(array_unique($dates));
        };

        $this->assertSame(['2026-11-24', '2026-11-23'], $asked('market:detect-patterns --days=2'));
    }
}
