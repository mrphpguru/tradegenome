<?php

namespace Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** docs/api-work/17 Z1: the Feed Guard's expected plan comes from the same catalog + sessions the capture uses. */
class FeedPlanCommandTest extends TestCase
{
    use RefreshDatabase;

    private function policy(string $name, string $session, int $expiries, bool $live = true): void
    {
        DB::table('collection_policies')->insert([
            'scope_type' => 'product', 'scope_id' => 1, 'fact_type' => 'option_chain', 'granularity' => null,
            'selector' => json_encode(['capture' => ['name' => $name, 'session' => $session, 'opt' => 'nse_fo', 'expiry_count' => $expiries]]),
            'cadence_seconds' => 60, 'provider_precedence' => json_encode(['kotak', 'smartapi']),
            'is_prospective_only' => true, 'is_active' => true, 'live_enabled' => $live,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_only_scheduled_runs_and_live_policies_are_expected_with_their_hours(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-11-25 08:00:00');   // a normal trading day (24 Nov is a holiday)
        config(['marketdata.capture.session_providers' => ['nse' => 'kotak', 'mcx' => 'smartapi']]);
        $this->policy('NIFTY', 'nse', 3);
        $this->policy('RELIANCE', 'nse_stk', 1);      // its run is not scheduled → not collected → not expected
        $this->policy('BANKNIFTY', 'nse', 1, false);  // switched off

        Artisan::call('market:feed-plan');
        $plan = json_decode(trim(Artisan::output()), true);

        $this->assertSame([['name' => 'NIFTY', 'run' => 'nse', 'segment' => 'nse_fo', 'expiry_count' => 3]], $plan['items']);
        $this->assertSame(['provider' => 'kotak', 'open' => '09:15', 'close' => '15:30', 'timezone' => 'Asia/Kolkata', 'closed' => false, 'holiday' => null], $plan['runs']['nse']);
        $this->assertSame('09:00', $plan['runs']['mcx']['open']);
        $this->assertSame(['smartapi', 'kotak', 'fyers'], $plan['usage']['providers']);
        $this->assertEquals(50, $plan['usage']['limits']['fyers']['per_minute']['value']);  // doc 17 Z2: declared limits travel too
    }
}
