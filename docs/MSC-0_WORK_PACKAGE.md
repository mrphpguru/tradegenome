# TradeGenome — MSC-0 Work Package (Implementation Program)

> **Canonical implementation plan for MSC Phase 1, foundation half.** Converts the frozen MSC
> architecture into an engineering program. **No code, no pseudocode — planning only.** Read
> after `MK-1_PHASE1_ARCHITECTURE_REVIEW.md` (the authorization gate) and before opening a
> ticket. Scope is deliberately four workstreams; **all UI is out of scope** (Phase 2/3).
>
> Assumes: architecture frozen · MSC docs canonical · the Conditional-GO verdict and its two
> gates (capture continuity; calibrate-before-surface) bind every workstream below.

---

## Shared assumptions & invariants (apply to all workstreams)

- **Derive-on-read.** Primitives/archetypes/salience compute from immutable `OptionChainCapture`
  (+ frozen `OptionChainDailyBaseline`); no rollup/snapshot tables for the read path.
- **Two version constants** stamped on everything: `primitives_version` (formulas) and
  `band_config_version` (per-instrument band + threshold config).
- **Outcome mutation stays orchestrator-only.** Stamping is enrichment *outside* the replay
  path (the `ComputeExecutionExcursionAction` precedent): after-commit, queued, idempotent,
  retryable, never throws into a trader action.
- **Fire-and-forget instrumentation**, `user_id`-scoped where personal, global where market.
- **Surfacing gate:** nothing in these four workstreams is shown to a user; classification is
  shadow-logged only until band constants are calibrated and frozen. (UI is a later phase.)

---

## Workstream 1 — Market Data Continuity (Gate 0)

**Purpose.** Guarantee a continuous, complete, trustworthy option-chain corpus. This is the
clock for everything downstream and the only workstream that cannot be parallelised away.

**Tasks.**
1. Make the capture loop run unattended every trading day: supervise the **Kotak sidecar** and
   `schedule:run`/`schedule:work` so `market:capture-chains */5` actually fires (today it only
   runs when the sidecar is up by hand). Mechanism: a Windows service / Task-Scheduler startup
   task for dev; a supervised process for any hosted target.
2. Reconcile the watch-list in `config/marketdata.php` to the approved set (add `MIDCPNIFTY`;
   confirm `CRUDEOIL` retain/drop) — `band_config` must cover every captured underlying.
3. Add a **capture-completeness daily job** that scores each (underlying, trading-day):
   expected vs actual 5-min slots within session hours, `status` mix, `leg_count` health,
   baseline-frozen?, gaps. Persist a daily rollup for trend; reuse `CaptureHealth` for live state.
4. Wire **alerting**: on stale (`CaptureHealth::STALE_MINUTES`), on a missed session, on
   sustained `partial`/`failed`, on sidecar disconnect.
5. Backfill the multi-session primitives' runway from `bhavcopy` EOD where forward capture was
   absent (seed the trailing-gap/migration history, clearly source-tagged).

**Dependencies.** Kotak sidecar + `BrokerSessionProvider`/`BrokerFeedManager` (exist);
`MarketSession`, `OptionChainCaptureService`, `DailyBaselineRecorder`, `CaptureHealth` (exist).
No dependency on WS2–4.

**Deliverables.** Supervised capture running daily; `capture:completeness` command + scheduled
job + persisted daily score; alerting hooks; reconciled watch-list; a documented "capture is
continuous" definition.

**Acceptance criteria.** ≥ **10 consecutive trading days** with completeness ≥ **95%** of
expected 5-min slots across all configured underlyings during their sessions; zero unnoticed
stale windows (alert fired within one cadence); baseline frozen every session.

**Risks.** Sidecar/session drops mid-session (auto-reconnect already in the command, but the
*process* must stay up); broker rate limits on full-chain quoting; MCX vs NSE session-hour
edge cases; dev-machine reboots. Mitigation: supervision + alerting + the completeness score
as the objective signal.

**Required existing services.** `OptionChainCaptureService`, `CaptureHealth`, `MarketSession`,
`DailyBaselineRecorder`, `BrokerFeedManager`, `KotakNeoSessionProvider`, the
`market:capture-chains` command + `*/5` schedule.

**Required new tables.** One optional rollup: `capture_completeness_daily` (date, underlying,
expected_slots, actual_slots, score, status_mix, leg_count_min, notes) — for trend/dashboard;
live health stays derive-on-read.

**Required migrations.** One additive (the optional rollup table). No changes to capture tables.

**Validation procedure.** Run the completeness job over a trailing window; assert the
acceptance threshold; manually kill the sidecar and confirm an alert fires within one cadence;
confirm baseline rows exist for each captured session.

**Estimated effort.** 3–5 dev-days build; **then a 10-trading-day elapsed soak** (calendar, not effort).

---

## Workstream 2 — Primitive Layer v2

**Purpose.** Implement the corrected, band-relative, directional primitives the classifier
consumes (`MK-1_PRIMITIVE_LAYER_V2.md` §1–6 frozen; §7–8 calibration).

**Tasks.**
1. A `PrimitiveSet` DTO + a pure builder computing §1–6 off one capture + its frozen baseline:
   directional band-relative walls, band-relative concentration, gap-safe `spotPos`,
   gap/`gapMoneyness`, defend/cover vs baseline.
2. Band resolver (§7 hybrid): moneyness target + strike-count floor + moneyness cap, grid-snap;
   per-segment params in versioned `band_config`.
3. Stamp `primitives_version` + `band_config_version` on the DTO.
4. Mark experimental primitives (`gapPercentile`, `migration`) explicitly null-with-reason
   until ≥20 sessions.
5. **Calibration harness:** a command that runs the primitives over the warehouse and emits the
   band-concentration / spotPos-occupancy / ΔOI distributions feeding the sweep.

**Dependencies.** WS1 only for *calibration values* (needs the corpus), **not** for building or
unit-testing (the existing 116 captures suffice). Consumes `OptionChainAnalytics`/`ChainMath`/
`OptionChainStrike` patterns.

**Deliverables.** `PrimitiveSet` DTO + builder + band resolver; `band_config` (seeded with the
PL-v2 §7 starting table); calibration command; unit tests on real + fixture captures.

**Acceptance criteria.** Deterministic output for a given (capture, versions); no divide-by-zero
on `gap=0` (returns null); band-relative concentration discriminates on the 06-12 corpus
(`at_support`/`at_resistance` candidates resolve, not 100% diffuse); experimental primitives
return null+reason pre-20-sessions.

**Risks.** Band constants stay guesses until the sweep (mitigated: shadow-only + versioned
config); heterogeneous strike grids (handled by the hybrid resolver); ATM-collapse (handled by
strike-count floor).

**Required existing services.** `OptionChainCapture`/`OptionChainStrike` models,
`OptionChainDailyBaseline`, `ChainMath` (maxPain), `OptionChainAnalytics` (reference patterns),
`InstrumentMaster`/resolver.

**Required new tables.** **None** — pure derive-on-read; `band_config` is versioned config, not a table.

**Required migrations.** None.

**Validation procedure.** Unit tests (pure-function determinism, gap=0, sparse vs dense grid);
run the calibration command over the warehouse and review distributions before freezing
`band_config_version`.

**Estimated effort.** 4–6 dev-days.

---

## Workstream 3 — Archetype Registry + Classifier

**Purpose.** Code-as-config registry + a generic ordered-cascade classifier
(`MK-1_ARCHETYPE_ENGINE.md` reconciled; `MK-1_PHASE1_BUILD_PACKAGE.md` §2).

**Tasks.**
1. `ArchetypeRegistry` returning immutable definitions (id, label, order, conditions over named
   primitives, threshold refs, tags, terminal) — **8 ids registered, append-only**.
2. Generic cascade `classify(PrimitiveSet) → {id, version, tags}` — pure, deterministic.
3. **Activation map:** 4 active MVA (`diffuse`, `at_support`, `at_resistance`, `compression`-
   shadow); `expansion`/`pinned` shadow-only.
4. **CI config-lint:** exactly one terminal, strictly ordered, every referenced
   primitive/threshold exists; assert id-set append-only across versions.
5. Shadow-log classifications per capture (no surfacing).

**Dependencies.** WS2 (consumes `PrimitiveSet`). Calibrated thresholds (WS1 soak) before any
*activation*; building + shadow-logging needs neither.

**Deliverables.** `ArchetypeRegistry` + classifier + activation config + config-lint test +
shadow classification log path.

**Acceptance criteria.** MECE (every capture → exactly one id); deterministic; config-lint
green; re-classifying a stored capture under a new registry version is reproducible; only MVA
ids are eligible to surface (others shadow).

**Risks.** Threshold drift (versioned + shadow-only); id reuse (lint guard); cascade rule
referencing an uncomputable primitive (the reconciled `pinned` rule already dropped `compressed`).

**Required existing services.** WS2 `PrimitiveSet`; versioned config infra; the
`WorkflowEventRecorder` allowlist pattern (for the shadow-log discipline).

**Required new tables.** None for the registry (code-config). Shadow classification may reuse
the planned `structure_salience_logs`/`structure_events` plumbing **or** a lightweight
`archetype_shadow_logs`; persisting the shadow stream is optional in Phase 1 and gated like Events.

**Required migrations.** None (registry); optional if a dedicated shadow-log table is chosen.

**Validation procedure.** Unit tests on the cascade over real captures + synthetic edge boards;
config-lint in CI; a re-classification test proving version re-derivation from a stored capture.

**Estimated effort.** 3–4 dev-days.

---

## Workstream 4 — Execution Stamping (priority, non-backfillable)

**Purpose.** Persist the market structure active at entry onto each execution — the one Phase-1
write that cannot be backfilled (`MK-1_PHASE1_BUILD_PACKAGE.md` §1).

**Tasks.**
1. Additive **nullable** columns on `strategy_executions`: `entry_archetype`,
   `entry_archetype_version`, `entry_support`, `entry_resistance`, `entry_clarity`, `entry_dte`,
   `entry_capture_id` (FK→`option_chain_captures`), `entry_stamped_at`, plus `primitives_version`
   + `band_config_version`. Index `entry_archetype` for future Mirror bucketing.
2. A queued, after-commit `StampExecutionStructureAction`: on entry (transition to `open`, or
   recorded entry time for imports), find the nearest capture at-or-before the first leg's
   `executed_at` for the resolved underlying, run WS2+WS3, write the columns. Idempotent;
   `entry_stamped_at` set only on success.
3. A `structure:stamp-executions` retry command for nulls (mirrors the excursion backfill).
4. Degraded-capture guard: skip+retry on low `leg_count`/`partial`, never stamp bad structure.

**Dependencies.** WS2 + WS3 (to produce the stamp). For *value*, WS1 continuity (stamping a day
with no capture yields nulls). Can be **built** against WS2/WS3 before WS1 soak completes; goes
**live** when capture is continuous.

**Deliverables.** Migration; `StampExecutionStructureAction` (hooked after the lifecycle
transition, outside the orchestrator); retry command; tests incl. an idempotency + an
"orchestrator outcome untouched" guard.

**Acceptance criteria.** New trades stamped within one queue cycle of entry; raw primitives +
`entry_capture_id` always stamped even when the archetype label is provisional; label
re-derivable from `entry_capture_id` under a new version; a stamping failure never 500s order
entry and never mutates `realized_pnl`/`realized_r`; nulls retryable.

**Risks.** Non-backfillable — every un-captured day is lost (mitigated by sequencing live the
moment WS1 holds); underlying resolution for contract symbols (use the resolver, null+retry on
fail); multiple expiries (stamp traded expiry if derivable, else nearest weekly,
`entry_capture_id` makes it auditable).

**Required existing services.** `strategy_executions`/`StrategyExecution`,
`ExecutionLifecycleOrchestrator` (transition hook point), the queue, `ComputeExecutionExcursionAction`
(precedent), `InstrumentResolver`, WS2 builder + WS3 classifier.

**Required new tables.** None — additive columns on `strategy_executions`.

**Required migrations.** **One** additive nullable column migration (zero-downtime; existing
rows untouched, legacy stays null permanently).

**Validation procedure.** Feature test: open an execution against a seeded capture → assert
columns populate after-commit; re-run → assert idempotent; edit a leg + replay → assert outcome
columns unchanged and stamp untouched; run the retry command over nulls; degraded-capture →
assert skipped not mis-stamped.

**Estimated effort.** 3–4 dev-days.

---

## A · Engineering Work Breakdown Structure

| WS | Component | New tables | Migrations | Effort | Gated by |
|---|---|---|---|---|---|
| 1 | Capture continuity + completeness + alerting | `capture_completeness_daily` (opt) | 1 (opt) | 3–5d + 10d soak | — (start now) |
| 2 | Primitive Layer v2 (DTO, builder, band resolver, calib harness) | none | 0 | 4–6d | WS1 only for calibration values |
| 3 | Archetype Registry + classifier + config-lint | none (opt shadow-log) | 0 (opt) | 3–4d | WS2 |
| 4 | Execution Stamping (columns, action, retry cmd) | none | 1 | 3–4d | WS2+WS3 (build); WS1 (go-live) |

## B · Critical Path

```
WS1 capture continuity ──(10-day soak)──────────────┐
        │ (build, parallel)                          ▼
WS2 Primitive Layer v2 ──► WS3 Registry/Classifier ──► band CALIBRATION (5→10→20→40d) ──► (surfacing, Phase 2)
        └──────────────► WS4 Execution Stamping (build) ──► WS4 GO-LIVE (needs WS1 continuous)
```

The **gating chain is WS1's soak**, not dev effort: WS2/WS3/WS4 code can all complete during
the soak. The two true serial constraints are **WS2 → WS3 → WS4 (build)** and **WS1 continuity →
WS4 go-live**. Calibration is a calendar-elapsed activity (5–40 trading days) running on top of
continuous capture, gating *activation/surfacing*, not the build.

## C · First Deployable Milestone

**"Data exists and is classified, in the dark."** Capture running continuously (WS1 soak
underway) + Primitive Layer v2 + Registry classifying every capture into shadow logs.
Nothing user-facing, no stamping yet. Proves the pipeline end-to-end on live data.

## D · First Production Milestone

**"Execution Stamping live."** WS1 continuity confirmed + band constants calibrated and frozen
at a `band_config_version` + WS4 deployed: every new trade is stamped with primitives +
`entry_capture_id` + version-tagged archetype, after-commit, idempotent. The first durable,
non-backfillable user-data value the program produces. (UI/Mirror remain Phase 2.)

## E · Definition of Done

- Capture continuous: ≥10 consecutive trading days ≥95% completeness, alerting live.
- Primitive Layer v2 frozen + unit-tested + `band_config_version` calibrated from the sweep.
- Registry: 8 ids registered / 4 MVA active, config-lint green, re-derivation test passing.
- Execution Stamping live: new trades stamped after-commit, idempotent, retry command for nulls,
  **zero** impact on `realized_pnl`/`realized_r` (orchestrator-only invariant guarded by test).
- All instrumentation fire-and-forget, `user_id`-scoped where personal; additive migrations only.
- Events + Salience explicitly **out of scope here** (their plumbing is a separate, MSC-0-gated
  work package); no UI in this program.
