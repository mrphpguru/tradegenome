<?php

/*
 | Forex warehouse (TwelveData) — a store separate from the Indian market_candles but the same
 | shape. Free tier is 800 credits/day (8/min); a /time_series call is 1 credit (≤5000 bars), so
 | the scheduled 5-min cadence (~288/day) stays inside it. Backfill:
 |     php artisan forex:sync-candles --days=30
 */
return [
    // Gate the scheduled sync. Off by default so it never fires on a host without a TwelveData key.
    'sync_enabled' => (bool) env('FOREX_SYNC_ENABLED', false),

    'source'      => 'twelvedata',   // provenance stamped on every bar
    'segment'     => 'forex',        // the (non-Indian) segment label
    'interval'    => '1min',         // TwelveData interval
    'granularity' => 'm1',           // stored granularity (matches market_candles vocab)

    'backfill_days'       => (int) env('FOREX_BACKFILL_DAYS', 30),
    'incremental_minutes' => (int) env('FOREX_INCREMENTAL_MINUTES', 15),

    // TwelveData symbol => stored instrument name. Symbol-generic: add EUR/USD, XAG/USD, … here.
    'symbols' => [
        'XAU/USD' => 'XAUUSD',
    ],
];
