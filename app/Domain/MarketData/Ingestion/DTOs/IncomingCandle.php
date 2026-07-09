<?php

namespace App\Domain\MarketData\Ingestion\DTOs;

use Carbon\CarbonImmutable;

/**
 * A closed 1-min candle delivered by the sidecar (producer->ACK). Provenance travels with it —
 * source (provider) + capture method — so the canonical write records who produced the value.
 * Identity is (instrument, granularity, ts); everything else is data/provenance.
 */
final readonly class IncomingCandle
{
    public function __construct(
        public string $instrument,        // canonical key, e.g. "NIFTY"
        public string $exchange,          // segment code, e.g. "nse_idx" / "mcx_fo"
        public string $granularity,       // "m1"
        public CarbonImmutable $ts,       // minute start (UTC)
        public float $open,
        public float $high,
        public float $low,
        public float $close,
        public ?int $volume,              // null for index spot
        public ?int $oi,                  // null for index spot
        public string $contractExpiry = '', // '' = spot/index; 'front' = continuous; else YYYY-MM-DD
        public string $source = 'kotak_live',
        public string $captureMethod = 'ws_stream',
    ) {}

    /** Stable idempotency key = the canonical candle identity. */
    public function identity(): string
    {
        return implode('|', [$this->instrument, $this->granularity, $this->ts->toIso8601String()]);
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        return new self(
            instrument: (string) $row['instrument'],
            exchange: (string) $row['exchange'],
            granularity: (string) ($row['granularity'] ?? 'm1'),
            ts: CarbonImmutable::parse((string) $row['ts'])->utc(),
            open: (float) $row['open'],
            high: (float) $row['high'],
            low: (float) $row['low'],
            close: (float) $row['close'],
            volume: isset($row['volume']) ? (int) $row['volume'] : null,
            oi: isset($row['oi']) ? (int) $row['oi'] : null,
            contractExpiry: (string) ($row['contract_expiry'] ?? ''),
            source: (string) ($row['source'] ?? 'kotak_live'),
            captureMethod: (string) ($row['capture_method'] ?? 'ws_stream'),
        );
    }
}
