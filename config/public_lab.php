<?php

// The public strategy lab (doc 111). Lags, tag labels, the SEBI link, the disclaimer and the forbidden words have one
// owner, config/public_lab.json (shared with Sentinel's publisher). Here only where this host finds the published files.
return array_merge(
    json_decode((string) file_get_contents(__DIR__.'/public_lab.json'), true) ?? [],
    [
        'snapshot_path' => env('PUBLIC_LAB_SNAPSHOTS', storage_path('bot-sentinel/public')),
        'contract_versions' => [1, 2, 3],  // v3 (11 Dec) only adds backtest_trades and replay tf_ms / version
    ],
);
