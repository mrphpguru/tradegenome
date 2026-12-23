<?php

// Every withoutOverlapping() lock has an expiry fitted to its job (5 min for minute jobs, 50 for hourly, 120 for daily).
// The bare default is 24 h: a run killed by a scheduler restart left its lock held and silently stopped its job for a
// day (23 Nov: the CoinDCX bar copy and the setup-step copy stopped at a restart, 08:47 UTC).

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

// Kotak session refresh: the sidecar session lapses daily, so re-establish it
// before market open (hands-off when KOTAK_TOTP_SECRET is set). This is what keeps
// the capture from going "Stale" every morning; the Capture Health page has a
// Reconnect button for hosts where the scheduler isn't running (e.g. local).
Schedule::command('kotak:connect')
    ->weekdays()
    ->dailyAt('08:45')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(120)
    ->when(fn () => (bool) config('marketdata.capture.enabled'));

// Fyers unattended login: Fyers discontinued refresh tokens (SEBI, 2026-04-01), so the access
// token must be minted daily through a full login. The sidecar does this hands-off from the TOTP
// seed (FYERS_TOTP_SECRET + FYERS_PIN) — mirrors kotak:connect. Opt-in via FYERS_AUTO_LOGIN so it
// never fires on hosts without Fyers configured.
Schedule::command('fyers:connect')
    ->weekdays()
    ->dailyAt('08:40')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(120)
    ->when(fn () => (bool) config('fyers.auto_login'));

// MSC-0 WS1 — warm every configured broker session (brokerfeed.providers) before the open.
// Retrying + idempotent, so a cold boot where the sidecar isn't ready yet recovers on its own
// instead of needing a manual second start. Also intended to be run by the boot supervisor.
Schedule::command('feed:ensure')
    ->weekdays()
    ->dailyAt('08:50')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(120)
    ->when(fn () => (bool) config('marketdata.capture.enabled'));

// Refresh the Kotak scrip master before the open so capture resolves the CURRENT nearest expiry.
// Runs after feed:ensure (08:50) warms the session and before the 09:00 MCX open. Without this the
// instrument_master drifts stale — it once went a month old (last import 2026-06-17), so NEW weekly
// contracts were missing and NIFTY captured the 28 Jul MONTHLY instead of the weekly. Idempotent
// upsert (KotakScripMasterImporter), so a re-run is safe. timezone() BEFORE dailyAt(), same as above.
Schedule::command('instruments:sync-kotak --segments=nse_fo,bse_fo,mcx_fo')
    ->weekdays()
    ->dailyAt('08:52')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(120)
    ->when(fn () => (bool) config('marketdata.capture.enabled'));

// SmartAPI and Fyers masters, on the same daily discipline Kotak already had.
//
// Only Kotak was scheduled, so the other two refreshed only when someone clicked Sync — and by
// 2026-08-10 both were TWELVE DAYS stale while Kotak was current. It had not bitten yet because
// SmartAPI carries MCX and the secondary indices, which roll monthly rather than weekly; it would
// have bitten on a new weekly series or a mid-month listing, in exactly the way a stale Kotak
// master once made NIFTY capture the monthly expiry instead of the weekly.
//
// Deliberately BEFORE Kotak's 08:52 rather than alongside it: Kotak's slot is the one the 09:00
// open depends on, and it must not queue behind two other providers' downloads. Staggered five
// minutes apart so two large imports never overlap. --auto marks these as scheduled runs, which is
// what the instruments page reports as "last automatic sync".
Schedule::command('instruments:sync --provider=smartapi --auto')
    ->weekdays()
    ->dailyAt('08:30')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(120)
    ->when(fn () => (bool) config('marketdata.capture.enabled'));

Schedule::command('instruments:sync --provider=fyers --auto')
    ->weekdays()
    ->dailyAt('08:35')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(120)
    ->when(fn () => (bool) config('marketdata.capture.enabled'));

// Futures/index canonical identity, so a newly-listed contract is addressable without anyone
// remembering to run a command.
//
// Options already register themselves at first observation during capture; futures did not, and a
// new contract had no instrument_id — so it could be neither collected nor researched — until a
// human ran the seeder.
//
// --no-policies is what makes this safe to schedule. The registrar also creates collection
// policies, and identity must never imply collection: an unattended run must not switch on
// collection for an asset someone merely added to config. Contract ROLLS are unaffected either
// way, because policies are product-scoped and existing ones are never overwritten — a new expiry
// inherits the policy its product already has.
//
// Runs after the masters refresh (it reads them) and just after the open, so a contract listed
// today is addressable within the first few minutes. Futures bars are backfillable, so those few
// minutes cost nothing that cannot be recovered.
// 27 Nov 2026: also 08:57, BEFORE the MCX open — futures quotes (OI) are not backfillable, so a contract that lists
// today must be in the watch set from the first minute. 09:05 stays as the second pass (a late Kotak / Fyers master).
// The markets come from the control panel (FuturesIdentityRegistrar::specs), so a market added there rolls by itself.
foreach (['08:57', '09:05'] as $seedAt) {
    Schedule::command('market:seed-futures-identity --no-policies')
        ->weekdays()
        ->dailyAt($seedAt)
        ->timezone('Asia/Kolkata')
        ->withoutOverlapping(120)
        ->when(fn () => (bool) config('marketdata.capture.enabled'));
}

// MD-2 forward option-chain capture: every minute on weekdays. Split into two
// concurrent runs — one per market — because a single combined cycle overran the
// 1-min cadence once the MCX watch set grew (Gold/Silver added 2026-07-08): the run
// exceeded 60s during NSE hours, withoutOverlapping then dropped every other minute,
// and NSE intraday resolution silently halved (~348 → ~190 frames/day). Intraday OI is
// non-backfillable, so that data was lost for good. Running NSE and MCX as separate

// commands keeps each serial cycle well under 60s (measured: NSE ~39s, MCX ~22s). The two
// runs have DISTINCT command strings, so their withoutOverlapping mutex keys differ and they
// never block each other. Each underlying still self-gates to its own market hours
// (MarketSession::isOpen), so the shared 09:00–23:35 window is just the outer envelope.
// Gated by config so it stays dormant until MARKETDATA_CAPTURE_ENABLED=true.

// withoutOverlapping(2): the lock auto-expires after 2 min so a run killed mid-capture
// (e.g. the dev stack's --kill-others teardown) can't orphan the lock and silently block
// every later cycle. Cadence is 1 min (config marketdata.capture.cadence_minutes); the
// completeness scorer reads the same constant, so the two never drift.
// ORDER MATTERS: ->timezone() MUST precede ->between(). Laravel's between() snapshots
// Carbon::now($this->timezone) into a closure at definition time, so if timezone() runs
// after it the window is frozen in UTC — here that silently shifted the live capture window
// to 14:30–05:05 IST and killed every morning capture. Same rule for the between() blocks below.
// Stage 1 (2026-07-22): providers pinned per run. Kotak keeps full-depth NSE indices;
// SmartAPI carries MCX (full depth, verified) and the secondary indices (near-ATM). This
// sheds ~1,600 legs/min off Kotak to make headroom for NIFTY x4 (Stage 2). Backups:
// config/marketdata.php.stage1-pre, routes/console.php.stage1-pre.
// Stage 2 (2026-07-22 10:16): NIFTY x4 multi-expiry on its own kotak run (expiry_count=4,
// monthly_pinned). Own session key so its ~4x leg load is a separate mutex and cannot extend
// the nse index cycle past cadence. SENSEX stays at 1 (Thu is its expiry; x4 is Friday).
// Session -> provider now lives in config so the onboard page's responsibility resolver reads the
// SAME assignment the scheduler acts on. Values unchanged; only their home moved.
$captureRuns = (array) config('marketdata.capture.session_providers', []);
$captureStarts = [];  // per broker account: the n-th run on it starts n × 5 s after the minute (rate limits, 23 Nov)
foreach ($captureRuns as $captureSession => $captureProvider) {
  // a session may be split over parallel runs (marketdata.capture.session_parts): own command strings → own locks
  $captureParts = max(1, (int) (config('marketdata.capture.session_parts')[$captureSession] ?? 1));
  for ($capturePart = 1; $capturePart <= $captureParts; $capturePart++) {
    $captureDelay = 5 * ($captureStarts[$captureProvider] = ($captureStarts[$captureProvider] ?? -1) + 1);
    Schedule::command('market:capture-chains --session='.$captureSession.' --provider='.$captureProvider
        .($captureParts > 1 ? ' --part='.$capturePart.'/'.$captureParts : '')
        .($captureDelay > 0 ? ' --delay='.min(30, $captureDelay) : ''))
        ->weekdays()
        ->everyMinute()
        ->timezone('Asia/Kolkata')
        ->between('09:00', '23:59')  // MCX runs to 23:55 while New York is off daylight saving; MarketSession gates the rest
        ->withoutOverlapping(2)
        ->runInBackground()  // each run its own process, all starting at :00 (SC-1 R16). Without it the scheduler started
        // them one after another: once the runs together passed 60 s, each one's lock skipped every other minute
        // (server, 23 Nov: NIFTY / MCX every 2 min instead of every minute).
        ->when(fn () => (bool) config('marketdata.capture.enabled'));
  }
}

// Doc 18 R2: spare chain copies from a second broker, beside the primary runs above (own command strings → own locks).
foreach ((array) config('marketdata.capture.shadow_runs', []) as $shadowSession => $shadow) {
    $shadowProvider = (string) ($shadow['provider'] ?? '');
    $shadowDelay = 5 * ($captureStarts[$shadowProvider] = ($captureStarts[$shadowProvider] ?? -1) + 1);
    Schedule::command('market:capture-chains --session='.$shadowSession.' --provider='.$shadowProvider.' --only --front-only'
        .($shadowDelay > 0 ? ' --delay='.min(30, $shadowDelay) : ''))
        ->weekdays()
        ->everyMinute()
        ->timezone('Asia/Kolkata')
        ->between((string) ($shadow['from'] ?? '09:00'), '23:59')
        ->withoutOverlapping(2)
        ->runInBackground()
        ->when(fn () => (bool) config('marketdata.capture.enabled') && (bool) config('marketdata.capture.shadow_enabled'));
}

// Slice 01 — per-expiry futures acquisition (docs/api-work/SLICE-01_PER_EXPIRY_FUTURES.md).
// Two independent streams for the ~27 nearest-3-per-underlying futures contracts, both
// entirely policy-driven (collection_policies -> instruments -> provider_instrument_map) —
// no hardcoded instrument list, unlike the capture-chains block above. Own switch, own
// schedule slot, own mutex: the two command strings differ from market:capture-chains and
// from each other, so withoutOverlapping() can never contend with the option-chain cycle.
// Cadence matches the seeded policy (marketdata.futures.policies, cadence=60s -> everyMinute).
// Session envelope mirrors the capture block above: NSE/BSE close 15:30, MCX runs to 23:30,
// so 09:00-23:35 covers all three without a per-underlying gate — neither service checks
// MarketSession itself, so outside that window a run just finds nothing new to fetch.
// timezone() BEFORE between() (Laravel snapshots the window at definition time — see the
// capture block's note above for what happens if the order is reversed).
// Dormant until MARKETDATA_FUTURES_ACQUISITION_ENABLED=true — bring up outside market hours
// (SLICE-01 §8), then watch one full session against the §9 DoD (>=95% bars on all 27
// contracts, non-null OI, and — the real acceptance gate — capture completeness unchanged).
// Every TWO minutes, not every minute. The sync is watermark-driven with a 3-minute overlap, so a
// slower cadence collects exactly the same bars — it just asks for them in one call instead of two.
// At one-minute cadence a ~48s run for 31 instruments left no headroom beside chain capture on the
// same provider, and the pair of them breached its rate cap (184 x HTTP 403 in a single session).
Schedule::command('futures:sync-bars')
    ->weekdays()
    ->everyTwoMinutes()
    ->timezone('Asia/Kolkata')
    ->between('09:00', '23:59')  // MCX runs to 23:55 while New York is off daylight saving; MarketSession gates the rest
    // A run takes 2–3 min; a 2-min lock let the next one start beside it, so up to 5 ran at once and SmartAPI refused
    // them (HTTP 403 → every refused request fell back to Fyers, whose Standard plan allows 5,000 a day; 23 Nov). The
    // lock outlives any run, so runs never overlap; a skipped slot loses nothing (the sync resumes from its watermark).
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(fn () => (bool) config('marketdata.futures_acquisition.enabled'));

// Historical backfill for policies that asked for it. Deliberately OUTSIDE market hours and
// bounded per run: it competes with live acquisition for the same provider rate limit, and live
// minutes are non-backfillable whereas history will still be there tomorrow. Walks a few 30-day
// windows per instrument each night and resumes from the oldest stored bar, so a multi-year
// history fills over successive runs without a single long-running request.
Schedule::command('market:backfill-history --chunks=6')
    ->weekdays()
    ->dailyAt('01:30')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(30)
    ->when(fn () => (bool) config('marketdata.futures_acquisition.enabled'));

Schedule::command('futures:poll-quotes')
    ->weekdays()
    ->everyMinute()
    ->timezone('Asia/Kolkata')
    ->between('09:00', '23:59')  // MCX runs to 23:55 while New York is off daylight saving; MarketSession gates the rest
    ->withoutOverlapping(2)
    ->when(fn () => (bool) config('marketdata.futures_acquisition.enabled'));

// Intraday capture watchdog: during market hours, alert the moment an OPEN market goes stale
// on live capture — intraday OI is non-backfillable, so a gap must be caught while the session
// is still open. MCX is critical (no EOD bhavcopy net). Runs every 3 min and re-alerts while a
// problem persists (intentional for a data-loss event). Gated by capture + watchdog enable flags.
Schedule::command('capture:watchdog')
    ->weekdays()
    ->everyThreeMinutes()
    ->timezone('Asia/Kolkata')
    ->between('09:00', '23:59')  // MCX runs to 23:55 while New York is off daylight saving; MarketSession gates the rest
    ->withoutOverlapping(5)
    ->when(fn () => (bool) config('marketdata.capture.enabled') && (bool) config('marketdata.capture.watchdog.enabled', true));

// MD-3 Phase 2: store a commentary snapshot every 15 min for replay/validation.
// Idempotent per latest capture; follows the same enable flag + market window.
Schedule::command('market:snapshot-commentary')
    ->weekdays()
    ->everyFifteenMinutes()
    ->timezone('Asia/Kolkata')
    ->between('09:00', '23:59')  // MCX runs to 23:55 while New York is off daylight saving; MarketSession gates the rest
    ->withoutOverlapping(10)
    ->when(fn () => (bool) config('marketdata.capture.enabled'));

// MF-23 (Phase 0, 2026-07-28): persist index breadth every 15 min — it was computed live and
// discarded before this (IndexBreadthService itself is unchanged, still a pure read for the
// market cockpit). Same enable flag + market window as the commentary snapshot above.
Schedule::command('market:snapshot-breadth')
    ->weekdays()
    ->everyFifteenMinutes()
    ->timezone('Asia/Kolkata')
    ->between('09:00', '15:35')   // NSE cash session only — the breadth basket is NSE equities
    ->withoutOverlapping(10)
    ->when(fn () => (bool) config('marketdata.capture.enabled'));

// Price Structure freshness — keep stored structure_facts caught up with the candle feed so the
// market pages' swings / BOS / CHoCH / zones don't lag price (the derivation-lag that stranded the
// displayed swing days behind the chart). Full-series + idempotent (see StructureRefreshCommand);
// symbols follow the capture watch set. Hourly on trading days within session hours, off overnight.
// Gated by its own flag so it stays dormant until STRUCTURE_REFRESH_ENABLED=true.
Schedule::command('structure:refresh')
    ->weekdays()
    ->hourly()
    ->between('09:00', '23:59')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(50)
    ->runInBackground()
    ->when(fn () => (bool) config('marketdata.structure.enabled'));

// MD-3 Phase 4C/4D: after all markets close (post-MCX), record pattern occurrences with
// their now-complete forward outcomes so the research archive compounds hands-off. The
// command is idempotent per (instrument, capture, pattern) and re-patches partial earlier
// days. Same enable flag — dormant until MARKETDATA_CAPTURE_ENABLED=true.
// Only the newest 2 trading days, after the latest MCX close (23:55 IST in winter): the full re-scan of every day took
// 7 h 50 m and 3.2 GB on 24 Nov and grew each night. Tuesday–Saturday 00:10 = after each trading day.
Schedule::command('market:detect-patterns --days=2')
    ->days([2, 3, 4, 5, 6])
    ->dailyAt('00:10')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(120)
    ->when(fn () => (bool) config('marketdata.capture.enabled'));

// MSC-0 Workstream 1 (Gate 0): after all markets close, score + persist the day's
// forward-capture completeness so the continuity soak has objective daily evidence and
// unhealthy days raise a warning-level alert. Idempotent; same enable flag as capture.
Schedule::command('capture:completeness')
    ->weekdays()
    ->dailyAt('23:58')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(120)
    ->when(fn () => (bool) config('marketdata.capture.enabled'));

// EOD OI safety net: every evening re-pull the trailing week's exchange bhavcopy so any
// day the live feed missed is recovered from the authoritative EOD source. Idempotent
// (existing captures are skipped), so the rolling 7-day window self-heals a transient
// outage with no bookkeeping. NSE/BSE only in practice — MCX bhavcopy is bot-blocked, so
// MCX leans on the live Kotak→SmartAPI failover above. Runs after NSE/BSE files settle.
Schedule::command('market:backfill-bhavcopy')
    ->weekdays()
    ->dailyAt('20:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(120)
    ->when(fn () => (bool) config('marketdata.capture.enabled'));

// Zero-Data-Loss: continuously assess provider health from sync telemetry (the failover signal).
Schedule::command('market:provider-health')
    ->weekdays()->hourlyAt(5)->timezone('Asia/Kolkata')
    ->withoutOverlapping(50)->when(fn () => (bool) config('marketdata.sync.enabled'));

// FT-1 forward tests: after the market close, pull fresh candles for every active test's
// instrument, then advance the snapshots over the new data (the "tomorrow's data arrives →
// the strategy updates" loop). Idempotent. Dormant until FORWARD_AUTO_ADVANCE=true.
Schedule::command('forward:refresh-feed')
    ->weekdays()
    ->dailyAt('16:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(120)
    ->when(fn () => (bool) config('validation.forward_auto_advance'));

// Keep local DB in sync with production (append-only incremental + mutable full reload).
// --no-backup: scheduled runs must not fill the disk with multi-GB safety dumps every cycle.
// Mutex expires after 3h so a slow pull cannot leave the lock stuck forever.
// Gated on SSH config + DB_PULL_SCHEDULE_ENABLED — dormant on machines without DB_PULL_*.
Schedule::command('db:pull --force --no-backup')
    ->everyTwoHours()
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(180)
    ->when(fn () => (bool) config('dbpull.ssh.host') && (bool) config('dbpull.schedule_enabled'));

// api-work 14 P3: CoinDCX completed minutes from the feed worker's bus into instrument_bars (every market minute; crypto
// trades all week, so not weekdays-only).
Schedule::command('marketdata:ingest-coindcx-bus')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground()
    ->when(fn () => (bool) config('marketdata.coindcx_ingest'));

// doc 96 W2b: Sentinel's strategy setup steps (forming to SL / target) from its alert outbox into strategy_setup_steps.
Schedule::command('strategy:ingest-setup-steps')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground()
    ->when(fn () => (bool) config('sentinel.setup_ingest'));

// option_chain_strikes month partitions (TODO 6g): close the finished month into its own partition. Daily so a missed
// night catches up; it does nothing until a month has ended. 00:20 IST: every market is closed.
Schedule::command('market:strikes-partition-roll')
    ->dailyAt('00:20')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(120);

// Auto trade control panel (doc 98 §6.2): a riskier setting change takes effect when its wait is over.
Schedule::command('auto-trade:apply-due')
    ->everyMinute()
    ->withoutOverlapping(5);

// Crypto plan C2 (owner 23 Dec 2026): CoinDCX funding rates every 15 minutes, around the clock (perpetuals never close).
Schedule::command('market:funding-rates')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(fn () => (bool) config('marketdata.funding.enabled'));
