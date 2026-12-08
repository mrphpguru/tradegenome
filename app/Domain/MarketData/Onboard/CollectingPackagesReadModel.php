<?php

namespace App\Domain\MarketData\Onboard;

use App\Domain\MarketData\Services\HeldContracts;
use App\Domain\MarketData\Services\OptionChainCaptureService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Flatten active (and recently stopped) collection policies into employee-readable package rows.
 */
final class CollectingPackagesReadModel
{
    public const SORTABLE = ['tg_id', 'name', 'market_type', 'packages', 'status'];

    public function __construct(private readonly ProviderResponsibilityResolver $providers) {}

    /**
     * One row per instrument, not per policy.
     *
     * An instrument's packages (cash / futures / options) are separate `collection_policies` rows,
     * but an operator thinks in instruments — three "Reliance" rows read as three Reliances. Stop
     * and Resume stay per package, since that is the grain they actually act on.
     *
     * @return list<array{
     *   key: string,
     *   tg_id: ?int,
     *   underlying_id: int,
     *   name: string,
     *   symbol: string,
     *   venue: string,
     *   market_type: string,
     *   packages: list<array{policy_id: int, package: string, fact: string, detail: string, on: bool, collected_by: ?string, provider_ids: list<array{token: string, label: ?string}>, instrument_ids: list<array{id: int, kind: string, label: ?string}>}>,
     *   providers: list<array{provider: string, label: string, token: ?string, mapped: int, role: string, facts: list<string>, note: string}>,
     *   on_count: int,
     *   total: int,
     *   status: string,
     *   on: bool
     * }>
     */
    public function rows(string $search = '', string $sort = 'name', string $direction = 'asc'): array
    {
        $policies = DB::table('collection_policies as cp')
            ->join('products as p', function ($j) {
                $j->on('p.id', '=', 'cp.scope_id')->where('cp.scope_type', '=', 'product');
            })
            ->join('underlyings as u', 'u.id', '=', 'p.underlying_id')
            ->leftJoin('exchanges as e', 'e.id', '=', 'p.exchange_id')
            ->orderBy('u.symbol')
            ->orderBy('p.kind')
            ->orderBy('cp.fact_type')
            ->get([
                'cp.id as policy_id',
                'cp.fact_type',
                'cp.is_active',
                'cp.live_enabled',
                'cp.selector',
                'cp.backfill_enabled',
                'cp.is_prospective_only',
                'cp.provider_precedence',
                'p.id as product_id',
                'p.code as product_code',
                'p.kind as product_kind',
                'p.name as product_name',
                'u.id as underlying_id',
                'u.symbol',
                'u.name as asset_name',
                'u.asset_class',
                'e.code as venue',
            ]);

        $groups = [];
        $responsibility = [];
        $productIds = [];
        foreach ($policies as $row) {
            $on = (bool) $row->is_active && (bool) ($row->live_enabled ?? true);
            $selector = is_string($row->selector) ? (json_decode($row->selector, true) ?: []) : ((array) $row->selector);

            // Edit is per instrument, so the group key is the same (symbol, venue) pair the wizard
            // resolves an instrument by.
            $key = $row->symbol.'|'.($row->venue ?? '');

            $groups[$key] ??= [
                'key' => $key,
                'underlying_id' => (int) $row->underlying_id,
                'name' => (string) ($row->asset_name ?: $row->symbol),
                'symbol' => (string) $row->symbol,
                'venue' => (string) ($row->venue ?? ''),
                'market_type' => (string) $row->asset_class,
                'packages' => [],
            ];

            $productIds[] = (int) $row->product_id;

            $groups[$key]['packages'][] = [
                'policy_id' => (int) $row->policy_id,
                'product_id' => (int) $row->product_id,
                'package' => $this->packageLabel($row, $selector),
                'fact' => $row->fact_type === 'option_chain' ? 'Option chain (not candles)' : 'OHLC bars',
                'detail' => $this->detail($row, $selector),
                'on' => $on,
            ];

            $responsibility[$key]['symbol'] = (string) $row->symbol;
            $responsibility[$key]['venue'] = (string) ($row->venue ?? '');
            $responsibility[$key]['packages'][] = [
                'policy_id' => (int) $row->policy_id,
                'product_id' => (int) $row->product_id,
                'fact_type' => (string) $row->fact_type,
                'precedence' => json_decode((string) $row->provider_precedence, true) ?: [],
            ];
        }

        $instrumentsByProduct = $this->instrumentsByProduct(array_values(array_unique($productIds)));
        $identityByUnderlying = $this->identityByUnderlying(
            array_values(array_unique(array_column(array_values($groups), 'underlying_id')))
        );

        ['providers' => $providers, 'owners' => $owners, 'package_ids' => $packageIds] = $this->providers->describe($responsibility);

        $rows = collect($groups)->map(function (array $group) use ($providers, $owners, $packageIds, $instrumentsByProduct, $identityByUnderlying) {
            $group['providers'] = $providers[$group['key']] ?? [];
            $group['packages'] = array_map(
                function (array $package) use ($owners, $packageIds, $instrumentsByProduct) {
                    return [
                        'policy_id' => $package['policy_id'],
                        'package' => $package['package'],
                        'fact' => $package['fact'],
                        'detail' => $package['detail'],
                        'on' => $package['on'],
                        'collected_by' => $owners[$package['policy_id']] ?? null,
                        'provider_ids' => $packageIds[$package['policy_id']] ?? [],
                        'instrument_ids' => $instrumentsByProduct[$package['product_id']] ?? [],
                    ];
                },
                $group['packages'],
            );

            // Row TG id = the durable identity other tables join on.
            // 1) cash/index/spot on a collecting product (Reliance equity on _CASH)
            // 2) else the underlying's index/spot/equity/continuous row (incl. null product_id)
            $tgId = null;
            foreach ($group['packages'] as $package) {
                foreach ($package['instrument_ids'] as $instrument) {
                    if ($instrument['kind'] !== 'future') {
                        $tgId = $instrument['id'];
                        break 2;
                    }
                }
            }
            $tgId ??= $identityByUnderlying[$group['underlying_id']] ?? null;

            $total = count($group['packages']);
            $onCount = count(array_filter($group['packages'], fn (array $p) => $p['on']));

            return [
                'key' => $group['key'],
                'tg_id' => $tgId,
                'underlying_id' => $group['underlying_id'],
                'name' => $group['name'],
                'symbol' => $group['symbol'],
                'venue' => $group['venue'],
                'market_type' => $group['market_type'],
                'packages' => $group['packages'],
                'providers' => $group['providers'],
                'on_count' => $onCount,
                'total' => $total,
                'status' => match (true) {
                    $onCount === 0 => 'OFF',
                    $onCount === $total => 'ON',
                    default => 'Partly on',
                },
                'on' => $onCount > 0,
            ];
        });

        $needle = mb_strtolower(trim($search));
        if ($needle !== '') {
            $rows = $rows->filter(function (array $row) use ($needle) {
                $packageIds = [];
                foreach ($row['packages'] as $package) {
                    foreach ($package['provider_ids'] as $id) {
                        $packageIds[] = $id['token'];
                        if ($id['label']) {
                            $packageIds[] = $id['label'];
                        }
                    }
                    foreach ($package['instrument_ids'] as $id) {
                        $packageIds[] = (string) $id['id'];
                    }
                }

                $haystack = mb_strtolower(implode(' ', array_merge(
                    [
                        $row['name'], $row['symbol'], $row['venue'], $row['market_type'], $row['status'],
                        (string) ($row['tg_id'] ?? ''), (string) $row['underlying_id'],
                    ],
                    array_column($row['packages'], 'package'),
                    array_column($row['packages'], 'fact'),
                    array_column($row['packages'], 'detail'),
                    array_column($row['providers'], 'label'),
                    array_filter(array_column($row['providers'], 'token')),
                    $packageIds,
                )));

                return str_contains($haystack, $needle);
            });
        }

        $column = in_array($sort, self::SORTABLE, true) ? $sort : 'name';
        $asc = $direction !== 'desc';

        return $rows
            ->sort(function (array $a, array $b) use ($column, $asc) {
                $cmp = match ($column) {
                    'packages' => $a['total'] <=> $b['total'],
                    'tg_id' => ($a['tg_id'] ?? PHP_INT_MAX) <=> ($b['tg_id'] ?? PHP_INT_MAX),
                    default => strnatcasecmp((string) $a[$column], (string) $b[$column]),
                };
                if ($cmp === 0) {
                    $cmp = strnatcasecmp($a['name'], $b['name']);
                }

                return $asc ? $cmp : -$cmp;
            })
            ->values()
            ->all();
    }

    /**
     * Canonical instruments.id values per product — cash/index first, then dated futures.
     * Options omitted here (same deferral as broker-token display on packages).
     *
     * @return array<int, list<array{id: int, kind: string, label: ?string}>>
     */
    private function instrumentsByProduct(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $rows = DB::table('instruments')
            ->whereIn('product_id', $productIds)
            ->whereIn('kind', ['equity', 'index', 'spot', 'future'])
            ->where('is_active', true)
            ->orderByRaw("CASE kind WHEN 'equity' THEN 1 WHEN 'index' THEN 2 WHEN 'spot' THEN 3 WHEN 'future' THEN 4 ELSE 5 END")
            ->orderBy('expiry_date')
            ->get(['id', 'product_id', 'kind', 'expiry_date']);

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->product_id][] = [
                'id' => (int) $row->id,
                'kind' => (string) $row->kind,
                'label' => $row->expiry_date !== null
                    ? CarbonImmutable::parse((string) $row->expiry_date)->format('M Y')
                    : null,
            ];
        }

        return $out;
    }

    /**
     * Durable identity instrument per underlying — index / spot / equity / continuous —
     * including rows whose `product_id` is null (NIFTY spot; commodity CONT without a bars product).
     *
     * @param  list<int>  $underlyingIds
     * @return array<int, int>  underlying_id => instruments.id
     */
    private function identityByUnderlying(array $underlyingIds): array
    {
        if ($underlyingIds === []) {
            return [];
        }

        $rows = DB::table('instruments')
            ->whereIn('underlying_id', $underlyingIds)
            ->whereIn('kind', ['index', 'spot', 'equity', 'continuous_future'])
            ->where('is_active', true)
            ->orderByRaw("CASE kind WHEN 'index' THEN 1 WHEN 'spot' THEN 2 WHEN 'equity' THEN 3 WHEN 'continuous_future' THEN 4 ELSE 5 END")
            ->orderBy('id')
            ->get(['id', 'underlying_id', 'kind']);

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->underlying_id] ??= (int) $row->id;
        }

        return $out;
    }

    /** @param  array<string, mixed>  $selector */
    private function packageLabel(object $row, array $selector): string
    {
        return match ($row->fact_type) {
            'option_chain' => $this->optionPackage($selector),
            'bars' => $this->barsPackage($row, $selector),
            default => ucfirst(str_replace('_', ' ', (string) $row->fact_type)),
        };
    }

    /** @param  array<string, mixed>  $selector */
    private function barsPackage(object $row, array $selector): string
    {
        $kind = (string) $row->product_kind;
        if ($kind === 'cash' || str_ends_with((string) $row->product_code, '_CASH')) {
            return 'Cash';
        }
        if ($kind === 'index' || str_ends_with((string) $row->product_code, '_IDX')) {
            return 'Index';
        }
        if ($kind === 'continuous_future' || str_ends_with((string) $row->product_code, '_CONT')) {
            return 'Continuous series';
        }
        if ($kind === 'future') {
            $fut = $selector['futures_contracts'] ?? [];
            $parts = [];
            if (! empty($fut['current_month_role'])) {
                $parts[] = 'Current month';
            }
            foreach ($fut['expiries'] ?? [] as $d) {
                if (CarbonImmutable::parse((string) $d)->endOfDay()->isPast()) {
                    continue;   // an expired contract is not collected any more (8 Dec 2026: NIFTY still said "Aug 2026")
                }
                $parts[] = CarbonImmutable::parse((string) $d)->format('M Y');
            }

            return 'Futures'.($parts !== [] ? ' · '.implode(', ', $parts) : '');
        }

        return (string) $row->product_name;
    }

    /** @param  array<string, mixed>  $selector */
    private function optionPackage(array $selector): string
    {
        $parts = [];
        $extra = [];
        if (! empty($selector['current_month']) || (($selector['capture']['current_month'] ?? false) === true)) {
            $mode = $selector['expiry_mode'] ?? $selector['capture']['expiry_mode'] ?? 'monthly';
            $parts[] = 'Current month ('.$mode.')';
        }
        foreach ($this->optionDates($selector) as $d) {
            $parts[] = CarbonImmutable::parse((string) $d)->format('d M Y');
        }
        $strike = $selector['strike_mode'] ?? $selector['capture']['strike_mode'] ?? 'atm_band';
        $band = $selector['atm_band'] ?? $selector['capture']['atm_band'] ?? null;
        $strikeLabel = $strike === 'full_chain' ? 'all strikes' : ('ATM±'.($band ?? '?'));

        foreach (['quarterly' => 'Quarterly', 'monthly' => 'Monthly'] as $k => $word) {  // 8 Dec 2026
            $x = (array) ($selector['capture'][$k] ?? []);
            if (! empty($x['on'])) {
                $extra[] = "{$word} ATM±".($x['atm_band'] ?? 20);
            }
        }

        return 'Options'.($parts !== [] ? ' · '.implode(', ', $parts) : '').' · '.$strikeLabel
            .(! empty($extra) ? ' + '.implode(' + ', $extra) : '');
    }

    /**
     * The dates the option capture uses now. A rolling plan ("next", "monthly_pinned") stores the dates of the day it was
     * saved; showing those read as "still collecting Aug 2026" in December (8 Dec 2026), so it is asked for its live dates.
     *
     * @param  array<string, mixed>  $selector
     * @return list<string>
     */
    private function optionDates(array $selector): array
    {
        $stored = $selector['expiries'] ?? $selector['capture']['expiries'] ?? [];
        $spec = (array) ($selector['capture'] ?? []);
        $mode = $spec['expiry_mode'] ?? $selector['expiry_mode'] ?? 'next';
        if ($mode !== 'fixed' && ($spec['name'] ?? '') !== '') {
            try {
                $live = [];
                foreach (app(OptionChainCaptureService::class)->plannedExpiries($spec) as [$date, $scope]) {
                    $rules = explode(',', implode(',', (array) ($scope['rules'] ?? [])));
                    if ($date !== null && (in_array('nearest', $rules, true) || in_array('pinned', $rules, true))) {
                        $live[] = (string) $date;
                    }
                }
                if ($live !== []) {
                    sort($live);

                    return $live;
                }
            } catch (\Throwable) {
                // the page still shows the stored dates below
            }
        }

        return array_values(array_filter($stored, fn ($d) => ! CarbonImmutable::parse((string) $d)->endOfDay()->isPast()));
    }

    /** Venue is deliberately absent — it belongs to the instrument, not to each of its packages. */
    private function detail(object $row, array $selector = []): string
    {
        $bits = [];
        // an expiry whose band is widened right now to reach an open position's strike (owner, 8 Dec 2026): from the
        // latest minute's captures tagged "held" — 2N+1 strikes stored = ATM ±N
        $name = (string) ($selector['capture']['name'] ?? '');
        if ($row->fact_type === 'option_chain' && $name !== '' && HeldContracts::forUnderlying($name) !== []) {
            $last = DB::table('option_chain_captures')->where('underlying', $name)->where('source', '!=', 'bhavcopy')->max('captured_at');
            $held = $last === null ? collect() : DB::table('option_chain_captures as c')
                ->where('c.underlying', $name)->where('c.captured_at', $last)->where('c.rules', 'like', '%held%')
                ->get(['c.id', 'c.expiry_date']);
            $cap = (array) ($selector['capture'] ?? []);
            $own = max((int) ($cap['atm_band'] ?? 0), (int) (($cap['quarterly'] ?? [])['atm_band'] ?? 0), (int) (($cap['monthly'] ?? [])['atm_band'] ?? 0));
            foreach ($held as $c) {
                $n = intdiv(max(0, DB::table('option_chain_strikes')->where('capture_id', $c->id)->count() - 1), 2);
                if ($own > 0 && $n > $own) {  // only a band that really grew past its own setting
                    $bits[] = CarbonImmutable::parse((string) $c->expiry_date)->format('d M')." widened to ±{$n} for an open position";
                }
            }
        }
        if ($row->fact_type === 'bars' && $row->backfill_enabled) {
            $bits[] = 'backfill on';
        }
        if ($row->is_prospective_only) {
            $bits[] = 'forward-only';
        }

        return implode(' · ', $bits);
    }
}
