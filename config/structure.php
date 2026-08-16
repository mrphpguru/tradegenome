<?php

/*
|--------------------------------------------------------------------------
| Price Structure Platform (docs/smc-engine-clasic)
|--------------------------------------------------------------------------
|
| Versioned detector parameters. Changing any value here is a new params
| version — it must be reflected in `params_version` so facts recompute and
| coexist (docs 14 Versioning). Keep these deterministic; no wall-clock.
|
*/

return [

    'schema_version' => env('STRUCTURE_SCHEMA_VERSION', '1'),

    'detectors' => [

        'swing' => [
            'version' => '1',          // detector_version — bump when the rule changes
            'params_version' => '1',   // bump when a param below changes
            'internal_strength' => 2,  // fractal lookback for an Internal pivot
            'external_strength' => 5,  // fractal lookback for an External pivot
        ],

        'structure' => [
            'version' => '1',
            'params_version' => '1',
            'break' => 'close',        // close-through (MVP) vs wick-through
        ],

        'fvg' => [
            'version' => '1',
            'params_version' => '1',
            'min_gap' => 0.0,          // minimum gap size (price units) to qualify; 0 = no filter
            'fill' => 'full',          // full-fill for mitigation (MVP); touch recorded as attribute
        ],

        'order_block' => [
            'version' => '1',
            'params_version' => '1',
            'zone' => 'candle',        // full-candle range (MVP) vs body vs fvg-overlap
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Structure price basis — WHICH price series a symbol's facts describe
    |--------------------------------------------------------------------------
    |
    | A swing, a BOS or an order block is a statement about a specific price
    | series. The index and the front-month future are different series: the
    | future carries basis and steps at every roll. Facts derived from one are
    | not interchangeable with facts derived from the other, so the series is
    | DECLARED here rather than inferred.
    |
    | This config is AUTHORITATIVE. Basis is never inferred from available bars,
    | provider mappings, instrument kind, the current contract or symbol naming.
    | In particular there is NO fallback from `index` to `front_month_future`
    | when index bars happen to be missing: a symbol declared `index` with no
    | index history reports NO BARS and stays visibly broken, because silently
    | substituting futures would change what every fact means without saying so.
    |
    | `front_month_future` is for genuinely index-less symbols — MCX commodities
    | have no cash index, so their canonical series is the dated contract holding
    | the front-month ROLE at the as-of date (resolved, never stored; see
    | MarketServices\FrontMonthResolver and the continuous_future retirement in
    | migration 2026_07_29_110000).
    |
    | A symbol absent from `symbols` resolves to the identity plane's primary
    | series (index / spot / equity). It can never resolve to a future — that
    | requires an explicit declaration here.
    |
    | Bump `version` when a symbol's basis changes: existing facts describe the
    | OLD series and must not be silently reinterpreted as describing the new one.
    */
    'price_basis' => [
        'version' => '1',

        'symbols' => [
            // Cash indices — the series traders actually reference for these.
            'NIFTY' => 'index',
            'SENSEX' => 'index',
            'BANKNIFTY' => 'index',
            'FINNIFTY' => 'index',
            'MIDCPNIFTY' => 'index',

            // MCX commodities: no cash index exists, so the dated front-month contract is
            // the canonical series.
            'NATURALGAS' => 'front_month_future',
            'CRUDEOIL' => 'front_month_future',
            'GOLD' => 'front_month_future',
            'SILVER' => 'front_month_future',
        ],
    ],

];
