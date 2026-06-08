<?php

namespace App\Domain\BrokerFeed\Providers\SmartApi;

use App\Domain\BrokerFeed\Contracts\BrokerAuthenticator;
use App\Domain\BrokerFeed\DTOs\BrokerSessionData;
use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Exceptions\BrokerAuthException;
use App\Domain\BrokerFeed\Exceptions\BrokerFeedException;
use App\Domain\BrokerFeed\Repositories\Contracts\BrokerSessionRepository;
use App\Domain\BrokerFeed\Services\TotpGenerator;
use Carbon\CarbonImmutable;

final class SmartApiAuthenticator implements BrokerAuthenticator
{
    private const PROVIDER = BrokerProvider::SmartApi;

    public function __construct(
        private readonly SmartApiClient $client,
        private readonly SmartApiConfig $config,
        private readonly TotpGenerator $totp,
        private readonly BrokerSessionRepository $sessions,
    ) {}

    public function authenticate(int $userId): BrokerSessionData
    {
        $code = $this->totp->generate($this->config->totpSecret);

        try {
            $data = $this->client->loginByPassword($code);
        } catch (BrokerAuthException $e) {
            // Persist the failure so the cockpit can show "not connected"
            // without a retry storm. Transport errors are left transient.
            $this->sessions->markError($userId, self::PROVIDER, $e->getMessage());
            throw $e;
        }

        return $this->persist($userId, $data);
    }

    public function refresh(int $userId): BrokerSessionData
    {
        $current = $this->sessions->current($userId, self::PROVIDER);

        if ($current?->jwt_token === null || $current->refresh_token === null) {
            return $this->authenticate($userId);
        }

        try {
            $data = $this->client->generateTokens($current->jwt_token, $current->refresh_token);
        } catch (BrokerAuthException|BrokerFeedException) {
            // Refresh is best-effort; fall back to a full TOTP login.
            return $this->authenticate($userId);
        }

        return $this->persist($userId, $data);
    }

    public function logout(int $userId): void
    {
        $current = $this->sessions->current($userId, self::PROVIDER);

        if ($current?->jwt_token !== null) {
            try {
                $this->client->logout($current->jwt_token);
            } catch (BrokerAuthException|BrokerFeedException) {
                // Local expiry is what matters; ignore remote logout failure.
            }
        }

        $this->sessions->expire($userId, self::PROVIDER);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function persist(int $userId, array $data): BrokerSessionData
    {
        $jwt = $data['jwtToken'] ?? null;

        if (! is_string($jwt) || $jwt === '') {
            $this->sessions->markError($userId, self::PROVIDER, 'No jwtToken in SmartAPI response.');

            throw new BrokerAuthException('SmartAPI returned no jwtToken.');
        }

        $session = new BrokerSessionData(
            userId: $userId,
            provider: self::PROVIDER,
            clientCode: $this->config->clientCode,
            jwtToken: $jwt,
            refreshToken: isset($data['refreshToken']) ? (string) $data['refreshToken'] : null,
            feedToken: isset($data['feedToken']) ? (string) $data['feedToken'] : null,
            status: BrokerSessionStatus::Active,
            issuedAt: CarbonImmutable::now(),
            expiresAt: null,
        );

        $this->sessions->store($session);

        return $session;
    }
}
