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
];
