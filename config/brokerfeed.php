<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default broker feed provider
    |--------------------------------------------------------------------------
    | The active source for executions and market data. SmartAPI is the
    | verified primary; Kotak Neo may register later as a second source.
    */

    'default' => env('BROKER_FEED_DEFAULT', 'smartapi'),

    /*
    |--------------------------------------------------------------------------
    | Feed provider priority (warm-up + future quote failover)
    |--------------------------------------------------------------------------
    | Ordered list the warm-up (`feed:ensure`) brings up before market open and the
    | order option-chain capture fails over through (OptionChainCaptureService): the
    | first provider that returns a non-failed board wins that slot, so a missed slot
    | on one feed is filled by the next IN THE SAME CYCLE. Default = Kotak master →
    | SmartAPI failover (both give live quotes); override per host with
    | BROKER_FEED_PROVIDERS=… A provider that can't fill just fails its attempt and we
    | fail over — never a hard error.
    */
    'providers' => array_values(array_unique(array_filter(array_map(
        'trim',
        explode(',', (string) env('BROKER_FEED_PROVIDERS', 'kotakneo,smartapi')),
    )))),

    /*
    |--------------------------------------------------------------------------
    | Kotak Neo (via Python sidecar)
    |--------------------------------------------------------------------------
    | When BROKER_FEED_DEFAULT=kotakneo, the execution + session contracts bind
    | to the KotakNeo provider, which talks to the FastAPI sidecar (sidecar/).
    | The shared secret must match KOTAK_SIDECAR_SECRET in sidecar/.env.
    | See docs/KN-1_KOTAK_NEO_FEED.md.
    */

    'kotakneo' => [
        'sidecar_url'    => env('KOTAK_SIDECAR_URL', 'http://127.0.0.1:8765'),
        'sidecar_secret' => env('KOTAK_SIDECAR_SECRET'),
        'timeout'        => (int) env('KOTAK_SIDECAR_TIMEOUT', 20),
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduled execution sync
    |--------------------------------------------------------------------------
    | When true, `broker:sync-executions --all` is scheduled after market
    | close for every connected user (read-only: it stages availability, it
    | does NOT auto-compose trades — composition stays a trader decision).
    | Off by default; flip it on once a Trading API key is configured.
    */

    'auto_sync' => env('BROKER_AUTO_SYNC', false),

    /*
    |--------------------------------------------------------------------------
    | Angel One SmartAPI
    |--------------------------------------------------------------------------
    | TOTP secret + MPIN are effectively a permanent key to the account.
    | Fine in a gitignored .env for dev; move to an encrypted secret store
    | for any shared/production host (see docs/SA-1_SMARTAPI_CONNECTION.md §9).
    */

    'smartapi' => [
        // Angel One's current API host. The legacy apiconnect.angelbroking.com authenticates
        // login but the market/historical endpoints reject it — use apiconnect.angelone.in.
        'base'        => env('SMARTAPI_BASE', 'https://apiconnect.angelone.in'),
        // doc 17: one limiter shared by every process that calls SmartAPI (Redis), per endpoint group, a little under the
        // published limits (quotes 10/s, login 1/s; candles: 3/s is what stopped the refusals). Off = no shared limiter.
        'shared_limiter' => (bool) env('SMARTAPI_SHARED_LIMITER', true),
        'per_second' => ['candles' => 3, 'quotes' => 9, 'login' => 1, 'other' => 3],
        'api_key'     => env('SMARTAPI_CLIENT_ID'),   // X-PrivateKey for the trading/connect app
        // Angel binds market-feed + historical entitlement to the app key used AT LOGIN; the
        // trading key is rejected ("Invalid API Key"). One "data" app key serves both — set it
        // here; market_api_key falls back to it, and both fall back to api_key when unset.
        'historical_api_key' => env('SMARTAPI_HISTORICAL_API_KEY'),
        'market_api_key'     => env('SMARTAPI_MARKET_API_KEY'),
        'client_code' => env('SMARTAPI_CLIENT_CODE'),
        'mpin'        => env('SMARTAPI_MPIN'),
        'totp_secret' => env('SMARTAPI_TOTP_SECRET'),
        // Public scrip master (no key) — source for the MD-1 instrument master.
        'scrip_master_url' => env(
            'SMARTAPI_SCRIP_MASTER_URL',
            'https://margincalculator.angelbroking.com/OpenAPI_File/files/OpenAPIScripMaster.json',
        ),
    ],

    /*
    | Best-effort audit headers SmartAPI expects. Placeholders are accepted;
    | hardened with real public IP later (SA-1 §6 decision: placeholders now).
    */
    'client_context' => [
        'local_ip'   => env('SMARTAPI_LOCAL_IP', '192.168.1.10'),
        'public_ip'  => env('SMARTAPI_PUBLIC_IP', '106.193.147.98'),
        'mac'        => env('SMARTAPI_MAC', 'AA:BB:CC:DD:EE:FF'),
    ],

];
