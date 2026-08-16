<?php

namespace App\Domain\MarketData\Onboard;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Answers "which API is collecting this, and under which id?" for the onboard page.
 *
 * Responsibility is not stored anywhere — it is the intersection of three independent facts, and
 * showing any one of them alone misleads:
 *
 *   1. `collection_policies.provider_precedence` — the ordered wish.
 *   2. `provider_capabilities`                   — whether that provider CAN serve that fact type.
 *   3. `provider_instrument_map`                 — whether it holds a token for these instruments.
 *
 * The owner of a package is the first provider in precedence that satisfies both 2 and 3, which is
 * exactly how `InstrumentBarSync::providerMapping()` picks at runtime. Anything else in the list is
 * a fallback, blocked, or absent — and each of those is a different operational answer, so they are
 * reported as different roles rather than collapsed into "not used".
 *
 * Broker ids still come from `instrument_master` when the provider is not yet mapped for collection.
 * Kotak listing RELIANCE as `2885` while we only collect via SmartAPI is a real answer; a dash there
 * reads as "Kotak does not know this name", which is false.
 */
final class ProviderResponsibilityResolver
{
    public const ROLE_PRIMARY = 'primary';

    public const ROLE_FALLBACK = 'fallback';

    /** Named in precedence but the provider cannot serve this fact — collects nothing, silently. */
    public const ROLE_UNAVAILABLE = 'unavailable';

    /** Holds tokens but no policy asks for it. */
    public const ROLE_IDLE = 'idle';

    public const ROLE_UNMAPPED = 'unmapped';

    /** Belongs to a different acquisition pipeline (forex), so it can never own a package here. */
    public const ROLE_OTHER_LANE = 'other lane';

    /**
     * A package that is BUILT, not fetched — a continuous series is rolled from dated contracts,
     * so no provider owns it and none ever should. Distinct from "no provider", which means a
     * package that needs a source and has none.
     */
    public const OWNER_DERIVED = '__derived__';

    private const FACT_LABELS = [
        'bars' => 'bars',
        'option_chain' => 'chain',
        'quotes' => 'quotes',
        'open_interest' => 'OI',
        'depth' => 'depth',
        'settlement' => 'settlement',
    ];

    /**
     * Cash / index catalogue segments per venue family — SmartAPI and Fyers use the short code;
     * Kotak uses the lowercase segment name. Missing either half hides a provider's id.
     *
     * @var array<string, list<string>>
     */
    private const CATALOGUE_CASH_EXCHANGES = [
        'NSE' => ['NSE', 'nse_cm'],
        'BSE' => ['BSE', 'bse_cm'],
        'MCX' => ['MCX'],
        'CDS' => ['CDS'],
    ];

    /**
     * @param  array<string, array{symbol?: string, venue: string, packages: list<array{policy_id?: int, product_id: int, fact_type: string, precedence: list<string>}>}>  $groups  keyed by row key
     * @return array{
     *   providers: array<string, list<array{provider: string, label: string, token: ?string, mapped: int, role: string, facts: list<string>, note: string}>>,
     *   owners: array<int, ?string>,
     *   package_ids: array<int, list<array{token: string, label: ?string}>>
     * }
     */
    public function describe(array $groups): array
    {
        $productIds = [];
        $lookups = [];
        foreach ($groups as $group) {
            foreach ($group['packages'] as $package) {
                $productIds[] = $package['product_id'];
            }
            $symbol = (string) ($group['symbol'] ?? '');
            $venue = (string) ($group['venue'] ?? '');
            if ($symbol !== '' && $venue !== '') {
                $lookups[$symbol.'|'.$venue] = ['symbol' => $symbol, 'venue' => $venue];
            }
        }

        $coverage = $this->coverage(array_values(array_unique($productIds)));
        $capabilities = $this->capabilities();
        $roster = $this->roster();
        $catalogue = $this->catalogueTokens(array_values($lookups));
        $productKinds = $this->productKinds(array_values(array_unique($productIds)));
        $chainSessions = $this->chainSessions($groups);

        $providers = [];
        $owners = [];
        $ownerKeys = [];
        foreach ($groups as $key => $group) {
            $catalogueKey = ((string) ($group['symbol'] ?? '')).'|'.((string) ($group['venue'] ?? ''));
            [$providers[$key], $groupOwners, $groupOwnerKeys] = $this->forGroup(
                $group,
                $coverage,
                $capabilities,
                $roster,
                $catalogue[$catalogueKey] ?? [],
                $productKinds,
                $chainSessions,
            );
            $owners += $groupOwners;
            $ownerKeys += $groupOwnerKeys;
        }

        return [
            'providers' => $providers,
            'owners' => $owners,
            'package_ids' => $this->packageInstrumentIds($groups, $ownerKeys),
        ];
    }

    /**
     * @param  array<string, array{symbol?: string, venue: string, packages: list<array{policy_id?: int, product_id: int, fact_type: string, precedence: list<string>}>}>  $groups
     * @return array<string, list<array{provider: string, label: string, token: ?string, mapped: int, role: string, facts: list<string>, note: string}>>
     */
    public function resolve(array $groups): array
    {
        return $this->describe($groups)['providers'];
    }

    /**
     * @param  array{symbol?: string, venue: string, packages: list<array{product_id: int, fact_type: string, precedence: list<string>}>}  $group
     * @param  array<int, array<string, array{mapped: int, token: string}>>  $coverage
     * @param  array<string, array<string, array<string, array{supported: bool, notes: ?string}>>>  $capabilities
     * @param  list<array{provider: string, label: string, lane: string}>  $roster
     * @param  array<string, string>  $catalogueTokens  provider => token from instrument_master
     * @return array{
     *   0: list<array{provider: string, label: string, token: ?string, mapped: int, role: string, facts: list<string>, note: string}>,
     *   1: array<int, ?string>,
     *   2: array<int, string>
     * }
     */
    private function forGroup(
        array $group,
        array $coverage,
        array $capabilities,
        array $roster,
        array $catalogueTokens,
        array $productKinds = [],
        array $chainSessions = [],
    ): array {
        $venue = $group['venue'];
        $lanes = array_column($roster, 'lane', 'provider');
        $labels = array_column($roster, 'label', 'provider');
        $owners = [];
        $named = [];
        $blocked = [];
        $perPolicy = [];
        $ownerKeys = [];

        foreach ($group['packages'] as $package) {
            // Being named is independent of being reached: the search below stops at the owner, but
            // a provider listed after it is still a configured fallback, not an idle mapping.
            foreach ($package['precedence'] as $provider) {
                $named[$provider] = true;
            }

            $policyId = $package['policy_id'] ?? null;
            if ($policyId !== null) {
                $perPolicy[$policyId] = null;
            }

            // A continuous series is ROLLED from dated contracts, never fetched. Asking which
            // provider owns it is a category error, and answering "no provider" reads as a fault
            // when the package is healthy. Say what it is instead.
            if (($productKinds[$package['product_id']] ?? null) === 'continuous_future') {
                if ($policyId !== null) {
                    $perPolicy[$policyId] = self::OWNER_DERIVED;
                }

                continue;
            }

            // Chain capture is assigned per SESSION, not per instrument: it pulls a whole board by
            // underlying through the chain API and holds no per-leg broker token. Resolving it the
            // futures way (does anyone map these instruments?) always answers "nobody", which is
            // why NATURALGAS showed "no provider" while capturing every minute.
            if ($package['fact_type'] === 'option_chain') {
                $session = $chainSessions[$policyId] ?? null;
                $provider = $session !== null
                    ? (config('marketdata.capture.session_providers', [])[$session] ?? null)
                    : null;

                if ($provider !== null) {
                    $owners[$provider][] = $this->factLabel($package['fact_type']);
                    if ($policyId !== null) {
                        $perPolicy[$policyId] = $labels[$provider] ?? $provider;
                    }
                }

                continue;
            }

            foreach ($package['precedence'] as $provider) {
                if (($lanes[$provider] ?? 'collection') !== 'collection') {
                    continue;
                }

                $capable = $this->capable($capabilities, $provider, $package['fact_type'], $venue);

                if (! $capable['supported']) {
                    $blocked[$provider] ??= $capable['notes'] ?? 'cannot serve '.$this->factLabel($package['fact_type']);

                    continue;
                }

                if (($coverage[$package['product_id']][$provider]['mapped'] ?? 0) === 0) {
                    continue;
                }

                $owners[$provider][] = $this->factLabel($package['fact_type']);
                if ($policyId !== null) {
                    $perPolicy[$policyId] = $labels[$provider] ?? $provider;
                    $ownerKeys[$policyId] = $provider;
                }
                break;
            }
        }

        $lines = [];
        foreach ($roster as $entry) {
            $provider = $entry['provider'];
            [$mapped, $cashToken] = $this->representative($group['packages'], $coverage, $provider);

            // Left-column id is cash / EQ only. Futures legs must not appear here as "3 ids" —
            // Silver has no cash market, so the cell is empty even when three futures are mapped.
            $token = $cashToken ?? $catalogueTokens[$provider] ?? null;

            if ($entry['lane'] !== 'collection') {
                $lines[] = [
                    'provider' => $provider,
                    'label' => $entry['label'],
                    'token' => $token,
                    'mapped' => 0,
                    'has_cash' => $token !== null,
                    'role' => self::ROLE_OTHER_LANE,
                    'facts' => [],
                    'note' => $entry['lane'].' pipeline only',
                ];

                continue;
            }

            $facts = array_values(array_unique($owners[$provider] ?? []));

            $role = match (true) {
                $facts !== [] => self::ROLE_PRIMARY,
                isset($blocked[$provider]) => self::ROLE_UNAVAILABLE,
                $mapped === 0 => self::ROLE_UNMAPPED,
                isset($named[$provider]) => self::ROLE_FALLBACK,
                default => self::ROLE_IDLE,
            };

            $lines[] = [
                'provider' => $provider,
                'label' => $entry['label'],
                'token' => $token,
                'mapped' => $mapped,
                'has_cash' => $token !== null,
                'role' => $role,
                'facts' => $facts,
                'note' => $role === self::ROLE_UNAVAILABLE ? (string) $blocked[$provider] : '',
            ];
        }

        return [$lines, $perPolicy, $ownerKeys];
    }

    /**
     * Broker tokens for the Packages column — cash and futures only; options deferred.
     *
     * @param  array<string, array{packages: list<array{policy_id?: int, product_id: int, fact_type: string}>}>  $groups
     * @param  array<int, string>  $ownerKeys  policy_id => provider key
     * @return array<int, list<array{token: string, label: ?string}>>
     */
    private function packageInstrumentIds(array $groups, array $ownerKeys): array
    {
        $wanted = [];
        foreach ($groups as $group) {
            foreach ($group['packages'] as $package) {
                $policyId = $package['policy_id'] ?? null;
                if ($policyId === null || ! isset($ownerKeys[$policyId])) {
                    continue;
                }
                // Options stay out of this column until their id display is designed.
                if ($package['fact_type'] === 'option_chain') {
                    continue;
                }

                $wanted[$policyId] = [
                    'product_id' => $package['product_id'],
                    'provider' => $ownerKeys[$policyId],
                    'fact_type' => $package['fact_type'],
                ];
            }
        }

        if ($wanted === []) {
            return [];
        }

        $productIds = array_values(array_unique(array_column($wanted, 'product_id')));
        $providers = array_values(array_unique(array_column($wanted, 'provider')));

        $rows = DB::table('provider_instrument_map as m')
            ->join('instruments as i', 'i.id', '=', 'm.instrument_id')
            ->whereIn('i.product_id', $productIds)
            ->whereIn('m.provider', $providers)
            ->where('m.is_active', true)
            ->whereIn('i.kind', ['equity', 'index', 'spot', 'future'])
            ->orderBy('i.expiry_date')
            ->orderBy('m.provider_token')
            ->get([
                'i.product_id',
                'i.kind',
                'i.expiry_date',
                'm.provider',
                'm.provider_token',
            ]);

        $byProductProvider = [];
        foreach ($rows as $row) {
            $key = ((int) $row->product_id).'|'.$row->provider;
            $byProductProvider[$key][] = $row;
        }

        $out = [];
        foreach ($wanted as $policyId => $meta) {
            $key = $meta['product_id'].'|'.$meta['provider'];
            $ids = [];
            foreach ($byProductProvider[$key] ?? [] as $row) {
                $kind = (string) $row->kind;
                // Cash / index packages: only the non-dated series. Futures packages: dated futures.
                if ($kind === 'future' && $row->expiry_date === null) {
                    continue;
                }
                if (in_array($kind, ['equity', 'index', 'spot'], true) && $row->expiry_date !== null) {
                    continue;
                }

                $ids[] = [
                    'token' => (string) $row->provider_token,
                    'label' => $row->expiry_date !== null
                        ? CarbonImmutable::parse((string) $row->expiry_date)->format('M Y')
                        : null,
                ];
            }
            $out[$policyId] = $ids;
        }

        return $out;
    }

    /**
     * Cash / index token per provider from the staging catalogue — not the collection map.
     *
     * @param  list<array{symbol: string, venue: string}>  $lookups
     * @return array<string, array<string, string>>  keyed by "SYMBOL|VENUE" then provider => token
     */
    private function catalogueTokens(array $lookups): array
    {
        if ($lookups === []) {
            return [];
        }

        $exchanges = [];
        $symbols = [];
        foreach ($lookups as $lookup) {
            $symbols[] = $lookup['symbol'];
            foreach (self::CATALOGUE_CASH_EXCHANGES[$lookup['venue']] ?? [$lookup['venue']] as $exchange) {
                $exchanges[] = $exchange;
            }
        }

        $rows = DB::table('instrument_master')
            ->whereIn('exchange', array_values(array_unique($exchanges)))
            ->where(function ($q) use ($symbols) {
                foreach (array_unique($symbols) as $symbol) {
                    $q->orWhere(function ($inner) use ($symbol) {
                        $inner->where('name', $symbol)
                            ->orWhere('symbol', $symbol)
                            ->orWhere('symbol', 'like', $symbol.'-%')
                            ->orWhere('symbol', 'like', '%:'.$symbol.'-%');
                    });
                }
            })
            ->where(function ($q) {
                // Equity cash + index rows only — F&O legs would flood the cell with strike noise.
                $q->whereIn('instrument_type', ['EQ', 'AMXIDX', 'INDEX', ''])
                    ->orWhereNull('instrument_type');
            })
            ->where('is_active', true)
            ->get(['source', 'exchange', 'instrument_token', 'symbol', 'name', 'instrument_type']);

        $out = [];
        foreach ($lookups as $lookup) {
            $key = $lookup['symbol'].'|'.$lookup['venue'];
            $allowed = self::CATALOGUE_CASH_EXCHANGES[$lookup['venue']] ?? [$lookup['venue']];
            $symbol = strtoupper($lookup['symbol']);

            foreach ($rows as $row) {
                if (! in_array((string) $row->exchange, $allowed, true)) {
                    continue;
                }
                if (! $this->catalogueMatches($symbol, (string) $row->name, (string) $row->symbol)) {
                    continue;
                }
                // Block / odd-lot scrips share the name but are not the cash series we collect.
                if (preg_match('/-(BL|BE|BZ|IL|SM)$/i', (string) $row->symbol) === 1) {
                    continue;
                }

                $provider = (string) $row->source;
                $out[$key][$provider] ??= (string) $row->instrument_token;
            }
        }

        return $out;
    }

    private function catalogueMatches(string $symbol, string $name, string $rowSymbol): bool
    {
        $name = strtoupper(trim($name));
        $rowSymbol = strtoupper(trim($rowSymbol));

        return $name === $symbol
            || $rowSymbol === $symbol
            || str_starts_with($rowSymbol, $symbol.'-')
            || str_contains($rowSymbol, ':'.$symbol.'-');
    }

    /**
     * `mapped` counts every wired leg (drives primary / fallback / unmapped).
     * `cash_token` is only the EQ / index / spot id — never a futures or option leg.
     *
     * @param  list<array{product_id: int, fact_type: string, precedence: list<string>}>  $packages
     * @param  array<int, array<string, array{mapped: int, cash_token: ?string}>>  $coverage
     * @return array{0: int, 1: ?string}
     */
    private function representative(array $packages, array $coverage, string $provider): array
    {
        $mapped = 0;
        $cashToken = null;

        foreach (array_unique(array_column($packages, 'product_id')) as $productId) {
            $entry = $coverage[$productId][$provider] ?? null;
            if ($entry === null) {
                continue;
            }

            $mapped += $entry['mapped'];
            $cashToken ??= $entry['cash_token'];
        }

        return [$mapped, $cashToken];
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, string>  product_id => kind
     */
    private function productKinds(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return DB::table('products')
            ->whereIn('id', $productIds)
            ->pluck('kind', 'id')
            ->map(fn ($k) => (string) $k)
            ->all();
    }

    /**
     * Capture session per option_chain policy, read from the policy's own selector — the same
     * value the scheduler filters on.
     *
     * @param  array<string, array{packages: list<array{policy_id?: int, fact_type: string}>}>  $groups
     * @return array<int, string>  policy_id => session
     */
    private function chainSessions(array $groups): array
    {
        $policyIds = [];
        foreach ($groups as $group) {
            foreach ($group['packages'] as $package) {
                if (($package['fact_type'] ?? null) === 'option_chain' && isset($package['policy_id'])) {
                    $policyIds[] = (int) $package['policy_id'];
                }
            }
        }

        if ($policyIds === []) {
            return [];
        }

        $out = [];
        foreach (DB::table('collection_policies')->whereIn('id', array_unique($policyIds))->get(['id', 'selector']) as $row) {
            $selector = is_string($row->selector) ? (json_decode($row->selector, true) ?: []) : ((array) $row->selector);
            $session = $selector['capture']['session'] ?? null;
            if (is_string($session) && $session !== '') {
                $out[(int) $row->id] = $session;
            }
        }

        return $out;
    }

    /**
     * Absence of a capability row is unknown, not denial — `option_chain` has no rows at all, and
     * treating unknown as "cannot" would report every chain as collected by nobody.
     *
     * @param  array<string, array<string, array<string, array{supported: bool, notes: ?string}>>>  $capabilities
     * @return array{supported: bool, notes: ?string}
     */
    private function capable(array $capabilities, string $provider, string $factType, string $venue): array
    {
        return $capabilities[$provider][$factType][$venue]
            ?? $capabilities[$provider][$factType]['*']
            ?? ['supported' => true, 'notes' => null];
    }

    /** @return array<int, array<string, array{mapped: int, cash_token: ?string}>> */
    private function coverage(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        // Aggregated in SQL: an option product can hold thousands of legs, and this runs per page load.
        $rows = DB::table('provider_instrument_map as m')
            ->join('instruments as i', 'i.id', '=', 'm.instrument_id')
            ->whereIn('i.product_id', $productIds)
            ->where('m.is_active', true)
            ->groupBy('i.product_id', 'm.provider')
            ->get([
                DB::raw('i.product_id as product_id'),
                DB::raw('m.provider as provider'),
                DB::raw('COUNT(*) as mapped'),
                // Cash id only: equity / index / spot. Futures and options stay out of this column.
                DB::raw("MIN(CASE WHEN i.kind IN ('equity', 'index', 'spot') THEN m.provider_token END) as cash_token"),
                DB::raw("SUM(CASE WHEN i.kind IN ('equity', 'index', 'spot') THEN 1 ELSE 0 END) as cash_mapped"),
            ]);

        $coverage = [];
        foreach ($rows as $row) {
            $cashMapped = (int) $row->cash_mapped;
            $coverage[(int) $row->product_id][(string) $row->provider] = [
                'mapped' => (int) $row->mapped,
                // Only print when exactly one cash instrument — two would be ambiguous.
                'cash_token' => $cashMapped === 1 ? (string) $row->cash_token : null,
            ];
        }

        return $coverage;
    }

    /** @return array<string, array<string, array<string, array{supported: bool, notes: ?string}>>> */
    private function capabilities(): array
    {
        $indexed = [];
        foreach (DB::table('provider_capabilities')->get() as $row) {
            $indexed[(string) $row->provider][(string) $row->fact_type][(string) $row->venue_code] = [
                'supported' => (bool) $row->is_supported,
                'notes' => $row->notes !== null ? (string) $row->notes : null,
            ];
        }

        return $indexed;
    }

    /** @return list<array{provider: string, label: string, lane: string}> */
    private function roster(): array
    {
        $roster = [];
        foreach ((array) config('marketdata.provider_roster', []) as $entry) {
            $provider = (string) ($entry['provider'] ?? '');
            if ($provider === '') {
                continue;
            }

            $roster[] = [
                'provider' => $provider,
                'label' => (string) ($entry['label'] ?? $provider),
                'lane' => (string) ($entry['lane'] ?? 'collection'),
            ];
        }

        return $roster;
    }

    private function factLabel(string $factType): string
    {
        return self::FACT_LABELS[$factType] ?? str_replace('_', ' ', $factType);
    }
}
