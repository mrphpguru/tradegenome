<?php

namespace App\Domain\BrokerFeed\DTOs;

/**
 * Outcome of warming one broker session (MSC-0 WS1 capture continuity). `status` is
 * connected | failed | skipped (skipped = provider not configured on this host).
 */
final class FeedWarmResult
{
    public function __construct(
        public readonly string $provider,
        public readonly string $status,
        public readonly int $attempts,
        public readonly string $message,
    ) {}

    public function connected(): bool
    {
        return $this->status === 'connected';
    }

    public function skipped(): bool
    {
        return $this->status === 'skipped';
    }
}
