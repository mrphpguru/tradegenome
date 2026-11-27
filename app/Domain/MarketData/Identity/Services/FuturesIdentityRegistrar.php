<?php

namespace App\Domain\MarketData\Identity\Services;

use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Product;
use App\Domain\MarketData\Identity\Models\Underlying;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Slice 01, step 2 — populates the identity plane for per-expiry futures from the provider scrip
 * master. See docs/api-work/SLICE-01_PER_EXPIRY_FUTURES.md.
 *
 * The whole plane for this slice is under 100 rows: 3 venues, 3 schedules, 9 assets, 9 products,
 * 27 instruments, their asset roles, capabilities and provider mappings. That smallness is the
 * point — identity is cheap and should be universal; COLLECTION is the expensive thing and is
 * decided separately by policy.
 *
 * `instrument_master` is not modified. Under the frozen model it is demoted to a provider STAGING
 * table: the raw scrip import that feeds `provider_instrument_map`, never read by a product.
 *
 * Idempotent by construction — every write is keyed on a natural identity (venue code, asset symbol,
 * product code, instrument canonical_key, provider+token), so re-running reconciles rather than
 * duplicates. Safe to run every day as contracts roll.
 */
final class FuturesIdentityRegistrar
{
    /** Providers whose tokens are mapped when present. SmartAPI is the acquisition source. */
    private const PROVIDERS = ['smartapi', 'kotak', 'fyers'];

    public function __construct(
        private readonly CanonicalKeyBuilder $keys,
        private readonly PrimaryIdentityEnsurer $primaryIdentities,
        private readonly ProviderTokenClaims $claims,
    ) {}

    /**
     * @param  bool  $createPolicies  Whether a NEW product may also be given collection policies.
     *                                False is what makes this safe to schedule: identity must not
     *                                imply collection, and an unattended run that switches on
     *                                collection for a newly-configured asset decides something a
     *                                human should. Contract rolls are unaffected either way —
     *                                policies are product-scoped and existing ones are never
     *                                touched, so a new expiry inherits the policy it already had.
     * @return array<string, int> counts by entity, for the command's report
     */
    public function register(?CarbonImmutable $asOf = null, bool $dryRun = false, bool $createPolicies = true): array
    {
        $asOf ??= CarbonImmutable::now();
        $counts = ['venues' => 0, 'schedules' => 0, 'assets' => 0, 'products' => 0,
            'instruments' => 0, 'capabilities' => 0, 'mappings' => 0, 'policies' => 0, 'conflicts' => 0, 'skipped' => 0];

        $perAsset = (int) config('marketdata.futures.contracts', 3);
        $capabilities = (array) config('marketdata.futures.capabilities', []);

        // Explicit transaction rather than DB::transaction(): --dry runs the real work and then
        // rolls it back, so the reported plan is what WOULD happen, not an estimate of it.
        DB::beginTransaction();

        try {
            $this->providerCapabilities($counts);

            foreach ($this->specs() as $spec) {
                $venue = $this->venue($spec['venue'], $counts);
                $schedule = $this->schedule($spec['schedule'], $venue, $counts);
                $asset = $this->asset($spec, $counts);
                // Null for commodities: they have no primary series instrument to hang contracts
                // off. The contracts are the identity; there is no parent to link them to.
                $parent = $this->primaryIdentities->ensure($asset, $venue, $schedule, $spec['name'] ?? null);
                $product = $this->product($spec, $venue, $schedule, $asset, $capabilities, $counts, $createPolicies);

                $contracts = $this->contractsFor($spec, $asOf, $perAsset);
                if ($contracts->isEmpty()) {
                    $counts['skipped']++;

                    continue;
                }

                foreach ($contracts as $row) {
                    $instrument = $this->instrument($row, $spec, $product, $schedule, $asset, $parent?->id, $counts);
                    $this->capabilities($instrument, $capabilities, $counts);
                    $this->mapProviders($instrument, $spec, $row, $counts);
                }
            }
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $dryRun ? DB::rollBack() : DB::commit();

        return $counts;
    }

    /**
     * What each provider can actually serve. Seeded here because it is bootstrap reference data,
     * but it is NOT identity — it is what lets the control centre refuse to offer an impossible
     * configuration (a bars priority list containing Kotak, which has no historical endpoint).
     *
     * Re-seeding refreshes support flags and notes: provider entitlements genuinely change, and a
     * stale "unsupported" would hide a capability we have since acquired.
     */
    private function providerCapabilities(array &$counts): void
    {
        foreach ((array) config('marketdata.provider_capabilities', []) as $capability) {
            $key = [
                'provider' => $capability['provider'],
                'venue_code' => $capability['venue_code'] ?? '*',
                'fact_type' => $capability['fact_type'],
            ];

            $isNew = ! DB::table('provider_capabilities')->where($key)->exists();

            DB::table('provider_capabilities')->updateOrInsert($key, [
                'is_supported' => (bool) ($capability['supported'] ?? true),
                'max_history_days' => $capability['history'] ?? null,
                'is_verified' => (bool) ($capability['verified'] ?? false),
                'notes' => $capability['notes'] ?? null,
                'updated_at' => now(), 'created_at' => now(),
            ]);

            $isNew && $counts['capabilities']++;
        }
    }

    /** ≈ Venue. */
    private function venue(string $code, array &$counts): Exchange
    {
        $spec = (array) config("marketdata.futures.venues.{$code}", []);
        $venue = Exchange::firstOrNew(['code' => $code]);
        $wasNew = ! $venue->exists;

        $venue->fill([
            'name' => $spec['name'] ?? $code,
            'country' => $spec['country'] ?? null,
            'timezone' => $spec['timezone'] ?? 'UTC',
            'currency' => $spec['currency'] ?? 'INR',
            'market_group' => $spec['market_group'] ?? 'india',
            'is_active' => true,
        ])->save();

        $wasNew && $counts['venues']++;

        return $venue;
    }

    /** ≈ SessionSchedule. */
    private function schedule(string $code, Exchange $venue, array &$counts): ExchangeSegment
    {
        $spec = (array) config("marketdata.futures.schedules.{$code}", []);
        $schedule = ExchangeSegment::firstOrNew(['exchange_id' => $venue->id, 'code' => $code]);
        $wasNew = ! $schedule->exists;

        $schedule->fill([
            'name' => $spec['name'] ?? $code,
            'kind' => 'derivatives',
            'session_open' => $spec['open'] ?? null,
            'session_close' => $spec['close'] ?? null,
            'is_active' => true,
        ])->save();

        $wasNew && $counts['schedules']++;

        return $schedule;
    }

    /**
     * ≈ Asset — GLOBAL and venue-free. `exchange_segment_id` is deliberately left null: it is the
     * deprecated column from the pre-freeze model, kept only so the older acquisition backbone keeps
     * compiling. Nothing new writes it.
     */
    private function asset(array $spec, array &$counts): Underlying
    {
        $asset = Underlying::firstOrNew(['symbol' => $spec['symbol'], 'asset_class' => $spec['asset_class']]);
        $wasNew = ! $asset->exists;

        $asset->fill(['name' => $spec['name'], 'is_active' => true])->save();
        $wasNew && $counts['assets']++;

        return $asset;
    }

    private function product(
        array $spec, Exchange $venue, ExchangeSegment $schedule, Underlying $asset,
        array $capabilities, array &$counts, bool $createPolicies = true
    ): Product {
        $code = $spec['symbol'].'_FUT';
        $product = Product::firstOrNew(['exchange_id' => $venue->id, 'code' => $code]);
        $wasNew = ! $product->exists;

        $product->fill([
            'underlying_id' => $asset->id,
            'exchange_segment_id' => $schedule->id,
            'name' => $spec['name'].' Futures',
            'kind' => 'future',
            'quote_currency' => 'INR',
            'settlement' => 'cash',
            'expiry_rule' => 'monthly',
            'is_active' => true,
        ])->save();

        $wasNew && $counts['products']++;
        $createPolicies && $this->policies($product, $counts);

        // Declared capability, at the family level — never inferred from whether rows happen to exist.
        // insertOrIgnore: these are pure primary-key rows with nothing to update, and it returns the
        // number actually inserted, so the command's report counts creations rather than touches.
        DB::table('product_capabilities')->insertOrIgnore(
            array_map(fn (string $c) => ['product_id' => $product->id, 'capability' => $c], $capabilities)
        );

        return $product;
    }

    /**
     * Collection policy — an OPERATIONAL concern, seeded here only because this is the slice's
     * bootstrap path. Scoped to the PRODUCT, not the instrument: "every NIFTY_FUT contract gets m1
     * bars" is one durable row, where instrument scope would churn every month as contracts roll.
     *
     * Existing rows are never overwritten — once a human tunes a cadence or retention, a re-seed
     * must not silently revert it.
     */
    private function policies(Product $product, array &$counts): void
    {
        $precedence = json_encode((array) config('marketdata.futures.provider_precedence', ['smartapi']));

        foreach ((array) config('marketdata.futures.policies', []) as $policy) {
            $key = [
                'scope_type' => 'product', 'scope_id' => $product->id,
                'fact_type' => $policy['fact_type'], 'granularity' => $policy['granularity'] ?? null,
            ];

            if (DB::table('collection_policies')->where($key)->exists()) {
                continue;
            }

            DB::table('collection_policies')->insert($key + [
                'cadence_seconds' => $policy['cadence'] ?? null,
                'history_depth_days' => $policy['history_days'] ?? null,
                'retention_days' => null,
                'provider_precedence' => $precedence,
                'is_prospective_only' => (bool) ($policy['prospective'] ?? false),
                'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $counts['policies']++;
        }
    }

    /**
     * The nearest $limit unexpired contracts for this asset, from the provider scrip master.
     * Ordered by expiry, so index 0 is the front month — though "front month" as a CONCEPT is a
     * derived role resolved as-of a date, never stored here (domain model §3.7).
     *
     * @return Collection<int, InstrumentMaster>
     */
    /**
     * The futures markets to keep registered: every futures product the CONTROL PANEL collects (an active bars or quotes
     * policy on it — the onboard page writes these), plus the config list as the bootstrap set. A market added on the
     * panel therefore gets each new contract registered by the daily run, with no config edit (owner 27 Nov 2026:
     * "future contracts auto update and pulled without intervention, as defined in our control panel").
     *
     * @return list<array<string, mixed>>
     */
    private function specs(): array
    {
        $specs = [];
        foreach ((array) config('marketdata.futures.assets', []) as $spec) {
            $specs[$spec['symbol']] = $spec;
        }
        $panel = DB::table('products as p')
            ->join('underlyings as u', 'u.id', '=', 'p.underlying_id')
            ->join('exchanges as e', 'e.id', '=', 'p.exchange_id')
            ->join('exchange_segments as s', 's.id', '=', 'p.exchange_segment_id')
            ->where('p.kind', 'future')->where('p.is_active', true)
            ->whereExists(fn ($q) => $q->from('collection_policies as cp')->whereColumn('cp.scope_id', 'p.id')
                ->where('cp.scope_type', 'product')->where('cp.is_active', true)->whereIn('cp.fact_type', ['bars', 'quotes']))
            ->get(['u.symbol', 'u.name', 'u.asset_class', 'e.code as venue', 's.code as schedule']);
        foreach ($panel as $p) {
            $master = ['NSE' => 'NFO', 'BSE' => 'BFO', 'MCX' => 'MCX'][$p->venue] ?? null;
            if ($master === null || isset($specs[$p->symbol])) {
                continue;
            }
            $specs[$p->symbol] = ['symbol' => $p->symbol, 'name' => $p->name, 'asset_class' => $p->asset_class,
                'venue' => $p->venue, 'schedule' => $p->schedule, 'master' => ['exchange' => $master,
                    'type' => match ($p->asset_class) {
                        'index' => 'FUTIDX', 'commodity' => 'FUTCOM', default => 'FUTSTK'
                    }]];
        }

        return array_values($specs);
    }

    private function contractsFor(array $spec, CarbonImmutable $asOf, int $limit): Collection
    {
        return InstrumentMaster::query()
            ->where('source', 'smartapi')
            ->where('exchange', $spec['master']['exchange'])
            ->where('instrument_type', $spec['master']['type'])
            ->where('name', $spec['symbol'])
            ->whereDate('expiry_date', '>=', $asOf->toDateString())
            ->orderBy('expiry_date')
            ->limit($limit)
            ->get();
    }

    private function instrument(
        InstrumentMaster $row, array $spec, Product $product,
        ExchangeSegment $schedule, Underlying $asset, ?int $parentInstrumentId, array &$counts
    ): Instrument {
        $expiry = CarbonImmutable::parse($row->expiry_date)->toDateString();
        $key = $this->keys->future($spec['venue'], $spec['symbol'], $expiry);

        // Prefer natural identity (product + expiry) so a key-format change never duplicates
        // an existing numeric instrument_id — then stamp the builder key.
        $instrument = Instrument::query()
            ->where('product_id', $product->id)
            ->where('kind', Instrument::KIND_FUTURE)
            ->whereDate('expiry_date', $expiry)
            ->first()
            ?? Instrument::firstOrNew(['canonical_key' => $key]);
        $wasNew = ! $instrument->exists;

        $instrument->fill([
            'canonical_key' => $key,
            'underlying_id' => $asset->id,
            'product_id' => $product->id,
            'exchange_segment_id' => $schedule->id,
            'kind' => Instrument::KIND_FUTURE,
            'symbol' => $row->symbol,
            'display_name' => $spec['name'].' '.CarbonImmutable::parse($expiry)->format('M Y').' FUT',
            'expiry_date' => $expiry,
            'lot_size' => $row->lot_size,
            'settles_against_instrument_id' => $parentInstrumentId,
            // tick_size is intentionally NOT copied: the scrip master reports it in an unverified
            // unit (NIFTY reads 10, BANKNIFTY 20 — plausible as paise, not confirmed). Persisting a
            // number whose unit we cannot state would be worse than leaving it null, and nothing in
            // this slice consumes it. Resolve against contract specs before populating.
            'first_seen' => $instrument->first_seen ?? now()->toDateString(),
            'last_seen' => now()->toDateString(),
            'is_active' => true,
        ])->save();

        $wasNew && $counts['instruments']++;

        // Asset role. Futures carry `base` only; the plural/role shape exists for FX and crypto
        // pairs (EUR/USD is base EUR + quote USD), which a single underlying_id cannot express.
        DB::table('instrument_assets')->updateOrInsert(
            ['instrument_id' => $instrument->id, 'role' => 'base', 'ordinal' => 0],
            ['underlying_id' => $asset->id]
        );

        return $instrument;
    }

    /**
     * Resolved capability, per instrument. Regenerated from the product's declared set — capability
     * is DECLARED, never discovered, so a consumer can distinguish "this instrument never has depth"
     * from "we don't collect it" from "the feed is down".
     *
     * @param  list<string>  $capabilities
     */
    private function capabilities(Instrument $instrument, array $capabilities, array &$counts): void
    {
        $counts['capabilities'] += DB::table('instrument_capabilities')->insertOrIgnore(
            array_map(fn (string $c) => ['instrument_id' => $instrument->id, 'capability' => $c], $capabilities)
        );
    }

    /**
     * The ONLY place broker symbology is allowed to live. A provider is mapped when its scrip master
     * holds a matching contract; a provider that doesn't list it simply has no row, which is how the
     * model expresses "this provider can't serve this instrument".
     */
    private function mapProviders(Instrument $instrument, array $spec, InstrumentMaster $smartApiRow, array &$counts): void
    {
        foreach (self::PROVIDERS as $provider) {
            $row = $provider === 'smartapi'
                ? $smartApiRow
                : $this->providerRowFor($provider, $spec, $instrument->expiry_date);

            if ($row === null) {
                continue;
            }

            // A provider token identifies exactly one instrument, and the table enforces that. If
            // the token is already claimed by a DIFFERENT instrument, skip and report rather than
            // fail the whole seed or silently steal the mapping — the conflict is a data question
            // for a human, not something a bootstrap should decide.
            //
            // This is not hypothetical: the earlier P1 bootstrap mapped CRUDEOIL's CONTINUOUS
            // instrument to the front contract's token. Under the frozen model a continuous series
            // is a projection and owns no token, so the two models genuinely disagree about who
            // that token belongs to.
            $claimant = $this->claims->free($provider, (string) $row->instrument_token, (int) $instrument->id);  // releases a token held by an expired contract

            if ($claimant !== null && (int) $claimant !== (int) $instrument->id) {
                $counts['conflicts']++;
                Log::warning('Provider token already mapped to a different instrument — skipped', [
                    'provider' => $provider,
                    'token' => (string) $row->instrument_token,
                    'wanted_by' => $instrument->canonical_key,
                    'held_by_instrument_id' => (int) $claimant,
                ]);

                continue;
            }

            $key = ['provider' => $provider, 'instrument_id' => $instrument->id];
            $isNew = ! DB::table('provider_instrument_map')->where($key)->exists();

            DB::table('provider_instrument_map')->updateOrInsert($key, [
                'provider_token' => (string) $row->instrument_token,
                'provider_symbol' => $row->symbol,
                'provider_segment' => $row->exchange,
                'parent_tg_id' => $this->primaryIdentities->parentTgIdForInstrument($instrument),
                'is_active' => true,
                'last_verified_at' => now(),
                'updated_at' => now(),
                'created_at' => now(),
            ]);

            $isNew && $counts['mappings']++;
        }
    }

    private function providerRowFor(string $provider, array $spec, mixed $expiry): ?InstrumentMaster
    {
        return InstrumentMaster::query()
            ->where('source', $provider)
            ->where('name', $spec['symbol'])
            ->whereIn('instrument_type', ['FUTIDX', 'FUTCOM', 'FUTSTK'])
            ->whereDate('expiry_date', CarbonImmutable::parse($expiry)->toDateString())
            ->first();
    }
}
