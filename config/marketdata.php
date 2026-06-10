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
        'underlyings' => [
            ['name' => 'NATURALGAS', 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
            ['name' => 'CRUDEOIL',   'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
            ['name' => 'NIFTY',      'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'],
            ['name' => 'BANKNIFTY',  'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'],
            ['name' => 'SENSEX',     'opt' => 'bse_fo', 'fut' => ['bse_fo', 'IF'],     'session' => 'nse'],
        ],
    ],

];
