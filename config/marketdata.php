<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Option-chain capture (MD-2)
    |--------------------------------------------------------------------------
    | Forward intraday snapshots of the full option chain (nearest expiry, auto-roll)
    | for the watch set, written to option_chain_captures / _strikes. Global data.
    */
    /*
    |--------------------------------------------------------------------------
    | Candle acquisition (Sprint A/B) — the historical-candle sync backbone
    |--------------------------------------------------------------------------
    | Gates the scheduled market:sync-candles / gap-scan / gap-repair jobs. Dormant
    | until enabled, like capture. The work is driven by the watch_set table.
    */
    'sync' => [
        'enabled'    => env('MARKETDATA_SYNC_ENABLED', false),
        'max_chunks' => env('MARKETDATA_SYNC_MAX_CHUNKS', 6),  // bounded per-run work (flat memory)
        'repair_max' => env('MARKETDATA_REPAIR_MAX', 25),       // gaps attempted per repair run
        'csv_path'   => env('MARKETDATA_CSV_PATH', storage_path('app/market-data/csv')), // {INSTRUMENT}_{tf}.csv
    ],

    'capture' => [
        'enabled'    => env('MARKETDATA_CAPTURE_ENABLED', false),
        'chunk_size' => env('MARKETDATA_CAPTURE_CHUNK', 50), // legs per sidecar /quotes call

        // Tracked underlyings. fut = [segment, instrument_type] for the ATM reference;
        // opt = option segment; session = market-hours window key (see Services\MarketSession).
        // MSC-0 Workstream 1 watch-list. The approved MSC-0 set is NIFTY, BANKNIFTY,
        // FINNIFTY, MIDCPNIFTY, SENSEX, NATURALGAS; CRUDEOIL is retained additively because
        // it is one of only two instruments with a dense validation session (2026-06-12) and
        // capturing it is cheap — drop it if strict adherence to the six is preferred.
        'underlyings' => [
            ['name' => 'NATURALGAS', 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
            ['name' => 'CRUDEOIL',   'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
            ['name' => 'NIFTY',      'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'],
            ['name' => 'BANKNIFTY',  'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'],
            ['name' => 'FINNIFTY',   'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'],
            ['name' => 'MIDCPNIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'],
            ['name' => 'SENSEX',     'opt' => 'bse_fo', 'fut' => ['bse_fo', 'IF'],     'session' => 'nse'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Primitive Layer v2 (MSC — MK-1_PRIMITIVE_LAYER_V2.md)
    |--------------------------------------------------------------------------
    | Versioned, per-instrument config for the option-chain primitives the Archetype
    | Engine consumes. Two independent stamps: `primitives_version` bumps on any §1–6
    | FORMULA change; `band_config.version` bumps when the per-instrument band / θ
    | constants below are re-tuned (far more often). Both are stamped onto every
    | PrimitiveSet so stored structure is never silently reinterpreted.
    |
    | The band params are the §7 STARTING proposals — uncalibrated guesses, NOT frozen.
    | They will be replaced by the 5-day band-concentration sweep before any archetype
    | is surfaced (the architecture-review calibrate-before-surface gate). θ_defend /
    | θ_cover are per-segment because commodities reach +70–125% intraday OI change vs
    | indices <±15% (validation §6). See docs/MK-1_PRIMITIVE_LAYER_V2.md §7–8.
    */
    'primitives' => [
        'primitives_version' => 'pl-v2.0',

        'band_config' => [
            'version' => 'bc-2026-06-25.0',

            // m = moneyness target (primary); m_max = moneyness cap (anti-dilution);
            // min_side = strike-count floor per side (anti ATM-collapse / sparse grid);
            // theta_defend/theta_cover = §6 relative-ΔOI thresholds; min_open_oi = §6
            // baseline-OI floor that suppresses ratio blow-up on an illiquid open.
            'default' => [
                'm' => 0.03, 'm_max' => 0.06, 'min_side' => 4,
                'theta_defend' => 0.15, 'theta_cover' => 0.15, 'min_open_oi' => 1,
            ],

            // Per-symbol overrides (merged over default). Indices inherit the default
            // index profile; only commodities and any future per-symbol tuning live here.
            'symbols' => [
                'NATURALGAS' => ['m' => 0.05, 'm_max' => 0.10, 'min_side' => 6, 'theta_defend' => 0.40, 'theta_cover' => 0.40],
                'CRUDEOIL'   => ['m' => 0.05, 'm_max' => 0.08, 'min_side' => 4, 'theta_defend' => 0.40, 'theta_cover' => 0.40],
            ],
        ],

        // Archetype classifier thresholds (WS3). The ArchetypeRegistry cascade references these
        // by key; the config-lint test asserts every referenced key exists here. All values are
        // EXPERIMENTAL / uncalibrated (architecture-review §3) — the zone bounds, concentration
        // floor, mid-band and θ_pin are replaced by the calibration sweep before any archetype
        // is surfaced. `thresholds_version` is stamped alongside the registry version.
        'thresholds' => [
            'version' => 'th-2026-06-25.0',
            'zone_res' => 0.75,            // spotPos ≥ → price at resistance
            'zone_sup' => 0.25,            // spotPos ≤ → price at support
            'concentration_floor' => 0.40, // §3 clarity gate for intact roof/shelf
            'mid_low' => 0.40,             // compression: spot sits mid-channel …
            'mid_high' => 0.60,            // … between these bounds
            'pin_dte_max' => 1,            // pinned only within 1 DTE of expiry
            'theta_pin' => 0.005,          // |spot − maxPain| / spot < this → max-pain magnet
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Historical-candle source (MFE/MAE seam — MFE-2)
    |--------------------------------------------------------------------------
    | Which MarketDataProvider backs ComputeExecutionExcursionAction. 'fake' returns
    | no candles (MFE/MAE degrades to null) — the safe default until the SmartAPI
    | Historical Data key is confirmed (run `php artisan smartapi:probe-candles`).
    | 'smartapi' uses live getCandleData (it logs in with the Historical Data app key
    | from config('brokerfeed.smartapi.historical_api_key') — a global market-data
    | session, not per-user).
    */
    'candle' => [
        'provider' => env('MARKETDATA_CANDLE_PROVIDER', 'fake'), // fake | smartapi
    ],

    /*
    |--------------------------------------------------------------------------
    | Bhavcopy EOD backfill (MD-2 ③)
    |--------------------------------------------------------------------------
    | Historical (EOD) option-chain OI from free exchange bhavcopy archives, written
    | as source='bhavcopy' captures. NSE/BSE use the SEBI UDiFF format; MCX has its
    | own schema and an AJAX download endpoint (set MCX_BHAVCOPY_URL once verified).
    | URLs/headers must be verified on a real trading date.
    */
    'backfill' => [
        'underlyings' => [
            'NIFTY' => 'nse', 'BANKNIFTY' => 'nse', 'FINNIFTY' => 'nse', 'SENSEX' => 'bse',
            'NATURALGAS' => 'mcx', 'CRUDEOIL' => 'mcx',
        ],
        'sources' => [
            'nse' => [
                'type' => 'udiff', 'segment' => 'nse_fo', 'eod' => '15:30', 'zipped' => true,
                'url' => 'https://nsearchives.nseindia.com/content/fo/BhavCopy_NSE_FO_0_0_0_{Ymd}_F_0000.csv.zip',
            ],
            'bse' => [
                'type' => 'udiff', 'segment' => 'bse_fo', 'eod' => '15:30', 'zipped' => false,
                'url' => 'https://www.bseindia.com/download/BhavCopy/Derivative/BhavCopy_BSE_FO_0_0_0_{Ymd}_F_0000.CSV',
            ],
            // MCX's site is behind Akamai bot protection (403 to server requests), so
            // automated download isn't viable; forward MCX OI is captured via Kotak.
            // Set MCX_BHAVCOPY_URL only if a reachable mirror is found.
            'mcx' => [
                'type' => 'mcx', 'segment' => 'mcx_fo', 'eod' => '23:30', 'zipped' => false,
                'url' => env('MCX_BHAVCOPY_URL', ''),
            ],
        ],
    ],

];
