<?php

// The public strategy lab (doc 111). Lags, tag labels, the SEBI link, the disclaimer and the forbidden words have one
// owner, config/public_lab.json (shared with Sentinel's publisher). Here only where this host finds the published files.
return array_merge(
    json_decode((string) file_get_contents(__DIR__.'/public_lab.json'), true) ?? [],
    [
        'contact_email' => env('PUBLIC_LAB_CONTACT_EMAIL'),  // shown on /lab/about/contact; owner sets it
        'site_only' => (bool) env('PUBLIC_SITE_ONLY', false),  // the public server: lab routes only (PublicSiteOnly)
        'snapshot_path' => env('PUBLIC_LAB_SNAPSHOTS', storage_path('bot-sentinel/public')),
        'contract_versions' => [1, 2, 3, 4, 5, 6, 7, 8, 9],  // v9 (13 Dec): queue-tested strategies (status tested|testing, on_paper, test block); v3-v7 (11-12 Dec) only add fields: backtest_trades, replay tf_ms / version, replay summary (the trade card), v5 rules[].part/title, what_if, verdict watching, v6 gallery, v7 cover + weekly
    ],
);
