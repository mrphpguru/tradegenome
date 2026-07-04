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

    /*
    |--------------------------------------------------------------------------
    | Strategy Library V2 — Learning Assets
    |--------------------------------------------------------------------------
    |
    | Admin-authored educational media (docs/strategy-lab/strategy-factory —
    | "Learn this strategy"). Files store on this disk; because the disk is
    | stored per-row, switching to S3 is a config change with no code impact.
    | The `public` disk needs `php artisan storage:link` in each environment.
    |
    */

    'learning_disk' => env('LIBRARY_LEARNING_DISK', 'public'),

    'learning_max_upload_kb' => (int) env('LIBRARY_LEARNING_MAX_UPLOAD_KB', 51200), // 50 MB

];
