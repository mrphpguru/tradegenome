<?php

namespace App\Domain\MarketData\Acquisition\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Dual-read verification: does canonical `instrument_bars` say exactly what legacy
 * `market_candles` says, for every row that was migrated?
 *
 * Both tables carry `ts_utc`, so the comparison joins on the instant itself and never on a
 * wall-clock label. That matters: the legacy `ts` column is IST-labelled while the canonical
 * table is UTC-native, so a join on `ts` would silently compare bars 5h30m apart and report
 * healthy parity for a completely misaligned series.
 *
 * Read-only. It proves the copy is faithful; it does not switch any reader over.
 */
final class BarParityVerifier
{
    /** OHLCV equality tolerance. Both sides are DECIMAL, so this catches scale drift, not rounding. */
    private const EPSILON = 0.0000005;

    /**
     * Legacy rows are counted BOTH raw and per distinct instant, because the legacy table's unique
     * key is the IST-labelled `ts` while the canonical key is `ts_utc` — so the same bar can exist
     * twice under two labels and collapse to one canonical row. Reporting only the deduplicated
     * count would compare a collapsed set against itself and call the loss "parity".
     *
     * A collapse is lossless only when the duplicates AGREE. `conflicting_instants` counts the ones
     * that do not; any non-zero value means the upsert silently chose a winner, and the caller must
     * treat the series as unverified.
     *
     * @return array{
     *   legacy_rows: int, legacy_instants: int, duplicate_rows: int, conflicting_instants: int,
     *   canonical_rows: int, matched: int,
     *   missing_in_canonical: int, value_mismatches: int,
     *   samples: list<array{ts_utc: string, field: string, legacy: float, canonical: float}>
     * }
     */
    public function verify(
        string $instrument,
        string $segment,
        string $granularity,
        string $source,
        string $contractExpiry,
        int $instrumentId,
        ?CarbonImmutable $asOf = null,
    ): array {
        $shape = DB::table('market_candles')
            ->where('instrument', $instrument)
            ->where('segment', $segment)
            ->where('granularity', $granularity)
            ->where('source', $source)
            ->where('contract_expiry', $contractExpiry)
            ->when($asOf !== null, fn ($q) => $q->where('ts_utc', '<=', $asOf->format('Y-m-d H:i:s')))
            ->selectRaw('count(*) n_rows, count(distinct ts_utc) n_instants')
            ->first();

        $conflicting = DB::table('market_candles')
            ->where('instrument', $instrument)
            ->where('segment', $segment)
            ->where('granularity', $granularity)
            ->where('source', $source)
            ->where('contract_expiry', $contractExpiry)
            ->when($asOf !== null, fn ($q) => $q->where('ts_utc', '<=', $asOf->format('Y-m-d H:i:s')))
            ->groupBy('ts_utc')
            // Per-column rather than a concatenated hash: a group conflicts iff ANY column varies,
            // and `concat` is not portable across the MySQL app DB and the SQLite test DB.
            ->havingRaw('count(*) > 1 and (count(distinct open) > 1 or count(distinct high) > 1
                or count(distinct low) > 1 or count(distinct close) > 1
                or count(distinct coalesce(volume, -1)) > 1 or count(distinct coalesce(oi, -1)) > 1)')
            ->get(['ts_utc'])
            ->count();

        $legacy = DB::table('market_candles')
            ->where('instrument', $instrument)
            ->where('segment', $segment)
            ->where('granularity', $granularity)
            ->where('source', $source)
            ->where('contract_expiry', $contractExpiry)
            ->when($asOf !== null, fn ($q) => $q->where('ts_utc', '<=', $asOf->format('Y-m-d H:i:s')))
            ->orderBy('ts_utc')
            ->get(['ts_utc', 'open', 'high', 'low', 'close', 'volume', 'oi'])
            ->keyBy(fn ($r) => CarbonImmutable::parse((string) $r->ts_utc)->format('Y-m-d H:i:s'));

        $canonical = DB::table('instrument_bars')
            ->where('instrument_id', $instrumentId)
            ->where('granularity', $granularity)
            ->when($asOf !== null, fn ($q) => $q->where('ts_utc', '<=', $asOf->format('Y-m-d H:i:s')))
            ->orderBy('ts_utc')
            ->get(['ts_utc', 'open', 'high', 'low', 'close', 'volume', 'open_interest'])
            ->keyBy(fn ($r) => CarbonImmutable::parse((string) $r->ts_utc)->format('Y-m-d H:i:s'));

        $matched = 0;
        $missing = 0;
        $mismatches = 0;
        $samples = [];

        foreach ($legacy as $ts => $l) {
            $c = $canonical->get($ts);
            if ($c === null) {
                $missing++;

                continue;
            }

            $fields = [
                'open' => [(float) $l->open, (float) $c->open],
                'high' => [(float) $l->high, (float) $c->high],
                'low' => [(float) $l->low, (float) $c->low],
                'close' => [(float) $l->close, (float) $c->close],
                'volume' => [(float) ($l->volume ?? 0), (float) ($c->volume ?? 0)],
                'oi' => [(float) ($l->oi ?? 0), (float) ($c->open_interest ?? 0)],
            ];

            $clean = true;
            foreach ($fields as $field => [$lv, $cv]) {
                if (abs($lv - $cv) > self::EPSILON) {
                    $clean = false;
                    if (count($samples) < 5) {
                        $samples[] = ['ts_utc' => $ts, 'field' => $field, 'legacy' => $lv, 'canonical' => $cv];
                    }
                }
            }

            $clean ? $matched++ : $mismatches++;
        }

        return [
            'legacy_rows' => (int) $shape->n_rows,
            'legacy_instants' => (int) $shape->n_instants,
            'duplicate_rows' => (int) $shape->n_rows - (int) $shape->n_instants,
            'conflicting_instants' => $conflicting,
            'canonical_rows' => $canonical->count(),
            'matched' => $matched,
            'missing_in_canonical' => $missing,
            'value_mismatches' => $mismatches,
            'samples' => $samples,
        ];
    }
}
