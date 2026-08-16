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
 * Registers a canonical identity for every option contract we have actually OBSERVED.
 *
 * Identity, collection and research are three independent things, and this class is only the first.
 * It records what exists. It does not decide what is collected (policy does) or what is researched
 * (a strategy does), and it must never be shaped by either — an ATM window or a front-expiry rule
 * here would mean a condor, a ratio spread or a far OTM hedge could not be researched tomorrow on
 * contracts the platform demonstrably captured today.
 *
 * Source of truth for which contracts exist: distinct tuples from option_chain_captures ×
 * option_chain_strikes. Never instrument_master, which lists the exchange's whole world rather than
 * our observations.
 *
 * What it validates and refuses — never repairs, because a guessed correction becomes a contract
 * that looks real forever: an unsupported underlying, an impossible expiry, a corrupt strike.
 * Provider tokens are mapped only when unambiguous; an identity with no provider is a valid and
 * expected outcome. Creates no collection policies and schedules nothing.
 */
final class OptionIdentityRegistrar
{
    private const PROVIDERS = ['smartapi', 'kotak', 'fyers'];

    /** Capture exchange → provider master exchange spellings. */
    private const MASTER_EXCHANGES = [
        'nse_fo' => ['nse_fo', 'NFO'],
        'bse_fo' => ['bse_fo', 'BFO'],
        'mcx_fo' => ['mcx_fo', 'MCX'],
    ];

    private const OPTION_TYPES = ['OPTIDX', 'OPTSTK', 'OPTFUT', 'OPTCOM', 'CE', 'PE'];

    public function __construct(
        private readonly CanonicalKeyBuilder $keys,
        private readonly PrimaryIdentityEnsurer $primaryIdentities,
    ) {}

    /**
     * @param  list<string>|null  $onlyUnderlyings  uppercase symbols; null = all with history
     * @return array{
     *   assets:int, products:int, instruments:int, mappings:int,
     *   canonical_only:int, ambiguous:int, contracts:int, skipped:int
     * }
     */
    public function register(bool $dryRun = false, ?array $onlyUnderlyings = null): array
    {
        $only = $onlyUnderlyings === null
            ? null
            : array_values(array_unique(array_map(fn ($s) => strtoupper(trim((string) $s)), $onlyUnderlyings)));

        // Enumerate outside the write transaction — scanning strike history must not hold row locks
        // for the duration of identity upserts.
        return $this->registerObservedContracts($this->enumerateContractsFromHistory($only), $dryRun);
    }

    /**
     * Register identities for a set of observed contracts.
     *
     * The one validated path into the identity plane, shared by the historical recovery scan and by
     * live capture. Two callers, one definition of what a valid contract is — the alternative is a
     * live path that admits something the recovery path would have refused, and no way to tell
     * which rows came from which.
     *
     * @param  iterable<object{exchange:string,underlying:string,expiry_date:string,strike:mixed}>  $contracts
     * @return array<string, int>
     */
    public function registerObservedContracts(iterable $contracts, bool $dryRun = false): array
    {
        $counts = [
            'assets' => 0,
            'products' => 0,
            'instruments' => 0,
            'mappings' => 0,
            'canonical_only' => 0,
            'ambiguous' => 0,
            'contracts' => 0,
            'skipped' => 0,
            'beyond_horizon' => 0,
            'invalid_strike' => 0,
        ];

        $contracts = is_array($contracts) ? collect($contracts) : collect(iterator_to_array($contracts));
        $counts['contracts'] = $contracts->count();

        if ($contracts->isEmpty()) {
            return $counts;
        }

        // Identity is granted within a bounded forward horizon. Cheap as identity is, it is not
        // free of meaning: an instrument row asserts "this contract exists", and that assertion
        // should not rest on a single mis-stamped capture.
        $horizon = CarbonImmutable::now()
            ->addDays((int) config('marketdata.options.identity_horizon_days', 400))
            ->toDateString();

        /** @var array<string, true> $implausible */
        $implausible = [];

        DB::beginTransaction();

        try {
            $productCache = [];
            $masterCache = [];

            foreach ($contracts as $contract) {
                $exchange = strtolower((string) $contract->exchange);
                $underlying = strtoupper((string) $contract->underlying);
                $expiry = CarbonImmutable::parse($contract->expiry_date)->toDateString();
                $strike = $contract->strike;

                if ($underlying === '' || $exchange === '' || ! isset(self::MASTER_EXCHANGES[$exchange])) {
                    $counts['skipped']++;

                    continue;
                }

                // An expiry far beyond the research horizon is refused rather than registered.
                //
                // This bounds the identity plane — the point of Reason B is the contracts we
                // actually observed, not every strike an exchange has ever listed — and it stops a
                // defect in captured data becoming a permanent phantom instrument. Two such series
                // exist in history: CRUDEOIL and NATURALGAS carry captures stamped 2036-06-16 and
                // 2036-06-23, both observed only during 12–17 June 2026 and both stopping on the
                // day their 2026 counterpart expired. They are a misparsed year, and registering
                // them would mint ~400 instruments for contracts that never existed.
                if ($expiry > $horizon) {
                    $counts['beyond_horizon']++;
                    $implausible[$underlying.' '.$expiry] = true;

                    continue;
                }

                // A corrupt strike is rejected and logged, never repaired. There is no safe way to
                // guess what a garbled strike was meant to be, and a wrong guess becomes a contract
                // that looks real forever — the same failure the 2036 expiries would have been.
                if (! is_numeric($strike) || (float) $strike <= 0.0 || ! is_finite((float) $strike)) {
                    $counts['invalid_strike']++;
                    Log::warning('Option identity refused: implausible strike', [
                        'underlying' => $underlying, 'expiry' => $expiry, 'strike' => $strike,
                    ]);

                    continue;
                }

                $product = $productCache[$exchange.'|'.$underlying]
                    ??= $this->ensureProduct($exchange, $underlying, $counts);

                foreach (['CE', 'PE'] as $side) {
                    $instrument = $this->ensureOptionInstrument(
                        $product,
                        $underlying,
                        $exchange,
                        $expiry,
                        $strike,
                        $side,
                        $counts,
                    );

                    $mapped = $this->mapProviders(
                        $instrument,
                        $underlying,
                        $exchange,
                        $expiry,
                        $strike,
                        $side,
                        $masterCache,
                        $counts,
                    );

                    if (! $mapped) {
                        $counts['canonical_only']++;
                    }
                }
            }
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $dryRun ? DB::rollBack() : DB::commit();

        if ($implausible !== []) {
            Log::warning('Option identity refused for expiries beyond the research horizon', [
                'horizon' => $horizon,
                'series' => array_keys($implausible),
                'note' => 'likely mis-stamped capture data; no instruments were created for these',
            ]);
        }

        return $counts;
    }

    /**
     * The contracts that do NOT yet have a canonical identity.
     *
     * The live path's fast exit. Capture runs every minute against boards of a few hundred strikes;
     * re-deriving identity for all of them every cycle would add avoidable work to a latency-
     * sensitive job whose data is non-backfillable. This is one indexed lookup on canonical_key,
     * and on all but the first capture of a series it returns nothing.
     *
     * Checks only the CE leg: identities are created in CE/PE pairs by the same transaction, so a
     * present CE means the pair is present.
     *
     * @param  iterable<object{exchange:string,underlying:string,expiry_date:string,strike:mixed}>  $contracts
     * @return list<object>
     */
    public function unseen(iterable $contracts): array
    {
        $byKey = [];

        foreach ($contracts as $contract) {
            $exchange = strtolower((string) $contract->exchange);
            if (! isset(self::MASTER_EXCHANGES[$exchange]) || ! is_numeric($contract->strike)) {
                continue;   // validation proper happens in registerObservedContracts; this is a lookup
            }

            $key = $this->keys->option(
                $this->keys->venueFromSegment($exchange),
                strtoupper((string) $contract->underlying),
                CarbonImmutable::parse($contract->expiry_date)->toDateString(),
                $contract->strike,
                'CE',
            );

            $byKey[$key] = $contract;
        }

        if ($byKey === []) {
            return [];
        }

        $known = DB::table('instruments')
            ->whereIn('canonical_key', array_keys($byKey))
            ->pluck('canonical_key')
            ->all();

        return array_values(array_diff_key($byKey, array_flip($known)));
    }

    /**
     * Distinct option contracts already observed in the warehouse (Reason B).
     *
     * Chunked scan — a single GROUP BY over the full strike table is too heavy on MySQL.
     *
     * @param  list<string>|null  $onlyUnderlyings
     * @return Collection<int, object{exchange:string,underlying:string,expiry_date:string,strike:mixed}>
     */
    public function enumerateContractsFromHistory(?array $onlyUnderlyings = null): Collection
    {
        $seen = [];

        // ONE representative capture per series per DAY, not every capture ever taken.
        //
        // A series is captured every minute, so NIFTY alone holds ~21,000 captures over ~40 trading
        // days, and re-reading each one means scanning millions of rows to rediscover the same
        // board. A day's first capture already lists that day's contracts, and the union across
        // days accumulates every contract ever listed. Same identity set, scan measured in seconds.
        //
        // This is a PERFORMANCE bound on how often we look, never on WHAT we record: every strike
        // on the board we read earns an identity.
        $dailyCaptureIds = DB::table('option_chain_captures')
            ->selectRaw('MIN(id) as id')
            ->whereNotNull('underlying')
            ->whereNotNull('exchange')
            ->whereNotNull('expiry_date')
            ->when(
                $onlyUnderlyings !== null && $onlyUnderlyings !== [],
                fn ($q) => $q->whereIn('underlying', $onlyUnderlyings),
            )
            ->groupByRaw('underlying, expiry_date, DATE(captured_at)')
            ->pluck('id')
            ->all();

        if ($dailyCaptureIds === []) {
            return collect();
        }

        $query = DB::table('option_chain_captures')
            ->select(['id', 'exchange', 'underlying', 'expiry_date'])
            ->whereIn('id', $dailyCaptureIds)
            ->orderBy('id');

        $query->chunkById(200, function ($captures) use (&$seen) {
            $meta = [];
            foreach ($captures as $capture) {
                $meta[(int) $capture->id] = $capture;
            }

            if ($meta === []) {
                return;
            }

            $rows = DB::table('option_chain_strikes')
                ->whereIn('capture_id', array_keys($meta))
                ->whereNotNull('strike')
                ->distinct()
                ->get(['capture_id', 'strike']);

            // EVERY strike on the board earns an identity — deep ITM, deep OTM, wings and all.
            //
            // No distance-from-the-money filter, and no expiry ranking. Those are research
            // decisions: an iron condor, a broken-wing butterfly, a ratio spread and a far OTM
            // hedge all reference contracts an ATM window would have excluded. Identity records
            // what the market listed and we observed; which of it a strategy uses is decided
            // later, by the strategy.
            foreach ($rows as $row) {
                $capture = $meta[(int) $row->capture_id] ?? null;
                if ($capture === null) {
                    continue;
                }

                $key = strtolower((string) $capture->exchange).'|'
                    .strtoupper((string) $capture->underlying).'|'
                    .CarbonImmutable::parse($capture->expiry_date)->toDateString().'|'
                    .(string) $row->strike;

                $seen[$key] = (object) [
                    'exchange' => (string) $capture->exchange,
                    'underlying' => (string) $capture->underlying,
                    'expiry_date' => CarbonImmutable::parse($capture->expiry_date)->toDateString(),
                    'strike' => $row->strike,
                ];
            }
        });

        return collect(array_values($seen));
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function ensureProduct(string $exchange, string $underlying, array &$counts): Product
    {
        [$venueCode, $scheduleCode, $assetClass] = $this->mapExchange($exchange, $underlying);

        $venue = Exchange::query()->firstOrCreate(
            ['code' => $venueCode],
            [
                'name' => $venueCode,
                'country' => 'IN',
                'timezone' => 'Asia/Kolkata',
                'currency' => 'INR',
                'market_group' => 'india',
                'is_active' => true,
            ],
        );

        $schedule = ExchangeSegment::query()->firstOrCreate(
            ['code' => $scheduleCode],
            [
                'exchange_id' => $venue->id,
                'name' => $scheduleCode,
                'kind' => 'derivatives',
                'session_open' => '09:15',
                'session_close' => $venueCode === 'MCX' ? '23:30' : '15:30',
                'is_active' => true,
            ],
        );

        $asset = Underlying::query()->firstOrNew([
            'symbol' => $underlying,
            'asset_class' => $assetClass,
        ]);
        if (! $asset->exists) {
            $asset->fill(['name' => $underlying, 'is_active' => true])->save();
            $counts['assets']++;
        } elseif (! $asset->is_active) {
            $asset->update(['is_active' => true]);
        }

        $this->primaryIdentities->ensure($asset, $venue, $schedule, $underlying);

        $product = Product::query()->firstOrNew([
            'exchange_id' => $venue->id,
            'code' => $underlying.'_OPT',
        ]);
        $wasNew = ! $product->exists;
        $product->fill([
            'underlying_id' => $asset->id,
            'exchange_segment_id' => $schedule->id,
            'name' => $underlying.' Options',
            'kind' => 'option',
            'quote_currency' => 'INR',
            'settlement' => 'cash',
            'expiry_rule' => 'mixed',
            'is_active' => true,
        ])->save();
        $wasNew && $counts['products']++;

        return $product->loadMissing(['schedule', 'venue', 'asset']);
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function ensureOptionInstrument(
        Product $product,
        string $underlying,
        string $exchange,
        string $expiry,
        mixed $strike,
        string $side,
        array &$counts,
    ): Instrument {
        $venue = $this->keys->venueFromSegment($exchange);
        $key = $this->keys->option($venue, $underlying, $expiry, $strike, $side);

        $instrument = Instrument::query()
            ->where('product_id', $product->id)
            ->where('kind', Instrument::KIND_OPTION)
            ->whereDate('expiry_date', $expiry)
            ->where('strike', $strike)
            ->where('option_type', $side)
            ->first()
            ?? Instrument::firstOrNew(['canonical_key' => $key]);

        $wasNew = ! $instrument->exists;

        $asset = $product->relationLoaded('asset')
            ? $product->asset
            : Underlying::query()->find($product->underlying_id);
        $parentId = $asset !== null
            ? $this->primaryIdentities->parentIdFor($asset, Instrument::KIND_OPTION, $expiry)
            : null;

        $instrument->fill([
            'canonical_key' => $key,
            'underlying_id' => $product->underlying_id,
            'product_id' => $product->id,
            'exchange_segment_id' => $product->exchange_segment_id,
            'kind' => Instrument::KIND_OPTION,
            'symbol' => sprintf('%s%s%s%s', $underlying, CarbonImmutable::parse($expiry)->format('dMy'), $this->keys->normalizeStrike($strike), $side),
            'display_name' => sprintf(
                '%s %s %s %s',
                $underlying,
                CarbonImmutable::parse($expiry)->format('d M Y'),
                $this->keys->normalizeStrike($strike),
                $side,
            ),
            'expiry_date' => $expiry,
            'strike' => $strike,
            'option_type' => $side,
            'settles_against_instrument_id' => $parentId,
            'first_seen' => $instrument->first_seen ?? now()->toDateString(),
            'last_seen' => now()->toDateString(),
            'is_active' => true,
        ])->save();

        $wasNew && $counts['instruments']++;

        DB::table('instrument_assets')->updateOrInsert(
            ['instrument_id' => $instrument->id, 'role' => 'base', 'ordinal' => 0],
            ['underlying_id' => $product->underlying_id],
        );

        return $instrument;
    }

    /**
     * @param  array<string, Collection<int, InstrumentMaster>>  $masterCache
     * @param  array<string, int>  $counts
     */
    private function mapProviders(
        Instrument $instrument,
        string $underlying,
        string $exchange,
        string $expiry,
        mixed $strike,
        string $side,
        array &$masterCache,
        array &$counts,
    ): bool {
        $anyMapped = false;
        $aliases = self::MASTER_EXCHANGES[$exchange] ?? [$exchange];

        foreach (self::PROVIDERS as $provider) {
            $cacheKey = $provider.'|'.$underlying;
            $rows = $masterCache[$cacheKey] ??= InstrumentMaster::query()
                ->where('source', $provider)
                ->where('name', $underlying)
                ->where(function ($q) {
                    $q->whereIn('instrument_type', self::OPTION_TYPES)
                        ->orWhereIn('option_type', ['CE', 'PE']);
                })
                ->get();

            $matches = $rows->filter(function (InstrumentMaster $row) use ($expiry, $strike, $side, $aliases) {
                if (strtoupper((string) $row->option_type) !== $side) {
                    return false;
                }
                if ($row->expiry_date === null) {
                    return false;
                }
                if (CarbonImmutable::parse($row->expiry_date)->toDateString() !== $expiry) {
                    return false;
                }
                if ((string) $row->strike_price !== (string) $strike
                    && bccomp((string) $row->strike_price, (string) $strike, 4) !== 0) {
                    return false;
                }

                return in_array((string) $row->exchange, $aliases, true);
            })->values();

            if ($matches->count() === 0) {
                continue;
            }

            if ($matches->count() > 1) {
                $counts['ambiguous']++;
                Log::warning('Ambiguous option provider token — withheld', [
                    'provider' => $provider,
                    'canonical_key' => $instrument->canonical_key,
                    'tokens' => $matches->pluck('instrument_token')->all(),
                ]);

                continue;
            }

            /** @var InstrumentMaster $row */
            $row = $matches->first();
            $claimant = DB::table('provider_instrument_map')
                ->where('provider', $provider)
                ->where('provider_token', (string) $row->instrument_token)
                ->value('instrument_id');

            if ($claimant !== null && (int) $claimant !== (int) $instrument->id) {
                $counts['ambiguous']++;
                Log::warning('Option provider token already mapped to a different instrument — withheld', [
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

            if ($isNew) {
                $counts['mappings']++;
            }
            $anyMapped = true;

            if ($instrument->lot_size === null && $row->lot_size !== null) {
                $instrument->update(['lot_size' => $row->lot_size]);
            }
        }

        return $anyMapped;
    }

    /** @return array{0: string, 1: string, 2: string} venue, schedule, asset_class */
    private function mapExchange(string $exchange, string $underlying): array
    {
        return match (strtolower($exchange)) {
            'nse_fo' => ['NSE', 'NSE_FO', str_contains($underlying, 'NIFTY') || $underlying === 'SENSEX' ? 'index' : 'equity'],
            'bse_fo' => ['BSE', 'BSE_FO', 'index'],
            'mcx_fo' => ['MCX', 'MCX_FO', 'commodity'],
            default => throw new \InvalidArgumentException("Unknown capture exchange [{$exchange}]"),
        };
    }
}
