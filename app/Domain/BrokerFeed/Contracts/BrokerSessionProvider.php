<?php

namespace App\Domain\BrokerFeed\Contracts;

use App\Domain\BrokerFeed\DTOs\BrokerSessionData;

/**
 * Provider-agnostic session access for everything downstream (SA-2/3/4,
 * the cockpit). Callers never name a specific broker.
 */
interface BrokerSessionProvider
{
    public function currentSession(int $userId): ?BrokerSessionData;

    /**
     * Return a usable session, reusing a fresh one and only re-authenticating
     * (refresh, then full login) when necessary.
     */
    public function ensureFresh(int $userId): BrokerSessionData;

    public function isConnected(int $userId): bool;
}
