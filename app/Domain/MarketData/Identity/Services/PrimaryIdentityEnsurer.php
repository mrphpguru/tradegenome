<?php

namespace App\Domain\MarketData\Identity\Services;

use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Underlying;
use Illuminate\Support\Facades\DB;

/**
 * Durable TradeGenome identity (`instruments.id` / TG ID) for an underlying,
 * plus the family parent link on derived contracts (`settles_against_instrument_id`).
 *
 * Futures and options are contracts; other tables join on the primary series
 * (index / equity / spot / continuous). F&O-only onboard must still register that row.
 *
 * @see docs/api-work/MARKET_DOMAIN_SCHEMA.md §2.3
 */
final class PrimaryIdentityEnsurer
{
    public function __construct(private readonly CanonicalKeyBuilder $keys) {}

    /**
     * Preferred kind for the durable identity of an asset class.
     * Matches {@see InstrumentRegistry::primaryForUnderlying}.
     *
     * Commodities return NULL: an MCX commodity has no cash index and no spot, so there is no
     * primary series instrument to create. It used to return `continuous_future`, which minted a
     * placeholder that could hold no observed bars — the row migration 2026_07_29_110000 retired
     * and this method kept recreating. Commodity identity is the dated contracts; the front-month
     * role over them is resolved at read time, never stored.
     */
    public function kindForAssetClass(string $assetClass): ?string
    {
        return match ($assetClass) {
            'index' => Instrument::KIND_INDEX,
            'commodity' => null,
            'currency', 'crypto' => Instrument::KIND_SPOT,
            default => Instrument::KIND_EQUITY,
        };
    }

    /**
     * @return Instrument|null null for asset classes that have no primary series (commodities)
     */
    public function ensure(
        Underlying $asset,
        Exchange $venue,
        ExchangeSegment $schedule,
        ?string $displayName = null,
    ): ?Instrument {
        $existing = $this->findPrimary($asset);
        if ($existing !== null) {
            if (! $existing->is_active) {
                $existing->is_active = true;
                $existing->last_seen = now()->toDateString();
                $existing->save();
            }

            return $existing;
        }

        $kind = $this->kindForAssetClass((string) $asset->asset_class);

        // No primary series for this asset class — nothing to create. Returning null is what keeps
        // the retired continuous_future row from being reinvented under a different name.
        if ($kind === null) {
            return null;
        }

        $symbol = strtoupper((string) $asset->symbol);
        $key = $this->keys->forKind($venue->code, $symbol, $kind);
        $label = $displayName ?: (string) ($asset->name ?: $symbol);

        $instrument = Instrument::query()->firstOrNew(['canonical_key' => $key]);
        $instrument->fill([
            'underlying_id' => $asset->id,
            // Identity-only: no bars product required (same pattern as legacy NIFTY spot).
            'product_id' => $instrument->product_id,
            'exchange_segment_id' => $schedule->id,
            'kind' => $kind,
            'symbol' => $kind === Instrument::KIND_CONTINUOUS_FUTURE ? $symbol.'!1' : $symbol,
            'display_name' => $kind === Instrument::KIND_CONTINUOUS_FUTURE ? $label.' Continuous' : $label,
            'roll_rule' => $kind === Instrument::KIND_CONTINUOUS_FUTURE ? 'provider_native' : null,
            'is_active' => true,
            'first_seen' => $instrument->first_seen ?? now()->toDateString(),
            'last_seen' => now()->toDateString(),
        ])->save();

        DB::table('instrument_capabilities')->insertOrIgnore([
            ['instrument_id' => $instrument->id, 'capability' => 'bars'],
        ]);

        return $instrument->refresh();
    }

    /** Active primary identity for an underlying, if any. */
    public function findPrimary(Underlying $asset): ?Instrument
    {
        return Instrument::query()
            ->where('underlying_id', $asset->id)
            // continuous_future deliberately absent: retired kind, never a primary series.
            ->whereIn('kind', [
                Instrument::KIND_INDEX,
                Instrument::KIND_SPOT,
                Instrument::KIND_EQUITY,
            ])
            ->orderByRaw("CASE kind
                WHEN 'index' THEN 1
                WHEN 'spot' THEN 2
                WHEN 'equity' THEN 3
                ELSE 5 END")
            ->orderBy('id')
            ->first();
    }

    /**
     * Parent instrument id for a derived contract (stored as settles_against_instrument_id).
     *
     * Index/equity futures & options → TG identity.
     * Commodity futures → continuous TG identity.
     * Commodity options → same-expiry dated future, else continuous TG.
     */
    public function parentIdFor(Underlying $asset, string $contractKind, ?string $expiry = null): ?int
    {
        if ($contractKind === Instrument::KIND_OPTION
            && (string) $asset->asset_class === 'commodity'
            && $expiry !== null
        ) {
            $futureId = Instrument::query()
                ->where('underlying_id', $asset->id)
                ->where('kind', Instrument::KIND_FUTURE)
                ->whereDate('expiry_date', $expiry)
                ->where('is_active', true)
                ->orderBy('id')
                ->value('id');

            if ($futureId !== null) {
                return (int) $futureId;
            }
        }

        return $this->findPrimary($asset)?->id;
    }

    /**
     * Stamp settles_against_instrument_id on a future/option when missing (or always when $force).
     *
     * @return bool true when the row was updated
     */
    public function linkContract(Instrument $contract, bool $force = false): bool
    {
        if (! in_array($contract->kind, [Instrument::KIND_FUTURE, Instrument::KIND_OPTION], true)) {
            return false;
        }

        if (! $force && $contract->settles_against_instrument_id !== null) {
            return false;
        }

        $asset = $contract->relationLoaded('underlying')
            ? $contract->underlying
            : Underlying::query()->find($contract->underlying_id);

        if ($asset === null) {
            return false;
        }

        $expiry = $contract->expiry_date !== null
            ? (is_string($contract->expiry_date)
                ? $contract->expiry_date
                : $contract->expiry_date->toDateString())
            : null;

        $parentId = $this->parentIdFor($asset, (string) $contract->kind, $expiry);
        if ($parentId === null) {
            return false;
        }

        if ((int) $contract->settles_against_instrument_id === $parentId) {
            return false;
        }

        $contract->settles_against_instrument_id = $parentId;
        $contract->save();

        return true;
    }

    /**
     * Heal every underlying that has a collection policy but no active primary identity.
     * Idempotent — safe to call when the collecting page loads.
     *
     * @return int number of underlyings ensured (created or reactivated)
     */
    public function ensureMissingForCollecting(): int
    {
        $rows = DB::table('underlyings as u')
            ->join('products as p', 'p.underlying_id', '=', 'u.id')
            ->join('collection_policies as cp', function ($join) {
                $join->on('cp.scope_id', '=', 'p.id')
                    ->where('cp.scope_type', '=', 'product');
            })
            ->join('exchanges as e', 'e.id', '=', 'p.exchange_id')
            ->join('exchange_segments as es', 'es.id', '=', 'p.exchange_segment_id')
            ->orderBy('u.id')
            ->orderByRaw("CASE WHEN es.kind = 'cash' THEN 0 ELSE 1 END")
            ->orderBy('p.id')
            ->get([
                'u.id as underlying_id',
                'u.name',
                'e.id as exchange_id',
                'es.id as segment_id',
            ]);

        $seen = [];
        $healed = 0;
        foreach ($rows as $row) {
            $uid = (int) $row->underlying_id;
            if (isset($seen[$uid])) {
                continue;
            }
            $seen[$uid] = true;

            $asset = Underlying::query()->findOrFail($uid);
            $before = $this->findPrimary($asset);
            $needsHeal = $before === null || ! $before->is_active;

            $venue = Exchange::query()->findOrFail((int) $row->exchange_id);
            $schedule = ExchangeSegment::query()->findOrFail((int) $row->segment_id);
            $this->ensure($asset, $venue, $schedule, (string) $row->name);

            if ($needsHeal) {
                $healed++;
            }
        }

        return $healed;
    }

    /**
     * Family TG id for a mapped instrument — stamped on provider_instrument_map.parent_tg_id.
     * Primary identity rows (index/equity/spot/continuous) return null (they ARE the TG id).
     * Derived futures/options return the underlying's primary identity id.
     */
    public function parentTgIdForInstrument(Instrument $instrument): ?int
    {
        if (in_array($instrument->kind, [
            Instrument::KIND_INDEX,
            Instrument::KIND_SPOT,
            Instrument::KIND_EQUITY,
            Instrument::KIND_CONTINUOUS_FUTURE,
        ], true)) {
            return null;
        }

        if ($instrument->underlying_id === null) {
            return null;
        }

        $asset = $instrument->relationLoaded('underlying')
            ? $instrument->underlying
            : Underlying::query()->find($instrument->underlying_id);

        return $asset !== null ? $this->findPrimary($asset)?->id : null;
    }

    /**
     * Ensure TG identities, settle parent on contracts, and stamp parent_tg_id on map rows.
     *
     * @return array{identities: int, parents: int, map_parents: int}
     */
    public function healFamilyLinks(): array
    {
        $identities = $this->ensureMissingForCollecting();
        $parents = $this->backfillMissingParents();
        $mapParents = $this->backfillMissingMapParents();

        return [
            'identities' => $identities,
            'parents' => $parents,
            'map_parents' => $mapParents,
        ];
    }

    /**
     * @return int number of contracts updated
     */
    public function backfillMissingParents(): int
    {
        $updated = 0;

        Instrument::query()
            ->whereIn('kind', [Instrument::KIND_FUTURE, Instrument::KIND_OPTION])
            ->whereNull('settles_against_instrument_id')
            ->where('is_active', true)
            ->orderBy('id')
            ->chunkById(200, function ($contracts) use (&$updated) {
                foreach ($contracts as $contract) {
                    if ($this->linkContract($contract)) {
                        $updated++;
                    }
                }
            });

        return $updated;
    }

    /**
     * Stamp provider_instrument_map.parent_tg_id for derived contracts still missing it.
     *
     * @return int number of map rows updated
     */
    public function backfillMissingMapParents(): int
    {
        $updated = 0;

        $rows = DB::table('provider_instrument_map as m')
            ->join('instruments as i', 'i.id', '=', 'm.instrument_id')
            ->whereIn('i.kind', [Instrument::KIND_FUTURE, Instrument::KIND_OPTION])
            ->whereNull('m.parent_tg_id')
            ->where('m.is_active', true)
            ->orderBy('m.id')
            ->get(['m.id', 'm.instrument_id', 'i.underlying_id', 'i.kind']);

        $primaryByUnderlying = [];
        foreach ($rows as $row) {
            $uid = (int) $row->underlying_id;
            if (! array_key_exists($uid, $primaryByUnderlying)) {
                $asset = Underlying::query()->find($uid);
                $primaryByUnderlying[$uid] = $asset !== null ? $this->findPrimary($asset)?->id : null;
            }
            $parentTgId = $primaryByUnderlying[$uid];
            if ($parentTgId === null) {
                continue;
            }

            $changed = DB::table('provider_instrument_map')
                ->where('id', $row->id)
                ->whereNull('parent_tg_id')
                ->update([
                    'parent_tg_id' => $parentTgId,
                    'updated_at' => now(),
                ]);

            $updated += $changed;
        }

        return $updated;
    }
}
