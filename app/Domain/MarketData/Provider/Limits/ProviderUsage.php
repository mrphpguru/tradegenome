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
 *       md:usage:<provider>:ep:<Ymd UTC>   hash endpoint → count (8 days)
 */
final class ProviderUsage
{
    public const PREFIX = 'md:usage';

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
        try {
            Redis::pipeline(function ($pipe) use ($minute, $day, $eps, $endpoint) {
                $pipe->incr($minute);
                $pipe->expire($minute, 2 * 86400);
                $pipe->incr($day);
                $pipe->expire($day, 8 * 86400);
                $pipe->hincrby($eps, $endpoint, 1);
                $pipe->expire($eps, 8 * 86400);
            });
        } catch (Throwable) {
            // counting is never allowed to break a market-data request
        }
    }
}
