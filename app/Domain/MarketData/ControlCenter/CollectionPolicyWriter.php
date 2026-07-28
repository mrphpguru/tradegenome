<?php

namespace App\Domain\MarketData\ControlCenter;

use App\Domain\MarketData\MarketServices\StorageEstimator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The ONLY path through which collection policy changes — Control Center slice B.
 *
 * A control plane is not a form. `propose()` computes what would happen and returns it unwritten;
 * `apply()` writes the change and its audit row IN THE SAME TRANSACTION, so an applied change that
 * is not audited is impossible. `revert()` restores a previous state as a new, audited change
 * rather than by deletion — the trail is append-only, because "who turned this off and when" must
 * survive the turning back on.
 *
 * Two gates exist because two mistakes are qualitatively different:
 *   - Disabling a PROSPECTIVE-ONLY fact permanently forfeits data no vendor sells and no backfill
 *     can reach. It requires typing the scope name.
 *   - Exceeding the platform's daily volume budget is recoverable but expensive. It requires an
 *     explicit acknowledgement.
 * A change that cannot possibly work — a provider that does not serve the fact — is BLOCKED, since
 * no acknowledgement makes it work.
 */
final class CollectionPolicyWriter
{
    public function __construct(private readonly StorageEstimator $estimator) {}

    /**
     * Compute a change without writing anything.
     *
     * @param  array<string, array{is_active?: bool, live_enabled?: bool, backfill_enabled?: bool,
     *          cadence_seconds?: ?int, history_depth_days?: ?int, retention_days?: ?int,
     *          provider_precedence?: array<int, string>, selector?: ?array}>  $desired  keyed by fact_type
     */
    public function propose(string $scopeType, int $scopeId, array $desired): PolicyChangeSet
    {
        $existing = $this->policies($scopeType, $scopeId)->keyBy('fact_type');
        $instrumentCount = $this->instrumentCount($scopeType, $scopeId);
        $sessionMinutes = $this->sessionMinutes($scopeType, $scopeId);

        $changes = [];
        $warnings = [];
        $after = collect();

        foreach ($existing as $factType => $policy) {
            $after->put($factType, clone $policy);
        }

        foreach ($desired as $factType => $wanted) {
            $before = $existing->get($factType);
            $proposed = $this->merge($before, $factType, $wanted, $scopeType, $scopeId);

            if ($before !== null && $this->identical($before, $proposed)) {
                continue;
            }

            $changes[] = [
                'fact_type' => $factType,
                'before' => $before !== null ? (array) $before : null,
                'after' => (array) $proposed,
                'verb' => $this->verb($before, $proposed),
            ];

            $after->put($factType, $proposed);

            foreach ($this->warningsFor($before, $proposed, $factType, $scopeType, $scopeId) as $warning) {
                $warnings[] = $warning;
            }
        }

        $rowsBefore = $this->estimate($existing, $instrumentCount, $sessionMinutes);
        $rowsAfter = $this->estimate($after, $instrumentCount, $sessionMinutes);

        foreach ($this->budgetWarnings($rowsAfter['rows'], $rowsBefore['rows']) as $warning) {
            $warnings[] = $warning;
        }

        return new PolicyChangeSet(
            scopeType: $scopeType,
            scopeId: $scopeId,
            scopeLabel: $this->label($scopeType, $scopeId),
            changes: $changes,
            rowsBefore: $rowsBefore['rows'],
            rowsAfter: $rowsAfter['rows'],
            bytesBefore: $rowsBefore['bytes'],
            bytesAfter: $rowsAfter['bytes'],
            warnings: $warnings,
        );
    }

    /**
     * Apply a proposal. The policy write and its audit row share one transaction — an applied
     * change that is not recorded must be impossible, not merely unlikely.
     *
     * @return int the policy_changes id
     */
    public function apply(PolicyChangeSet $set, int $userId, ?string $reason = null): int
    {
        if ($set->isEmpty()) {
            throw new \InvalidArgumentException('Nothing to apply.');
        }

        if ($set->isBlocked()) {
            throw new \RuntimeException('This change cannot be applied: '.collect($set->warnings)
                ->firstWhere('level', PolicyWarning::BLOCKING)?->title);
        }

        return DB::transaction(function () use ($set, $userId, $reason) {
            foreach ($set->changes as $change) {
                $this->write($set->scopeType, $set->scopeId, $change);
            }

            return DB::table('policy_changes')->insertGetId([
                'scope_type' => $set->scopeType,
                'scope_id' => $set->scopeId,
                'summary' => \Illuminate\Support\Str::limit($set->summary(), 250),
                'before' => json_encode(array_column($set->changes, 'before')),
                'after' => json_encode(array_column($set->changes, 'after')),
                'rows_before' => $set->rowsBefore,
                'rows_after' => $set->rowsAfter,
                // The warnings the operator was actually shown — what makes a later review of a
                // bad decision possible rather than a matter of recollection.
                'warnings' => json_encode(array_map(fn (PolicyWarning $w) => $w->toArray(), $set->warnings)),
                'reason' => $reason,
                'applied_by' => $userId,
                'applied_at' => CarbonImmutable::now('UTC'),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    /**
     * Restore the state a change replaced, as a NEW audited change. Reverting by deleting the
     * original row would erase the fact that it ever happened, and the trail exists precisely to
     * answer "what changed on the 3rd" after someone has already put it back.
     */
    public function revert(int $changeId, int $userId): int
    {
        $change = DB::table('policy_changes')->find($changeId);
        if ($change === null || $change->reverted_at !== null) {
            throw new \InvalidArgumentException('Change not found or already reverted.');
        }

        $desired = [];
        foreach (json_decode($change->before, true) ?? [] as $before) {
            if ($before === null) {
                continue;   // the change created this policy; reverting means disabling it
            }
            $desired[$before['fact_type']] = [
                'is_active' => (bool) $before['is_active'],
                'live_enabled' => (bool) ($before['live_enabled'] ?? true),
                'backfill_enabled' => (bool) ($before['backfill_enabled'] ?? false),
                'cadence_seconds' => $before['cadence_seconds'] ?? null,
                'history_depth_days' => $before['history_depth_days'] ?? null,
                'retention_days' => $before['retention_days'] ?? null,
                'provider_precedence' => json_decode((string) ($before['provider_precedence'] ?? '[]'), true) ?: [],
            ];
        }

        // Policies the change CREATED have no before-state; reverting turns them off.
        foreach (json_decode($change->after, true) ?? [] as $i => $after) {
            $before = (json_decode($change->before, true) ?? [])[$i] ?? null;
            if ($before === null && $after !== null) {
                $desired[$after['fact_type']] = ['is_active' => false];
            }
        }

        $set = $this->propose($change->scope_type, (int) $change->scope_id, $desired);
        $revertId = $this->apply($set, $userId, 'Revert of change #'.$changeId);

        DB::table('policy_changes')->where('id', $changeId)->update([
            'reverted_at' => CarbonImmutable::now('UTC'),
            'reverted_by_change_id' => $revertId,
            'updated_at' => now(),
        ]);

        return $revertId;
    }

    // ── internals ──────────────────────────────────────────────────────────────────────────────

    private function write(string $scopeType, int $scopeId, array $change): void
    {
        $after = $change['after'];
        $key = [
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'fact_type' => $after['fact_type'],
            'granularity' => $after['granularity'] ?? null,
        ];

        DB::table('collection_policies')->updateOrInsert($key, [
            'is_active' => $after['is_active'],
            'live_enabled' => $after['live_enabled'],
            'backfill_enabled' => $after['backfill_enabled'],
            'cadence_seconds' => $after['cadence_seconds'],
            'history_depth_days' => $after['history_depth_days'],
            'retention_days' => $after['retention_days'],
            'provider_precedence' => $after['provider_precedence'],
            'selector' => $after['selector'] ?? null,
            'is_prospective_only' => $after['is_prospective_only'],
            'updated_at' => now(),
            'created_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $wanted */
    private function merge(?object $before, string $factType, array $wanted, string $scopeType, int $scopeId): object
    {
        $precedence = $wanted['provider_precedence'] ?? null;

        return (object) [
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'fact_type' => $factType,
            'granularity' => $wanted['granularity'] ?? $before?->granularity,
            'is_active' => (bool) ($wanted['is_active'] ?? $before?->is_active ?? false),
            'live_enabled' => (bool) ($wanted['live_enabled'] ?? $before?->live_enabled ?? true),
            'backfill_enabled' => (bool) ($wanted['backfill_enabled'] ?? $before?->backfill_enabled ?? false),
            'cadence_seconds' => array_key_exists('cadence_seconds', $wanted) ? $wanted['cadence_seconds'] : $before?->cadence_seconds,
            'history_depth_days' => array_key_exists('history_depth_days', $wanted) ? $wanted['history_depth_days'] : $before?->history_depth_days,
            'retention_days' => array_key_exists('retention_days', $wanted) ? $wanted['retention_days'] : $before?->retention_days,
            'provider_precedence' => $precedence !== null ? json_encode(array_values($precedence)) : ($before?->provider_precedence ?? json_encode([])),
            'selector' => array_key_exists('selector', $wanted)
                ? ($wanted['selector'] !== null ? json_encode($wanted['selector']) : null)
                : ($before?->selector ?? null),
            // Prospective-only is a property of the FACT, not an operator choice — intraday OI and
            // depth have no historical source anywhere, whoever configures them.
            'is_prospective_only' => in_array($factType, ['open_interest', 'depth', 'quotes'], true),
        ];
    }

    /**
     * A no-op must be recognised as one, so re-affirming the current configuration produces no
     * change, no audit row and no alarming preview.
     *
     * Booleans are normalised through int, NOT through string: `(string) false` is the empty
     * string while the database returns "0", so a plain string comparison reports every false flag
     * as a difference — and every save would then look like a real change.
     */
    private function identical(object $before, object $after): bool
    {
        $normalise = static fn (mixed $value): string => match (true) {
            is_bool($value) => (string) (int) $value,
            $value === null => '',
            default => (string) $value,
        };

        foreach (['is_active', 'live_enabled', 'backfill_enabled', 'cadence_seconds',
            'history_depth_days', 'retention_days', 'provider_precedence', 'selector'] as $field) {
            if ($normalise($before->{$field} ?? null) !== $normalise($after->{$field} ?? null)) {
                return false;
            }
        }

        return true;
    }

    private function verb(?object $before, object $after): string
    {
        return match (true) {
            $before === null => 'enable',
            ! $before->is_active && $after->is_active => 'enable',
            $before->is_active && ! $after->is_active => 'disable',
            default => 'reconfigure',
        };
    }

    /** @return array<int, PolicyWarning> */
    private function warningsFor(?object $before, object $after, string $factType, string $scopeType, int $scopeId): array
    {
        $warnings = [];

        // Turning OFF a prospective-only fact destroys data permanently. Turning it ON does not,
        // so the gate is deliberately asymmetric — friction where the mistake is unrecoverable.
        $wasOn = $before?->is_active ?? false;
        if ($wasOn && ! $after->is_active && $after->is_prospective_only) {
            $warnings[] = PolicyWarning::irreversible(
                'Permanent data loss: '.str_replace('_', ' ', $factType),
                'Intraday '.str_replace('_', ' ', $factType).' has no historical source — no vendor sells it and no backfill can reach it. Every session not collected while this is off is lost forever, even if you turn it back on.'
            );
        }

        // A provider list that cannot serve the fact is not a warning to acknowledge, it is a
        // configuration that silently collects nothing.
        if ($after->is_active) {
            $precedence = json_decode((string) $after->provider_precedence, true) ?: [];
            $capable = DB::table('provider_capabilities')
                ->where('fact_type', $factType)->where('is_supported', true)
                ->pluck('provider')->all();

            $usable = array_intersect($precedence, $capable);

            if ($precedence !== [] && $usable === []) {
                $warnings[] = PolicyWarning::blocking(
                    'No provider can serve '.str_replace('_', ' ', $factType),
                    'None of '.implode(', ', $precedence).' supports this fact. Enabling it would collect nothing. Capable providers: '.(implode(', ', $capable) ?: 'none registered').'.'
                );
            } elseif (count($usable) < count($precedence)) {
                $warnings[] = PolicyWarning::advisory(
                    'Some providers cannot serve '.str_replace('_', ' ', $factType),
                    implode(', ', array_diff($precedence, $capable)).' will be skipped — they do not support this fact.'
                );
            }
        }

        return $warnings;
    }

    /** @return array<int, PolicyWarning> */
    private function budgetWarnings(int $rowsAfter, int $rowsBefore): array
    {
        $budget = (int) config('marketdata.control_center.daily_row_budget', 12_000_000);
        if ($budget <= 0) {
            return [];
        }

        // Platform total excluding this scope's contribution, plus what it would become.
        $platform = $this->estimator->platformTotal()['rows'] - $rowsBefore + $rowsAfter;

        if ($platform > $budget) {
            return [PolicyWarning::budget(
                'Exceeds the daily volume budget',
                sprintf(
                    'Projected %s rows/day against a %s budget. Applying this needs an explicit acknowledgement.',
                    StorageEstimator::humanRows($platform),
                    StorageEstimator::humanRows($budget),
                )
            )];
        }

        return [];
    }

    /** @param \Illuminate\Support\Collection<string, object> $policies */
    private function estimate($policies, int $instrumentCount, int $sessionMinutes): array
    {
        return $this->estimator->forPolicies($policies->map(function ($policy) use ($instrumentCount, $sessionMinutes) {
            $copy = clone $policy;
            $copy->instrument_count = $instrumentCount;
            $copy->session_minutes = $sessionMinutes;

            return $copy;
        }));
    }

    private function policies(string $scopeType, int $scopeId)
    {
        return DB::table('collection_policies')
            ->where('scope_type', $scopeType)->where('scope_id', $scopeId)->get();
    }

    private function instrumentCount(string $scopeType, int $scopeId): int
    {
        return DB::table('instruments')->where('is_active', true)
            ->when($scopeType === 'product',
                fn ($q) => $q->where('product_id', $scopeId),
                fn ($q) => $q->where('id', $scopeId))
            ->count();
    }

    private function sessionMinutes(string $scopeType, int $scopeId): int
    {
        $schedule = DB::table('products as p')
            ->join('exchange_segments as s', 's.id', '=', 'p.exchange_segment_id')
            ->when($scopeType === 'product',
                fn ($q) => $q->where('p.id', $scopeId),
                fn ($q) => $q->join('instruments as i', 'i.product_id', '=', 'p.id')->where('i.id', $scopeId))
            ->first(['s.session_open', 's.session_close']);

        return $this->estimator->sessionMinutes($schedule->session_open ?? null, $schedule->session_close ?? null);
    }

    private function label(string $scopeType, int $scopeId): string
    {
        return $scopeType === 'product'
            ? (string) (DB::table('products')->where('id', $scopeId)->value('name') ?? "Product #{$scopeId}")
            : (string) (DB::table('instruments')->where('id', $scopeId)->value('canonical_key') ?? "Instrument #{$scopeId}");
    }
}
