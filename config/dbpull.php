<?php

/*
|--------------------------------------------------------------------------
| db:pull — one-click incremental pull of the online DB into local
|--------------------------------------------------------------------------
|
| Used only by App\Console\Commands\DbPullCommand. The dump runs ON the
| server over SSH (mysqldump against the server's localhost), so the
| production MySQL port never needs to be public. All connection values
| live in the gitignored .env — never commit real credentials.
|
| Strategy (see the command for detail):
|   - append_only tables: pulled INCREMENTALLY by id watermark (local MAX(id)),
|     because they are written once and never updated (the "captures are
|     immutable" invariant). This is the bulk of the data and the slow part.
|   - everything else: full DROP+CREATE+reload each pull — small + mutable,
|     so a full copy is both fast and always correct (catches edits/deletes).
|   - ignore: never pulled from prod (local/runtime-only tables).
|
*/

return [

    'ssh' => [
        'host' => env('DB_PULL_SSH_HOST'),
        'user' => env('DB_PULL_SSH_USER'),
        'port' => (int) env('DB_PULL_SSH_PORT', 22),
        // Optional private key (OpenSSH). Leave empty when using password auth.
        'key' => env('DB_PULL_SSH_KEY'),
        // Optional SSH password (Windows: uses PuTTY plink -pw). Prefer key when both set.
        'password' => env('DB_PULL_SSH_PASS'),
    ],

    // The remote database, as seen FROM THE SERVER (so host is normally 127.0.0.1).
    'remote' => [
        'database' => env('DB_PULL_REMOTE_DB', 'tradegenome'),
        'host' => env('DB_PULL_REMOTE_DB_HOST', '127.0.0.1'),
        'port' => (int) env('DB_PULL_REMOTE_DB_PORT', 3306),
        'user' => env('DB_PULL_REMOTE_DB_USER'),
        'password' => env('DB_PULL_REMOTE_DB_PASS'),
    ],

    // Binaries. On Laragon, point these at
    // C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin\mysql.exe / mysqldump.exe
    // if they are not on PATH.
    'binaries' => [
        'ssh' => env('DB_PULL_SSH_BIN', 'ssh'),
        'mysql' => env('DB_PULL_MYSQL_BIN', 'mysql'),
        'mysqldump' => env('DB_PULL_MYSQLDUMP_BIN', 'mysqldump'),
    ],

    // Write-once warehouse tables — pulled incrementally by id watermark.
    // A table here MUST have an auto-increment `id` and never be UPDATEd after
    // insert. If a backfill ever edits one of these, move it out of this list.
    'append_only' => [
        'option_chain_captures',
        'option_chain_strikes',
        'option_chain_daily_baselines',
        'option_chain_commentary_snapshots',
        'option_chain_pattern_occurrences',
        'market_candles',
        'capture_completeness_daily',
        'workflow_events',
        'structure_facts',
        'structure_fact_edges',
        'option_structure_facts',
        'option_structure_fact_edges',
        'evidence_reads',
        'learning_ledger_records',
    ],

    // Never pulled from prod — local queue/cache/session/runtime tables.
    'ignore' => [
        'migrations',
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'password_reset_tokens',
        // The trade journal is local to each machine (owner decision 2026-10-26): the Sentinel account sync and trade
        // ticket write CoinDCX trades here, and a reload from prod would replace them daily (and drop columns prod
        // lacks). Everything that points at a trade is kept with it, so no local row refers to a prod-only trade.
        // Strategies too (2026-10-27): every trade points at a strategy version, and the Sentinel account sync needs its
        // locally created "CoinDCX Gold / Natural Gas" strategies, which prod does not have.
        'strategies',
        'strategy_versions',
        'execution_groups',
        'strategy_executions',
        'trade_legs',
        'execution_reviews',
        'execution_review_versions',
        'execution_checklists',
        'execution_evidence',
        'trade_screenshots',
        'journal_entries',
        'behavioral_signals',
        'ai_insights',
        'legacy_trade_migrations',
    ],

    // Never pulled, dropped or reloaded — any local table whose name starts with one of these prefixes.
    // `sentinel_`: TradeGenome Sentinel's local-only research tables (shared by its Python process and Laravel;
    // they do not exist in production, and their data must survive every pull). Matching is case-insensitive.
    'ignore_prefixes' => [
        'sentinel_',
    ],

    // Where local safety backups are written before each pull.
    'backup_path' => storage_path('db-backups'),

    // Local scheduler (routes/console.php). Only meaningful on APP_ENV=local.
    // Set DB_PULL_SCHEDULE_ENABLED=false to pause without clearing SSH config.
    'schedule_enabled' => (bool) env('DB_PULL_SCHEDULE_ENABLED', true),
];
