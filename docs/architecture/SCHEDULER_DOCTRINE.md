# Scheduler Doctrine

> **Rule for every scheduled task in the app.** Read before adding, removing, or debugging a
> scheduled job. Enforced by `SchedulerStatusTest`.

## The doctrine

**Every scheduler of the site must be visible on `/admin/market-data/scheduler`, and that page must
reflect the *real* schedule — never a hand-maintained list.**

Concretely:

1. **One place to register a schedule: `routes/console.php`.** Use `Schedule::command(...)`. Do not
   schedule jobs from ad-hoc system crontab, one-off `CronCreate`, or anywhere else — those are
   invisible to the page and get lost (exactly what happened to the expiry-calibration readings
   during the 2026-07-23 server reconciliation).
2. **The page enumerates the live schedule.** `SchedulerHealth` reads the actual registered
   `Illuminate\Console\Scheduling\Schedule` events, so **any job you add appears automatically** with
   its real cron, timezone, next run, and gate state. No page change is ever needed to surface a new
   job.
3. **A job that is off must read "Disabled", not vanish.** Config-gated jobs (`->when(...)`) still
   appear, marked `disabled`, so "off by design" is never mistaken for "broken".

## How a job is judged

`SchedulerHealth::snapshot()` gives each event one status:

| Status | Meaning |
|---|---|
| `firing` | A minute-cadence job producing fresh artifacts during an open market. |
| `stalled` | A minute-cadence job that *should* be producing (market open) but its artifact is stale (> `STALE_MINUTES`). The only status that fails the page. |
| `waiting` | A minute-cadence job outside market hours. |
| `scheduled` | An enabled periodic job with a known next run. |
| `disabled` | Its `->when()` gate is currently false. **Not a fault** — see the gate chips. |

"Scheduled ≠ producing": the two **non-backfillable** minute jobs (`market:capture-chains`,
`candles:sync-live`) additionally carry an artifact-freshness check (latest capture / latest m1
candle), because those are the ones whose silent failure loses data forever.

## Why some jobs are "Disabled" (the config gates)

Four flags gate whole workstreams; the page shows them as chips. As of 2026-07-23 on prod:

| Gate | State | Disables |
|---|---|---|
| `marketdata.capture.enabled` | **on** | option-chain capture + live candles + watchdog |
| `marketdata.sync.enabled` | **off** | `market:sync-candles`, `market:gap-scan`, `market:gap-repair`, `market:provider-health` |
| `brokerfeed.auto_sync` | **off** | `broker:sync-executions` |
| `validation.forward_auto_advance` | **off** | `forward:refresh-feed` |

So `market:gap-scan` reading **Disabled** is correct behaviour, not a stalled scheduler — it's gated
by `marketdata.sync.enabled=false`. To turn a workstream on, flip its env flag (e.g.
`MARKETDATA_SYNC_ENABLED=true`); the jobs then read `scheduled` and run at their next window.

## Rules for future development

1. **Register in `routes/console.php` or it doesn't exist.** No crontab, no CronCreate for app jobs.
2. **Always set `->timezone('Asia/Kolkata')`**, and put it **before** `->between()` / `->dailyAt()`
   (Laravel snapshots the window at definition time — the file documents this gotcha; getting it
   wrong silently shifts the window into UTC and kills the job).
3. **Gate optional workstreams with `->when(fn () => config(...))`** so they surface as `disabled`,
   not by commenting the job out (a commented job is invisible — a doctrine violation).
4. **A new job needs no page change.** If you find yourself editing `SchedulerHealth` to show a job,
   stop — the enumeration already shows it; you only touch `SchedulerHealth` to add a *new artifact
   freshness check* for a new non-backfillable minute job.
5. **`SchedulerStatusTest` guards this** — it asserts the page lists the real schedule (≥15 jobs) and
   that a gated job reads `disabled`. Keep it green.
