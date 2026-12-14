<?php

// TradeGenome Sentinel viewers (bots/tradegenome_sentinel, local) for "Analyze in Sentinel" on a journal trade
// (docs/AiBot/TradeGenomeSentinel/33_JOURNAL_TRADE_REVIEW.md). Keyed by the journal symbol with every non-alphanumeric
// character removed and a leading "B" pair prefix dropped (XAU-USDT, B-XAU_USDT and XAUUSDT are the same market).
return [
    // The Sentinel trade ticket (viewer -> Laravel, machine to machine): shared secret and the one journal account it
    // may write to. Unset = the ticket is off (every request refused).
    'journal' => [
        'key' => env('SENTINEL_JOURNAL_KEY', ''),
        'user_id' => env('SENTINEL_JOURNAL_USER_ID'),
    ],

    // Sentinel's alert outbox (storage/bot-sentinel/alerts/<market>/fired.jsonl): its strategy setup steps are copied
    // into strategy_setup_steps every minute (doc 96 W2b). Off = the copy stops; the alerts are not affected.
    'alerts_root' => env('SENTINEL_ALERTS_ROOT', storage_path('bot-sentinel/alerts')),
    'setup_ingest' => (bool) env('SENTINEL_SETUP_INGEST', true),
    // The Feed Guard's published state (bots/tradegenome_sentinel/feedguard, docs/api-work/17): chain_health.json,
    // usage_health.json. Read-only for the Operations Center tile.
    'logs_root' => env('SENTINEL_LOGS_ROOT', storage_path('bot-sentinel/logs')),
    // The auto job's state (doc 99 §13), read-only for the panel: status.json (what the job sees) and the STOP file.
    'auto_root' => env('SENTINEL_AUTO_ROOT', storage_path('bot-sentinel/auto')),

    // Sentinel's logs folder, read-only: the Feed Guard's key checks for the Connections page (docs/api-work/19).
    'logs_root' => env('SENTINEL_LOGS_ROOT', storage_path('bot-sentinel/logs')),

    // Sentinel's strategy registry (doc 49), read-only: the strategies and markets the auto trade panel lists (doc 98).
    'registry_path' => env('SENTINEL_REGISTRY_PATH', base_path('bots/tradegenome_sentinel/strategies/registry.json')),

    // Chart viewers not running (BTC / ETH paused for T40 memory, 4 Dec 2026): left out of the restart card (mockup 116).
    'paused_viewers' => array_filter(explode(',', (string) env('SENTINEL_PAUSED_VIEWERS', 'btc,eth'))),

    'viewers' => [
        'XAUUSDT' => env('SENTINEL_XAU_URL', 'http://127.0.0.1:8766'),
        'NATGASUSDT' => env('SENTINEL_NATGAS_URL', 'http://127.0.0.1:8768'),
    ],
];
