<?php

namespace App\Domain\BrokerFeed\DTOs;

use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Models\BrokerSession;
use Carbon\CarbonImmutable;

final readonly class BrokerSessionData
{
    public function __construct(
        public int $userId,
        public BrokerProvider $provider,
        public string $clientCode,
        public string $jwtToken,
        public ?string $refreshToken,
        public ?string $feedToken,
        public BrokerSessionStatus $status,
        public ?CarbonImmutable $issuedAt,
        public ?CarbonImmutable $expiresAt,
    ) {}

    public static function fromModel(BrokerSession $model): self
    {
        return new self(
            userId: $model->user_id,
            provider: $model->provider,
            clientCode: (string) $model->client_code,
            jwtToken: (string) $model->jwt_token,
            refreshToken: $model->refresh_token,
            feedToken: $model->feed_token,
            status: $model->status,
            issuedAt: $model->issued_at ? CarbonImmutable::parse($model->issued_at) : null,
            expiresAt: $model->expires_at ? CarbonImmutable::parse($model->expires_at) : null,
        );
    }
}
