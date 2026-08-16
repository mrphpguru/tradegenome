<?php

namespace Tests\Feature\Domain\MarketData\MarketServices;

use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Product;
use App\Domain\MarketData\MarketServices\PriceBasis;
use App\Domain\MarketData\MarketServices\PriceBasisResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

/**
 * The declared price basis decides which series a symbol means — always, and regardless of where
 * the data happens to be.
 *
 * PB-1 (no implicit fallback) and PB-2 (explicit as-of) are the two invariants; every test here
 * exists to make one of them fail loudly if it is ever relaxed.
 */
class PriceBasisResolverTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalInstrument;

    private PriceBasisResolver $resolver;

    private CarbonImmutable $asOf;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = $this->app->make(PriceBasisResolver::class);
        $this->asOf = CarbonImmutable::parse('2026-08-13 04:00:00', 'UTC');
    }

    /** A · B · the index-declared symbols resolve to their index instrument. */
    public function test_index_symbols_resolve_to_the_index_instrument(): void
    {
        foreach (['NIFTY', 'SENSEX'] as $symbol) {
            $this->seedCanonicalInstrument($symbol);

            $this->assertSame(PriceBasis::Index, $this->resolver->basisFor($symbol));
            $this->assertSame($symbol, $this->resolver->resolve($symbol, $this->asOf)?->symbol);
            $this->assertSame(Instrument::KIND_INDEX, $this->resolver->resolve($symbol, $this->asOf)?->kind);
        }
    }

    /**
     * C · D · E · the load-bearing one: an index-declared symbol with NO index bars, whose futures
     * are full of data, still resolves to the index.
     */
    public function test_index_symbols_never_fall_back_to_futures_when_the_index_is_empty(): void
    {
        foreach (['BANKNIFTY', 'FINNIFTY', 'MIDCPNIFTY'] as $symbol) {
            $index = $this->seedCanonicalInstrument($symbol);
            $this->seedFuture($symbol, $index, '2026-08-25');

            $resolved = $this->resolver->resolve($symbol, $this->asOf);

            $this->assertSame(PriceBasis::Index, $this->resolver->basisFor($symbol));
            $this->assertSame($index->id, $resolved?->id, "{$symbol} must resolve to its index");
            $this->assertSame(Instrument::KIND_INDEX, $resolved?->kind, "{$symbol} must not become a future");
        }
    }

    /** F · G · H · I · commodities resolve to the dated front-month contract. */
    public function test_commodity_symbols_resolve_to_the_front_month_dated_contract(): void
    {
        foreach (['NATURALGAS', 'CRUDEOIL', 'GOLD', 'SILVER'] as $symbol) {
            $near = $this->seedCommodityFutures($symbol, ['2026-08-26', '2026-09-25']);

            $resolved = $this->resolver->resolve($symbol, $this->asOf);

            $this->assertSame(PriceBasis::FrontMonthFuture, $this->resolver->basisFor($symbol));
            $this->assertSame($near->id, $resolved?->id, "{$symbol} must resolve to the nearest live contract");
            $this->assertSame(Instrument::KIND_FUTURE, $resolved?->kind);
        }
    }

    /** K · L · the same symbol resolves to DIFFERENT contracts at different as-of dates. */
    public function test_front_month_is_resolved_by_as_of_date(): void
    {
        $this->seedCommodityFutures('GOLD', ['2026-08-05', '2026-10-05']);

        $inJuly = $this->resolver->resolve('GOLD', CarbonImmutable::parse('2026-08-01 04:00:00', 'UTC'));
        $inAugust = $this->resolver->resolve('GOLD', CarbonImmutable::parse('2026-08-13 04:00:00', 'UTC'));

        $this->assertSame('2026-08-05', $inJuly?->expiry_date->toDateString());
        $this->assertSame('2026-10-05', $inAugust?->expiry_date->toDateString(), 'the near contract expired');
        $this->assertNotSame($inJuly?->id, $inAugust?->id);
    }

    /** K · deterministic: the same as-of always gives the same contract. */
    public function test_front_month_resolution_is_deterministic(): void
    {
        $this->seedCommodityFutures('CRUDEOIL', ['2026-08-19', '2026-09-21']);

        $this->assertSame(
            $this->resolver->resolve('CRUDEOIL', $this->asOf)?->id,
            $this->resolver->resolve('CRUDEOIL', $this->asOf)?->id,
        );
    }

    /** A continuous_future row is never resolved to, even if one exists. */
    public function test_a_continuous_future_row_is_never_resolved(): void
    {
        $index = $this->seedCanonicalInstrument('CRUDEOIL', Instrument::KIND_INDEX, 'MCX_FUT', 'MCX', 'commodity');
        Instrument::create([
            'canonical_key' => 'MCX:CRUDEOIL:CONT',
            'underlying_id' => $index->underlying_id,
            'exchange_segment_id' => $index->exchange_segment_id,
            'kind' => Instrument::KIND_CONTINUOUS_FUTURE,
            'symbol' => 'CRUDEOIL!1',
            'is_active' => true,
        ]);

        // Declared front_month_future, but no dated contracts exist → null, never the CONT row.
        $this->assertNull($this->resolver->resolve('CRUDEOIL', $this->asOf));
    }

    /** An undeclared symbol resolves to its primary series and can never reach a future. */
    public function test_an_undeclared_symbol_resolves_to_its_primary_series_only(): void
    {
        config()->set('structure.price_basis.symbols', []);
        $index = $this->seedCanonicalInstrument('BANKNIFTY');
        $this->seedFuture('BANKNIFTY', $index, '2026-08-25');

        $resolved = $this->resolver->resolve('BANKNIFTY', $this->asOf);

        $this->assertNull($this->resolver->basisFor('BANKNIFTY'));
        $this->assertSame($index->id, $resolved?->id);
        $this->assertNotSame(Instrument::KIND_FUTURE, $resolved?->kind);
    }

    /** The basis version is exposed so facts can be stamped with the series they describe. */
    public function test_the_basis_version_is_readable(): void
    {
        $this->assertSame('1', $this->resolver->basisVersion());
    }

    private function seedFuture(string $symbol, Instrument $parent, string $expiry): Instrument
    {
        return Instrument::create([
            'canonical_key' => 'NSE:'.$symbol.':FUT:'.str_replace('-', '', $expiry),
            'underlying_id' => $parent->underlying_id,
            'exchange_segment_id' => $parent->exchange_segment_id,
            'kind' => Instrument::KIND_FUTURE,
            'symbol' => $symbol,
            'expiry_date' => $expiry,
            'is_active' => true,
        ]);
    }

    /**
     * A commodity futures PRODUCT plus its dated contracts — front month is resolved through the
     * product ladder, so the product row is what makes the symbol resolvable at all.
     *
     * @param  list<string>  $expiries  ascending
     */
    private function seedCommodityFutures(string $symbol, array $expiries): Instrument
    {
        $base = $this->seedCanonicalInstrument($symbol, Instrument::KIND_INDEX, 'MCX_FUT', 'MCX', 'commodity');

        $product = Product::create([
            'exchange_id' => DB::table('exchange_segments')->where('id', $base->exchange_segment_id)->value('exchange_id'),
            'underlying_id' => $base->underlying_id,
            'exchange_segment_id' => $base->exchange_segment_id,
            'code' => $symbol.'_FUT',
            'name' => $symbol.' Futures',
            'kind' => 'future',
            'is_active' => true,
        ]);

        $first = null;
        foreach ($expiries as $expiry) {
            $i = Instrument::create([
                'canonical_key' => 'MCX:'.$symbol.':FUT:'.str_replace('-', '', $expiry),
                'underlying_id' => $base->underlying_id,
                'product_id' => $product->id,
                'exchange_segment_id' => $base->exchange_segment_id,
                'kind' => Instrument::KIND_FUTURE,
                'symbol' => $symbol,
                'expiry_date' => $expiry,
                'is_active' => true,
            ]);
            $first ??= $i;
        }

        return $first;
    }
}
