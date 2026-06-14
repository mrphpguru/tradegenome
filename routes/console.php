<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// SA-2b scheduled opt-in: after the NSE close on weekdays, sweep every
// connected user's day fills so they're ready to import. Read-only — it never
// auto-composes. Gated by config so it stays dormant until a Trading API key
// is configured (BROKER_AUTO_SYNC=true).
Schedule::command('broker:sync-executions --all')
    ->weekdays()
    ->dailyAt('15:45')
    ->timezone('Asia/Kolkata')
    ->when(fn () => (bool) config('brokerfeed.auto_sync'));

// MD-2 forward option-chain capture: every 5 min on weekdays across the union of
// NSE + MCX hours (the command gates each underlying to its own session). Gated by
// config so it stays dormant until MARKETDATA_CAPTURE_ENABLED=true. No overlap.
Schedule::command('market:capture-chains')
    ->weekdays()
    ->everyFiveMinutes()
    ->between('09:00', '23:35')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping()
    ->when(fn () => (bool) config('marketdata.capture.enabled'));

// MD-3 Phase 2: store a commentary snapshot every 15 min for replay/validation.
// Idempotent per latest capture; follows the same enable flag + market window.
Schedule::command('market:snapshot-commentary')
    ->weekdays()
    ->everyFifteenMinutes()
    ->between('09:00', '23:35')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping()
    ->when(fn () => (bool) config('marketdata.capture.enabled'));

// MD-3 Phase 4C/4D: after all markets close (post-MCX), record pattern occurrences with
// their now-complete forward outcomes so the research archive compounds hands-off. The
// command is idempotent per (instrument, capture, pattern) and re-patches partial earlier
// days. Same enable flag — dormant until MARKETDATA_CAPTURE_ENABLED=true.
Schedule::command('market:detect-patterns')
    ->weekdays()
    ->dailyAt('23:50')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping()
    ->when(fn () => (bool) config('marketdata.capture.enabled'));

// FT-1 forward tests: after the market close, capture a daily snapshot for every active
// forward test (idempotent per day). Dormant until FORWARD_AUTO_ADVANCE=true — forward
// testing is only as live as the candle feed (docs/FT-1_FORWARD_TEST_ENGINE.md, risk 1).
Schedule::command('forward:advance --all')
    ->weekdays()
    ->dailyAt('16:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping()
    ->when(fn () => (bool) config('validation.forward_auto_advance'));
