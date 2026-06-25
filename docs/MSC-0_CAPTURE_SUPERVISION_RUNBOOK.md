# MSC-0 — Capture Supervision Runbook

> **Operations runbook (not architecture).** Its single job: keep forward option-chain capture
> running continuously so the MSC warehouse accrues a real intraday corpus. Optimised for the
> **single-machine Windows + Laragon** deployment in use today; production notes are called out
> separately. If you are looking for *why* the system is shaped this way, read
> `MK-1_PHASE1_ARCHITECTURE_REVIEW.md` and `MSC-0_WORK_PACKAGE.md` instead — this is the *how to
> run it day to day* doc.

Everything below uses Laragon's PHP 8.3. In commands, `php artisan …` means
`& "E:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe" artisan …`.

---

## 1 · Objective

Guarantee continuous capture for all seven watch-list underlyings during their sessions (IST):

| Underlying | Segment | Session | Window | Expected 5-min slots/day |
|---|---|---|---|---|
| NIFTY | nse_fo | nse | 09:15–15:30 | 76 |
| BANKNIFTY | nse_fo | nse | 09:15–15:30 | 76 |
| FINNIFTY | nse_fo | nse | 09:15–15:30 | 76 |
| MIDCPNIFTY | nse_fo | nse | 09:15–15:30 | 76 |
| SENSEX | bse_fo | nse | 09:15–15:30 | 76 |
| NATURALGAS | mcx_fo | mcx | 09:00–23:30 | 175 |
| CRUDEOIL | mcx_fo | mcx | 09:00–23:30 | 175 |

**Minimum uptime requirement:** ≥ **95%** of expected slots per underlying per trading day
(`CaptureCompletenessScorer::HEALTHY_SCORE`), i.e. **≥73/76** NSE/BSE and **≥167/175** MCX, with
the daily baseline frozen and **zero `failed` captures**. A day below that for any underlying is
an incomplete day and does not count toward the soak (§8).

Exchange holidays are **not** modelled (`MarketSession` is weekday+window only) — on a holiday
the market is effectively closed; do not count it as a trading day.

---

## 2 · Critical Components

| Component | Purpose | Failure impact | Detection |
|---|---|---|---|
| **Laravel scheduler** (`schedule:work` / `schedule:run` cron) | Fires `market:capture-chains` every 5 min (+ `kotak:connect` 08:45, `capture:completeness` 23:58) | No scheduler → **zero captures all day**, silently | `php artisan schedule:list` shows "Next Due"; no new rows in `option_chain_captures` |
| **Kotak sidecar** (`uvicorn` on 127.0.0.1:8765) | Holds the live broker session; serves `/quotes` the capture reads | Down → every cycle fails reconnect → **no captures** | `php artisan kotak:status`; sidecar HTTP not responding on :8765 |
| **Capture command** (`market:capture-chains`) | Snapshots the full nearest-expiry chain per open underlying; self-heals a dropped session (one cycle cost) | Bug/crash → gap for that cycle (non-backfillable) | `php artisan market:capture-status`; per-run log line |
| **Completeness scorer** (`capture:completeness`) | Scores + persists daily completeness (the Gate-0 evidence) and warns on unhealthy days | Down → lose the objective signal (capture itself unaffected) | `capture_completeness_daily` rows; `capture.completeness.unhealthy` log |
| **Daily baseline recorder** | Freezes the immutable session-open reference (first OK capture) that all ΔOI/migration measures against | No baseline → ΔOI/defend-cover primitives degrade for that day | `option_chain_daily_baselines` row per (underlying, day); `baseline=n` in the completeness report |

`MARKETDATA_CAPTURE_ENABLED=true` is the master gate — if false, **all** of the above stay
dormant by design. Confirm it first whenever "nothing is capturing."

---

## 3 · Startup Procedure (machine boot)

After any reboot, the capture stack does **not** come up on its own today (manual sidecar).
Bring it up and validate:

**Must be running:**
1. **MySQL + Redis/queue** (Laragon services).
2. **Kotak sidecar** — `cd sidecar && .venv/Scripts/uvicorn main:app --host 127.0.0.1 --port 8765 --ws none` (or run the whole stack with `composer dev:kotak`, which also starts `schedule:work`).
3. **Scheduler** — `php artisan schedule:work` (keep the window open) **or** a Windows Task Scheduler task running `schedule:run` every minute.

**One-shot warm-up (run this once at boot, before the open):**
- `php artisan feed:ensure` → brings **every configured provider** (`brokerfeed.providers`,
  e.g. `kotakneo,smartapi`) live, **retrying** so a sidecar that is still booting recovers on
  its own instead of needing a manual second start. Idempotent; safe to re-run. Also scheduled
  at **08:50 IST** on weekdays. Exit 0 = at least one provider live.

**Validation commands & expected output:**
- `php artisan kotak:status` → session **connected** (re-run `php artisan kotak:connect` if not; hands-off when `KOTAK_TOTP_SECRET` is set).
- `php artisan schedule:list` → `market:capture-chains` shows a near-term **Next Due**.
- `php artisan market:capture-status` → each open underlying **fresh** (age < 12 min); markets-closed rows simply show last capture.
- `php artisan market:capture-chains --force` (optional smoke) → prints per-underlying `status legs strikes`; expect `ok` with non-zero legs for open markets.

> **Future-production note:** the sidecar and `schedule:run` should be OS-supervised services
> (Windows Service / NSSM, or systemd on Linux) with auto-restart, not a manual terminal. On this
> dev box they are manual — which is the single biggest continuity risk (§5).

### 3.1 · Unattended auto-start (removes the manual morning start)

The "had to start capture twice this morning" symptom is a cold-boot ordering problem: the 5-min
scheduler fires before the sidecar/login is ready. Two fixes, in order of permanence:

1. **`feed:ensure` retries through the cold window.** Because it retries with backoff, a single
   run at boot waits out the sidecar coming up — no second manual start. Wire it to run on login.
2. **Supervise the processes so they auto-start on boot** (the real fix). On this Windows host,
   create three **Task Scheduler** tasks (Trigger: *At log on* / *At startup*; *Restart on failure*):
   - **Sidecar** — `…\sidecar\.venv\Scripts\uvicorn.exe main:app --host 127.0.0.1 --port 8765 --ws none` (Start in `…\sidecar`).
   - **Scheduler** — `php artisan schedule:work` (or a 1-minute `schedule:run` task).
   - **Warm-up** — `php artisan feed:ensure` (one-shot, depends on the sidecar task; the 08:50
     scheduled run is the backstop).

   Linux/hosted target: the sidecar + `schedule:run` become **systemd** units (`Restart=always`),
   `feed:ensure` an `ExecStartPost` or a `@reboot`/pre-open cron. Once supervised, a reboot
   restores the full stack with **zero** manual steps — satisfying §10's reboot-survival bar.

---

## 4 · Trading-Day Operations

**Pre-open (before 09:00 IST):**
- Confirm machine + Laragon up; sidecar responding (`kotak:status`).
- Confirm scheduler running (`schedule:list`).
- Confirm `08:45` `kotak:connect` ran (session connected) — or run it manually.

**Market-open (09:15 NSE / 09:00 MCX):**
- Within ~10 min, `market:capture-status` shows fresh captures for open underlyings.
- Confirm a `option_chain_daily_baselines` row appears for each (first OK capture freezes it).

**Mid-session (periodic):**
- `market:capture-status` → no underlying **Stale** (age > 12 min) while its market is open.
- Watch for repeated reconnect warnings in logs (session instability).

**Post-close (after 23:30 IST / MCX close):**
- `23:58` `capture:completeness` runs automatically. Review its output (§7).
- Any `INCOMPLETE` row → triage same evening (the data is non-backfillable for forward capture).

---

## 5 · Failure Scenarios

| Scenario | Symptoms | Diagnosis | Recovery |
|---|---|---|---|
| **Sidecar stopped** | Capture logs "No live broker session and reconnect failed"; `:8765` refused | `kotak:status` errors; uvicorn not running | Restart sidecar (§3.2); then `kotak:connect`; verify `market:capture-chains --force` |
| **Scheduler stopped** | No new `option_chain_captures` rows; no log lines every 5 min | `schedule:list` not advancing / `schedule:work` not running | Restart `schedule:work` (or fix the `schedule:run` cron/Task); confirm next cycle writes a row |
| **Login/session expired** | Captures fail mid-session after working earlier; reconnect warnings | `kotak:status` disconnected | `kotak:connect` (TOTP+MPIN, hands-off if `KOTAK_TOTP_SECRET` set); the command also self-heals next cycle |
| **API unavailable** (Kotak down/rate-limited) | `status=partial`/`failed` rows; low `legs` | `market:capture-status` shows partial; sidecar reachable but quotes thin | Wait/retry next cycle; if sustained, note the gap; do not mis-stamp — partial captures are flagged, not silently trusted |
| **Missing captures** (gap) | `actual_slots` < expected; gaps in the day | `capture:completeness --date=YYYY-MM-DD` score < 0.95 | Identify cause above; forward capture **cannot be backfilled** — record the gap, restore the loop |
| **Missing baseline** | `baseline=n` in completeness; ΔOI primitives degraded | No `option_chain_daily_baselines` row (first capture wasn't `ok`) | Ensure an `ok` capture lands; baseline freezes from the first OK of the session (can't be retro-set to a missed open) |
| **Capture lag > threshold** | `market:capture-status` shows age > 12 min while open | Sidecar slow / scheduler skipped / overlap lock stuck | Check sidecar health + scheduler; the `withoutOverlapping(5)` lock auto-expires so a killed run can't block 24h |

---

## 6 · Monitoring

- **Capture completeness score** — `actual_slots / expected_slots` per (underlying, day),
  persisted in `capture_completeness_daily`; **healthy ≥ 0.95** with baseline present and zero failures.
- **Freshness / missing-capture threshold** — `CaptureHealth::STALE_MINUTES = 12`: an open market
  with nothing fresher than 12 min is **Stale** (two missed 5-min cycles).
- **Alert thresholds & escalation:**
  - **INFO** — score 0.95–1.00, all healthy → no action.
  - **WARN** (`capture.completeness.unhealthy` log; `market:capture-status` Stale) — any open
    underlying Stale, or a day's score 0.80–0.95 → check sidecar/scheduler same session.
  - **CRITICAL** — score < 0.80 for a day, or **zero** captures during open hours, or sidecar/
    scheduler down → fix immediately; this is lost, non-backfillable data.
- **Where alerts surface today:** the warning-level log channel + the `market:capture-status` CLI
  + the admin Capture Status page (`App\Livewire\Market\CaptureStatus`).

> **Future-production note:** wire the `capture.completeness.unhealthy` log and a Stale-state probe
> to a real notifier (email/Slack/Healthchecks.io dead-man's-switch). On dev it's manual review.

---

## 7 · Daily Validation

**End-of-day process (after MCX close):**
1. `capture:completeness` runs at 23:58 (or run `php artisan capture:completeness` manually).
2. Review the per-underlying report: `actual/expected · score · ok/part/fail · legsMin · baseline · OK|INCOMPLETE`.
3. Cross-check `php artisan market:capture-status` for the final freshness picture.

**Expected report:** one line per underlying; on a good day every line ends `OK` and the summary
reads "All scored rows healthy."

**Pass / Fail:**
- **PASS (day counts toward soak):** every watch-list underlying `healthy=true` (score ≥ 0.95,
  baseline present, zero failed).
- **FAIL:** any underlying `INCOMPLETE`. Record the cause (§5). The day does not count.

---

## 8 · 10-Day Soak Tracking

Track consecutive **trading** days (skip weekends/holidays). Fill from the `capture:completeness`
report each evening:

| Trading day | NIFTY | BANKNIFTY | FINNIFTY | MIDCPNIFTY | SENSEX | NATURALGAS | CRUDEOIL | All healthy? |
|---|---|---|---|---|---|---|---|---|
| D1 (date) | | | | | | | | |
| D2 | | | | | | | | |
| … | | | | | | | | |
| D10 | | | | | | | | |

(Enter each cell as the score, e.g. `0.99`; mark the row ✅ only if every underlying ≥ 0.95.)

**Acceptance criteria:**
- **5 trading days** — 5 consecutive all-healthy days → *interim* confidence; permits building/
  shadow-running downstream and starting band calibration (data, not surfacing).
- **10 trading days** — 10 consecutive all-healthy days → **Capture Continuity Achieved** (§10);
  the Gate-0 release condition.

A single FAIL day resets the consecutive counter.

---

## 9 · Go / No-Go Criteria

No downstream step proceeds until its gate below is met. All gates assume the §10 continuity bar.

| Step | May proceed when |
|---|---|
| **Primitive Layer surfacing** | ≥10-day continuity **and** band constants calibrated + frozen at a `band_config_version` (the architecture-review surfacing gate). Until then: compute + shadow-log only. |
| **Archetype activation** (the 4-MVA set) | Continuity met, band config frozen, and the per-archetype classification verified against the now-continuous corpus. Others stay shadow-only. |
| **Execution Stamping rollout** | ≥10-day continuity (stamping a day with no capture yields nulls). Build earlier; **flip live the moment continuity holds** — it is non-backfillable. |
| **Event validation** | Continuity met (Structure Events need consecutive dense captures); validate only after the corpus is dense across instruments. |

---

## 10 · Definition of Success — "Capture Continuity Achieved"

Measurable, all conditions simultaneously:

1. **≥10 consecutive trading days** with **every** watch-list underlying scoring **≥ 0.95**
   completeness in `capture_completeness_daily`.
2. **Zero** `failed` captures and **baseline frozen** on each of those days.
3. **No Stale event** during open hours went unnoticed — every WARN/CRITICAL was detected within
   one cadence (≤ 12 min) via `market:capture-status` / the unhealthy log.
4. The capture stack **survives a reboot** without manual intervention (production target) or has a
   documented, reliably-followed manual startup (today's dev reality, §3).

When all four hold, Gate 0 is cleared and MSC Phase 1 may proceed per §9.

---

### Operator quick-reference

| Need | Command |
|---|---|
| Warm all feeds (boot) | `php artisan feed:ensure` |
| Is the session up? | `php artisan kotak:status` |
| Reconnect session | `php artisan kotak:connect` |
| Is capture fresh? | `php artisan market:capture-status` |
| Force a capture now | `php artisan market:capture-chains --force` |
| Is the scheduler live? | `php artisan schedule:list` |
| Score a day | `php artisan capture:completeness --date=YYYY-MM-DD` |
| Run the full stack (dev) | `composer dev:kotak` |
