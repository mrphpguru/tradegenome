<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Option-chain capture (MD-2)
    |--------------------------------------------------------------------------
    | Forward intraday snapshots of the full option chain (nearest expiry, auto-roll)
    | for the watch set, written to option_chain_captures / _strikes. Global data.
    */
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
