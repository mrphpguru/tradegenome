<?php

namespace App\Domain\BrokerFeed\Services;

use App\Domain\BrokerFeed\Contracts\BrokerAuthenticator;
use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\BrokerFeed\DTOs\BrokerSessionData;
use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Repositories\Contracts\BrokerSessionRepository;

/**
 * Public entry point for the broker feed. Resolves the configured provider
 * and owns the reuse-or-reauthenticate decision so callers (SA-2/3/4, the
 * cockpit) never re-login per request.
 */
final class BrokerFeedManager implements BrokerSessionProvider
{
    public function __construct(
        private readonly BrokerAuthenticator $authenticator,
        private readonly BrokerSessionRepository $sessions,
    ) {}

    public function provider(): BrokerProvider
    {
        return BrokerProvider::fromConfigKey((string) config('brokerfeed.default', 'smartapi'));
    }

    public function authenticate(int $userId): BrokerSessionData
    {
        return $this->authenticator->authenticate($userId);
    }

    public function logout(int $userId): void
    {
        $this->authenticator->logout($userId);
    }

    public function currentSession(int $userId): ?BrokerSessionData
    {
        $model = $this->sessions->current($userId, $this->provider());

        return $model !== null && $model->status === BrokerSessionStatus::Active
            ? BrokerSessionData::fromModel($model)
            : null;
    }

    public function ensureFresh(int $userId): BrokerSessionData
    {
        $model = $this->sessions->current($userId, $this->provider());

        if ($model !== null && $model->isFresh()) {
            return BrokerSessionData::fromModel($model);
        }

        if ($model?->refresh_token !== null) {
            return $this->authenticator->refresh($userId);
        }

        return $this->authenticator->authenticate($userId);
    }

    public function isConnected(int $userId): bool
    {
        $model = $this->sessions->current($userId, $this->provider());

        return $model !== null && $model->status === BrokerSessionStatus::Active;
    }
}
