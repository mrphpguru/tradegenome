<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Strategy Library — Reference Backtests & Verification
    |--------------------------------------------------------------------------
    |
    | docs/strategy-lab/strategy-factory/04 §3 + 08 Verification. A Deployable
    | catalog entry becomes "Verified" once its computed reference backtest
    | clears the minimum-trade gate. Below the gate, the card/detail shows the
    | insufficient-sample copy rather than a headline number.
    |
    */

    'verification_min_trades' => (int) env('LIBRARY_VERIFICATION_MIN_TRADES', 30),

    'reference_backtest' => [
        // Provenance stamp; bump when the engine changes so runs are recomputed.
        'engine_version' => env('LIBRARY_ENGINE_VERSION', 'mode-a-v1'),
        'capital' => 100000.0,
        // Bound the backtest to a recent window (the full multi-year m1 history is far too large
        // to load at once). This is also the window shown as provenance on the card.
        'window_days' => (int) env('LIBRARY_REFERENCE_WINDOW_DAYS', 180),
    ],

];
