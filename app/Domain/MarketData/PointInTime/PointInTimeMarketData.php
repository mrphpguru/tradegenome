<?php

namespace App\Domain\MarketData\PointInTime;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\ChainSnapshot;
use App\Domain\Dataset\DTOs\Quote;
use App\Domain\Dataset\DTOs\StrikeRow;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DatasetGateway;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Services\InstrumentRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Market data as it stood at a given instant.
 *
 * ONE service for every consumer — replay, backtesting, validation, AI, notebooks and whatever
 * comes next. Not a replay subsystem: the moment "the backtester's data source" and "the live
 * research data source" are different objects, they drift, and the backtest starts proving things
 * about a dataset production never sees. Everything here reads the canonical stores directly and
 * introduces no tables, no caches and no derived copies.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────
 * THE GUARANTEE, AND ITS ONE EXCEPTION
 *
 * PointInTimeMarketData guarantees point-in-time correctness EXCEPT for revisions that overwrite
 * historical values. Research requiring revision-perfect historical reconstruction is NOT YET
 * SUPPORTED.
 *
 * The canonical store keeps only the CURRENT revision of a bar, never its history. If a bar was
 * restated after `asOf`, the value visible at `asOf` no longer exists anywhere and cannot be
 * served — the corrected value is returned instead. Event-time filtering does not fix this, and no
 * amount of care in this class can: the earlier value was never stored.
 *
 * Do not assume this service provides revision history. It does not. What it provides is
 * {@see restatementsAfter()}, so a research run can ASSERT its window is unaffected rather than
 * quietly hope so. A study whose conclusions depend on revision-perfect reconstruction needs
 * bitemporal storage, which is a schema change nobody has made yet — not a flag on this class.
 * ─────────────────────────────────────────────────────────────────────────────────────────────
 *
 * THE CONTRACT — a fact is visible only if its own timestamp is at or before `asOf`:
 *
 *   bars           ts_utc      <= asOf
 *   quotes         ts_utc      <= asOf
 *   option chains  captured_at <= asOf
 *   identities     not expired at asOf
 *
 * That is EVENT time, deliberately, not ingestion time. Ingestion time would be the stricter
 * "what had we collected by then", but most history arrives by backfill, so filtering on it would
 * make every historical window empty — a rule so strict it answers nothing is not a stronger
 * guarantee, it is a broken service.
 *
 * A contract that had not yet been listed at `asOf` needs no rule: it has no observations at or
 * before that instant, so it returns nothing. Existence enforces itself.
 */
final class PointInTimeMarketData
{
    public function __construct(
        private readonly DatasetGateway $gateway,
        private readonly InstrumentRegistry $registry,
    ) {}

    /**
     * Bars for an instrument up to `asOf`.
     *
     * The window's end is CLAMPED rather than validated: a caller asking for more than it should
     * see gets less, never an exception and never the future. Clamping is what makes the service
     * safe to hand a naive window in a loop.
     *
     * Point-in-time EXCEPT for revisions: a bar restated after `asOf` is returned at its corrected
     * value, because the earlier one was never stored. Pair with {@see restatementsAfter()} when
     * that matters. See the class docblock.
     *
     * @return list<Bar>
     */
    public function bars(Instrument $instrument, Granularity $granularity, TimeWindow $window, CarbonImmutable $asOf): array
    {
        $asOf = $asOf->utc();

        if ($window->from->utc()->greaterThan($asOf)) {
            return [];
        }

        $key = $this->registry->legacyStorageKey($instrument);

        $series = $this->gateway->read(new DatasetQuery(
            kind: DatasetKind::Candle,
            instrument: $key['instrument'],
            window: new TimeWindow($window->from->utc(), $this->earliest($window->to->utc(), $asOf), $granularity),
            source: null,
            contractExpiry: $key['contract_expiry'],
        ));

        // Belt and braces. The reader already filters by window, but this is the class whose whole
        // job is that no future bar escapes, so it does not delegate that guarantee.
        return array_values(array_filter(
            $series->points,
            fn (Bar $bar) => ! $bar->ts->utc()->greaterThan($asOf),
        ));
    }

    /** The most recent bar at or before `asOf`, or null if the series had not started. */
    public function latestBar(Instrument $instrument, Granularity $granularity, CarbonImmutable $asOf, int $lookbackDays = 7): ?Bar
    {
        $asOf = $asOf->utc();

        $bars = $this->bars(
            $instrument,
            $granularity,
            new TimeWindow($asOf->subDays($lookbackDays), $asOf, $granularity),
            $asOf,
        );

        return $bars === [] ? null : $bars[array_key_last($bars)];
    }

    /**
     * The last observed quote at or before `asOf` — executable prices where the provider gave them.
     *
     * Reads `instrument_quotes` directly rather than through the dataset gateway: a quote is a
     * point observation, not a series, and the gateway's contract is series.
     */
    public function quote(Instrument $instrument, CarbonImmutable $asOf, int $staleAfterMinutes = 15): ?Quote
    {
        $asOf = $asOf->utc();

        $row = DB::table('instrument_quotes')
            ->where('instrument_id', $instrument->id)
            ->where('ts_utc', '<=', $asOf->format('Y-m-d H:i:s'))
            // A quote from days ago is not "the current quote" — it is a stale print that would
            // silently become an execution price. The caller decides how stale is too stale.
            ->where('ts_utc', '>=', $asOf->subMinutes($staleAfterMinutes)->format('Y-m-d H:i:s'))
            ->orderByDesc('ts_utc')
            ->first(['ts_utc', 'ltp', 'bid', 'ask', 'bid_qty', 'ask_qty', 'open_interest', 'volume']);

        return $row === null ? null : new Quote(
            ts: CarbonImmutable::parse($row->ts_utc, 'UTC'),
            ltp: $this->float($row->ltp),
            bid: $this->float($row->bid),
            ask: $this->float($row->ask),
            bidQty: $row->bid_qty === null ? null : (int) $row->bid_qty,
            askQty: $row->ask_qty === null ? null : (int) $row->ask_qty,
            openInterest: $this->float($row->open_interest),
            volume: $this->float($row->volume),
        );
    }

    /**
     * The option board as it stood at `asOf` — the last capture at or before that instant.
     *
     * The whole board, every strike observed, with canonical identity attached per leg. No ATM
     * window: a condor, a ratio spread and a far OTM hedge all price contracts an ATM filter would
     * have hidden, and deciding which strikes matter is the strategy's job, not this service's.
     *
     * `$maxAgeMinutes` refuses a board too old to be describing the requested instant. Capture runs
     * every minute, so a gap of hours means the feed was down — and silently returning a morning
     * board for an afternoon timestamp is how a backtest fills at prices that had moved long ago.
     */
    public function optionChain(string $underlying, string $expiry, CarbonImmutable $asOf, int $maxAgeMinutes = 15): ?ChainSnapshot
    {
        $asOf = $asOf->utc();

        $capture = DB::table('option_chain_captures')
            ->where('underlying', strtoupper($underlying))
            ->whereDate('expiry_date', $expiry)
            ->where('captured_at', '<=', $asOf->format('Y-m-d H:i:s'))
            ->where('captured_at', '>=', $asOf->subMinutes($maxAgeMinutes)->format('Y-m-d H:i:s'))
            ->where('status', '!=', 'failed')
            ->orderByDesc('captured_at')
            ->first();

        if ($capture === null) {
            return null;
        }

        return new ChainSnapshot(
            ts: CarbonImmutable::parse($capture->captured_at, 'UTC'),
            expiry: $capture->expiry_date === null
                ? null
                : CarbonImmutable::parse($capture->expiry_date)->toDateString(),
            atm: $this->float($capture->atm_strike),
            strikes: $this->strikesFor($capture),
            futureRef: $this->float($capture->future_ref),
        );
    }

    /**
     * One option leg's observed state at `asOf`, addressed by canonical identity.
     *
     * The multi-leg primitive: a spread, straddle or condor is priced by asking this once per leg
     * with the same `asOf`, so every leg is read from the same instant and no leg can be priced
     * from a board the others never saw.
     */
    public function optionLeg(Instrument $option, CarbonImmutable $asOf, int $maxAgeMinutes = 15): ?Quote
    {
        if ($option->kind !== Instrument::KIND_OPTION || $option->expiry_date === null || $option->strike === null) {
            return null;
        }

        $underlying = $option->underlying?->symbol ?? $option->symbol;
        $chain = $this->optionChain((string) $underlying, $option->expiry_date->toDateString(), $asOf, $maxAgeMinutes);

        if ($chain === null) {
            return null;
        }

        $side = strtoupper((string) $option->option_type);
        $strike = (float) $option->strike;

        foreach ($chain->strikes as $row) {
            if (abs($row->strike - $strike) > 0.0001) {
                continue;
            }

            return $side === 'CE'
                ? new Quote($chain->ts, $row->ceLtp, $row->ceBid, $row->ceAsk, $row->ceBidQty, $row->ceAskQty, $row->ceOi, $row->ceVolume)
                : new Quote($chain->ts, $row->peLtp, $row->peBid, $row->peAsk, $row->peBidQty, $row->peAskQty, $row->peOi, $row->peVolume);
        }

        return null;
    }

    /**
     * The contracts tradeable at `asOf` for an underlying.
     *
     * Filters on expiry only. A contract listed after `asOf` needs no filter here because it has no
     * observations at or before then — asking for its data returns nothing, which is the same
     * answer a listing check would give and cannot fall out of step with reality.
     *
     * @return list<Instrument>
     */
    public function tradableContracts(string $underlying, string $kind, CarbonImmutable $asOf): array
    {
        return Instrument::query()
            ->with('underlying')
            ->where('kind', $kind)
            ->where('is_active', true)
            ->whereHas('underlying', fn ($q) => $q->whereRaw('UPPER(symbol) = ?', [strtoupper($underlying)]))
            // Expired at asOf is not tradeable at asOf, whatever today's identity plane says.
            ->whereDate('expiry_date', '>=', $asOf->utc()->toDateString())
            ->orderBy('expiry_date')
            ->orderBy('strike')
            ->get()
            ->all();
    }

    /**
     * How many bars in a window were restated AFTER `asOf` — the count this service's one
     * exception makes necessary.
     *
     * For each of these bars the value visible at `asOf` no longer exists and cannot be
     * reconstructed; {@see bars()} returns the corrected value instead. A run needing strict
     * point-in-time fidelity should assert this is zero rather than assume it.
     *
     * Zero here does NOT mean the service reconstructed history — it means no bar in the window
     * was overwritten, so the exception did not bite. Revision-perfect reconstruction remains
     * unsupported and would require bitemporal storage.
     */
    public function restatementsAfter(Instrument $instrument, Granularity $granularity, TimeWindow $window, CarbonImmutable $asOf): int
    {
        return (int) DB::table('instrument_bars')
            ->where('instrument_id', $instrument->id)
            ->where('granularity', $granularity->value)
            ->whereBetween('ts_utc', [
                $window->from->utc()->format('Y-m-d H:i:s'),
                $this->earliest($window->to->utc(), $asOf->utc())->format('Y-m-d H:i:s'),
            ])
            ->where('revision', '>', 0)
            ->where('updated_at', '>', $asOf->utc()->format('Y-m-d H:i:s'))
            ->count();
    }

    /** @return list<StrikeRow> */
    private function strikesFor(object $capture): array
    {
        $rows = DB::table('option_chain_strikes')
            ->where('capture_id', $capture->id)
            ->orderBy('strike')
            ->get();

        // One lookup for the whole board rather than one per leg: a NIFTY board is a few hundred
        // strikes and a backtest walks thousands of boards.
        $identities = $this->optionIdentities(
            (string) $capture->underlying,
            CarbonImmutable::parse($capture->expiry_date)->toDateString(),
        );

        return $rows->map(function ($row) use ($identities) {
            $strike = (float) $row->strike;

            return new StrikeRow(
                strike: $strike,
                ceOi: $this->float($row->ce_oi),
                peOi: $this->float($row->pe_oi),
                ceLtp: $this->float($row->ce_ltp),
                peLtp: $this->float($row->pe_ltp),
                ceVolume: $this->float($row->ce_volume),
                peVolume: $this->float($row->pe_volume),
                ceBid: $this->float($row->ce_bid ?? null),
                ceAsk: $this->float($row->ce_ask ?? null),
                ceBidQty: isset($row->ce_bid_qty) ? (int) $row->ce_bid_qty : null,
                ceAskQty: isset($row->ce_ask_qty) ? (int) $row->ce_ask_qty : null,
                peBid: $this->float($row->pe_bid ?? null),
                peAsk: $this->float($row->pe_ask ?? null),
                peBidQty: isset($row->pe_bid_qty) ? (int) $row->pe_bid_qty : null,
                peAskQty: isset($row->pe_ask_qty) ? (int) $row->pe_ask_qty : null,
                ceInstrumentId: $identities[$this->legKey($strike, 'CE')] ?? null,
                peInstrumentId: $identities[$this->legKey($strike, 'PE')] ?? null,
            );
        })->all();
    }

    /** @return array<string, int> keyed by strike|side */
    private function optionIdentities(string $underlying, string $expiry): array
    {
        return DB::table('instruments as i')
            ->join('underlyings as u', 'u.id', '=', 'i.underlying_id')
            ->where('i.kind', Instrument::KIND_OPTION)
            ->whereRaw('UPPER(u.symbol) = ?', [strtoupper($underlying)])
            ->whereDate('i.expiry_date', $expiry)
            ->get(['i.id', 'i.strike', 'i.option_type'])
            ->mapWithKeys(fn ($r) => [$this->legKey((float) $r->strike, (string) $r->option_type) => (int) $r->id])
            ->all();
    }

    private function legKey(float $strike, string $side): string
    {
        return number_format($strike, 4, '.', '').'|'.strtoupper($side);
    }

    private function earliest(CarbonImmutable $a, CarbonImmutable $b): CarbonImmutable
    {
        return $a->lessThan($b) ? $a : $b;
    }

    private function float(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
