<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\MarketData\Contracts\ChainCaptureProvider;
use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\DTOs\CapturedChain;
use App\Domain\MarketData\DTOs\MarketQuote;
use App\Domain\MarketData\DTOs\SpotReference;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Services\SpotReferenceResolver;
use App\Domain\MarketData\Support\BookLevels;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Shared chain-capture pipeline (MSC-0 Layer A): resolve the nearest-expiry legs for one
 * underlying, batch-quote them, fold into one row per strike, and grade completeness. Provider
 * subclasses supply only what differs — their `source()`, their quote provider, and how a
 * canonical segment (nse_fo/mcx_fo/bse_fo) maps to the exchange value stored on their instrument
 * rows. The persisted capture always carries the CANONICAL segment, so a NIFTY board looks the
 * same whether Kotak or SmartAPI filled it (only `source` differs) — cross-provider consistency.
 */
abstract class AbstractChainCaptureProvider implements ChainCaptureProvider
{
    abstract public function source(): string;

    abstract protected function quotes(): MarketQuoteProvider;

    /** Map a canonical capture segment to this provider's instrument-row exchange value. */
    abstract protected function exchangeFor(string $canonicalSegment): string;

    /**
     * The shared resolver for provider-independent facts. Subclasses no longer resolve spot against
     * their own symbology (2026-07-28) — see {@see spotReference()}.
     */
    abstract protected function spotResolver(): SpotReferenceResolver;

    public function captureChain(array $spec): ?CapturedChain
    {
        $name = $spec['name'];
        $canonicalSegment = $spec['opt'];
        $exchange = $this->exchangeFor($canonicalSegment);

        // A specific expiry may be injected by the service (multi-expiry capture); otherwise nearest.
        $expiry = $spec['expiry'] ?? $this->nearestExpiry($name, $exchange);
        if ($expiry === null) {
            return null;
        }

        $legs = InstrumentMaster::query()
            ->where('source', $this->source())->where('exchange', $exchange)->where('name', $name)
            ->whereIn('option_type', ['CE', 'PE'])->whereDate('expiry_date', $expiry)
            ->whereNotNull('strike_price')->where('is_active', true)->get();
        $legs = static::newestPerContract($legs);

        // ATM is resolved against the FULL board, then the board is narrowed — narrowing first
        // would bias the ATM strike toward whatever slice happened to survive.
        [$futureRef, $futureOi, $atm, $lowerCircuit, $upperCircuit, $depth] = $this->atmReference($spec, $legs);
        $spot = $this->spotReference($name, $canonicalSegment);

        $legs = $this->applyStrikeScope($legs, $spec['strike_scope'] ?? null, $atm);

        $quoteMap = $this->quoteInChunks($legs);
        $rows = $this->foldStrikes($legs, $quoteMap);

        $quotedLegs = $legs->filter(fn ($l) => isset($quoteMap[$l->id]))->count();
        $status = match (true) {
            $quotedLegs === 0 => 'failed',
            $quotedLegs < $legs->count() => 'partial',
            default => 'ok',
        };

        return new CapturedChain(
            underlying: $name,
            segment: $canonicalSegment,   // persist the canonical segment, not the provider's exchange
            expiry: $expiry,
            futureRef: $futureRef,
            futureOi: $futureOi,
            atm: $atm,
            rows: array_values($rows),
            quotedLegs: $quotedLegs,
            status: $status,
            spotRef: $spot?->value,
            spotSource: $spot?->provider,
            futureLowerCircuit: $lowerCircuit,
            futureUpperCircuit: $upperCircuit,
            futureDepth: $depth,
        );
    }

    /**
     * Cash/index spot for this underlying (MF-15), from the shared {@see SpotReferenceResolver}
     * rather than this provider's own quote path. Spot is provider-INDEPENDENT — the NIFTY cash
     * level is the same number whoever reports it — so resolving it per capture-provider meant one
     * provider's broken symbology could blank it (which is exactly what Kotak's cash-index
     * neosymbol did to NIFTY/BANKNIFTY/SENSEX until 2026-07-28).
     *
     * Still degrades to null and never throws: the option board is the load-bearing data.
     */
    protected function spotReference(string $name, string $canonicalSegment): ?SpotReference
    {
        return $this->spotResolver()->for($name, $canonicalSegment);
    }

    /**
     * Narrow the board to ATM ± N *strikes* (not ± N points) when this expiry opted into a band.
     *
     * Fails open in every ambiguous case — no scope, full-chain scope, or an unresolved ATM all
     * return the untouched board. That asymmetry is deliberate: capturing too much wastes storage,
     * but capturing too little is unrecoverable, because the strikes that were never recorded
     * cannot be backfilled from any provider.
     *
     * @param  Collection<int, InstrumentMaster>  $legs
     * @param  array<string, mixed>|null  $scope
     * @return Collection<int, InstrumentMaster>
     */
    /**
     * One leg per strike × CE/PE: the newest row of the broker's instrument file. A re-issued contract keeps its old row
     * (an earlier load's token, no longer quoted) beside the new one, and that stale row made every capture of the chain
     * "partial" (7 Dec 2026: SENSEX 31 Dec, 18 June-load tokens; the Feed Guard reported NSE chains not captured).
     */
    public static function newestPerContract(Collection $legs): Collection
    {
        return $legs
            ->sortByDesc(fn ($l) => sprintf('%012d%012d', $l->updated_at ? $l->updated_at->getTimestamp() : 0, $l->id))
            ->unique(fn ($l) => ((float) $l->strike_price).'|'.$l->option_type)
            ->values();
    }

    protected function applyStrikeScope(Collection $legs, ?array $scope, ?float $atm): Collection
    {
        $band = (int) ($scope['atm_band'] ?? 0);
        if (($scope['strike_mode'] ?? null) !== 'atm_band' || $band < 1 || $atm === null || $legs->isEmpty()) {
            return $legs;
        }

        $strikes = $legs->pluck('strike_price')
            ->map(fn ($s) => (float) $s)
            ->unique()->sort()->values();

        $atmIndex = $strikes->search(fn (float $s) => $s === $atm);
        if ($atmIndex === false) {
            return $legs;
        }

        // Kept as a list compared strictly: float strikes (1050.5) cannot be array keys without
        // being truncated to int.
        // an open position's strike outside the band widens it to reach that strike (owner, 8 Dec 2026)
        foreach ((array) ($scope['include_strikes'] ?? []) as $held) {
            $i = $strikes->search(fn (float $s) => $s === (float) $held);
            if ($i !== false) {
                $band = max($band, abs($i - $atmIndex));
            }
        }
        $keep = $strikes->slice(max(0, $atmIndex - $band), $band * 2 + 1)->all();

        return $legs->filter(fn (InstrumentMaster $l) => in_array((float) $l->strike_price, $keep, true))->values();
    }

    protected function nearestExpiry(string $name, string $exchange): ?string
    {
        return InstrumentMaster::query()
            ->where('source', $this->source())->where('exchange', $exchange)->where('name', $name)
            ->whereNotNull('option_type')->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', CarbonImmutable::now()->toDateString())
            ->orderBy('expiry_date')->value('expiry_date')?->toDateString();
    }

    /**
     * The expiries to capture for this underlying (nearest first), from this provider's instrument
     * universe. Two modes:
     *  - 'next' (default): the next $limit distinct expiries by date.
     *  - 'monthly_pinned': always the nearest MONTHLY (last expiry of its calendar month) PLUS the
     *    nearest ($limit-1) weeklies. Differs from 'next' only in a 5-weekly month, where it keeps the
     *    monthly and drops the 4th weekly — the owner rule "current monthly at any cost + 3 weeklies".
     *
     * @param  array<string, mixed>  $spec
     * @return list<string> expiry dates as Y-m-d
     */
    public function nextExpiries(array $spec, int $limit, string $mode = 'next'): array
    {
        $limit = max(1, $limit);
        $all = InstrumentMaster::query()
            ->where('source', $this->source())
            ->where('exchange', $this->exchangeFor($spec['opt']))
            ->where('name', $spec['name'])
            ->whereNotNull('option_type')->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', CarbonImmutable::now()->toDateString())
            ->distinct()->orderBy('expiry_date')
            ->pluck('expiry_date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())
            ->values();

        if ($mode !== 'monthly_pinned' || $limit === 1 || $all->count() <= $limit) {
            return $all->take($limit)->all();
        }

        // Nearest monthly = the earliest expiry that is the LAST one in its calendar month.
        $monthly = $all->groupBy(fn ($d) => substr($d, 0, 7))->map->max()->sort()->first();

        return $all->reject(fn ($d) => $d === $monthly)   // nearest weeklies…
            ->take($limit - 1)
            ->push($monthly)                              // …plus the pinned monthly
            ->unique()->sort()->values()
            ->all();
    }

    /**
     * Front-future LTP + OI (ATM reference + buildup signal), the strike nearest it, and — where
     * the provider returns them (MF-17/MF-32) — the future's circuit band + best-5 depth. Depth/
     * circuit are additive extras: absent on a provider that doesn't carry them (Kotak, unverified)
     * degrades to null, same as a missing future.
     *
     * @param  Collection<int, InstrumentMaster>  $legs
     * @return array{0: ?float, 1: ?int, 2: ?float, 3: ?float, 4: ?float, 5: ?array} [futureRef, futureOi, atmStrike, lowerCircuit, upperCircuit, depth]
     */
    protected function atmReference(array $spec, Collection $legs): array
    {
        $future = $this->frontFuture($spec);
        if ($future === null) {
            return [null, null, null, null, null, null];
        }

        return $this->atmFrom($this->quotes()->quotesFor([$future])[$future->id] ?? null, $legs);
    }

    /** The front-month future of the chain's underlying (its ATM reference), or null. */
    protected function frontFuture(array $spec): ?InstrumentMaster
    {
        [$futSegment, $futType] = $spec['fut'];

        return InstrumentMaster::query()
            ->where('source', $this->source())->where('exchange', $this->exchangeFor($futSegment))
            ->where('name', $spec['name'])->where('instrument_type', $futType)->whereNull('option_type')
            ->whereDate('expiry_date', '>=', CarbonImmutable::now()->toDateString())
            ->orderBy('expiry_date')->first();
    }

    /**
     * @param  Collection<int, InstrumentMaster>  $legs
     * @return array{0: ?float, 1: ?int, 2: ?float, 3: ?float, 4: ?float, 5: ?array}
     */
    protected function atmFrom(?MarketQuote $quote, Collection $legs): array
    {
        $ref = $quote?->ltp;
        if ($ref === null || $ref <= 0) {
            return [null, null, null, null, null, null];
        }

        $atm = $legs->pluck('strike_price')->map(fn ($s) => (float) $s)->unique()
            ->sortBy(fn ($s) => abs($s - $ref))->first();

        return [$ref, (int) $quote->oi, $atm, $quote->lowerCircuit, $quote->upperCircuit, $quote->depth];
    }

    /**
     * @param  Collection<int, InstrumentMaster>  $legs
     * @return array<int, MarketQuote>
     */
    protected function quoteInChunks(Collection $legs): array
    {
        $chunk = (int) config('marketdata.capture.chunk_size', 50);
        // Consecutive chunk timeouts tolerated AFTER the first chunk has come back, before we
        // give up on the rest of this chain and keep what we already have.
        $failLimit = max(1, (int) config('marketdata.capture.chunk_failure_limit', 2));

        $map = [];
        $anySuccess = false;
        $consecutiveFailures = 0;

        foreach ($legs->chunk($chunk) as $batch) {
            try {
                $map += $this->quotes()->quotesFor($batch);
                $anySuccess = true;
                $consecutiveFailures = 0;
            } catch (\Throwable $e) {
                // One slow /quotes call (Neo sidecar cURL 28) must not discard the WHOLE chain.
                // Before this, a single chunk timeout threw all the way out of captureChain, so a
                // 700-leg NSE board fell over to SmartAPI's smaller instrument universe (~40% of the
                // strikes) instead of persisting the ~650 Kotak legs that DID come back. So:
                //  - No chunk has succeeded yet → the source is down from the start; rethrow so the
                //    provider loop fails over (fast, and matches the old whole-chain behaviour).
                //  - A chunk has already succeeded → the source is up and this is a transient blip;
                //    skip these legs and continue, degrading to a `partial` chain rather than losing
                //    it. A run of $failLimit consecutive blips means it wedged mid-chain — stop
                //    quoting and keep what we have (still a fuller chain than the failover source),
                //    which also caps the timeout cost so one underlying can't overrun the cadence.
                report($e);
                if (! $anySuccess) {
                    throw $e;
                }
                if (++$consecutiveFailures >= $failLimit) {
                    break;
                }
            }
        }

        return $map;
    }

    /**
     * Fold CE + PE legs into one row per strike.
     *
     * @param  Collection<int, InstrumentMaster>  $legs
     * @param  array<int, MarketQuote>  $quoteMap
     * @return array<string, array<string, mixed>>
     */
    protected function foldStrikes(Collection $legs, array $quoteMap): array
    {
        $rows = [];
        foreach ($legs as $leg) {
            $quote = $quoteMap[$leg->id] ?? null;
            if ($quote === null) {
                continue;
            }
            $strike = (string) (float) $leg->strike_price;
            $rows[$strike] ??= ['strike' => (float) $leg->strike_price,
                'ce_oi' => 0, 'ce_ltp' => null, 'ce_volume' => 0,
                'pe_oi' => 0, 'pe_ltp' => null, 'pe_volume' => 0,
                // Null, not zero. A provider that reports no depth has told us nothing about
                // tradeability; a zero bid would claim it told us there is none.
                'ce_bid' => null, 'ce_ask' => null, 'ce_bid_qty' => null, 'ce_ask_qty' => null,
                'pe_bid' => null, 'pe_ask' => null, 'pe_bid_qty' => null, 'pe_ask_qty' => null];

            $side = $leg->option_type === 'CE' ? 'ce' : 'pe';
            // Clamp to >= 0: the feed can emit a garbage/overflowed (negative) volume or OI, and the
            // columns are UNSIGNED — a single bad strike would otherwise throw SQLSTATE 22003 and crash
            // the ENTIRE capture (taking down every underlying processed after it). A bad value degrades
            // to 0 for that one strike instead of losing the whole chain. (Seen live 2026-07-07: a NIFTY
            // strike returned ce_volume=-1968777521 and stalled all NSE capture.)
            $rows[$strike]["{$side}_oi"] = max(0, (int) $quote->oi);
            $rows[$strike]["{$side}_ltp"] = $quote->ltp;
            $rows[$strike]["{$side}_volume"] = max(0, (int) $quote->volume);

            // Executable prices, from the depth the quote ALREADY carries — the same batch call
            // that returns ltp/oi/volume. No extra request, so no extra rate-limit cost on a
            // provider that is already the constrained one.
            $book = BookLevels::topOfBook($quote->depth);

            $rows[$strike]["{$side}_bid"] = $book['bid'];
            $rows[$strike]["{$side}_ask"] = $book['ask'];
            $rows[$strike]["{$side}_bid_qty"] = $book['bid_qty'];
            $rows[$strike]["{$side}_ask_qty"] = $book['ask_qty'];
        }

        return $rows;
    }

}
