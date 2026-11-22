<?php

namespace Tests\Feature\Domain\MarketData\Identity;

use App\Console\Commands\OnboardCoinDcxCommand;
use App\Domain\MarketData\Identity\Models\Instrument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** CoinDCX as one more venue (docs/api-work/14 P1): identity from the shared contract, nothing collected. */
class OnboardCoinDcxCommandTest extends TestCase
{
    use RefreshDatabase;

    private function contract(): array
    {
        return json_decode((string) file_get_contents(base_path(OnboardCoinDcxCommand::CONTRACT)), true);
    }

    public function test_every_contract_market_becomes_a_perpetual_instrument_mapped_to_coindcx(): void
    {
        $this->artisan('marketdata:onboard-coindcx')->assertSuccessful();
        $this->artisan('marketdata:onboard-coindcx')->assertSuccessful(); // idempotent

        $markets = $this->contract()['markets'];
        $this->assertSame(1, DB::table('exchanges')->where('code', 'COINDCX')->count());
        $this->assertSame(count($markets), Instrument::query()->where('kind', Instrument::KIND_PERPETUAL)->count());

        foreach ($markets as $m) {
            $instrument = Instrument::query()->where('canonical_key', "COINDCX:{$m['symbol']}:PERP")->firstOrFail();
            $this->assertSame($m['tick'], rtrim(rtrim((string) $instrument->tick_size, '0'), '.') ?: '0', $m['key']);
            $this->assertNull($instrument->expiry_date);
            $map = DB::table('provider_instrument_map')->where('instrument_id', $instrument->id)->where('provider', 'coindcx')->sole();
            $this->assertSame($m['pair'], $map->provider_symbol);
            $this->assertSame(1, DB::table('provider_instrument_map')->where('instrument_id', $instrument->id)->count());
        }
    }

    public function test_nothing_is_collected_and_indian_venues_are_never_asked(): void
    {
        $this->artisan('marketdata:onboard-coindcx')->assertSuccessful();

        $policies = DB::table('collection_policies')->whereJsonContains('provider_precedence', 'coindcx')->get();
        $this->assertCount(count($this->contract()['markets']), $policies);
        $this->assertTrue($policies->every(fn ($p) => ! $p->live_enabled && ! $p->backfill_enabled));

        $cap = fn (string $venue, string $fact) => DB::table('provider_capabilities')
            ->where(['provider' => 'coindcx', 'venue_code' => $venue, 'fact_type' => $fact])->value('is_supported');
        $this->assertSame(1, (int) $cap('COINDCX', 'bars'));
        foreach (['NSE', 'BSE', 'MCX'] as $venue) {
            $this->assertSame(0, (int) $cap($venue, 'bars'));
        }
    }
}
