# Sprint — Zero Data Loss Platform

> Goal: TradeGenome **never permanently loses market data** under provider outages, crashes,
> network failures, or restarts. Acceptance = data integrity under *abnormal* conditions, validated
> by chaos. No new providers/features — resilience hardening only.
>
> Much of the foundation already exists from Milestone A + Sprint B (checkpoints, idempotent upsert,
> gap detect/repair, audit). This sprint **validates** that resilience and **fills the gaps**
> (health monitoring, failover, minute-completeness, 1-min chain, chaos).

## Requirement status & build order

| # | Requirement | Already have | Gap to build | Increment |
|---|---|---|---|---|
| 5 | **Replay of missed windows after recovery** | checkpoints (resume) + gap-repair (refetch) | — (now **validated**) | **1 ✅** |
| 7 | **Chaos / failure validation** | — | failure-injection tests + ops runbook | **1 ✅ (sim) → 6 (ops)** |
| 1 | **Provider health monitoring** (heartbeat, latency, error rate, rate-limit) | `providers.status/last_health_at`; fetch-level retry/backoff | health service + checks log + status compute | **2 ✅** |
| 6 | **Data-health dashboard** (coverage, provider status, missing minutes, replay backlog, repair) | `market:data-health` (coverage, gaps, sync) + `market:provider-health` (provider status) | + missing **minutes** (Inc 3) | **2 ✅ (provider status); minutes → 3** |
| 3 | **Minute-level completeness** | day-level gap-scan + `expectedBarCount` | partial-session (missing-minute) detection | **3 ✅** |
| 2 | **Automatic failover** (Neo ↔ SmartAPI, per capability) | provider-keyed registry | capability-priority routing + try-next-on-failure | 4 |
| 4 | **1-minute option-chain capture** | 5-min capture | rate-limit validation → cadence change | 5 |

## Resilience already PROVEN (Increment 1, this commit)

The data-loss-prevention core is structural and now tested under failure:

- **Idempotent upsert** — re-running any window never duplicates or loses (V1).
- **Per-chunk checkpoint** — a crash/failure mid-sync **preserves every completed chunk**; the run is
  recorded as `error` and the checkpoint is **not advanced past the failure** (test:
  *provider_failure_midway_preserves_committed_progress*).
- **Automatic recovery** — the next run resumes from the checkpoint and **advances past the failure
  with no manual step** (test: *next_run_auto_recovers_and_advances_past_the_failure*).
- **Missed-window replay** — `gap-scan` + `gap-repair` detect and refetch any missing session
  (Sprint B), including holes left by an outage.

So **crash / process-kill / restart / transient provider failure → zero permanent loss** is already
true and validated. The remaining sprint work hardens *detection, failover, and observability* so the
platform also *notices and reacts* automatically.

## Remaining increments (build order)

- **Increment 2 — Provider health + dashboard.** `ProviderHealthService` (probe heartbeat/latency,
  classify ok/degraded/down/rate-limited → `providers` + a `provider_health_checks` log);
  `market:provider-health` (scheduled); extend `market:data-health` with provider status, missing
  **minutes**, and replay backlog (open gaps).
- **Increment 3 — Minute-level completeness.** Extend `GapScanner` to flag *partial* sessions
  (`actual_bars < expected_bars`) as missing-minute gaps (calendar session window aware), feeding the
  same repair loop.
- **Increment 4 — Capability failover.** Promote the registry to capability+priority routing
  (Historical Candles · Live Quotes · Option Chain); on a provider failure/down-health, try the next
  provider for that capability (Neo ↔ SmartAPI for live/chain; candles remain SmartAPI-only until a vendor).
- **Increment 5 — 1-minute option chain.** First **validate Kotak/SmartAPI rate limits** (probe), then
  raise capture cadence with backpressure; never exceed provider limits.
- **Increment 6 — Chaos operations.** A runbook + scripted drills: stop Neo, stop SmartAPI, kill the
  sidecar, restart Laravel, drop the network → assert auto-recovery + zero permanent loss. Sim tests
  cover the in-process failure modes; ops drills cover the infra modes.

## Acceptance (sprint exit)
Under each failure mode (provider down, sidecar killed, Laravel restarted, network dropped), the
platform **detects, recovers, and reports** automatically, and a post-recovery `gap-scan` shows **no
permanent holes** in the candle store (only genuinely-unsourceable windows marked `unfillable`).
