<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiClient;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiConfig;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiSharedSession;
use App\Domain\BrokerFeed\Services\TotpGenerator;
use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\DTOs\MarketQuote;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Live quotes from Angel One SmartAPI (Market Data API, FULL mode — which carries opnInterest
 * and tradeVolume). Resolves source='smartapi' rows, groups their tokens by SmartAPI exchange
 * (NFO/MCX/BFO…), makes one /quote/ call, and maps the response back by exchange|token.
 *
 * Runs its own login (the main trading/market key) and memoizes the jwt for the process, re-
 * logging once if the session expires mid-day — the same self-managed-session pattern as
 * SmartApiMarketDataProvider. The SmartAPI field names below are the documented FULL-mode keys;
 * they carry fallbacks (opnInterest|oi, tradeVolume|volume) so a minor field rename degrades to 0
 * rather than throwing, pending live verification with the market-data key.
 */
final class SmartApiQuoteProvider implements MarketQuoteProvider
{
    private ?string $jwt = null;

    /** SmartAPI market data: at most 50 tokens per request (Angel One SmartAPI docs, "Market Data API"). */
    public const MAX_TOKENS = 50;

    public function __construct(
        private readonly SmartApiClient $client,
        private readonly SmartApiConfig $config,
        private readonly TotpGenerator $totp,
    ) {}

    public function quotesFor(iterable $instruments): array
    {
        $smart = Collection::make($instruments)->filter(fn ($i) => $i->source === 'smartapi');
        if ($smart->isEmpty()) {
            return [];
        }

        return $this->bind($smart, $this->quotesForTokens(self::tokensOf($smart)));
    }

    /**
     * Quotes for several groups of instruments asked AT ONCE (one request per group of at most MAX_TOKENS), in the
     * groups' order: a quote map like quotesFor(), or the Throwable that group failed with. A group that failed in the
     * parallel ask is asked again on its own (that path re-logs on an expired session), so one bad answer costs a
     * retry, not the group.
     *
     * @param  list<iterable>  $groups
     * @return array<int, array<int|string, MarketQuote>|Throwable>
     */
    public function quotesForMany(array $groups): array
    {
        $smart = array_map(fn ($g) => Collection::make($g)->filter(fn ($i) => $i->source === 'smartapi'), array_values($groups));
        $batches = [];
        foreach ($smart as $i => $g) {
            $tokens = self::tokensOf($g);
            if ($g->isNotEmpty() && count(self::batches($tokens)) === 1) {
                $batches[$i] = $tokens;
            }
        }

        $out = [];
        try {
            $answers = $batches === [] ? [] : $this->client->getMarketDataMany($this->jwt(), 'FULL', array_values($batches), $this->config->marketKey());
        } catch (Throwable $e) {
            $answers = [];   // the login itself failed: each group goes the one-by-one way below, which re-logs
        }
        $answerOf = array_combine(array_keys($batches), array_pad($answers, count($batches), null)) ?: [];
        foreach ($smart as $i => $g) {
            $a = $answerOf[$i] ?? null;
            if (is_array($a)) {
                $out[$i] = $this->bind($g, $this->mapRows((array) ($a['fetched'] ?? [])));

                continue;
            }
            try {
                $out[$i] = $g->isEmpty() ? [] : $this->quotesFor($g);
            } catch (Throwable $e) {
                $out[$i] = $e;
            }
        }

        return $out;
    }

    /** @return array<string, list<string>> */
    private static function tokensOf(Collection $smart): array
    {
        return $smart->groupBy(fn ($i) => (string) $i->exchange)
            ->map(fn ($group) => $group->pluck('instrument_token')->map('strval')->values()->all())
            ->all();
    }

    /**
     * @param  array<string, MarketQuote>  $byToken
     * @return array<int|string, MarketQuote>
     */
    private function bind(Collection $smart, array $byToken): array
    {
        $byKey = $smart->keyBy(fn ($i) => $i->exchange.'|'.$i->instrument_token);

        $quotes = [];
        foreach ($byToken as $key => $quote) {
            $instrument = $byKey->get($key);
            $quotes[$instrument?->id ?? $quote->token] = $instrument === null
                ? $quote
                : new MarketQuote(
                    instrumentId: $instrument->id,
                    symbol: $quote->symbol !== '' ? $quote->symbol : (string) $instrument->symbol,
                    exchange: $quote->exchange, token: $quote->token,
                    ltp: $quote->ltp, change: $quote->change, pctChange: $quote->pctChange,
                    open: $quote->open, high: $quote->high, low: $quote->low, close: $quote->close,
                    volume: $quote->volume, oi: $quote->oi, updatedAt: $quote->updatedAt,
                    lowerCircuit: $quote->lowerCircuit, upperCircuit: $quote->upperCircuit,
                    depth: $quote->depth,
                );
        }

        return $quotes;
    }

    /**
     * Quotes by raw provider coordinates, keyed "EXCHANGE|TOKEN".
     *
     * The entry point for the canonical identity plane, whose provider tokens come from
     * `provider_instrument_map` rather than from scrip-master rows — so the new acquisition path
     * never touches `instrument_master`, which the market domain model demotes to provider staging.
     * Mirrors SmartApiMarketDataProvider::candlesForToken.
     *
     * @param  array<string, list<string>>  $exchangeTokens
     * @return array<string, MarketQuote>
     */
    public function quotesForTokens(array $exchangeTokens): array
    {
        if ($exchangeTokens === []) {
            return [];
        }

        $rows = [];
        foreach (self::batches($exchangeTokens) as $batch) {
            array_push($rows, ...$this->fetch($batch));
        }

        return $this->mapRows($rows);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, MarketQuote>
     */
    private function mapRows(array $rows): array
    {
        $quotes = [];
        foreach ($rows as $row) {
            $exchange = (string) ($row['exchange'] ?? '');
            $token = (string) ($row['symbolToken'] ?? '');

            $quotes[$exchange.'|'.$token] = new MarketQuote(
                instrumentId: null,
                symbol: (string) ($row['tradingSymbol'] ?? ''),
                exchange: $exchange,
                token: $token,
                ltp: (float) ($row['ltp'] ?? 0),
                change: (float) ($row['netChange'] ?? 0),
                pctChange: (float) ($row['percentChange'] ?? 0),
                open: (float) ($row['open'] ?? 0),
                high: (float) ($row['high'] ?? 0),
                low: (float) ($row['low'] ?? 0),
                close: (float) ($row['close'] ?? 0),
                volume: (float) ($row['tradeVolume'] ?? $row['volume'] ?? 0),
                oi: (float) ($row['opnInterest'] ?? $row['oi'] ?? 0),
                updatedAt: $row['exchFeedTime'] ?? null,
                lowerCircuit: isset($row['lowerCircuit']) ? (float) $row['lowerCircuit'] : null,
                upperCircuit: isset($row['upperCircuit']) ? (float) $row['upperCircuit'] : null,
                depth: $this->mapDepth($row['depth'] ?? null),
            );
        }

        return $quotes;
    }

    /**
     * SmartAPI's market-data call takes at most MAX_TOKENS tokens per request; more and it refuses the WHOLE request
     * ("Tokens max limit exceeded" AB4029). On 24 Nov 2026 the futures watch set grew to 55 and every quote poll was
     * refused until 27 Nov — four days of per-expiry futures OI lost (not backfillable). So a request is split into
     * batches of at most MAX_TOKENS, each keeping its exchange grouping.
     *
     * @param  array<string, array<int, string>>  $exchangeTokens
     * @return list<array<string, list<string>>>
     */
    public static function batches(array $exchangeTokens, int $max = self::MAX_TOKENS): array
    {
        $batches = [];
        $current = [];
        $size = 0;
        foreach ($exchangeTokens as $exchange => $tokens) {
            foreach (array_values($tokens) as $token) {
                if ($size === $max) {
                    $batches[] = $current;
                    $current = [];
                    $size = 0;
                }
                $current[$exchange][] = (string) $token;
                $size++;
            }
        }
        if ($current !== []) {
            $batches[] = $current;
        }

        return $batches;
    }

    /**
     * @param  array<string, array<int, string>>  $exchangeTokens
     * @return array<int, array<string, mixed>>
     */
    private function fetch(array $exchangeTokens): array
    {
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $data = $this->client->getMarketData($this->jwt(), 'FULL', $exchangeTokens, $this->config->marketKey());

                return (array) ($data['fetched'] ?? []);
            } catch (Throwable $e) {
                // One re-login on an auth failure; any other error (or a second failure) is a
                // failed quote → the capture service fails over to the next provider.
                if ($attempt === 1 && $this->isAuthError($e)) {
                    $this->jwt = null;
                    app(SmartApiSharedSession::class)->forget((string) $this->config->marketKey());

                    continue;
                }
                throw $e;
            }
        }

        return [];
    }

    private function jwt(): string
    {
        // One login shared by every process (SmartApiSharedSession): a login per run is refused by SmartAPI (23 Nov).
        // Logged in with the data key so the session is entitled for Market Data (the trading key's quote is refused).
        return $this->jwt ??= app(SmartApiSharedSession::class)->token((string) $this->config->marketKey(),
            fn () => (string) ($this->client->loginByPassword($this->totp->generate($this->config->totpSecret),
                $this->config->marketKey())['jwtToken'] ?? ''));
    }

    /**
     * @return array{buy: list<array{price: float, quantity: int, orders: int}>, sell: list<array{price: float, quantity: int, orders: int}>}|null
     */
    private function mapDepth(mixed $raw): ?array
    {
        if (! is_array($raw) || ! isset($raw['buy'], $raw['sell'])) {
            return null;
        }

        $side = static fn (mixed $levels): array => Collection::make((array) $levels)
            ->map(fn ($l) => [
                'price' => (float) ($l['price'] ?? 0),
                'quantity' => (int) ($l['quantity'] ?? 0),
                'orders' => (int) ($l['orders'] ?? 0),
            ])->all();

        return ['buy' => $side($raw['buy']), 'sell' => $side($raw['sell'])];
    }

    private function isAuthError(Throwable $e): bool
    {
        $message = strtolower($e->getMessage());
        foreach (['invalid token', 'token expired', 'session', 'unauthor', 'ab1010', 'http 401'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }
}
