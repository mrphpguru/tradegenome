<?php

namespace App\Domain\BrokerFeed\Repositories\Contracts;

use App\Domain\BrokerFeed\DTOs\BrokerSessionData;
use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Models\BrokerSession;

interface BrokerSessionRepository
{
    public function current(int $userId, BrokerProvider $provider): ?BrokerSession;

    /**
     * Upsert the single session row for (user, provider).
     */
    public function store(BrokerSessionData $data): BrokerSession;

    public function markError(int $userId, BrokerProvider $provider, string $message): void;

    public function expire(int $userId, BrokerProvider $provider): void;
}
