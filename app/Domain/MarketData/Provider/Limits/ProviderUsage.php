<?php

namespace App\Domain\MarketData\Provider\Limits;

use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Counts every request this app sends to a market-data source (docs/api-work/17 Z2): per provider per minute and per
 * day, plus a per-endpoint breakdown for the day, in Redis. The Feed Guard compares the counts with the declared limits
 * (config/provider_limits.php) and warns long before a broker blocks the account. Probing a broker up to its limit
 * would risk exactly that block (Fyers: three per-minute breaches = blocked for the day), so we count, never probe.
 *
 * The provider is told by the address the request goes to, read from the same config the clients use. Counting never
 * delays or fails a request: a Redis problem is skipped.
 *
 * Keys: md:usage:<provider>:m:<YmdHi UTC>  (2 days)  · md:usage:<provider>:d:<Ymd UTC>  (8 days)
 *       md:usage:<provider>:s:<YmdHis UTC> (15 min: the per-second peaks, doc 17 Z3 — refusals come from bursts)
 *       md:usage:<provider>:ep:<Ymd UTC>   hash endpoint → count (8 days)
 */
final class ProviderUsage
{
    public const PREFIX = 'md:usage';

    /**
     * Endpoints a sidecar answers itself (Fyers status is cached 60 s in the sidecar): listed per endpoint for the day
     * but never counted against the broker's budget. Counting them made Fyers look 6,310 of 5,000 used on 23 Nov, so
     * the router refused the Fyers fallback while SmartAPI refused GOLD bars, and GOLD went stale for most of the evening.
     */
    public const LOCAL_ENDPOINTS = ['fyers' => ['status', 'health'], 'kotak' => ['status', 'health']];

    /** @return array{0: string, 1: string}|null [provider, endpoint] for a market-data source, else null */
    public function classify(string $url): ?array
    {
        $bases = [
            'smartapi' => (string) config('brokerfeed.smartapi.base'),
            'kotak' => (string) config('brokerfeed.kotakneo.sidecar_url'),
            'fyers' => (string) config('fyers.sidecar_url'),
        ];
        foreach ($bases as $provider => $base) {
            $base = rtrim($base, '/');
            if ($base !== '' && str_starts_with($url, $base)) {
                $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
                $parts = array_values(array_filter(explode('/', $path)));

                return [$provider, $parts === [] ? 'root' : (string) end($parts)];  // quote, loginByPassword, history …
            }
        }

        return null;
    }

    /**
     * Why this provider must not be asked now, or null: today's or this minute's requests have reached $share of a
     * declared limit (doc 17 Z2). Used before a FALLBACK, where the request can wait (bars are fetched again by the
     * sync's watermark or the nightly history fill) but a blocked account cannot (Fyers: three per-minute breaches =
     * blocked for the day). Unknown limits and an unreadable counter never block.
     */
    public function overBudget(string $provider, ProviderLimits $limits, float $share = 0.8, ?int $atEpoch = null): ?string
    {
        $at = $atEpoch ?? time();
        $checks = [
            [LimitDimension::RequestsPerMinute, self::PREFIX.":{$provider}:m:".gmdate('YmdHi', $at), 'this minute'],
            [LimitDimension::RequestsPerDay, self::PREFIX.":{$provider}:d:".gmdate('Ymd', $at), 'today'],
        ];
        foreach ($checks as [$dim, $key, $when]) {
            $cap = $limits->limit($dim);
            if (! $cap->isKnown() || ! $cap->value) {
                continue;
            }
            try {
                $used = (int) Redis::get($key);
            } catch (Throwable) {
                return null;
            }
            if ($used >= $cap->value * $share) {
                return sprintf('own request budget: %d of %d %s (%s)', $used, (int) $cap->value, $when, $dim->value);
            }
        }

        return null;
    }

    /**
     * What a provider sent: the last complete minute, that minute's busiest second, and today (UTC). Null where
     * nothing was ever counted for it or Redis cannot be read (the page then says nothing rather than zero).
     *
     * @return array{last_minute: int, peak_second: int, today: int}|null
     */
    public function snapshot(string $provider, ?int $atEpoch = null): ?array
    {
        $at = ($atEpoch ?? time()) - 60;
        $minute = gmdate('YmdHi', $at);
        try {
            $seconds = Redis::mget(array_map(fn ($s) => self::PREFIX.":{$provider}:s:{$minute}".sprintf('%02d', $s), range(0, 59)));
            $last = Redis::get(self::PREFIX.":{$provider}:m:{$minute}");
            $today = Redis::get(self::PREFIX.":{$provider}:d:".gmdate('Ymd', $at + 60));
        } catch (Throwable) {
            return null;
        }
        if ($last === null && $today === null) {
            return null;
        }

        return ['last_minute' => (int) $last, 'peak_second' => (int) max(array_map('intval', (array) $seconds) ?: [0]),
            'today' => (int) $today];
    }

    public function record(string $url, ?int $atEpoch = null): void
    {
        $hit = $this->classify($url);
        if ($hit === null) {
            return;
        }
        [$provider, $endpoint] = $hit;
        $at = $atEpoch ?? time();
        $minute = self::PREFIX.":{$provider}:m:".gmdate('YmdHi', $at);
        $day = self::PREFIX.":{$provider}:d:".gmdate('Ymd', $at);
        $eps = self::PREFIX.":{$provider}:ep:".gmdate('Ymd', $at);
        $second = self::PREFIX.":{$provider}:s:".gmdate('YmdHis', $at);
        try {
            $local = in_array($endpoint, self::LOCAL_ENDPOINTS[$provider] ?? [], true);
            Redis::pipeline(function ($pipe) use ($second, $minute, $day, $eps, $endpoint, $local) {
                $pipe->hincrby($eps, $endpoint, 1);
                $pipe->expire($eps, 8 * 86400);
                if ($local) {
                    return;
                }
                $pipe->incr($second);
                $pipe->expire($second, 900);
                $pipe->incr($minute);
                $pipe->expire($minute, 2 * 86400);
                $pipe->incr($day);
                $pipe->expire($day, 8 * 86400);
            });
        } catch (Throwable) {
            // counting is never allowed to break a market-data request
        }
    }
}
