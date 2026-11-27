<?php

namespace App\Domain\MarketData\Acquisition\Services;

use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\DTOs\MarketQuote;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Provider\Limits\ProviderLimitRegistry;
use App\Domain\MarketData\Provider\Limits\ProviderUsage;
use App\Domain\MarketData\Providers\FyersQuoteProvider;
use App\Domain\MarketData\Providers\KotakQuoteProvider;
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
 *
 * FALLBACK (owner 27 Nov 2026: "if SmartAPI is failing, fallback must be Fyers"): every contract the policy's provider
 * did not return this minute (refused request or a missing leg) is asked of the next source in
 * marketdata.futures_acquisition.quote_fallback — Kotak (every field; OI, depth and circuit checked identical to
 * SmartAPI on 27 Nov), then Fyers (price, bid/ask, volume; no OI). Each source writes its own rows (provider column)
 * and its own Observation at the same cycle minute; a fallback never spends the last 20 % of its request budget.
 */
final class InstrumentQuotePoll
{
    public const LAST_ERROR = 'futures-quotes:last-error';

    /** The last minute a fallback source carried contracts: {at, served: {provider: n}, unserved}. Read by the health. */
    public const LAST_FALLBACK = 'futures-quotes:last-fallback';

    /** The sources this poll can ask for futures quotes. */
    public const SOURCES = ['smartapi', 'kotak', 'fyers'];

    private readonly ProviderUsage $usage;

    public function __construct(
        private readonly SmartApiQuoteProvider $quotes,
        /** Authorization comes from the same catalog every other lane asks. */
        private readonly ActiveCollectionCatalog $collection,
        private readonly KotakQuoteProvider $kotak,
        private readonly FyersQuoteProvider $fyers,
        private readonly ProviderLimitRegistry $limits,
        ?ProviderUsage $usage = null,
    ) {
        // the container passes null for an optional argument (23 Nov lesson), so the counter is made here
        $this->usage = $usage ?? new ProviderUsage;
    }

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

        $served = [];
        foreach ($this->groupBySegment(array_values($targets)) as $provider => $segments) {
            try {
                $served += $this->pollSegments($provider, $segments, $cycleAt, $dryRun, $result,
                    fn (array $exchangeTokens) => $this->fetch($provider, $exchangeTokens));
            } catch (\Throwable $e) {
                $this->failed($provider, array_keys($segments), $e, $cycleAt, $result);
            }
        }

        // Doc 18 R2: a spare copy from each parallel source, every minute, for every contract it maps (stored beside the
        // primary, own provider). A contract the primary missed is then already covered — no fallback request for it.
        $tried = array_unique(array_column($targets, 'provider'));
        foreach ((array) config('marketdata.futures_acquisition.quote_parallel', []) as $provider) {
            if (in_array($provider, $tried, true) || ($segments = $this->segmentsFor($provider, array_keys($targets))) === []) {
                continue;
            }
            $tried[] = $provider;
            try {
                $served += $this->pollSegments($provider, $segments, $cycleAt, $dryRun, $result,
                    fn (array $exchangeTokens) => $this->fetch($provider, $exchangeTokens));
            } catch (\Throwable $e) {
                $this->failed($provider, array_keys($segments), $e, $cycleAt, $result, fallback: true);
            }
        }

        $this->fallback(array_diff_key($targets, $served), $cycleAt, $dryRun, $result, $tried);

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
     * Contracts still without a row this minute → the fallback sources, in order, each asked only for what is left.
     *
     * @param  array<int, array{instrument_id: int, provider: string, segment: string, token: string}>  $missing
     */
    private function fallback(array $missing, CarbonImmutable $cycleAt, bool $dryRun, array &$result, array $tried = []): void
    {
        if ($missing === []) {
            return;
        }
        $tried = array_unique(array_merge($tried, array_column($missing, 'provider')));
        $servedBy = [];
        foreach ((array) config('marketdata.futures_acquisition.quote_fallback', []) as $provider) {
            if ($missing === [] || in_array($provider, $tried, true)) {
                continue;
            }
            if (($why = $this->usage->overBudget($provider, $this->limits->for($provider))) !== null) {
                Log::info('Quote fallback skipped', ['provider' => $provider, 'why' => $why]);

                continue;
            }
            $segments = $this->segmentsFor($provider, array_keys($missing));
            if ($segments === []) {
                continue;
            }
            try {
                $got = $this->pollSegments($provider, $segments, $cycleAt, $dryRun, $result,
                    fn (array $exchangeTokens) => $this->fetch($provider, $exchangeTokens));
            } catch (\Throwable $e) {
                $this->failed($provider, array_keys($segments), $e, $cycleAt, $result, fallback: true);

                continue;
            }
            if ($got !== []) {
                $servedBy[$provider] = count($got);
            }
            $missing = array_diff_key($missing, $got);
        }

        if ($servedBy !== [] && ! $dryRun) {
            Cache::put(self::LAST_FALLBACK, ['at' => $cycleAt->toIso8601ZuluString(), 'served' => $servedBy,
                'unserved' => count($missing)], 86400);
        }
    }

    /**
     * A source's coordinates for these instruments, grouped by segment (Fyers answers by symbol, the others by token).
     *
     * @param  list<int>  $instrumentIds
     * @return array<string, list<array{instrument_id: int, token: string}>>
     */
    private function segmentsFor(string $provider, array $instrumentIds): array
    {
        $segments = [];
        $maps = DB::table('provider_instrument_map')->whereIn('instrument_id', $instrumentIds)
            ->where('provider', $provider)->where('is_active', true)->get();
        foreach ($maps as $m) {
            $key = $provider === 'fyers' ? (string) $m->provider_symbol : (string) $m->provider_token;
            if ($key !== '') {
                $segments[(string) $m->provider_segment][] = ['instrument_id' => (int) $m->instrument_id, 'token' => $key];
            }
        }

        return $segments;
    }

    /**
     * One source's quotes, keyed "segment|token" (Fyers: "segment|symbol").
     *
     * @param  array<string, list<string>>  $exchangeTokens
     * @return array<string, MarketQuote>
     */
    private function fetch(string $provider, array $exchangeTokens): array
    {
        return match ($provider) {
            'smartapi' => $this->quotes->quotesForTokens($exchangeTokens),
            'kotak' => $this->kotak->quotesForTokens($exchangeTokens),
            'fyers' => $this->fyersBySegment($exchangeTokens),
            default => throw new \RuntimeException("no futures-quote source for provider {$provider}"),
        };
    }

    /**
     * @param  array<string, list<string>>  $segmentSymbols
     * @return array<string, MarketQuote>
     */
    private function fyersBySegment(array $segmentSymbols): array
    {
        $bySymbol = $this->fyers->quotesForSymbols(array_merge(...array_values($segmentSymbols)));
        $out = [];
        foreach ($segmentSymbols as $segment => $symbols) {
            foreach ($symbols as $symbol) {
                if (isset($bySymbol[$symbol])) {
                    $out[$segment.'|'.$symbol] = $bySymbol[$symbol];
                }
            }
        }

        return $out;
    }

    /** @param list<string> $segments */
    private function failed(string $provider, array $segments, \Throwable $e, CarbonImmutable $cycleAt, array &$result, bool $fallback = false): void
    {
        $result['failed']++;
        // The Feed Guard shows the last refusal with its incident (FuturesQuoteHealth): a refusal that repeats every
        // minute for days must not be silent again (24–27 Nov 2026). The primary's refusal is the one kept.
        if (! $fallback) {
            Cache::put(self::LAST_ERROR, ['at' => $cycleAt->toIso8601ZuluString(), 'provider' => $provider,
                'error' => mb_substr($e->getMessage(), 0, 300)], 86400);
        }
        Log::warning($fallback ? 'Quote fallback failed' : 'Quote poll failed', [
            'provider' => $provider, 'segments' => $segments, 'error' => $e->getMessage(),
        ]);
    }

    /**
     * Writes one source's batch; returns the instrument ids it wrote (dry run: the ones it got).
     *
     * @param  array<string, list<array{instrument_id: int, token: string}>>  $segments
     * @param  callable(array<string, list<string>>): array<string, MarketQuote>  $fetch
     * @return array<int, true>
     */
    private function pollSegments(string $provider, array $segments, CarbonImmutable $cycleAt, bool $dryRun, array &$result, callable $fetch): array
    {
        $exchangeTokens = [];
        foreach ($segments as $segment => $rows) {
            $exchangeTokens[$segment] = array_column($rows, 'token');
        }

        $expected = array_sum(array_map('count', $segments));
        $quotes = $fetch($exchangeTokens);
        $observed = count($quotes);

        if ($dryRun) {
            $result['quotes'] += $observed;
            $got = [];
            foreach ($segments as $segment => $targets) {
                foreach ($targets as $target) {
                    if (isset($quotes[$segment.'|'.$target['token']])) {
                        $got[$target['instrument_id']] = true;
                    }
                }
            }

            return $got;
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

        $lots = $provider === 'kotak' ? $this->lotSizes($segments) : [];
        $rows = [];
        $written = [];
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
                $volume = $quote->volume;
                // Kotak sends MCX volume in units; the stored series (SmartAPI) is in lots. Checked on all 15 MCX
                // contracts 27 Nov 2026: Kotak volume = SmartAPI volume × lot size, exactly. NSE is in units on both.
                if (str_starts_with(strtolower($segment), 'mcx') && ($lots[$target['instrument_id']] ?? 1) > 1) {
                    $volume = intdiv((int) $volume, $lots[$target['instrument_id']]);
                }

                $rows[] = [
                    'instrument_id' => $target['instrument_id'],
                    'ts_utc' => $cycleAt->format('Y-m-d H:i:s'),
                    'provider' => $provider,
                    'ltp' => $this->positive($quote->ltp),
                    'bid' => $book['bid'] ?? $quote->bid, 'ask' => $book['ask'] ?? $quote->ask,
                    'bid_qty' => $book['bid_qty'], 'ask_qty' => $book['ask_qty'],
                    'volume' => $volume > 0 ? (int) $volume : null,
                    // The point of this stream.
                    'open_interest' => $quote->oi > 0 ? (int) $quote->oi : null,
                    'lower_circuit' => $quote->lowerCircuit,
                    'upper_circuit' => $quote->upperCircuit,
                    'depth' => $quote->depth !== null ? json_encode($quote->depth) : null,
                    'observation_id' => $observationId,
                    'created_at' => now(), 'updated_at' => now(),
                ];
                $written[$target['instrument_id']] = true;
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
        $result['quotes'] += count($rows);

        return $written;
    }

    /**
     * @param  array<string, list<array{instrument_id: int, token: string}>>  $segments
     * @return array<int, int> instrument id => lot size
     */
    private function lotSizes(array $segments): array
    {
        $ids = array_merge(...array_map(fn ($rows) => array_column($rows, 'instrument_id'), array_values($segments)));

        return DB::table('instruments')->whereIn('id', $ids)->pluck('lot_size', 'id')->map(fn ($v) => max(1, (int) $v))->all();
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

    /**
     * The first source that holds an active mapping: the policy's precedence, then the fallback order — a contract
     * with no SmartAPI token is still collected from Kotak or Fyers rather than skipped. Fyers answers by symbol.
     *
     * @param  list<string>  $precedence
     */
    private function mapping(int $instrumentId, array $precedence): ?object
    {
        $order = array_values(array_unique(array_merge($precedence,
            (array) config('marketdata.futures_acquisition.quote_fallback', []))));
        foreach ($order as $provider) {
            if (! in_array($provider, self::SOURCES, true)) {
                continue;
            }

            $mapping = DB::table('provider_instrument_map')
                ->where('instrument_id', $instrumentId)->where('provider', $provider)
                ->where('is_active', true)->first();

            if ($mapping !== null) {
                if ($provider === 'fyers') {
                    $mapping->provider_token = (string) $mapping->provider_symbol;
                }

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
