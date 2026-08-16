<?php

namespace App\Domain\Dataset\Readers;

use App\Domain\Dataset\Contracts\DatasetReader;
use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\DatasetSeries;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Models\MarketCandle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Reads OHLCV series out of the CANONICAL bar store (`instrument_bars`).
 *
 * Still a boring reader by rule: pure projection, ordered by time, no indicators and no resampling.
 * What changed is where the bars come from. `market_candles` keyed series by a NAME plus a
 * convention string; it is frozen, carries a known timebase defect, and stopped being written on
 * 2026-08-05. `instrument_bars` keys by canonical identity, is written by one writer that refuses
 * conflicting observations, and is what every provider now lands in.
 *
 * One deliberate piece of derivation, and it is not an indicator: a `front` series is STITCHED from
 * the dated contracts that were front-month at each point in time. The frozen identity model says a
 * continuous contract is not a real instrument, so it exists as a read and nowhere else — see
 * {@see stitchFrontMonth()}.
 *
 * Deterministic by construction: a read returns canonical data or it returns nothing. It never
 * consults two stores, never compares their completeness, and never merges them. A series canonical
 * does not hold is a data-population problem, fixed by populating canonical — not by the reader
 * looking elsewhere. The frozen legacy store is reachable ONLY in an explicit migration/debugging
 * mode, off by default, which exists to compare a cutover against what came before.
 */
final class CandleReader implements DatasetReader
{
    public function __construct(private readonly CanonicalSeriesResolver $resolver) {}

    public function kind(): DatasetKind
    {
        return DatasetKind::Candle;
    }

    public function read(DatasetQuery $query): DatasetSeries
    {
        $points = $this->readCanonical($query);

        // Canonical is authoritative, full stop. A series it does not hold returns EMPTY — that is
        // a data-population problem to be fixed by populating canonical, never by the reader
        // quietly sourcing it elsewhere. The legacy store is reachable only in the explicit
        // migration/debugging mode below, and even then only when canonical has nothing: the two
        // are never merged, and completeness never influences the choice.
        if ($points === [] && $this->legacyModeEnabled()) {
            $points = $this->readLegacy($query);

            if ($points !== []) {
                Log::warning('Dataset read served from LEGACY market_candles — migration/debug mode is ON', [
                    'instrument' => $query->instrument,
                    'contract_expiry' => $query->contractExpiry,
                    'granularity' => $query->granularity()->value,
                    'points' => count($points),
                ]);
            }
        }

        return new DatasetSeries(
            id: new DatasetId(
                $query->kind,
                $query->instrument,
                $query->source ?? DataSource::SmartApiHistorical,
                $query->granularity(),
            ),
            points: $points,
        );
    }

    /** @return list<Bar> */
    private function readCanonical(DatasetQuery $query): array
    {
        $expiry = $query->contractExpiry;

        if ($expiry === CanonicalSeriesResolver::FRONT) {
            return $this->stitchFrontMonth($query);
        }

        $instrumentId = ($expiry === null || $expiry === '')
            ? $this->resolver->spotOrIndex($query->instrument)
            : $this->resolver->datedContract($query->instrument, $expiry);

        return $instrumentId === null ? [] : $this->barsFor($query, [$instrumentId]);
    }

    /**
     * A continuous front-month series, assembled from the contracts that were actually front.
     *
     * For every minute we take the bar from the nearest contract that had NOT yet expired at that
     * minute. That is what "front month" means, and it is the only version of it that is
     * point-in-time honest: reading today's front contract backwards across a roll would show
     * prices nobody could have traded at the time, and a backtest would happily believe them.
     *
     * The seam at a roll is a genuine price discontinuity between two different contracts. It is
     * left visible rather than back-adjusted — adjustment is a research choice with several valid
     * answers, and a reader that silently picked one would be making it on the strategy's behalf.
     *
     * @return list<Bar>
     */
    private function stitchFrontMonth(DatasetQuery $query): array
    {
        $chain = $this->resolver->frontMonthChain($query->instrument);
        if ($chain === []) {
            return [];
        }

        $byTimestamp = [];

        // Oldest expiry first, so a nearer contract always overwrites a farther one for the same
        // minute and the last writer for any timestamp is the front contract at that timestamp.
        foreach ($chain as $contract) {
            foreach ($this->barsFor($query, [$contract['id']]) as $bar) {
                // A contract stops being front the moment it expires; bars stamped after its expiry
                // date belong to the next one along.
                if ($bar->ts->toDateString() > $contract['expiry']) {
                    continue;
                }

                $key = $bar->ts->getTimestamp();

                if (! isset($byTimestamp[$key]) || $contract['expiry'] < $byTimestamp[$key]['expiry']) {
                    $byTimestamp[$key] = ['bar' => $bar, 'expiry' => $contract['expiry']];
                }
            }
        }

        ksort($byTimestamp);

        return array_values(array_map(fn (array $e) => $e['bar'], $byTimestamp));
    }

    /**
     * @param  list<int>  $instrumentIds
     * @return list<Bar>
     */
    private function barsFor(DatasetQuery $query, array $instrumentIds): array
    {
        return DB::table('instrument_bars')
            ->whereIn('instrument_id', $instrumentIds)
            ->where('granularity', $query->granularity()->value)
            // The query's `source` is a legacy DataSource (e.g. smartapi_historical) whose provider
            // prefix is the canonical provider key. Filtering is best-effort by design: which vendor
            // supplied a bar is provenance, not identity, and a strategy asking for NIFTY minutes
            // should not get an empty series because it named the wrong vendor.
            ->when($query->source !== null, function ($q) use ($query) {
                $provider = explode('_', $query->source->value)[0];

                return $q->where('provider', $provider);
            })
            ->whereBetween('ts_utc', [
                $query->window->from->utc()->format('Y-m-d H:i:s'),
                $query->window->to->utc()->format('Y-m-d H:i:s'),
            ])
            ->orderBy('ts_utc')
            ->get(['ts_utc', 'open', 'high', 'low', 'close', 'volume', 'open_interest'])
            ->map(fn ($r) => new Bar(
                ts: CarbonImmutable::parse($r->ts_utc, 'UTC'),
                open: (float) $r->open,
                high: (float) $r->high,
                low: (float) $r->low,
                close: (float) $r->close,
                volume: $r->volume !== null ? (float) $r->volume : null,
                oi: $r->open_interest !== null ? (float) $r->open_interest : null,
            ))
            ->all();
    }

    /**
     * The pre-canonical store, readable only in migration/debugging mode.
     *
     * Frozen since 2026-08-05 and carrying a known timebase defect. It exists here so a cutover can
     * be compared against what came before — not as a second source of truth, and not as a safety
     * net for gaps in canonical coverage.
     *
     * @return list<Bar>
     */
    private function readLegacy(DatasetQuery $query): array
    {
        return MarketCandle::query()
            ->where('instrument', $query->instrument)
            ->where('granularity', $query->granularity()->value)
            ->when($query->source, fn ($q) => $q->where('source', $query->source->value))
            ->when($query->contractExpiry !== null, fn ($q) => $q->where('contract_expiry', $query->contractExpiry))
            ->whereBetween('ts', [$query->window->from, $query->window->to])
            ->orderBy('ts')
            ->get()
            ->map(fn (MarketCandle $c) => new Bar(
                ts: CarbonImmutable::parse($c->ts),
                open: (float) $c->open,
                high: (float) $c->high,
                low: (float) $c->low,
                close: (float) $c->close,
                volume: $c->volume !== null ? (float) $c->volume : null,
                oi: $c->oi !== null ? (float) $c->oi : null,
            ))
            ->all();
    }

    private function legacyModeEnabled(): bool
    {
        return (bool) config('marketdata.dataset.legacy_candle_mode', false);
    }
}
