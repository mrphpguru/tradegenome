<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\DTOs\MarketQuote;
use Illuminate\Support\Collection;

/**
 * Live quotes from Kotak (Quotes API via the sidecar). Resolves each instrument to
 * its Kotak segment+token (rows must be source='kotak'), batches one /quotes call,
 * and maps the response back by exchange|token. KN-2.
 */
final class KotakQuoteProvider implements MarketQuoteProvider
{
    public function __construct(private readonly KotakNeoSidecarClient $client) {}

    public function quotesFor(iterable $instruments): array
    {
        $kotak = Collection::make($instruments)->filter(fn ($i) => $i->source === 'kotak');
        if ($kotak->isEmpty()) {
            return [];
        }

        $payload = $kotak->map(fn ($i) => [
            'exchange_segment'  => $i->exchange,
            'instrument_token'  => (string) $i->instrument_token,
        ])->values()->all();

        $rows = $this->client->quotes($payload, 'all');
        $byKey = $kotak->keyBy(fn ($i) => $i->exchange.'|'.$i->instrument_token);

        $quotes = [];
        foreach ($rows as $row) {
            $instrument = $byKey->get(($row['exchange'] ?? '').'|'.($row['token'] ?? ''));
            $quotes[$instrument?->id ?? ($row['token'] ?? '')] = new MarketQuote(
                instrumentId: $instrument?->id,
                symbol: (string) ($row['symbol'] ?? $instrument?->symbol ?? ''),
                exchange: (string) ($row['exchange'] ?? ''),
                token: (string) ($row['token'] ?? ''),
                ltp: (float) ($row['ltp'] ?? 0),
                change: (float) ($row['change'] ?? 0),
                pctChange: (float) ($row['pct_change'] ?? 0),
                open: (float) ($row['open'] ?? 0),
                high: (float) ($row['high'] ?? 0),
                low: (float) ($row['low'] ?? 0),
                close: (float) ($row['close'] ?? 0),
                volume: (float) ($row['volume'] ?? 0),
                oi: (float) ($row['oi'] ?? 0),
                updatedAt: $row['updated_at'] ?? null,
                // Kotak has been returning these in every `all` response since the integration
                // shipped; this class simply never passed them on, so no Kotak-captured strike or
                // future could ever hold an executable price. Verified live 2026-08-07.
                lowerCircuit: isset($row['lower_circuit']) ? (float) $row['lower_circuit'] : null,
                upperCircuit: isset($row['upper_circuit']) ? (float) $row['upper_circuit'] : null,
                depth: is_array($row['depth'] ?? null) ? $row['depth'] : null,
            );
        }

        return $quotes;
    }
}
