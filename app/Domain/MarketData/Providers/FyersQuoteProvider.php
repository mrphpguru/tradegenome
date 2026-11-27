<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\BrokerFeed\Providers\Fyers\FyersSidecarClient;
use App\Domain\MarketData\DTOs\MarketQuote;

/**
 * Live quotes from Fyers by symbol (EXCHANGE:SYMBOL, the provider_symbol of a Fyers mapping). Fyers' multi-symbol quote
 * carries price, bid/ask and volume — NOT open interest, depth or circuit limits (checked live 27 Nov 2026; its depth
 * call has them but takes one symbol per request, too many for the Standard plan's 50 a minute). So Fyers is the LAST
 * fallback for futures quotes: a price is kept, the OI of that minute is not.
 */
final class FyersQuoteProvider
{
    public const MAX_SYMBOLS = 50;

    public function __construct(private readonly FyersSidecarClient $client) {}

    /**
     * @param  list<string>  $symbols
     * @return array<string, MarketQuote> keyed by the Fyers symbol
     */
    public function quotesForSymbols(array $symbols): array
    {
        $quotes = [];
        foreach (array_chunk(array_values(array_unique($symbols)), self::MAX_SYMBOLS) as $chunk) {
            foreach ($this->client->quotes($chunk) as $row) {
                $v = (array) ($row['v'] ?? []);
                $symbol = (string) ($row['n'] ?? $v['symbol'] ?? '');
                if ($symbol === '' || ($row['s'] ?? 'ok') !== 'ok') {
                    continue;   // a symbol Fyers did not answer is absent, not zero
                }
                $quotes[$symbol] = new MarketQuote(
                    instrumentId: null,
                    symbol: $symbol,
                    exchange: (string) ($v['exchange'] ?? ''),
                    token: (string) ($v['fyToken'] ?? ''),
                    ltp: (float) ($v['lp'] ?? 0),
                    change: (float) ($v['ch'] ?? 0),
                    pctChange: (float) ($v['chp'] ?? 0),
                    open: (float) ($v['open_price'] ?? 0),
                    high: (float) ($v['high_price'] ?? 0),
                    low: (float) ($v['low_price'] ?? 0),
                    close: (float) ($v['prev_close_price'] ?? 0),
                    volume: (float) ($v['volume'] ?? 0),
                    oi: 0.0,
                    updatedAt: isset($v['tt']) ? (string) $v['tt'] : null,
                    bid: isset($v['bid']) && (float) $v['bid'] > 0 ? (float) $v['bid'] : null,
                    ask: isset($v['ask']) && (float) $v['ask'] > 0 ? (float) $v['ask'] : null,
                );
            }
        }

        return $quotes;
    }
}
