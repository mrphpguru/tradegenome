<?php

namespace App\Domain\BrokerFeed\Providers\SmartApi;

use Illuminate\Support\Facades\Cache;

/**
 * One SmartAPI login per API key, shared by every process (doc 17). Each scheduled run is a new process; a token held
 * only in memory meant a fresh login per run — SmartAPI refuses logins that come that often (HTTP 403). On 24 Nov 2026
 * the bar sync alone logged in 435 times (once per 2-minute run) beside 37,836 candle requests, and SmartAPI refused
 * every bar request all day. The token is kept encrypted in the cache; one process logs in at a time, the others wait
 * and reuse it. The owner of SmartAPI session reuse: the quote provider (option chains) and the candle provider (bars)
 * both come here.
 */
final class SmartApiSharedSession
{
    private const TTL_HOURS = 6;

    /** @param callable(): string $login performs the real login and returns the jwt ('' on failure) */
    public function token(string $apiKey, callable $login): string
    {
        $key = $this->key($apiKey);
        if (is_string($cached = Cache::get($key)) && $cached !== '') {
            return decrypt($cached);
        }

        return Cache::lock($key.'.login', 30)->block(20, function () use ($key, $login): string {
            if (is_string($cached = Cache::get($key)) && $cached !== '') {
                return decrypt($cached);  // another process logged in while this one waited
            }
            $jwt = (string) $login();
            if ($jwt !== '') {
                Cache::put($key, encrypt($jwt), now()->addHours(self::TTL_HOURS));
            }

            return $jwt;
        });
    }

    /** The token was refused (expired / invalid): the next caller logs in again. */
    public function forget(string $apiKey): void
    {
        Cache::forget($this->key($apiKey));
    }

    private function key(string $apiKey): string
    {
        return 'smartapi.jwt.'.substr(hash('sha256', $apiKey), 0, 16);
    }
}
