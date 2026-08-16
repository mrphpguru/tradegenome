<?php

namespace App\Domain\MarketData\Provider\Limits;

/**
 * The vocabulary of provider capacity — every dimension any source might constrain.
 *
 * Naming the dimensions rather than the providers is what lets Step 3 compute availability without
 * knowing whether it is talking to an Indian broker, a global vendor or a crypto venue: it asks
 * "what is this source's REQUESTS_PER_MINUTE?", not "is this SmartAPI?".
 *
 * A provider declares only the dimensions that apply to it. A dimension it does not constrain is
 * absent, and absent reads as UNKNOWN — never as unlimited.
 */
enum LimitDimension: string
{
    // ── Rate ────────────────────────────────────────────────────────────────────────────────
    case MinRequestIntervalMs = 'min_request_interval_ms';
    case RequestsPerSecond = 'requests_per_second';
    case RequestsPerMinute = 'requests_per_minute';
    case BurstAllowance = 'burst_allowance';
    case MaxConcurrentRequests = 'max_concurrent_requests';

    // ── Quota / cost ────────────────────────────────────────────────────────────────────────
    // Providers meter differently: some count requests, some charge credits per call, some charge
    // per symbol. All three are expressible here, so a credit model needs no bespoke architecture.
    case RequestsPerDay = 'requests_per_day';
    case RequestsPerMonth = 'requests_per_month';
    case CreditsPerDay = 'credits_per_day';
    case CreditsPerMinute = 'credits_per_minute';
    case CreditsPerRequest = 'credits_per_request';

    // ── Request shape ───────────────────────────────────────────────────────────────────────
    case MaxSymbolsPerRequest = 'max_symbols_per_request';
    case MaxBarsPerRequest = 'max_bars_per_request';
    case MaxWindowDays = 'max_window_days';
    case MaxLookbackDays = 'max_lookback_days';

    // ── Retry / backoff guidance ────────────────────────────────────────────────────────────
    case RetryMaxAttempts = 'retry_max_attempts';
    case RetryBackoffBaseMs = 'retry_backoff_base_ms';

    // ── Streaming ───────────────────────────────────────────────────────────────────────────
    case MaxStreamSubscriptions = 'max_stream_subscriptions';
    case MaxStreamConnections = 'max_stream_connections';
    case ReconnectCooldownMs = 'reconnect_cooldown_ms';

    /** True where the dimension meters consumption over a period, so spend accrues against it. */
    public function isQuota(): bool
    {
        return in_array($this, [
            self::RequestsPerDay, self::RequestsPerMonth,
            self::CreditsPerDay, self::CreditsPerMinute,
        ], true);
    }
}
