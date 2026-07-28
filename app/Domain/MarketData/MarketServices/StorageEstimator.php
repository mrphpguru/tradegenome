<?php

namespace App\Domain\MarketData\MarketServices;

use Illuminate\Support\Facades\DB;

/**
 * MARKET SERVICES — projected ingestion volume for a collection configuration.
 *
 * DERIVED, NEVER STORED (control-centre design §2.3). A persisted `estimated_rows_per_day` column
 * goes stale the moment a policy changes and then lies confidently — and a cost figure that can be
 * wrong is worse than none, because it will be trusted. Recomputing from live policy is also what
 * lets the impact preview stay honest while an operator is still toggling.
 *
 * MS-1 (pure): deterministic for a given configuration, no clock, no provider.
 *
 * The estimate is deliberately coarse and rounded up. Its job is to make the difference between
 * "ATM ±5" and "full chain" unmissable — a 21× gap — not to predict disk usage to the megabyte.
 * Precision here would be false confidence; the order of magnitude is the decision.
 */
final class StorageEstimator
{
    /**
     * Approximate bytes per stored row, including index overhead. Measured shape, not a guess at
     * compression: a quote row carries a depth JSON blob and is far heavier than a bar.
     */
    private const BYTES_PER_ROW = [
        'bars' => 120,
        'quotes' => 320,          // includes best-5 depth JSON
        'depth' => 400,
        'open_interest' => 120,
        'settlement' => 100,
    ];

    /** Facts that are written once per session rather than on a cadence. */
    private const EOD_FACTS = ['settlement'];

    /**
     * Projected daily volume for one policy applied to a given instrument count.
     *
     * @return array{rows: int, bytes: int}
     */
    public function forPolicy(object $policy, int $instrumentCount, int $sessionMinutes): array
    {
        if ($instrumentCount === 0 || ! $policy->is_active) {
            return ['rows' => 0, 'bytes' => 0];
        }

        $factType = (string) $policy->fact_type;

        $perInstrument = in_array($factType, self::EOD_FACTS, true)
            ? 1
            : $this->samplesPerSession($policy, $sessionMinutes);

        // A bars policy with several granularities writes each of them.
        $streams = $factType === 'bars' ? max(1, $this->granularityCount($policy)) : 1;

        $rows = (int) ceil($instrumentCount * $perInstrument * $streams);

        return [
            'rows' => $rows,
            'bytes' => $rows * (self::BYTES_PER_ROW[$factType] ?? 200),
        ];
    }

    /**
     * Projected daily volume for a whole scope (a product, or the platform).
     *
     * @param  iterable<object>  $policies  each with an `instrument_count` and `session_minutes`
     * @return array{rows: int, bytes: int, by_fact: array<string, int>}
     */
    public function forPolicies(iterable $policies): array
    {
        $rows = 0;
        $bytes = 0;
        $byFact = [];

        foreach ($policies as $policy) {
            $estimate = $this->forPolicy(
                $policy,
                (int) ($policy->instrument_count ?? 0),
                (int) ($policy->session_minutes ?? 375),
            );

            $rows += $estimate['rows'];
            $bytes += $estimate['bytes'];
            $byFact[$policy->fact_type] = ($byFact[$policy->fact_type] ?? 0) + $estimate['rows'];
        }

        return ['rows' => $rows, 'bytes' => $bytes, 'by_fact' => $byFact];
    }

    /** Platform-wide projection — the number behind the budget meter. */
    public function platformTotal(): array
    {
        $policies = DB::table('collection_policies as cp')
            ->where('cp.is_active', true)
            ->leftJoin('products as p', function ($join) {
                $join->on('p.id', '=', 'cp.scope_id')->where('cp.scope_type', '=', 'product');
            })
            ->leftJoin('exchange_segments as s', 's.id', '=', 'p.exchange_segment_id')
            ->selectRaw('cp.*, s.session_open, s.session_close')
            ->get()
            ->map(function ($policy) {
                $policy->instrument_count = $this->instrumentCount($policy);
                $policy->session_minutes = $this->sessionMinutes($policy->session_open ?? null, $policy->session_close ?? null);

                return $policy;
            });

        return $this->forPolicies($policies);
    }

    /** How many instruments a policy's scope currently covers. */
    public function instrumentCount(object $policy): int
    {
        return DB::table('instruments')
            ->where('is_active', true)
            ->when(
                $policy->scope_type === 'product',
                fn ($q) => $q->where('product_id', $policy->scope_id),
                fn ($q) => $q->where('id', $policy->scope_id),
            )
            ->count();
    }

    /** Session length in minutes; defaults to a full NSE session when the schedule is unknown. */
    public function sessionMinutes(?string $open, ?string $close): int
    {
        if ($open === null || $close === null) {
            return 375;
        }

        [$oh, $om] = array_map('intval', explode(':', $open));
        [$ch, $cm] = array_map('intval', explode(':', $close));

        return max(1, ($ch * 60 + $cm) - ($oh * 60 + $om));
    }

    private function samplesPerSession(object $policy, int $sessionMinutes): float
    {
        $cadence = (int) ($policy->cadence_seconds ?? 0);
        if ($cadence <= 0) {
            return 0;   // no live cadence configured — backfill only, which is not a daily cost
        }

        return ($sessionMinutes * 60) / $cadence;
    }

    private function granularityCount(object $policy): int
    {
        $granularity = (string) ($policy->granularity ?? '');

        return $granularity === '' ? 1 : count(array_filter(explode(',', $granularity)));
    }

    /** Human-readable byte size — the control centre never shows raw byte counts. */
    public static function humanBytes(int $bytes): string
    {
        foreach ([['TB', 1024 ** 4], ['GB', 1024 ** 3], ['MB', 1024 ** 2], ['KB', 1024]] as [$unit, $size]) {
            if ($bytes >= $size) {
                return round($bytes / $size, $bytes / $size >= 100 ? 0 : 1).' '.$unit;
            }
        }

        return $bytes.' B';
    }

    /** Compact row counts — 714,000 reads as 714k, which is what the operator compares. */
    public static function humanRows(int $rows): string
    {
        return match (true) {
            $rows >= 1_000_000 => round($rows / 1_000_000, 1).'M',
            $rows >= 1_000 => round($rows / 1_000, 1).'k',
            default => (string) $rows,
        };
    }
}
