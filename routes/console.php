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
