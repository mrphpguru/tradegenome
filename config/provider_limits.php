<?php

use App\Domain\MarketData\Provider\Limits\LimitSource;

/*
|--------------------------------------------------------------------------
| Provider capacity — declared, sourced, and honest about what we don't know
|--------------------------------------------------------------------------
| The single authoritative location for what each SOURCE will tolerate. Adapters implement protocol
| mechanics (how to sign a request, how to page); they do not decide capacity policy — a limit
| buried in a class is invisible to anything that needs to plan spend against it.
|
| Every figure carries a `source`:
|
|   vendor_documented   published by the provider
|   internal_documented recorded in this repo from prior work, not re-checked against the vendor
|   observed            measured by this platform against the live API
|   assumed             a working figure with no evidence — treat as a guess
|   unknown             not established. NOT "unlimited": a value of null with no number at all.
|
| DO NOT add a number without a source. An undeclared dimension already reads as UNKNOWN, which is
| the safe answer; inventing a plausible figure is worse than admitting the gap, because a planner
| will spend against it.
*/

return [

    'providers' => [

        /*
        | SmartAPI (Angel One) — broker + Indian market data.
        | The rate figure is the one this platform actually operates to; the vendor's own published
        | per-endpoint numbers have NOT been re-checked, so nothing here claims vendor authority.
        */
        'smartapi' => [
            'type' => 'broker',
            'limits' => [
                'min_request_interval_ms' => [
                    'value' => 350, 'source' => LimitSource::Observed->value,
                    'note' => '350ms pacing cut 403s from 70 to 2 across comparable windows on 2026-08-06',
                ],
                'requests_per_second' => [
                    'value' => 3, 'source' => LimitSource::InternalDocumented->value,
                    'note' => 'docs/DATASET_PHASE5_CANDLE_DESIGN.md §101; not re-verified against Angel One docs',
                ],
                'requests_per_minute' => [
                    'value' => 500, 'source' => LimitSource::InternalDocumented->value,
                    'note' => 'Market Quote 10/s, 500/min, 5000/h, login 1/s — Angel One SmartAPI forum, moderator-confirmed (23 Nov 2026); '
                        .'the per-minute cap is on top of the per-second one (doc 17 Z2)',
                ],
                'burst_allowance' => [
                    'source' => LimitSource::Unknown->value,
                    'note' => '31 back-to-back requests provoked sustained 403s; the tolerated burst itself is unmeasured',
                ],
                'max_concurrent_requests' => ['source' => LimitSource::Unknown->value],
                'requests_per_day' => ['source' => LimitSource::Unknown->value],
                'max_symbols_per_request' => [
                    'value' => 1, 'source' => LimitSource::Observed->value,
                    'note' => 'getCandleData takes a single token per call',
                ],
                'max_lookback_days' => [
                    'value' => 1825, 'source' => LimitSource::InternalDocumented->value,
                    'note' => 'provider_capabilities.max_history_days for bars',
                ],
                'max_window_days' => [
                    'value' => 30, 'source' => LimitSource::Assumed->value,
                    'note' => 'the backfill chunk this platform uses; the real per-request cap is unverified',
                ],
                'max_bars_per_request' => ['source' => LimitSource::Unknown->value],
                'retry_max_attempts' => [
                    'value' => 4, 'source' => LimitSource::InternalDocumented->value,
                    'note' => 'existing adapter behaviour, retained',
                ],
                'retry_backoff_base_ms' => [
                    'value' => 500, 'source' => LimitSource::InternalDocumented->value,
                    'note' => 'linear, multiplied by attempt number',
                ],
            ],
            'retry_on_signals' => ['access rate', 'exceeding', 'rate limit', 'too many', 'http 429', 'http 403', 'ab1004'],
            'demerits' => [
                'Candle endpoint carries no open interest — OI must come from the quote stream.',
                'Historical windows are exchange-local (IST); a UTC window returns the wrong slice or nothing.',
                'Returns negative volumes on some bars, which a real market cannot produce.',
                'Historical Data requires a separate app key from the trading key.',
            ],
        ],

        /*
        | Fyers — broker + Indian market data, reached through an isolated sidecar.
        | Capacity is genuinely unmeasured: it has served real traffic only since 2026-08-06.
        */
        'fyers' => [
            'type' => 'broker',
            'limits' => [
                'min_request_interval_ms' => ['source' => LimitSource::Unknown->value],
                // fyers.in/api-docs/v3/getting-started/plans-and-limits (since 16 Oct 2026), DATA APIs, STANDARD plan
                // (Prime: 10/s, 500/min, 500,000/day). Over the per-minute limit more than 3 times in a day = blocked
                // for the rest of the day (error -429). Plan not yet confirmed by the owner: Standard assumed (doc 17 Z2).
                'requests_per_second' => ['value' => 5, 'source' => LimitSource::VendorDocumented->value,
                    'note' => 'data APIs, Standard plan (assumed until the owner confirms)'],
                'requests_per_minute' => ['value' => 50, 'source' => LimitSource::VendorDocumented->value,
                    'note' => 'data APIs, Standard plan; >3 breaches a day = blocked for the day'],
                'max_concurrent_requests' => ['source' => LimitSource::Unknown->value],
                'requests_per_day' => ['value' => 5000, 'source' => LimitSource::VendorDocumented->value,
                    'note' => 'data APIs, Standard plan'],
                'max_symbols_per_request' => [
                    'value' => 1, 'source' => LimitSource::Observed->value,
                    'note' => '/history takes one EXCHANGE:SYMBOL per call',
                ],
                'max_window_days' => ['source' => LimitSource::Unknown->value],
                'max_lookback_days' => ['source' => LimitSource::Unknown->value],
                'max_bars_per_request' => ['source' => LimitSource::Unknown->value],
                'retry_max_attempts' => ['source' => LimitSource::Unknown->value],
                'retry_backoff_base_ms' => ['source' => LimitSource::Unknown->value],
            ],
            'demerits' => [
                'Access tokens must be minted daily by TOTP login — SEBI disabled refresh tokens (2026-04-01).',
                'Login host api-t1.fyers.in is retired and returns 404 with an empty body; api-t2 is live.',
                'Identifier is EXCHANGE:SYMBOL, not a numeric token — a token-shaped mapping cannot address it.',
                'History windows are calendar dates, so a narrow request returns whole sessions to be trimmed.',
                'Unattended renewal has not yet survived an observed 08:40 IST cycle.',
            ],
        ],

        /*
        | Kotak Neo — broker, quotes and streaming only. Its constraint is capability, not capacity:
        | no amount of budget buys history from a source that has no history endpoint.
        */
        'kotak' => [
            'type' => 'broker',
            'limits' => [
                'max_stream_subscriptions' => [
                    'value' => 200, 'source' => LimitSource::InternalDocumented->value,
                    'note' => 'NEO websocket documented at <=200 scrips (docs/KN-1_KOTAK_NEO_FEED.md)',
                ],
                'requests_per_second' => ['value' => 10, 'source' => LimitSource::VendorDocumented->value,
                    'note' => 'kotakneo.com: "up to 10 requests per second across all APIs" (23 Nov 2026); quotes not listed separately'],
                'requests_per_minute' => ['source' => LimitSource::Unknown->value],
                'max_concurrent_requests' => [
                    'value' => 1, 'source' => LimitSource::InternalDocumented->value,
                    'note' => 'the sidecar owns a single Neo session; concurrent callers serialise behind it',
                ],
                'max_symbols_per_request' => ['source' => LimitSource::Unknown->value],
            ],
            'demerits' => [
                'No historical candle endpoint exists — live aggregation only.',
                'Single broker session per sidecar; the session lapses daily and needs re-establishing.',
                'Quote depth field names remain unverified against a live fill.',
            ],
        ],

        /*
        | Twelve Data — global market-data vendor. THE ARCHITECTURE TEST: it meters CREDITS rather
        | than requests, which the same dimensions express without any vendor-specific structure.
        */
        'twelvedata' => [
            'type' => 'market_data_vendor',
            'limits' => [
                'credits_per_day' => [
                    'value' => 800, 'source' => LimitSource::InternalDocumented->value,
                    'note' => 'Twelve Data free tier; plan-dependent and not re-checked',
                ],
                'credits_per_minute' => [
                    'value' => 8, 'source' => LimitSource::InternalDocumented->value,
                    'note' => 'Twelve Data free tier',
                ],
                'credits_per_request' => [
                    'value' => 1, 'source' => LimitSource::InternalDocumented->value,
                    'note' => 'a /time_series call is 1 credit',
                ],
                'max_bars_per_request' => [
                    'value' => 5000, 'source' => LimitSource::InternalDocumented->value,
                    'note' => 'one credit covers up to 5000 bars',
                ],
                'requests_per_second' => ['source' => LimitSource::Unknown->value],
                'max_symbols_per_request' => [
                    'source' => LimitSource::Unknown->value,
                    'note' => 'the API accepts batched symbols; the cap and its credit cost are unverified',
                ],
                'max_lookback_days' => [
                    'source' => LimitSource::Unknown->value,
                    'note' => 'plan-dependent',
                ],
                'requests_per_day' => ['source' => LimitSource::Unknown->value],
            ],
            'demerits' => [
                'Quotas are plan-dependent — a tier change silently changes capacity.',
                'Metered in credits, not requests: a cheap-looking call may cost several.',
                'Real-time vs delayed data and exchange entitlements vary by plan.',
                'Indian derivatives coverage is unestablished; assume unsupported until certified.',
                'Coverage is a catalogue, not an entitlement — a listed symbol may still be refused by plan.',
            ],
        ],
    ],
];
