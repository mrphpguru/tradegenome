<?php

namespace Tests\Feature\Domain\MarketData\Identity;

use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Underlying;
use App\Domain\MarketData\Identity\Services\PrimaryIdentityEnsurer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PrimaryIdentityEnsurerTest extends TestCase
{
    use RefreshDatabase;

    public function test_ensure_creates_index_identity_and_is_idempotent(): void
    {
        [$venue, $schedule, $asset] = $this->seedIndexUnderlying('FINNIFTY');

        $ensurer = app(PrimaryIdentityEnsurer::class);
        $first = $ensurer->ensure($asset, $venue, $schedule, 'Nifty Fin Svc');
        $second = $ensurer->ensure($asset, $venue, $schedule, 'Nifty Fin Svc');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(Instrument::KIND_INDEX, $first->kind);
        $this->assertSame('NSE:FINNIFTY:INDEX', $first->canonical_key);
        $this->assertSame(1, Instrument::query()->where('underlying_id', $asset->id)->count());
    }

    public function test_ensure_missing_for_collecting_leaves_retired_continuous_inactive(): void
    {
        $venue = Exchange::query()->firstOrCreate(
            ['code' => 'MCX'],
            ['name' => 'MCX', 'country' => 'IN', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR', 'market_group' => 'india', 'is_active' => true],
        );
        $schedule = ExchangeSegment::query()->firstOrCreate(
            ['code' => 'MCX_FO'],
            ['exchange_id' => $venue->id, 'name' => 'MCX_FO', 'kind' => 'derivatives', 'session_open' => '09:00', 'session_close' => '23:30', 'is_active' => true],
        );
        $asset = Underlying::query()->create([
            'symbol' => 'SILVER', 'asset_class' => 'commodity', 'name' => 'Silver', 'is_active' => true,
        ]);
        $productId = DB::table('products')->insertGetId([
            'exchange_id' => $venue->id,
            'exchange_segment_id' => $schedule->id,
            'underlying_id' => $asset->id,
            'code' => 'SILVER_FUT',
            'name' => 'Silver Futures',
            'kind' => 'future',
            'quote_currency' => 'INR',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('collection_policies')->insert([
            'scope_type' => 'product',
            'scope_id' => $productId,
            'fact_type' => 'bars',
            'provider_precedence' => json_encode(['smartapi']),
            'is_active' => true,
            'live_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $contId = DB::table('instruments')->insertGetId([
            'underlying_id' => $asset->id,
            'product_id' => null,
            'exchange_segment_id' => $schedule->id,
            'kind' => 'continuous_future',
            'symbol' => 'SILVER!1',
            'canonical_key' => 'MCX:SILVER:CONT',
            'is_active' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(PrimaryIdentityEnsurer::class)->ensureMissingForCollecting();

        // A retired continuous_future row stays retired. Healing used to reactivate it, which is
        // how migration 2026_07_29_110000's deactivation kept getting undone — the placeholder
        // came back, holding no observed bars, and symbols resolved to it instead of their
        // dated contracts.
        $this->assertFalse(
            (bool) DB::table('instruments')->where('id', $contId)->value('is_active'),
            'a retired continuous_future must never be reactivated',
        );
    }

    public function test_backfill_stamps_null_parents_on_futures(): void
    {
        [$venue, $schedule, $asset] = $this->seedIndexUnderlying('MIDCPNIFTY');
        $parent = app(PrimaryIdentityEnsurer::class)->ensure($asset, $venue, $schedule, 'Nifty Mid Sel');

        $productId = DB::table('products')->insertGetId([
            'exchange_id' => $venue->id,
            'exchange_segment_id' => $schedule->id,
            'underlying_id' => $asset->id,
            'code' => 'MIDCPNIFTY_FUT',
            'name' => 'Midcp Futures',
            'kind' => 'future',
            'quote_currency' => 'INR',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $futId = DB::table('instruments')->insertGetId([
            'underlying_id' => $asset->id,
            'product_id' => $productId,
            'exchange_segment_id' => $schedule->id,
            'kind' => 'future',
            'symbol' => 'MIDCPNIFTY26AUGFUT',
            'canonical_key' => 'NSE:MIDCPNIFTY:FUT:20260825',
            'expiry_date' => '2026-08-25',
            'settles_against_instrument_id' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $updated = app(PrimaryIdentityEnsurer::class)->backfillMissingParents();

        $this->assertGreaterThanOrEqual(1, $updated);
        $this->assertSame(
            $parent->id,
            (int) DB::table('instruments')->where('id', $futId)->value('settles_against_instrument_id'),
        );
    }

    public function test_commodity_option_parents_to_same_expiry_future(): void
    {
        $venue = Exchange::query()->firstOrCreate(
            ['code' => 'MCX'],
            ['name' => 'MCX', 'country' => 'IN', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR', 'market_group' => 'india', 'is_active' => true],
        );
        $schedule = ExchangeSegment::query()->firstOrCreate(
            ['code' => 'MCX_FO'],
            ['exchange_id' => $venue->id, 'name' => 'MCX_FO', 'kind' => 'derivatives', 'session_open' => '09:00', 'session_close' => '23:30', 'is_active' => true],
        );
        $asset = Underlying::query()->create([
            'symbol' => 'GOLD', 'asset_class' => 'commodity', 'name' => 'Gold', 'is_active' => true,
        ]);
        // A commodity has NO primary series instrument — no cash index, no spot, and the retired
        // continuous_future is no longer minted. Its identity is the dated contracts.
        $this->assertNull(app(PrimaryIdentityEnsurer::class)->ensure($asset, $venue, $schedule, 'Gold'));

        $futId = DB::table('instruments')->insertGetId([
            'underlying_id' => $asset->id,
            'product_id' => null,
            'exchange_segment_id' => $schedule->id,
            'kind' => 'future',
            'symbol' => 'GOLD26AUGFUT',
            'canonical_key' => 'MCX:GOLD:FUT:20260805',
            'expiry_date' => '2026-08-05',
            'settles_against_instrument_id' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $parentId = app(PrimaryIdentityEnsurer::class)->parentIdFor(
            $asset,
            Instrument::KIND_OPTION,
            '2026-08-05',
        );

        $this->assertSame($futId, $parentId);
    }

    public function test_backfill_stamps_parent_tg_id_on_provider_map(): void
    {
        [$venue, $schedule, $asset] = $this->seedIndexUnderlying('FINNIFTY');
        $parent = app(PrimaryIdentityEnsurer::class)->ensure($asset, $venue, $schedule, 'Nifty Fin');

        $futId = DB::table('instruments')->insertGetId([
            'underlying_id' => $asset->id,
            'product_id' => null,
            'exchange_segment_id' => $schedule->id,
            'kind' => 'future',
            'symbol' => 'FINNIFTY26AUGFUT',
            'canonical_key' => 'NSE:FINNIFTY:FUT:20260825',
            'expiry_date' => '2026-08-25',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $mapId = DB::table('provider_instrument_map')->insertGetId([
            'instrument_id' => $futId,
            'provider' => 'smartapi',
            'provider_token' => '999001',
            'parent_tg_id' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $updated = app(PrimaryIdentityEnsurer::class)->backfillMissingMapParents();

        $this->assertGreaterThanOrEqual(1, $updated);
        $this->assertSame(
            $parent->id,
            (int) DB::table('provider_instrument_map')->where('id', $mapId)->value('parent_tg_id'),
        );
    }

    /** @return array{0: Exchange, 1: ExchangeSegment, 2: Underlying} */
    private function seedIndexUnderlying(string $symbol): array
    {
        $venue = Exchange::query()->firstOrCreate(
            ['code' => 'NSE'],
            ['name' => 'NSE', 'country' => 'IN', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR', 'market_group' => 'india', 'is_active' => true],
        );
        $schedule = ExchangeSegment::query()->firstOrCreate(
            ['code' => 'NSE_FO'],
            ['exchange_id' => $venue->id, 'name' => 'NSE_FO', 'kind' => 'derivatives', 'session_open' => '09:15', 'session_close' => '15:30', 'is_active' => true],
        );
        $asset = Underlying::query()->create([
            'symbol' => $symbol, 'asset_class' => 'index', 'name' => $symbol, 'is_active' => true,
        ]);

        return [$venue, $schedule, $asset];
    }
}
