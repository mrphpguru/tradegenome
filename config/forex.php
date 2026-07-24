<?php

/*
 | Forex warehouse (TwelveData) — a store separate from the Indian market_candles but the same
 | shape. Free tier is 800 credits/day (8/min); a /time_series call is 1 credit (≤5000 bars), so
 | the scheduled 5-min cadence (~288/day) stays inside it. Backfill:
 |     php artisan forex:sync-candles --days=30
 */
return [
    // Gate the scheduled sync. Off by default so it never fires on a host without a provider key.
    'sync_enabled' => (bool) env('FOREX_SYNC_ENABLED', false),

    // Default provider key (must be registered in ForexProviderRegistry). Multiple sources are
    // supported exactly as the Indian side supports multiple brokers — add Yahoo etc. and switch
    // here (or per-run via `forex:sync-candles --provider=yahoo`). The bar's `source` is stamped
    // with the provider's own key, so each source's rows stay self-identifying.
    'provider'    => env('FOREX_PROVIDER', 'twelvedata'),

    'segment'     => 'forex',        // the (non-Indian) segment label
    'interval'    => '1min',         // provider interval (TwelveData: '1min'; a Yahoo adapter maps its own)
    'granularity' => 'm1',           // stored granularity (matches market_candles vocab)

    'backfill_days'       => (int) env('FOREX_BACKFILL_DAYS', 30),
    'incremental_minutes' => (int) env('FOREX_INCREMENTAL_MINUTES', 15),

    // TwelveData symbol => stored instrument name. Symbol-generic: add EUR/USD, XAG/USD, … here.
    'symbols' => [
        'XAU/USD' => 'XAUUSD',
    ],
];
