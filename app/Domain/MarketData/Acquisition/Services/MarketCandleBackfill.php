<?php

namespace App\Domain\MarketData\Acquisition\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\DTOs\BarWriteResult;
use App\Domain\MarketData\Acquisition\DTOs\SeriesPlan;
use App\Domain\MarketData\Acquisition\DTOs\SyncCounts;
use App\Domain\MarketData\Acquisition\Enums\BarGrade;
use App\Domain\MarketData\Acquisition\Enums\CandleClass;
use App\Domain\MarketData\Identity\Models\Instrument;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Backfills legacy `market_candles` onto canonical `instrument_bars`.
 *
 * Reads legacy, writes through {@see BarWriter} — the same upsert live acquisition uses — and
 * never deletes or alters the source table. `market_candles` keeps serving reads throughout;
 * cutover is a separate, later decision that this class deliberately cannot make.
 *
 * The legacy table is STILL BEING WRITTEN by live capture, so every run takes an `asOf` cut.
 * Without it, a count taken at the start of a run disagrees with the same count at the end and
 * no parity check can ever be stated as a fact.
 */
final class MarketCandleBackfill
{
    /**
     * Owner decision (2026-08-05, #6): front rows for these stay frozen for this slice. Their
     * dated contracts expired before capture began, so attributing them would mean guessing a
     * roll — and a wrong attribution is worse than an unmigrated row.
     */
    private const FROZEN_FRONT_SYMBOLS = ['CRUDEOIL', 'NATURALGAS'];

    /** Legacy `source` → (provider, how the bar came to exist). */
    private const SOURCE_MAP = [
        'smartapi_historical' => ['smartapi', BarGrade::ObservedPrimary],
        'kotak_capture_derived' => ['kotak', BarGrade::Derived],
        'bhavcopy' => ['bhavcopy', BarGrade::ObservedSecondary],
        'csv' => ['csv', BarGrade::ObservedSecondary],
        'derived' => ['derived', BarGrade::Derived],
    ];

    public function __construct(private readonly BarWriter $writer) {}

    /**
     * Classify every legacy series without writing anything.
     *
     * @return list<SeriesPlan>
     */
    public function plan(?CarbonImmutable $asOf = null): array
    {
        $identities = $this->indexIdentities();

        $rows = DB::table('market_candles')
            ->select('instrument', 'segment', 'granularity', 'source', 'contract_expiry', DB::raw('count(*) c'))
            ->when($asOf !== null, fn ($q) => $q->where('ts_utc', '<=', $asOf->format('Y-m-d H:i:s')))
            ->groupBy('instrument', 'segment', 'granularity', 'source', 'contract_expiry')
            ->orderBy('instrument')->orderBy('granularity')
            ->get();

        $plans = [];
        foreach ($rows as $row) {
            $symbol = strtoupper((string) $row->instrument);
            $expiry = (string) ($row->contract_expiry ?? '');
            [$provider, $grade] = self::SOURCE_MAP[$row->source] ?? ['unknown', BarGrade::ObservedSecondary];

            [$class, $instrumentId, $reason] = $this->classify($symbol, (string) $row->segment, $expiry, $identities);

            $plans[] = new SeriesPlan(
                instrument: $symbol,
                segment: (string) $row->segment,
                granularity: (string) $row->granularity,
                source: (string) $row->source,
                contractExpiry: $expiry,
                rows: (int) $row->c,
                class: $class,
                instrumentId: $instrumentId,
                provider: $provider,
                grade: $grade,
                reason: $reason,
            );
        }

        return $plans;
    }

    /**
     * @param  array<string, int>  $identities
     * @return array{0: CandleClass, 1: ?int, 2: string}
     */
    private function classify(string $symbol, string $segment, string $expiry, array $identities): array
    {
        if ($expiry === 'front') {
            return in_array($symbol, self::FROZEN_FRONT_SYMBOLS, true)
                ? [CandleClass::Frozen, null, 'front series; dated contracts predate capture']
                : [CandleClass::GateRequired, null, 'front series; awaiting verification gate'];
        }

        // An F&O-segment bar with no contract label names no contract at all. Owner decision
        // (2026-08-05): freeze rather than attribute.
        if (str_ends_with($segment, '_fo')) {
            return [CandleClass::Frozen, null, 'F&O segment with no contract label'];
        }

        $id = $identities[$symbol] ?? null;
        if ($id === null) {
            return [CandleClass::IdentityRegistered, null, 'no canonical identity yet — register first'];
        }

        return [CandleClass::Resolved, $id, 'canonical identity resolved'];
    }

    /**
     * Migrate the migratable plans. Returns per-series results keyed by {@see SeriesPlan::key()}.
     *
     * Conflicts are carried back rather than resolved: legacy holds duplicate rows for one canonical
     * instant that DISAGREE on value, and choosing between them is an evidence question with an
     * owner, not a storage default.
     *
     * @param  list<SeriesPlan>  $plans
     * @return array<string, BarWriteResult>
     */
    public function migrate(array $plans, ?CarbonImmutable $asOf = null, bool $dryRun = false): array
    {
        $out = [];
        foreach ($plans as $plan) {
            if (! $plan->isMigratable()) {
                continue;
            }

            $granularity = Granularity::tryFrom($plan->granularity);
            if ($granularity === null) {
                continue;
            }

            $instrument = Instrument::query()->find($plan->instrumentId);
            if ($instrument === null) {
                continue;
            }

            $result = BarWriteResult::zero();
            DB::table('market_candles')
                ->where('instrument', $plan->instrument)
                ->where('segment', $plan->segment)
                ->where('granularity', $plan->granularity)
                ->where('source', $plan->source)
                ->where('contract_expiry', $plan->contractExpiry)
                ->when($asOf !== null, fn ($q) => $q->where('ts_utc', '<=', $asOf->format('Y-m-d H:i:s')))
                ->orderBy('ts_utc')
                ->chunk(2000, function ($chunk) use (&$result, $plan, $instrument, $granularity, $dryRun) {
                    $bars = [];
                    foreach ($chunk as $c) {
                        $bars[] = new Bar(
                            ts: CarbonImmutable::parse((string) $c->ts_utc, 'UTC'),
                            open: (float) $c->open,
                            high: (float) $c->high,
                            low: (float) $c->low,
                            close: (float) $c->close,
                            volume: $c->volume === null ? null : (float) $c->volume,
                            oi: $c->oi === null ? null : (float) $c->oi,
                        );
                    }

                    $result = $dryRun
                        ? $result->merge(new BarWriteResult(new SyncCounts(fetched: count($bars), inserted: 0, updated: 0)))
                        : $result->merge($this->writer->write($instrument, $granularity, $plan->provider, $plan->grade, $bars));
                });

            $out[$plan->key()] = $result;
        }

        return $out;
    }

    /**
     * Canonical non-contract identities by underlying symbol — the join target for index/spot/equity
     * series, which carry no contract label.
     *
     * @return array<string, int>
     */
    private function indexIdentities(): array
    {
        return DB::table('instruments as i')
            ->join('underlyings as u', 'u.id', '=', 'i.underlying_id')
            ->whereIn('i.kind', [Instrument::KIND_INDEX, Instrument::KIND_SPOT, Instrument::KIND_EQUITY])
            ->where('i.is_active', true)
            ->orderByRaw("CASE i.kind WHEN 'index' THEN 1 WHEN 'spot' THEN 2 ELSE 3 END")
            ->pluck('i.id', 'u.symbol')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
