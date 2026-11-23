<?php

namespace App\Domain\MarketData\Provider\Health;

use App\Domain\MarketData\Acquisition\Services\CandleAcquisitionRegistry;
use App\Domain\MarketData\Provider\Limits\LimitDimension;
use App\Domain\MarketData\Provider\Limits\ProviderLimitRegistry;
use App\Domain\MarketData\Provider\Limits\ProviderUsage;
use App\Domain\MarketData\Provider\Routing\ReportsAuthState;
use App\Domain\MarketData\Provider\Routing\RoutingOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The Provider / API Master — one row per source, assembled from the CANONICAL path.
 *
 * Replaces health derived from `sync_runs` / `watch_set`, which described a pipeline that has been
 * retired: both tables are empty, so the old panel reported on nothing while looking informative.
 * Every signal here comes from something still true — declared capabilities and limits, the
 * canonical bar store, the router's own outcomes, and the adapters themselves.
 *
 * Mapping coverage counts ONLY instruments TradeGenome has onboarded. A provider's catalogue may
 * hold a million symbols; how many it knows is not interesting, and showing it would imply we might
 * collect them. What matters is how much of OUR universe it can address.
 */
final class ProviderMasterReadModel
{
    /** Window for "recent" failure counts. A day covers a full session on every venue we collect. */
    private const RECENT_HOURS = 24;

    public function __construct(
        private readonly CandleAcquisitionRegistry $adapters,
        private readonly ProviderLimitRegistry $limits,
        ?ProviderUsage $usage = null,
    ) {
        // Laravel's container passes the null default for an optional argument instead of building the class (23 Nov:
        // the budget guard was silently off), so the counter is created here when none is given.
        $this->usage = $usage ?? new ProviderUsage;
    }

    private readonly ProviderUsage $usage;

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        $onboarded = (int) DB::table('instruments')->where('is_active', true)->count();
        $since = CarbonImmutable::now()->subHours(self::RECENT_HOURS);

        $rows = [];
        foreach ($this->providers() as $provider) {
            $rows[] = $this->describe($provider, $onboarded, $since);
        }

        return $rows;
    }

    /**
     * Every provider we know of, from any angle: registered adapters, declared limits, declared
     * capabilities and the display roster. A source configured but not yet wired to canonical
     * acquisition still appears — hiding it would misrepresent what is set up.
     *
     * @return list<string>
     */
    private function providers(): array
    {
        $keys = array_merge(
            $this->adapters->providers(),
            $this->limits->declared(),
            array_column((array) config('marketdata.provider_roster', []), 'provider'),
            DB::table('provider_capabilities')->distinct()->pluck('provider')->all(),
        );

        $keys = array_values(array_unique(array_filter(array_map('strval', $keys))));
        sort($keys);

        return $keys;
    }

    /** @return array<string, mixed> */
    private function describe(string $provider, int $onboarded, CarbonImmutable $since): array
    {
        $adapter = $this->adapters->for($provider);
        $limits = $this->limits->for($provider);
        $roster = collect((array) config('marketdata.provider_roster', []))->firstWhere('provider', $provider);

        $mapped = (int) DB::table('provider_instrument_map as m')
            ->join('instruments as i', 'i.id', '=', 'm.instrument_id')
            ->where('m.provider', $provider)
            ->where('m.is_active', true)
            ->where('i.is_active', true)
            ->distinct()
            ->count('m.instrument_id');

        $lastCanonicalWrite = DB::table('instrument_bars')->where('provider', $provider)->max('updated_at');
        $outcomes = $this->recentOutcomes($provider, $since);
        $auth = $this->authStatus($adapter);

        return [
            'provider' => $provider,
            'label' => $roster['label'] ?? ucfirst($provider),
            'type' => $limits->type,
            'lane' => $roster['lane'] ?? null,

            // "Enabled" here means: can it actually serve canonical acquisition today? A provider
            // with no adapter is configured, not connected — and the page says which.
            'canonical' => $adapter !== null,
            'enabled' => $adapter !== null,

            'auth' => $auth,
            'last_success' => $lastCanonicalWrite,
            'last_routed_success' => $outcomes['last_success'],
            'health' => $this->health($adapter, $auth, $outcomes)->value,

            'capabilities' => $this->capabilities($provider),
            'mapping' => [
                'mapped' => $mapped,
                'onboarded' => $onboarded,
                'percent' => $onboarded > 0 ? (int) round($mapped / $onboarded * 100) : 0,
            ],
            'limits' => $this->pacingSummary($limits),
            // doc 17 Z2: what we actually sent, beside the limits it must stay under
            'requests' => $this->usage->snapshot($provider),
            'recent' => [
                'window_hours' => self::RECENT_HOURS,
                'used' => $outcomes['used'],
                'rate_limited' => $outcomes['rate_limited'],
                'failed' => $outcomes['failed'],
                'skipped' => $outcomes['skipped'],
            ],
            'last_failure' => $outcomes['last_failure'],
            'demerits' => $limits->demerits,
        ];
    }

    /**
     * Health from what the router actually observed, not from a probe.
     *
     * A provider is only UNAVAILABLE on positive evidence — it says so, or every recent attempt
     * failed. Silence stays UNKNOWN, because a source nobody has asked today has not proven
     * anything, and calling that healthy is how a dead feed goes unnoticed.
     *
     * @param  array<string, mixed>  $outcomes
     */
    private function health(?object $adapter, string $auth, array $outcomes): ProviderHealthState
    {
        if ($auth === 'FAILED') {
            return ProviderHealthState::Unavailable;
        }

        $bad = $outcomes['rate_limited'] + $outcomes['failed'];

        if ($outcomes['used'] > 0) {
            return $bad > 0 ? ProviderHealthState::Degraded : ProviderHealthState::Healthy;
        }

        if ($bad > 0) {
            return ProviderHealthState::Unavailable;   // asked, never once succeeded
        }

        return ProviderHealthState::Unknown;
    }

    /** OK / FAILED / UNKNOWN — only adapters that can genuinely answer are asked. */
    private function authStatus(?object $adapter): string
    {
        if (! $adapter instanceof ReportsAuthState) {
            return 'UNKNOWN';
        }

        try {
            return $adapter->authState();
        } catch (Throwable) {
            return 'UNKNOWN';
        }
    }

    /** @return array<string, mixed> */
    private function recentOutcomes(string $provider, CarbonImmutable $since): array
    {
        $counts = DB::table('provider_health_events')
            ->where('provider', $provider)
            ->where('occurred_at', '>=', $since)
            ->selectRaw('outcome, COUNT(*) n, MAX(occurred_at) last_at')
            ->groupBy('outcome')
            ->get()
            ->keyBy('outcome');

        $skipped = 0;
        foreach ([RoutingOutcome::NoAdapter, RoutingOutcome::Unsupported, RoutingOutcome::NoMapping, RoutingOutcome::Unavailable] as $o) {
            $skipped += (int) ($counts[$o->value]->n ?? 0);
        }

        $lastFailure = DB::table('provider_health_events')
            ->where('provider', $provider)
            ->whereIn('outcome', [RoutingOutcome::RateLimited->value, RoutingOutcome::Failed->value])
            ->orderByDesc('occurred_at')
            ->first(['outcome', 'detail', 'occurred_at']);

        return [
            'used' => (int) ($counts[RoutingOutcome::Used->value]->n ?? 0),
            'rate_limited' => (int) ($counts[RoutingOutcome::RateLimited->value]->n ?? 0),
            'failed' => (int) ($counts[RoutingOutcome::Failed->value]->n ?? 0),
            'skipped' => $skipped,
            'last_success' => $counts[RoutingOutcome::Used->value]->last_at ?? null,
            'last_failure' => $lastFailure === null ? null : [
                'outcome' => $lastFailure->outcome,
                'detail' => $lastFailure->detail,
                'at' => $lastFailure->occurred_at,
            ],
        ];
    }

    /**
     * Declared capabilities with their status. Absence of a row is UNVERIFIED, not unsupported —
     * the same rule the router applies, so the page cannot imply a denial the router ignores.
     *
     * @return list<array<string, mixed>>
     */
    private function capabilities(string $provider): array
    {
        return DB::table('provider_capabilities')
            ->where('provider', $provider)
            ->orderBy('fact_type')
            ->get(['fact_type', 'venue_code', 'is_supported', 'is_verified', 'notes'])
            ->map(fn ($r) => [
                'fact' => $r->fact_type,
                'venue' => $r->venue_code,
                'status' => ! $r->is_supported ? 'UNSUPPORTED' : ($r->is_verified ? 'SUPPORTED' : 'UNVERIFIED'),
                'note' => $r->notes,
            ])
            ->all();
    }

    /** @return list<array<string, mixed>> only the dimensions actually established */
    private function pacingSummary(object $limits): array
    {
        $out = [];
        foreach ([
            LimitDimension::MinRequestIntervalMs, LimitDimension::RequestsPerSecond,
            LimitDimension::CreditsPerDay, LimitDimension::CreditsPerMinute,
            LimitDimension::MaxWindowDays, LimitDimension::MaxStreamSubscriptions,
        ] as $dimension) {
            $limit = $limits->limit($dimension);
            if ($limit->isKnown()) {
                $out[] = ['name' => $dimension->value, 'value' => $limit->value, 'source' => $limit->source->value];
            }
        }

        return $out;
    }
}
