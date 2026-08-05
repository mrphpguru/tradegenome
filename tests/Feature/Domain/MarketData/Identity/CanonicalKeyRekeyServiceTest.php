<?php

namespace Tests\Feature\Domain\MarketData\Identity;

use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Product;
use App\Domain\MarketData\Identity\Models\Underlying;
use App\Domain\MarketData\Identity\Services\CanonicalKeyBuilder;
use App\Domain\MarketData\Identity\Services\CanonicalKeyRekeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class CanonicalKeyRekeyServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_manifest_and_apply_preserves_numeric_ids(): void
    {
        [$nifty, $fut, $cont] = $this->seedLegacyMixedKeys();

        $rekey = app(CanonicalKeyRekeyService::class);
        $manifest = $rekey->manifest();
        $gate = $rekey->validate($manifest);

        $this->assertTrue($gate['ok'], implode('; ', $gate['errors']));
        $this->assertCount(3, $manifest);

        $byId = collect($manifest)->keyBy('instrument_id');
        $this->assertSame('NSE:NIFTY:INDEX', $byId[$nifty->id]['proposed_canonical_key']);
        $this->assertSame('NSE:NIFTY:FUT:20260825', $byId[$fut->id]['proposed_canonical_key']);
        $this->assertSame('MCX:CRUDEOIL:CONT', $byId[$cont->id]['proposed_canonical_key']);

        $dry = $rekey->apply($manifest, dryRun: true);
        $this->assertSame(3, $dry['updated']);
        $this->assertSame('NSE_IDX|NIFTY|spot', $nifty->fresh()->canonical_key);

        $applied = $rekey->apply($manifest, dryRun: false);
        $this->assertSame(3, $applied['updated']);
        $this->assertSame($nifty->id, Instrument::where('canonical_key', 'NSE:NIFTY:INDEX')->value('id'));
        $this->assertSame($fut->id, Instrument::where('canonical_key', 'NSE:NIFTY:FUT:20260825')->value('id'));
        $this->assertSame($cont->id, Instrument::where('canonical_key', 'MCX:CRUDEOIL:CONT')->value('id'));
        $this->assertSame(3, Instrument::count());
    }

    public function test_validation_rejects_proposed_key_owned_by_other_id(): void
    {
        [$nifty] = $this->seedLegacyMixedKeys();
        Instrument::query()->where('id', '!=', $nifty->id)->delete();

        // Plant a competing row already on the target key.
        $segment = ExchangeSegment::first();
        $other = Instrument::create([
            'exchange_segment_id' => $segment->id,
            'kind' => Instrument::KIND_INDEX,
            'symbol' => 'OTHER',
            'canonical_key' => 'NSE:NIFTY:INDEX',
            'is_active' => true,
        ]);

        $manifest = [[
            'instrument_id' => $nifty->id,
            'old_canonical_key' => $nifty->canonical_key,
            'proposed_canonical_key' => 'NSE:NIFTY:INDEX',
            'kind' => 'index',
            'product_id' => null,
            'active' => true,
            'changed' => true,
        ]];

        $gate = app(CanonicalKeyRekeyService::class)->validate($manifest);
        $this->assertFalse($gate['ok']);
        $this->assertStringContainsString((string) $other->id, $gate['errors'][0]);
    }

    public function test_artisan_dry_run_does_not_write(): void
    {
        $this->seedLegacyMixedKeys();
        Artisan::call('market:rekey-canonical-keys');
        $this->assertSame(1, Instrument::where('canonical_key', 'NSE_IDX|NIFTY|spot')->count());
        $this->assertSame(0, Instrument::where('canonical_key', 'NSE:NIFTY:INDEX')->count());
    }

    public function test_registry_and_builder_agree(): void
    {
        $registry = app(\App\Domain\MarketData\Identity\Services\InstrumentRegistry::class);
        $keys = app(CanonicalKeyBuilder::class);

        $this->assertSame(
            $keys->index('NSE', 'NIFTY'),
            $registry->canonicalKey('NSE_IDX', 'NIFTY', Instrument::KIND_INDEX),
        );
        $this->assertSame(
            $keys->future('NSE', 'NIFTY', '2026-08-25'),
            $registry->canonicalKey('NSE_FO', 'NIFTY', Instrument::KIND_FUTURE, '2026-08-25'),
        );
    }

    /** @return list<Instrument> */
    private function seedLegacyMixedKeys(): array
    {
        $nse = Exchange::create(['code' => 'NSE', 'name' => 'NSE']);
        $mcx = Exchange::create(['code' => 'MCX', 'name' => 'MCX']);
        $nseIdx = ExchangeSegment::create([
            'exchange_id' => $nse->id, 'code' => 'NSE_IDX', 'name' => 'NSE Index', 'kind' => 'index',
            'session_open' => '09:15:00', 'session_close' => '15:30:00',
        ]);
        $nseFo = ExchangeSegment::create([
            'exchange_id' => $nse->id, 'code' => 'NSE_FO', 'name' => 'NSE FO', 'kind' => 'derivatives',
            'session_open' => '09:15:00', 'session_close' => '15:30:00',
        ]);
        $mcxFut = ExchangeSegment::create([
            'exchange_id' => $mcx->id, 'code' => 'MCX_FUT', 'name' => 'MCX Fut', 'kind' => 'derivatives',
            'session_open' => '09:00:00', 'session_close' => '23:30:00',
        ]);

        $niftyU = Underlying::create([
            'exchange_segment_id' => $nseIdx->id, 'symbol' => 'NIFTY', 'asset_class' => 'index', 'name' => 'NIFTY',
        ]);
        $crudeU = Underlying::create([
            'exchange_segment_id' => $mcxFut->id, 'symbol' => 'CRUDEOIL', 'asset_class' => 'commodity', 'name' => 'Crude',
        ]);

        $product = Product::create([
            'exchange_id' => $nse->id, 'code' => 'NIFTY_FUT', 'underlying_id' => $niftyU->id,
            'exchange_segment_id' => $nseFo->id, 'name' => 'NIFTY Futures', 'kind' => 'future',
            'quote_currency' => 'INR', 'is_active' => true,
        ]);

        $nifty = Instrument::create([
            'underlying_id' => $niftyU->id, 'exchange_segment_id' => $nseIdx->id,
            'kind' => Instrument::KIND_INDEX, 'symbol' => 'NIFTY',
            'canonical_key' => 'NSE_IDX|NIFTY|spot', 'is_active' => true,
        ]);
        $fut = Instrument::create([
            'underlying_id' => $niftyU->id, 'product_id' => $product->id, 'exchange_segment_id' => $nseFo->id,
            'kind' => Instrument::KIND_FUTURE, 'symbol' => 'NIFTY25AUG26FUT',
            'canonical_key' => 'NSE:NIFTY:FUT:2026-08-25', 'expiry_date' => '2026-08-25', 'is_active' => true,
        ]);
        $cont = Instrument::create([
            'underlying_id' => $crudeU->id, 'exchange_segment_id' => $mcxFut->id,
            'kind' => Instrument::KIND_CONTINUOUS_FUTURE, 'symbol' => 'CRUDEOIL!1',
            'canonical_key' => 'MCX_FUT|CRUDEOIL|continuous', 'is_active' => false,
        ]);

        return [$nifty, $fut, $cont];
    }
}
