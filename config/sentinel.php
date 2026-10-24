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

    'viewers' => [
        'XAUUSDT' => env('SENTINEL_XAU_URL', 'http://127.0.0.1:8766'),
        'NATGASUSDT' => env('SENTINEL_NATGAS_URL', 'http://127.0.0.1:8768'),
    ],
];
