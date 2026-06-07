<?php

namespace App\Domain\BrokerFeed\Contracts;

use App\Domain\BrokerFeed\DTOs\BrokerSessionData;

/**
 * Provider-specific authentication. SmartAPI implements this in SA-1;
 * Kotak Neo can register the same contract later as a second source.
 */
interface BrokerAuthenticator
{
    public function authenticate(int $userId): BrokerSessionData;

    public function refresh(int $userId): BrokerSessionData;

    public function logout(int $userId): void;
}
