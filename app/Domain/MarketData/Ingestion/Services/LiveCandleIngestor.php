<?php

namespace App\Domain\MarketData\Ingestion\Services;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Ingestion\DTOs\IncomingCandle;
use App\Domain\MarketData\Ingestion\DTOs\IngestResult;

/**
 * Consumer side of producer->ACK delivery (Market Data v1 §5B). Validates each closed candle, then
 * writes valid ones to the canonical warehouse and ACKs their identities.
 *
 * The write is an idempotent upsert on the CANONICAL identity (instrument, granularity,
 * contract_expiry, ts) — `source` is stamped as provenance, not identity. Because the identity is the
 * unique key (invariant §5A), a redelivery is a deterministic no-op/update, never a duplicate — this
 * is what makes delivery effectively-exactly-once. (instrument_id stays null until backfilled — TD-5;
 * unifying this with the historical CandleWriter onto one path is future cleanup — TD-8.)
 */
final class LiveCandleIngestor
{
    public function __construct(private readonly CandleIntegrityValidator $validator) {}

    /**
     * @param  iterable<IncomingCandle>  $candles
     */
    public function ingest(iterable $candles): IngestResult
    {
        $acked = [];
        $rejected = [];

        foreach ($candles as $candle) {
            $violations = $this->validator->validate($candle);
            if ($violations !== []) {
                $rejected[] = ['identity' => $candle->identity(), 'violations' => $violations];

                continue;
            }
            $this->write($candle);
            $acked[] = $candle->identity();
        }

        return new IngestResult($acked, $rejected);
    }

    private function write(IncomingCandle $c): void
    {
        MarketCandle::updateOrCreate(
            [
                'instrument' => $c->instrument, 'granularity' => $c->granularity,
                'contract_expiry' => $c->contractExpiry, 'ts' => $c->ts,
            ],
            [
                'source' => $c->source, 'segment' => $c->exchange,
                'open' => $c->open, 'high' => $c->high, 'low' => $c->low, 'close' => $c->close,
                'volume' => $c->volume, 'oi' => $c->oi,
                'ts_utc' => $c->ts->utc(),   // Phase 1 (F2) — see CandleWriter for the rationale
            ],
        );
    }
}
