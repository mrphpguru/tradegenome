<?php

namespace App\Domain\BrokerFeed\Repositories\Eloquent;

use App\Domain\BrokerFeed\DTOs\BrokerSessionData;
use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Models\BrokerSession;
use App\Domain\BrokerFeed\Repositories\Contracts\BrokerSessionRepository;

final class EloquentBrokerSessionRepository implements BrokerSessionRepository
{
    public function current(int $userId, BrokerProvider $provider): ?BrokerSession
    {
        return BrokerSession::query()
            ->where('user_id', $userId)
            ->where('provider', $provider->value)
            ->first();
    }

    public function store(BrokerSessionData $data): BrokerSession
    {
        return BrokerSession::updateOrCreate(
            ['user_id' => $data->userId, 'provider' => $data->provider->value],
            [
                'client_code'   => $data->clientCode,
                'jwt_token'     => $data->jwtToken,
                'refresh_token' => $data->refreshToken,
                'feed_token'    => $data->feedToken,
                'status'        => $data->status->value,
                'issued_at'     => $data->issuedAt,
                'expires_at'    => $data->expiresAt,
                'last_error'    => null,
            ],
        );
    }

    public function markError(int $userId, BrokerProvider $provider, string $message): void
    {
        BrokerSession::updateOrCreate(
            ['user_id' => $userId, 'provider' => $provider->value],
            [
                'status'     => BrokerSessionStatus::Error->value,
                'last_error' => $message,
            ],
        );
    }

    public function expire(int $userId, BrokerProvider $provider): void
    {
        BrokerSession::query()
            ->where('user_id', $userId)
            ->where('provider', $provider->value)
            ->update(['status' => BrokerSessionStatus::Expired->value]);
    }
}
