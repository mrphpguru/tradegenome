<?php

namespace App\Domain\MarketData\Ingestion\DTOs;

/**
 * Outcome of a producer->ACK batch. `acked` identities are durably committed (the sidecar may drop
 * them from its outbox); `rejected` carry their integrity violations (the sidecar keeps them / routes
 * to repair). A redelivered candle is acked again — idempotent by canonical identity.
 */
final readonly class IngestResult
{
    /**
     * @param list<string> $acked
     * @param list<array{identity: string, violations: list<string>}> $rejected
     */
    public function __construct(
        public array $acked,
        public array $rejected,
    ) {}

    /** @return array{acked: list<string>, rejected: list<array{identity: string, violations: list<string>}>} */
    public function toArray(): array
    {
        return ['acked' => $this->acked, 'rejected' => $this->rejected];
    }
}
