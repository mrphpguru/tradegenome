<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiClient;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiConfig;
use App\Domain\BrokerFeed\Services\TotpGenerator;
use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\DTOs\MarketQuote;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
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

        $exchangeTokens = $smart->groupBy(fn ($i) => (string) $i->exchange)
            ->map(fn ($group) => $group->pluck('instrument_token')->map('strval')->values()->all())
            ->all();

        $byToken = $this->quotesForTokens($exchangeTokens);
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

        $quotes = [];
        foreach ($this->fetch($exchangeTokens) as $row) {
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
                    Cache::forget($this->jwtKey());

                    continue;
                }
                throw $e;
            }
        }

        return [];
    }

    private function jwt(): string
    {
        if ($this->jwt !== null) {
            return $this->jwt;
        }

        // One login shared by every process (doc 17): each capture run is a new process every minute, and a token held
        // only in memory meant a fresh login per run per minute — SmartAPI refuses logins that come that often (HTTP 403,
        // a lost minute; T40, 23 Nov). The token is kept encrypted in the cache; one process logs in at a time.
        $key = $this->jwtKey();
        if (is_string($cached = Cache::get($key)) && $cached !== '') {
            return $this->jwt = decrypt($cached);
        }

        return $this->jwt = Cache::lock($key.'.login', 30)->block(20, function () use ($key): string {
            if (is_string($cached = Cache::get($key)) && $cached !== '') {
                return decrypt($cached);  // another process logged in while this one waited
            }
            // Log in with the data key so the session is entitled for Market Data (the trading
            // key authenticates but the quote endpoint rejects it as "Invalid API Key").
            $data = $this->client->loginByPassword($this->totp->generate($this->config->totpSecret), $this->config->marketKey());
            $jwt = (string) ($data['jwtToken'] ?? '');
            if ($jwt !== '') {
                Cache::put($key, encrypt($jwt), now()->addHours(6));
            }

            return $jwt;
        });
    }

    private function jwtKey(): string
    {
        return 'smartapi.market-jwt.'.substr(hash('sha256', (string) $this->config->marketKey()), 0, 16);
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
