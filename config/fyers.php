<?php

/*
 | Fyers sidecar wiring for the admin UI (the Feed Status manual-login panel).
 | Values come from the app .env; a config file so they survive config:cache
 | (raw env() returns null once config is cached).
 */
return [
    // Isolated Fyers sidecar (own process, port 8766).
    'sidecar_url' => env('FYERS_SIDECAR_HOST', 'http://127.0.0.1:8766'),
    'sidecar_secret' => env('FYERS_SIDECAR_SECRET', ''),

    // App OAuth credentials — for building the browser login URL.
    'client_id' => env('FYERS_API_ID', ''),
    'redirect_uri' => env('FYERS_REDIRECT_URL', env('FYERS_API_REDIRECT_URL', '')),

    // Opt-in to the scheduled unattended TOTP login (fyers:connect before market open).
    // Off by default so it never fires on hosts without Fyers configured.
    'auto_login' => (bool) env('FYERS_AUTO_LOGIN', false),

    /*
    |--------------------------------------------------------------------------
    | Chain capture (Phase 0 provider-load-distribution, 2026-07-27)
    |--------------------------------------------------------------------------
    | FyersChainCaptureProvider — native one-call option chain (spot + every strike in one
    | request), unlike Kotak/SmartAPI's per-leg chunked quoting. NOT YET WIRED into
    | marketdata.capture.underlyings / routes/console.php's scheduled provider assignment —
    | the symbol map below is sourced from Fyers's public naming convention
    | (docs.fyers.in / community examples: 'NSE:NIFTY50-INDEX') and a third-party SDK's
    | reverse-engineered response shape, NOT a live-verified sample (blocked 2026-07-27 night —
    | see docs/api-work/05_INDIAN_GLOBAL_IDENTITY_PLANE.md §7B). Verify with one manual
    | `php artisan market:capture-chains --session=<x> --provider=fyers --force` call before
    | flipping any scheduled command to use it.
    */
    'chain_capture' => [
        'strike_count' => (int) env('FYERS_CHAIN_STRIKE_COUNT', 50),

        // Canonical underlying name => Fyers symbol root for the /optionchain call.
        // UNVERIFIED — confirm exact suffixes live before activating.
        'underlyings' => [
            'NIFTY' => 'NSE:NIFTY50-INDEX',
            'BANKNIFTY' => 'NSE:NIFTYBANK-INDEX',
            'FINNIFTY' => 'NSE:FINNIFTY-INDEX',
            'MIDCPNIFTY' => 'NSE:MIDCPNIFTY-INDEX',
            'SENSEX' => 'BSE:SENSEX-INDEX',
        ],
    ],
];
