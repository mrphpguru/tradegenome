<?php

namespace App\Domain\MarketData\Acquisition\Services;

use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Providers\SmartApiQuoteProvider;
use App\Domain\MarketData\Support\BookLevels;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Slice 01, step 4 — fills `instrument_quotes` for the instruments a COLLECTION POLICY selects.
 *
 * This is the half of the slice that collects the fact the platform has never held: PER-EXPIRY
 * FUTURES OPEN INTEREST. Today the only OI anywhere is `option_chain_captures.future_oi`, which
 * covers the front contract of a captured option chain and nothing else — AUG and SEP futures have
 * no open interest recorded at all. Rollover %, long/short buildup and basis all depend on it, and
 * intraday OI is non-backfillable: a minute not polled is gone.
 *
 * It exists as a separate stream from bars because SmartAPI's getCandleData carries no OI
 * ("openInterest stays null" — SmartApiMarketDataProvider). Depth and the circuit band arrive on
 * the same quote response, so one poll yields OI + depth + circuit together.
 *
 * SIMULTANEITY: one poll is one Observation. Every row it writes carries that observation_id and
 * the SAME `ts_utc` — the cycle minute, not each row's own arrival. Rollover compares OI across
 * contracts, and that comparison is only sound if the contracts were observed together; stamping
 * per-row arrival times would make a batch look staggered and leave the comparison unprovable.
 * This mirrors the reasoning already used by OptionChainCaptureService for its cycle minute.
 */
final class InstrumentQuotePoll
{
    public const LAST_ERROR = 'futures-quotes:last-error';

    public function __construct(
        private readonly SmartApiQuoteProvider $quotes,
        /** Authorization comes from the same catalog every other lane asks. */
        private readonly ActiveCollectionCatalog $collection,
    ) {}

    /**
     * @return array{instruments: int, quotes: int, skipped: int, failed: int, observations: int}
     */
    public function poll(?CarbonImmutable $asOf = null, bool $dryRun = false): array
    {
        // One cycle = one instant, truncated to the minute and shared by every row written.
        $cycleAt = ($asOf ?? CarbonImmutable::now('UTC'))->utc()->startOfMinute();
        $result = ['instruments' => 0, 'quotes' => 0, 'skipped' => 0, 'failed' => 0, 'observations' => 0];

        // Every policy's targets are collected FIRST, then batched globally by (provider, segment).
        // Batching per policy instead would make one call per product — nine calls for three
        // exchanges — and, worse, would put each product in its own Observation, so a cross-product
        // comparison (NIFTY OI against BANKNIFTY OI) could no longer be shown to be simultaneous.
        // The batch boundary has to be the exchange call, because that is what is actually atomic.
        $targets = $this->watchSet($cycleAt, $result);

        $result['instruments'] = count($targets);

        foreach ($this->groupBySegment(array_values($targets)) as $provider => $segments) {
            try {
                $result['quotes'] += $this->pollSegments($provider, $segments, $cycleAt, $dryRun, $result);
            } catch (\Throwable $e) {
                $result['failed']++;
                // The Feed Guard shows the last refusal with its incident (FuturesQuoteHealth): a refusal that repeats
                // every minute for days must not be silent again (24–27 Nov 2026).
                Cache::put(self::LAST_ERROR, ['at' => $cycleAt->toIso8601ZuluString(), 'provider' => $provider,
                    'error' => mb_substr($e->getMessage(), 0, 300)], 86400);
                Log::warning('Quote poll failed', [
                    'provider' => $provider,
                    'segments' => array_keys($segments),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }

    /**
     * Every contract the quote policies ask for at $at (expired ones left out), keyed by instrument id. One owner of the
     * watch set: the poll and the Feed Guard's health check read the same list.
     *
     * @return array<int, array{instrument_id: int, provider: string, segment: string, token: string}>
     */
    public function watchSet(?CarbonImmutable $at = null, ?array &$result = null): array
    {
        $at ??= CarbonImmutable::now('UTC');
        $result ??= ['instruments' => 0, 'quotes' => 0, 'skipped' => 0, 'failed' => 0, 'observations' => 0];
        $targets = [];
        foreach ($this->policies() as $policy) {
            foreach ($this->targets($policy, $result, $at) as $target) {
                // An instrument can match both a product-scoped and an instrument-scoped policy;
                // keyed by id so it is quoted once.
                $targets[$target['instrument_id']] = $target;
            }
        }

        return $targets;
    }

    /** @return Collection<int, object> the quote policies in force */
    public function quotePolicies(): Collection
    {
        return $this->policies();
    }

    /**
     * @param  array<string, array<string, array{instrument_id: int, token: string}>>  $segments
     */
    private function pollSegments(string $provider, array $segments, CarbonImmutable $cycleAt, bool $dryRun, array &$result): int
    {
        $exchangeTokens = [];
        foreach ($segments as $segment => $rows) {
            $exchangeTokens[$segment] = array_column($rows, 'token');
        }

        $expected = array_sum(array_map('count', $segments));
        $quotes = $this->quotes->quotesForTokens($exchangeTokens);
        $observed = count($quotes);

        if ($dryRun) {
            return $observed;
        }

        $observationId = DB::table('observations')->insertGetId([
            'provider' => $provider,
            'scope_kind' => 'futures_quote_batch',
            'scope_ref' => implode(',', array_keys($segments)),
            'venue_time' => $cycleAt->format('Y-m-d H:i:s'),
            'received_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
            'expected_members' => $expected,
            'observed_members' => $observed,
            // Honest at leg level: a batch that returned 20 of 27 is `partial`, not `ok`. Capture-level
            // scoring cannot express that distinction, which is why its completeness numbers drift.
            'status' => match (true) {
                $observed === 0 => 'failed',
                $observed < $expected => 'partial',
                default => 'ok',
            },
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $result['observations']++;

        $rows = [];
        foreach ($segments as $segment => $targets) {
            foreach ($targets as $target) {
                $quote = $quotes[$segment.'|'.$target['token']] ?? null;
                if ($quote === null) {
                    continue;   // this leg didn't come back — absence, counted by the observation
                }

                // Top of book, flattened out of the depth JSON. The book was already being stored
                // and was already unqueryable: you cannot ask "where was the spread wider than X"
                // of a JSON blob across 34k rows. These four columns are that same observation in
                // a form a query can reach.
                $book = BookLevels::topOfBook($quote->depth);

                $rows[] = [
                    'instrument_id' => $target['instrument_id'],
                    'ts_utc' => $cycleAt->format('Y-m-d H:i:s'),
                    'provider' => $provider,
                    'ltp' => $this->positive($quote->ltp),
                    'bid' => $book['bid'], 'ask' => $book['ask'],
                    'bid_qty' => $book['bid_qty'], 'ask_qty' => $book['ask_qty'],
                    'volume' => $quote->volume > 0 ? (int) $quote->volume : null,
                    // The point of this stream.
                    'open_interest' => $quote->oi > 0 ? (int) $quote->oi : null,
                    'lower_circuit' => $quote->lowerCircuit,
                    'upper_circuit' => $quote->upperCircuit,
                    'depth' => $quote->depth !== null ? json_encode($quote->depth) : null,
                    'observation_id' => $observationId,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('instrument_quotes')->upsert(
                $chunk,
                ['instrument_id', 'ts_utc', 'provider'],
                ['ltp', 'bid', 'ask', 'bid_qty', 'ask_qty', 'volume', 'open_interest',
                    'lower_circuit', 'upper_circuit', 'depth', 'observation_id', 'updated_at']
            );
        }

        return count($rows);
    }

    /**
     * The instruments this policy selects, that declare the `quotes` capability and have a usable
     * provider mapping.
     *
     * @return list<array{instrument_id: int, provider: string, segment: string, token: string}>
     */
    private function targets(object $policy, array &$result, CarbonImmutable $cycleAt): array
    {
        $precedence = json_decode((string) $policy->provider_precedence, true) ?: ['smartapi'];
        $targets = [];

        foreach ($this->instrumentsFor($policy, $cycleAt) as $instrument) {
            if (! $this->declares($instrument->id, 'quotes')) {
                $result['skipped']++;

                continue;
            }

            $mapping = $this->mapping($instrument->id, $precedence);
            if ($mapping === null) {
                continue;   // no provider serves it — absence, not failure
            }

            $targets[] = [
                'instrument_id' => $instrument->id,
                'provider' => $mapping->provider,
                'segment' => (string) $mapping->provider_segment,
                'token' => (string) $mapping->provider_token,
            ];
        }

        return $targets;
    }

    /**
     * @param  list<array{instrument_id: int, provider: string, segment: string, token: string}>  $targets
     * @return array<string, array<string, list<array{instrument_id: int, token: string}>>>
     */
    private function groupBySegment(array $targets): array
    {
        $grouped = [];
        foreach ($targets as $target) {
            $grouped[$target['provider']][$target['segment']][] = [
                'instrument_id' => $target['instrument_id'],
                'token' => $target['token'],
            ];
        }

        return $grouped;
    }

    /** @return Collection<int, object> */
    private function policies(): Collection
    {
        return $this->collection->activePolicies(ActiveCollectionCatalog::FACT_QUOTES);
    }

    /** @return Collection<int, Instrument> */
    private function instrumentsFor(object $policy, CarbonImmutable $cycleAt): Collection
    {
        // A contract past its expiry has nothing to quote: SmartAPI answers it "unfetched", and 27 of them filled
        // the request until it passed SmartAPI's 50-token limit (24 Nov 2026). Expiry day itself is still quoted.
        $today = $cycleAt->setTimezone('Asia/Kolkata')->toDateString();

        return Instrument::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today))
            ->when(
                $policy->scope_type === 'product',
                fn ($q) => $q->where('product_id', $policy->scope_id),
                fn ($q) => $q->whereKey($policy->scope_id),
            )
            ->get();
    }

    private function declares(int $instrumentId, string $capability): bool
    {
        return DB::table('instrument_capabilities')
            ->where('instrument_id', $instrumentId)->where('capability', $capability)->exists();
    }

    /** @param list<string> $precedence */
    private function mapping(int $instrumentId, array $precedence): ?object
    {
        foreach ($precedence as $provider) {
            // Only SmartAPI serves quotes through this path today; Kotak's cash/futures quote fields
            // are unverified and Fyers is not wired for quotes. A mapping for another provider
            // exists but is not yet actionable.
            if ($provider !== 'smartapi') {
                continue;
            }

            $mapping = DB::table('provider_instrument_map')
                ->where('instrument_id', $instrumentId)->where('provider', $provider)
                ->where('is_active', true)->first();

            if ($mapping !== null) {
                return $mapping;
            }
        }

        return null;
    }

    /** A non-positive last-traded price is not a price — record absence rather than a false zero. */
    private function positive(float $value): ?float
    {
        return $value > 0 ? $value : null;
    }
}
