<?php

namespace App\Domain\MarketData\Services;

/**
 * The option strikes an open position holds, by underlying and expiry (owner, 8 Dec 2026: "an open position's strikes
 * must always be stored"). Read from Sentinel's paper records (storage/bot-sentinel/alerts/<market>/state.json: every
 * strategy state with an open `pos` whose legs carry expiry + strike), the one place they are kept today. Real broker
 * positions join here when option orders go live (doc 104 §6). Read-only; an unreadable file is no position.
 */
final class HeldContracts
{
    /** @var array<string, array<string, list<float>>>|null */
    private static ?array $memo = null;

    private static ?int $memoAt = null;

    /** @return array<string, list<float>>  expiry (Y-m-d) => strikes */
    public static function forUnderlying(string $name): array
    {
        return (self::all()[strtoupper($name)] ?? []);
    }

    /** @return array<string, array<string, list<float>>> */
    public static function all(): array
    {
        if (self::$memo !== null && self::$memoAt !== null && time() - self::$memoAt < 30) {
            return self::$memo;
        }
        $out = [];
        $today = now('Asia/Kolkata')->toDateString();
        foreach (glob(storage_path('bot-sentinel/alerts/*/state.json')) ?: [] as $file) {
            $state = json_decode((string) @file_get_contents($file), true);
            if (! is_array($state)) {
                continue;
            }
            $name = strtoupper(basename(dirname($file)));
            foreach ($state as $part) {
                $legs = is_array($part) ? (($part['pos'] ?? [])['legs'] ?? null) : null;
                foreach (is_array($legs) ? $legs : [] as $leg) {
                    if (! empty($leg['expiry']) && isset($leg['strike']) && empty($leg['close_ms'])) {
                        $out[$name][substr((string) $leg['expiry'], 0, 10)][] = (float) $leg['strike'];
                    }
                }
            }
        }
        // the strategy builder's paper trades (alerts/irpaper.py → auto/legs_feed.py), open for days or months (owner 28 Dec 2026)
        $chain = array_column(json_decode((string) file_get_contents(config_path('option_underlyings.json')), true)['underlyings'], 'chain', 'id');
        foreach (glob(storage_path('bot-sentinel/legs/feed/v*__*.json')) ?: [] as $file) {
            $feed = json_decode((string) @file_get_contents($file), true);
            $name = $chain[$feed['underlying'] ?? ''] ?? null;
            foreach ($name === null ? [] : ($feed['trades'] ?? []) as $trade) {
                foreach (($trade['status'] ?? null) === 'open' ? $trade['legs'] : [] as $leg) {
                    if (isset($leg['strike']) && ($leg['expiry'] ?? '') >= $today) {
                        $out[strtoupper($name)][$leg['expiry']][] = (float) $leg['strike'];
                    }
                }
            }
        }
        self::$memo = $out;
        self::$memoAt = time();

        return $out;
    }

    /** Tests: forget the memo. */
    public static function flush(): void
    {
        self::$memo = null;
        self::$memoAt = null;
    }
}
