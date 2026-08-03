<?php

namespace App\Domain\MarketData\Onboard;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Flatten active (and recently stopped) collection policies into employee-readable package rows.
 */
final class CollectingPackagesReadModel
{
    public const SORTABLE = ['name', 'market_type', 'packages', 'status'];

    /**
     * One row per instrument, not per policy.
     *
     * An instrument's packages (cash / futures / options) are separate `collection_policies` rows,
     * but an operator thinks in instruments — three "Reliance" rows read as three Reliances. Stop
     * and Resume stay per package, since that is the grain they actually act on.
     *
     * @return list<array{
     *   key: string,
     *   name: string,
     *   symbol: string,
     *   venue: string,
     *   market_type: string,
     *   packages: list<array{policy_id: int, package: string, fact: string, detail: string, on: bool}>,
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
                'p.code as product_code',
                'p.kind as product_kind',
                'p.name as product_name',
                'u.symbol',
                'u.name as asset_name',
                'u.asset_class',
                'e.code as venue',
            ]);

        $groups = [];
        foreach ($policies as $row) {
            $on = (bool) $row->is_active && (bool) ($row->live_enabled ?? true);
            $selector = is_string($row->selector) ? (json_decode($row->selector, true) ?: []) : ((array) $row->selector);

            // Edit is per instrument, so the group key is the same (symbol, venue) pair the wizard
            // resolves an instrument by.
            $key = $row->symbol.'|'.($row->venue ?? '');

            $groups[$key] ??= [
                'key' => $key,
                'name' => (string) ($row->asset_name ?: $row->symbol),
                'symbol' => (string) $row->symbol,
                'venue' => (string) ($row->venue ?? ''),
                'market_type' => (string) $row->asset_class,
                'packages' => [],
            ];

            $groups[$key]['packages'][] = [
                'policy_id' => (int) $row->policy_id,
                'package' => $this->packageLabel($row, $selector),
                'fact' => $row->fact_type === 'option_chain' ? 'Option chain (not candles)' : 'OHLC bars',
                'detail' => $this->detail($row),
                'on' => $on,
            ];
        }

        $rows = collect($groups)->map(function (array $group) {
            $total = count($group['packages']);
            $onCount = count(array_filter($group['packages'], fn (array $p) => $p['on']));

            return $group + [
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
                $haystack = mb_strtolower(implode(' ', array_merge(
                    [$row['name'], $row['symbol'], $row['venue'], $row['market_type'], $row['status']],
                    array_column($row['packages'], 'package'),
                    array_column($row['packages'], 'fact'),
                    array_column($row['packages'], 'detail'),
                )));

                return str_contains($haystack, $needle);
            });
        }

        $column = in_array($sort, self::SORTABLE, true) ? $sort : 'name';
        $asc = $direction !== 'desc';

        return $rows
            ->sort(function (array $a, array $b) use ($column, $asc) {
                $cmp = $column === 'packages'
                    ? $a['total'] <=> $b['total']
                    : strnatcasecmp((string) $a[$column], (string) $b[$column]);
                if ($cmp === 0) {
                    $cmp = strnatcasecmp($a['name'], $b['name']);
                }

                return $asc ? $cmp : -$cmp;
            })
            ->values()
            ->all();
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
        if (! empty($selector['current_month']) || (($selector['capture']['current_month'] ?? false) === true)) {
            $mode = $selector['expiry_mode'] ?? $selector['capture']['expiry_mode'] ?? 'monthly';
            $parts[] = 'Current month ('.$mode.')';
        }
        foreach ($selector['expiries'] ?? $selector['capture']['expiries'] ?? [] as $d) {
            $parts[] = CarbonImmutable::parse((string) $d)->format('d M Y');
        }
        $strike = $selector['strike_mode'] ?? $selector['capture']['strike_mode'] ?? 'atm_band';
        $band = $selector['atm_band'] ?? $selector['capture']['atm_band'] ?? null;
        $strikeLabel = $strike === 'full_chain' ? 'all strikes' : ('ATM±'.($band ?? '?'));

        return 'Options'.($parts !== [] ? ' · '.implode(', ', $parts) : '').' · '.$strikeLabel;
    }

    /** Venue is deliberately absent — it belongs to the instrument, not to each of its packages. */
    private function detail(object $row): string
    {
        $bits = [];
        if ($row->fact_type === 'bars' && $row->backfill_enabled) {
            $bits[] = 'backfill on';
        }
        if ($row->is_prospective_only) {
            $bits[] = 'forward-only';
        }

        return implode(' · ', $bits);
    }
}
