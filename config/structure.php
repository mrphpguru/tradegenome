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

];
