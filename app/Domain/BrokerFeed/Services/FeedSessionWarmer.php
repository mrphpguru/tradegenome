<?php

namespace App\Domain\BrokerFeed\Services;

use App\Domain\BrokerFeed\DTOs\FeedWarmResult;
use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoConnector;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSessionProvider;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiAuthenticator;
use App\Domain\BrokerFeed\Repositories\Contracts\BrokerSessionRepository;

/**
 * Brings configured broker sessions live before the first capture tick (MSC-0 WS1). Idempotent
 * and retrying: at server boot the sidecar/login often isn't ready when the 5-min scheduler
 * first fires, which is why capture had to be started by hand twice — this waits and retries
 * per provider instead of failing the cold start. Unconfigured providers are skipped, not failed.
 *
 * Warming every configured provider (not just the active one) is the groundwork for the planned
 * per-underlying FailoverQuoteProvider: once a fallback session is already live, failover is just
 * picking the next healthy provider, with no login latency mid-session.
 */
final class FeedSessionWarmer
{
    public function __construct(
        private readonly KotakNeoConnector $kotakConnector,
        private readonly KotakNeoSessionProvider $kotakSession,
        private readonly SmartApiAuthenticator $smartApi,
        private readonly BrokerSessionRepository $sessions,
    ) {}

    /**
     * @param  list<string>  $providers  priority-ordered provider keys
     * @return list<FeedWarmResult>
     */
    public function warm(array $providers, int $userId, int $attempts = 3, int $backoffMs = 2000): array
    {
        $attempts = max(1, $attempts);
        $backoffMs = max(0, $backoffMs);

        return array_map(
            fn (string $provider): FeedWarmResult => match ($provider) {
                'kotakneo' => $this->warmKotak($userId, $attempts, $backoffMs),
                'smartapi' => $this->warmSmartApi($userId, $attempts, $backoffMs),
                default => new FeedWarmResult($provider, 'skipped', 0, 'unknown provider'),
            },
            array_values($providers),
        );
    }

    private function warmKotak(int $userId, int $attempts, int $backoffMs): FeedWarmResult
    {
        if (blank(config('brokerfeed.kotakneo.sidecar_secret'))) {
            return new FeedWarmResult('kotakneo', 'skipped', 0, 'not configured');
        }

        $lastError = 'unknown';
        for ($i = 1; $i <= $attempts; $i++) {
            if ($this->kotakSession->isConnected($userId)) {
                return new FeedWarmResult('kotakneo', 'connected', $i, $i === 1 ? 'already live' : 'reconnected');
            }

            try {
                $this->kotakConnector->connect(null, $userId);
                if ($this->kotakSession->isConnected($userId)) {
                    return new FeedWarmResult('kotakneo', 'connected', $i, 'logged in');
                }
                $lastError = 'login returned but session not live';
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();   // sidecar likely not up yet — retry
            }

            $this->backoff($i, $attempts, $backoffMs);
        }

        return new FeedWarmResult('kotakneo', 'failed', $attempts, $lastError);
    }

    private function warmSmartApi(int $userId, int $attempts, int $backoffMs): FeedWarmResult
    {
        if (blank(config('brokerfeed.smartapi.client_code'))) {
            return new FeedWarmResult('smartapi', 'skipped', 0, 'not configured');
        }

        $existing = $this->sessions->current($userId, BrokerProvider::SmartApi);
        if ($existing !== null && $existing->status === BrokerSessionStatus::Active && $existing->isFresh()) {
            return new FeedWarmResult('smartapi', 'connected', 1, 'already live');
        }

        $lastError = 'unknown';
        for ($i = 1; $i <= $attempts; $i++) {
            try {
                $this->smartApi->authenticate($userId);

                return new FeedWarmResult('smartapi', 'connected', $i, 'logged in');
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
            }

            $this->backoff($i, $attempts, $backoffMs);
        }

        return new FeedWarmResult('smartapi', 'failed', $attempts, $lastError);
    }

    private function backoff(int $attempt, int $attempts, int $backoffMs): void
    {
        if ($attempt < $attempts && $backoffMs > 0) {
            usleep($backoffMs * 1000);
        }
    }
}
