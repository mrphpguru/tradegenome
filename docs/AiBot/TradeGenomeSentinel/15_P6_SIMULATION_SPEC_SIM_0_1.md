# 15 · P6 specification — simulator, costs, plan and metrics, `sim-0.1` (PROPOSED)

> **Removed 21 Nov 2026 (owner):** the P4 modules, the opportunity engine core, the P4 ledgers, the P6 simulation and the gold page's P4 candidate and P6 review panels are deleted from main (doc 81 §7). This document is kept as the record of that research.

Written 2026-10-15 on the office machine, at `9d35874`. **Status: approved by the owner on 2026-10-15** (decision
record §17); implementation authorised within this specification. Originally proposed the same day. No code, ledger, research run, verdict, snapshot, definition, schema or Git
state was changed for this document. The readiness verdict and the go/no-go checklist are in
`16_P6_READINESS_REVIEW.md`.

**Owner decisions fixed for this task (2026-10-15):**
- The product is a read-only AI scalping analyst for CoinDCX XAU-USDT.
- The engine baseline is `eng-0.2`, and P5 is closed.
- Entries are modelled conservatively, and ambiguous cases are resolved conservatively.
- Costs are the base fee model plus separate slippage sensitivity rows.
- Evaluation covers the development period only. Validation and the sealed holdout stay closed.
- No live orders and no broker integration.
- No change to frozen facts, P5 verdicts or historical research runs. No Git operations.

**Sources, all read in full for this spec:**
- `00_MASTER_PLAN.md`, `todo.md`, `HANDOVER.md`, `00_STAGE0_ARCHITECTURE_AUDIT.md`;
- `01_DEFINITIONS.md` (lq-0.1: §1.10, §1.11, §2.6, §3, §3.1, §4, §5, §8) and `01_DEFINITIONS_LQ_0_2.md` (§0, §2, §3.3, §5);
- `02_3_STAGE2_GATE_PASS.md`, `04_D7_ORDERBOOK_FINDINGS.md`, `11_LIVE_VIEWER.md` §8;
- `12_OPPORTUNITY_ENGINE_ARCHITECTURE.md` ("arch": §3–§8, §10, §11, §14–§20);
- `13_MODULE_SWEEP_RECLAIM_SR_0_1.md` ("sr": §6, §7, §11, §12, §13, §17) and `14_MODULE_BREAKOUT_RETEST_BO_0_1.md`
  ("bo": §6, §7, §11, §12, §17).

**Repository evidence used:**
- `engine/risk.py`, `instrument/{costs,risk,coindcx_xau}.py`, `research/replay.py`, `data/gate_lq02.py`;
- the authoritative run `storage/bot-sentinel/research/p4_fbb36b5102a1/` (`summary.json`, and a read-only scan of
  `ledger.jsonl`, sha256 verified at `232fc39c…7f4345`).

The scan read ledger records only. It read no 1M bar after any decision and computed no outcome.

**"Canonical scenarios."** There is no Sentinel canonical-scenarios document. `docs/CANONICAL_SCENARIOS.md` is the
main app's SD-1 seed catalogue and does not apply here. The nearest Sentinel equivalents are the module worked
examples (sr §13 E1–E11, bo §13 B0–B10) and `tests/engine_scenario.py`. §14 proposes the P6 fixture set as the canonical
P6 scenarios (gap G-28).

---

## 0 · How to read this specification

| Tag | Meaning |
|---|---|
| **F** | Frozen. Inherited from an approved document, which is cited. Not changed here. |
| **D** | Proposed design choice that no approved document makes. It needs approval. |
| **G-n** | A gap or conflict between approved documents. It is stated with options and a recommendation in §16. **Nothing marked G is resolved by this document.** |
| **S** | Sensitivity row (lq-0.1 §5 "Sensitivity"): development only, used to judge fragility, never to choose a value. |

Conventions are lq-0.1 §0:
- Times are stored in UTC. Market rules use `America/New_York`.
- Prices are XAU-USDT price points (tick 0.01).
- "Session entry" is lq-0.2 §0.3: closed-window minutes are not in the series.

---

## 1 · Position in the architecture

**What P6 is (arch §10 P6, §7.1, §7.3).** P6 is the simulator, cost model, research plan and metrics for the
development period. It turns the engine's recorded SETUPs into simulated entries, exits and costs, and computes
descriptive metrics. It issues no verdict: rejection and promotion are P7 (arch §10 P7, lq-0.1 §5).

**Proposed form (G-1).** P6 is a consumer of the frozen P4 ledger:
- `research/simulate.py`, `research/plan.py` and `research/metrics.py` (arch §2 layout, "proposed") read the
  ACTIONABLE transitions of `p4_fbb36b5102a1`;
- they read 1M bars after each decision instant, for outcome measurement only (arch §7.1);
- they write their own records to a new, content-addressed P6 run directory.

The engine, the modules and the ledger are not changed. Nothing is re-detected.

**The conflict this resolves (G-1).**
- Arch §4.1 rule 1 and the §7.1 loop (`engine.trigger_and_entries(t)`) put ACTIONABLE → TRIGGERED / CANCELLED and
  CLOSED inside the engine.
- arch §16 records them as "P6".
- Doing that inside the engine would make `eng-0.3`, a new ledger and a new run. That contradicts the fixed baseline
  `eng-0.2` and the P3-freeze guard (`test_zero_core_edits_since_the_p3_freeze_except_the_pinned_eng_0_2_engine`).

**Evidence that a consumer is equivalent for this run.** In the ledger, a SETUP stays ACTIONABLE (`*.ENTRY_PENDING`)
after its simulated entry or cancellation would have happened. It could still interact with other candidates through
same-module holds (C4) or cross-module conflicts. Measured over the whole development run:
- **0 of 381** `held` records have a stale-pending partner.
- **7** blocking cross-module conflict instants involve one stale-pending candidate: bo `f43e31f6`, SETUP 2026-05-11
  01:27 UTC, against sr `239f8570`. In each of them the sr candidate's own reason was `sr.NO_CONFIRMING_CANDLE` or
  `RISK.RR_TOO_LOW`. So the conflict changed the assessment label (WAIT `CONFLICT_DIRECTION` instead of WATCH), not
  any lifecycle.
- **No candidate lifecycle depends on the stale pending state.** One consequence remains, gap G-2: a SETUP blocked
  by the book cannot be retried later (sr O-17).

---

## 2 · Inputs and identities

Every item below is hashed into the plan (§11.1). A run refuses to start if any input differs from its plan.

| # | Input | Value for P6 development | Source | Tag |
|---|---|---|---|---|
| IN-1 | Engine run | `p4_fbb36b5102a1`. `ledger.jsonl` sha256 `232fc39cc2733df3f282a626802f0eb2d80be84d2a7e64572496760eb17f4345`, equal to `summary.json` | arch §18 "P5 close-out", Decision 1 | F |
| IN-2 | Engine and modules | `eng-0.2`; `sweep_reclaim@sr-0.2` params `e1d1ace3149f3a95`; `breakout_retest@bo-0.2` params `a3a5f0c1973dbcf1` | `summary.json` `versions` | F |
| IN-3 | Facts snapshot | lq-0.5, dataset `0c6c9a4616ea`, facts sha256 `dcd2bbfc5e78e8bf…`, regime `regime-0.2` | `summary.json`; HANDOVER §1 | F |
| IN-4 | 1M bars | The gated cache through `instrument/coindcx_xau.CoinDcxGatedSource`, read as the lq-0.2 1M session series (open-market minutes only; a missing open-market minute is an invalid entry). Its `identity()` is hashed. | lq-0.2 §0.3; arch §15 | F |
| IN-5 | Calendar | `CoinDcxCalendar(lq-0.5)`, New York windows, `tzdata==2026.5`, Good Friday 2026-04-03 closed | lq-0.2 §0.2; lq-0.3 | F |
| IN-6 | Periods | `periods_id` `ef5d6df58cda`. Development is `[2026-02-19 00:00 IST, 2026-06-24 00:00 IST)` = `[2026-02-18 18:30 UTC, 2026-06-23 18:30 UTC)`. Validation and holdout are sealed. | lq-0.2 §5; `data/gate_lq02.PERIODS` | F |
| IN-7 | Instrument | `coindcx-xau-1`: tick 0.01, `contract_multiplier None`, `multiplier_verified False` | arch §15; `instrument/coindcx_xau.SPEC` | F |
| IN-8 | Decision delay `D` | 20 s | lq-0.1 §2.6, §3.1 | F |
| IN-9 | Risk policy | `xau-lq01-1`: min room 10.00; min RR 1.5 gross; stop sanity 0.25 × ATR(15M); 4 entries per trading day; −3R daily stop; max hold 3 h | sr §10.2 RP-1…RP-5; `RISK_POLICY` | F |
| IN-10 | Cost models | `coindcx-fee-1` (0.01% per fill, confirmed) and `coindcx-fee-gst-1` (0.0118%, unconfirmed) | lq-0.1 §4; `FEES`, `FEES_GST` | F |
| IN-11 | Slippage rows | 0.00 / 0.10 / 0.25 / 0.50 points per market fill | lq-0.1 P33 | F (reporting) |
| IN-12 | Simulator version | `sim-0.1`. Immutable; any rule change is `sim-0.2` and a new run. | arch §8.1 "a changed … writes a new run" | D |
| IN-13 | Plan | §11.1 | lq-0.1 §5 "Freeze"; arch §7.3 | F (rule), D (content) |

**Read-only invariants (F).** P6 never writes to the ledger, the summary, the snapshot, any verdict file or any P4 run
directory. It verifies the ledger sha256 before and after it runs (§14 SIM-DT-5).

---

## 3 · Candidate eligibility

A **SETUP** for P6 is a ledger record with `type == "transition"` and `to[0] == "ACTIONABLE"`. The run has 45: sr 7,
bo 38 (arch §18). One is eligible when **all** of the following hold:

| # | Condition | Failure | Tag |
|---|---|---|---|
| EL-1 | Its candidate's module@version and params hash are in the plan | `excluded: MODULE_NOT_IN_PLAN` | D |
| EL-2 | It is the candidate's only ACTIONABLE transition (an engine invariant: terminal is final, and there is no path back) | run refused: `LEDGER_DEFECT` | F (arch §4.1 rules 1, 4) |
| EL-3 | `levels` has `entry_ref`, `stop` and `targets[0].price`, on the correct sides for the direction | run refused: `LEDGER_DEFECT` | F (arch §5.2) |
| EL-4 | The decision instant `C = t` lies in the development period | `excluded: OUT_OF_PERIOD` | F (lq-0.2 §5: a trade belongs to the period of its decision instant) |
| EL-5 | Recomputing the risk view at `C` with `engine/risk.py` reproduces the assessment's recorded `risk` entry exactly (room, stop distance, checks passed) | run refused: `RISK_MISMATCH` | D (cross-check, not a new rule) |
| EL-6 | The eligible open (§5) lies before the development end | `excluded: ENTRY_AFTER_PERIOD_END` | D (G-15) |

**Records after ACTIONABLE are ignored.** That covers `*.ENTRY_PENDING` stays and later terminal codes such as
`sr.ZONE_INVALIDATED` and `bo.LIFETIME_EXPIRED`. After `TRIGGERED` the module's conditions no longer apply (sr §6.5,
bo §6.5: "after entry the simulator governs exits"). For a blocked or cancelled SETUP they are ignored too (G-2).

---

## 4 · Books and the gates at `C`

### 4.1 Books (arch U7, F)

| Book | Members | Purpose |
|---|---|---|
| `book:sweep_reclaim` | sr SETUPs only | The module record. A bo trade never blocks an sr SETUP (bo §11). |
| `book:breakout_retest` | bo SETUPs only | The module record |
| `book:combined` | both, one position across modules | A separate report (U7), never a module record |
| `baseline:mirror:<module>` | §10.6, if G-24 is approved | Baseline only |

Each book holds **one position at a time** (lq-0.1 §4 "Positions", F) and keeps its own daily counters (§7).

### 4.2 Processing order (D; G-3)

SETUPs are processed in increasing `C`. At one `C`, they are processed in the order of the assessment's recorded
`ranked` list at `C`, which is `eng-0.2`'s rank. The candidate id is the fallback for any SETUP missing from that list.

- Evidence: one same-module, same-instant tie exists in development. At 2026-03-30 13:39 UTC, bo `2ba8090bdbdc7547`
  and `38703d2d3e493c8b` have identical levels and identical rank keys, and the id breaks the tie.
- No two different-module SETUPs share an instant, so the combined book has no such case in development.

Each SETUP is resolved completely before the next: its gates, its entry, and, if triggered, its whole path to exit.
Exits never depend on later SETUPs, so this order is causal (§11.3).

### 4.3 Gates, in this order (all are WAIT-kind blocks, never trades or losses)

Every applicable code is recorded. The first one is the primary code. A gate reads only information known by `C`
(§11.3).

| # | Gate | Condition (long; mirror for short) | Code | Tag |
|---|---|---|---|---|
| B-1 | Session end | `eligible_open_at > W − max_hold`, where `W` is the start of the first closed window after `eligible_open_at`. **Equality is allowed** ("later than"). | `SESSION_END_NEAR` | F (lq-0.1 §1.11; lq-0.2 §1.11; sr §12, ST-4) |
| B-2 | Position | The book has a trade whose `exit_known_at > C` | `POSITION_OPEN` | F (lq-0.1 §4), D (`exit_known_at`, §6.4) |
| B-3 | Daily limit | Entries already triggered in this book's trading day ≥ 4, **or** realised R in this book's trading day ≤ −3 | `DAILY_LIMIT` | F (A3), G-5 (basis) |

- **Trading day** is `calendar.trading_day(eligible_open_at)` (18:00 → 17:00 NY, lq-0.2 §0.2). A trade can never span
  a closure (§6), so its entry and exit share a trading day.
- **`W` (D; G-4).** `SessionCalendar.session_end_before` was never implemented (arch §15 deviation). Adding it to
  `instrument/` would break the P3-freeze guard. So the simulator finds `W` itself, with the existing
  `calendar.closed(t)` stepped minute by minute from `eligible_open_at`. This is deterministic and uses no new
  calendar behaviour.
- **Structural evidence (timing only, not an outcome).** Two development SETUPs have an eligible open after
  `W − 3 h`: sr `845d5fe9` (Thu 2026-05-07, eligible open 14:28 NY) and bo `a76fc5ba` (Wed 2026-03-25, 15:52 NY). Both
  will be `SESSION_END_NEAR`.
- **A block is final for that SETUP in that book (G-2).** sr O-17 says a blocked SETUP "is not consumed; it stays
  `zone_set`, and a later confirming candle inside the timeout may produce the SETUP". Over a frozen `eng-0.2` ledger
  that is impossible without re-detecting module conditions, which is forbidden (arch F8; arch §2 rule 3). The
  SESSION_END_NEAR cases cannot retry anyway: every later eligible open before the closure is also too late, and both
  candidates' windows end before the reopen. So only `POSITION_OPEN` and `DAILY_LIMIT` blocks are affected, and how
  many depends on outcomes. P6 reports them by code.

---

## 5 · Entry: availability, eligible open, pre-entry path, recheck

All of this is lq-0.1 §3.1 (corrected 2026-10-13), sr §6.2 and bo §6.2. It is engine-owned in the architecture and
simulator-owned under G-1.

| # | Step | Rule | Code if it fails | Tag |
|---|---|---|---|---|
| E-1 | Availability | `A = C + D`, with `D` = 20 s | — | F |
| E-2 | Eligible bar `E` | The first 1M session entry with `opened_at ≥ A` (inclusive). With `D = 20 s` it is the bar opening at `C + 1 min`, and it must be an open-market minute. | — | F (§3.1 items 3; lq-0.2 §2) |
| E-3 | Pre-entry bar `P` | The 1M bar opening at `C` (it closes at `C + 1 min`). Its intrabar path is unknown, so its whole range counts. | — | F (§3.1 item 6) |
| E-4 | `P` missing or invalid | Its range cannot be checked | `CANCELLED ENTRY_BAR_MISSING`, `bar: "pre_entry"` | G-9 |
| E-5 | `P` reached the stop | `P.low ≤ stop` | `CANCELLED STOP_HIT_BEFORE_ENTRY` | F |
| E-6 | `P` reached the target | `P.high ≥ target` | `CANCELLED TARGET_TAKEN_BEFORE_ENTRY`; the target is not re-selected | F |
| E-7 | Both E-5 and E-6 | — | `STOP_HIT_BEFORE_ENTRY` primary, both recorded | G-7 (adverse-first) |
| E-8 | `E` missing or invalid | — | `CANCELLED ENTRY_BAR_MISSING`, `bar: "eligible"`; never moved to a later bar | F (§3.1 item 5) |
| E-9 | `E` opens at or beyond the stop or target | `E.open ≤ stop` → `STOP_HIT_BEFORE_ENTRY`; `E.open ≥ target` → `TARGET_TAKEN_BEFORE_ENTRY` | CANCELLED | G-8 |
| E-10 | Recheck at `E.open` | `room' = target − E.open` and `sd' = E.open − stop`. (a) `room' ≥ 10.00`, else `ENTRY_ROOM_LOST`; (b) `sd' ≥ 0.25 × ATR(15M)`, else `ENTRY_STOP_TOO_TIGHT`; (c) `room' ≥ 1.5 × sd'`, exact decimals and gross, else `ENTRY_RR_LOST`. All failures are recorded; the primary is the first in the order a, b, c. | CANCELLED | F (rules, §3.1 item 7), G-10 (precedence) |
| E-11 | ATR(15M) for E-10(b) | ATR through the last completed 15M bar with `closes_at ≤ C` (sr O-11). No 15M bar closes in `(C, E.opened_at]`, so the value at `C` is the value at `E`. Computed with the existing `state/indicators.atr_through` and checked against the value printed in the ledger's `stop_sanity` detail at `C` (a mismatch refuses the run). | — | F (O-11), G-11 (source) |
| E-12 | TRIGGERED | `entry_at = E.opened_at`, `entry_price = E.open` (model price, before slippage), `1R = sd'`. The stop and target are the levels at `C` and stay fixed. `room_at_fill = room'` is reported. | — | F (§3.1 item 8; §1.10 "after entry the target is fixed"; P24) |

- **Arithmetic** is `engine/risk.py`'s, applied with `entry_ref = E.open`. It maps `RISK.TARGET_TOO_CLOSE` →
  `ENTRY_ROOM_LOST`, `RISK.STOP_TOO_TIGHT` → `ENTRY_STOP_TOO_TIGHT` and `RISK.RR_TOO_LOW` → `ENTRY_RR_LOST`. This is a
  read-only import, so the engine and the simulator cannot disagree on a check.
- **CANCELLED consumes the context.** sr §11 says so explicitly. In the frozen ledger the candidate is already used,
  so nothing can reseed it. Cancelled entries are counted by code. They are never a trade, a WAIT or a loss
  (§3.1 item 8, F).
- **`D` sensitivity is degenerate.** For any `0 < D ≤ 60 s` the eligible bar is the same (§3.1 item 3). The
  lq-0.1 S row `D = 60 s` therefore gives identical entries by construction. P6 states this and runs no separate row
  for it (§12).

---

## 6 · Position path, exits and unresolved outcomes

### 6.1 Walk (lq-0.1 §4, F)

The simulator walks consecutive 1M session entries from `E` inclusive. Each bar is evaluated in the fixed order below
and the **first** rule that fires ends the trade. The rules are written for a long; mirror every comparison for a
short.

| Order | Rule | Exit price | `exit_reason` / flags | Tag |
|---|---|---|---|---|
| 1 | The next bar would open at or after the development end | none; mark = close of the last bar walked | `UNRESOLVED PERIOD_END` | G-15 |
| 2 | The bar is missing or invalid (an lq-0.2 reset) | none; mark = close of the last valid bar walked | `UNRESOLVED DATA_GAP` | F (§4 "Unresolved") |
| 3 | No further bar in the data | mark = last close | `UNRESOLVED END_OF_DATA` | F |
| 4 | `open ≤ stop` | the bar's open | `stop`, `gap_fill = true` | F (§4 "Stop gap") |
| 5 | `open ≥ target` | **the target price**, not the better open | `target`, `gap_through_target = true` | G-13 |
| 6 | The bar is the last open-market minute before a closed window | the bar's open; its range is not walked | `session_close` | F (lq-0.1 §1.11 "at the open of the last 1M bar before the window"), G-14 |
| 7 | `low ≤ stop` and `high ≥ target` | the stop fill price (§6.2) | `stop`, `ambiguous = true` | F (adverse-first) |
| 8 | `low ≤ stop` | the stop fill price (§6.2) | `stop` | F |
| 9 | `high ≥ target` (S: `high ≥ target + 0.10`) | the target price (touch fill) | `target` | F |
| 10 | The bar is the 180th session entry from `E` inclusive (3 h) | the bar's close | `time` | F (§4 "Max hold"; lq-0.2 §2 "never across a closure") |

Notes:
- **The entry bar** is walked from its open, adverse first (F). Its open is the entry price, so rules 4 and 5 cannot
  fire on it after a passed recheck.
- **The closure boundary (G-14).** A trade can reach the last bar before a closure only when its entry is exactly at
  `W − max_hold`, the equality B-1 allows. Its 180th bar is then the 16:59 NY bar, so rule 6 (exit at the open) fires
  before rule 10 (exit at the close): the earlier event wins. If that bar also gaps through the stop or target,
  rules 4 and 5 run first. The price is the same open for a gap stop; only the label differs.
- **Trades never span a closure.** B-1 plus max hold guarantees it. A trade that would cross one is a defect, and the
  run is refused.

### 6.2 Fill prices

| Fill | Model price | Tag |
|---|---|---|
| Entry | `E.open` | F |
| Stop, no gap | **G-12.** Recommended: the stop rounded to the tick in the adverse direction (long: down; short: up). The trigger is unchanged, because bars trade on the 0.01 grid, so `low ≤ stop` already means a print at or below `floor_tick(stop)`. `1R` stays the exact `sd'` (§5 E-12). Evidence: 44 of 45 development stops are off the tick grid, each with 24 decimal places, e.g. `5124.960447561309819621232115`, because the buffer is ATR-relative. Every entry reference and target is on the grid. | G-12 |
| Stop, gap | `open` | F |
| Target | the target price (all targets in the run are on the tick grid) | F |
| Time | the close of the 180th bar | F |
| Session close | the open of the last bar before the window | F |
| Unresolved | none (a mark, not a fill) | F |

### 6.3 Path statistics (G-16)

- **MFE** = the maximum of (`high − entry_price`) and **MAE** = the maximum of (`entry_price − low`), over the bars
  from `E` to the exit bar inclusive (for a long).
  - For a `session_close` exit only the exit bar's open counts.
  - Both are reported in points and in R.
  - Both are flagged "intrabar order unknown": MFE on a stop bar may come from after the stop.
- Also reported: `bars_held`.

### 6.4 When a trade's exit is known (D)

`exit_known_at` = the close of the exit bar, for every exit including gap fills and session closes. For an unresolved
trade it is the mark time.

Live minutes settle 20 s after their close (`live/feed.py`), and `A = C + 20 s`. So an exit inside the bar that opens
at `C` is not known at `A`, and B-2 counts the position as open. That is the conservative and causal choice.

**An unresolved trade releases the book at its mark time and adds 0 to realised R (G-6).** In development this cannot
happen: there are 0 missing open-market minutes after the cut (DQ-2). It is specified and tested anyway.

---

## 7 · Daily risk limits (lq-0.1 §4 A3, F; basis G-5)

- **Scope:** per book and per trading day (§4.3). The S row "none" disables both limits. It does not disable
  `POSITION_OPEN` or `SESSION_END_NEAR`, which are not risk limits (lq-0.1 §4 "Positions", §1.11).
- **Entries:** the count of TRIGGERED trades in the trading day. Cancelled, blocked and excluded SETUPs do not count
  (§3.1 item 8: "cancelled entries are not trades").
- **Realised R:** the sum of the R of this book's trades in the trading day with `exit_known_at ≤ C`. Unresolved
  trades add 0 (G-6).
- **Threshold:** blocked when realised R ≤ −3. **Recommended basis (G-5): gross R.**
  - With gross R, the set of trades is the same in every cost row, so the cost rows measure cost alone and the
    break-even slippage of §10.5 is exact.
  - The alternative is per-row net R, which gives a different trade set per row.

---

## 8 · Records emitted

**Files (D; G-29):** `storage/bot-sentinel/research/p6_<plan_hash>/` holds `plan.json` (the hashed plan, §11.1),
`sim.jsonl`, `metrics.json` and `manifest.json` (the identities of every input and output file). Wall-clock duration
goes in `timing.json`, which is outside every hash. Every file is written once, as a temp file published with
`os.link`, as the verdict files are (arch §18). An existing directory refuses the run.

### 8.1 `sim.jsonl` — exactly one record per (book, SETUP)

Common fields, in every record:

| Field | Content |
|---|---|
| `type` | `"sim"` |
| `kind` | `excluded` · `blocked` · `cancelled` · `trade` · `unresolved` |
| `book` | §4.1 |
| `sim_version`, `plan_hash` | `sim-0.1`, §11.1 |
| `candidate`, `module`, `params_hash`, `direction` | from the ledger's candidate record |
| `ledger_run`, `ledger_seq` | `p4_fbb36b5102a1`, and the seq of the ACTIONABLE transition (provenance) |
| `C`, `A`, `eligible_open_at` | UTC ISO strings |
| `rank_position_at_C`, `same_instant_setups` | from the assessment at `C` (§4.2) |
| `levels_at_C` | `entry_ref`, `stop`, `stop_basis`, `target`, `target_basis` (fact id), `expires_at`, verbatim |
| `risk_at_C` | room, stop distance, `rr_gross`, the checks, exactly as recorded |
| `decision_fact_ids` | the fact ids in the ACTIONABLE transition's evidence (lq-0.1 §4 "all decision fact ids") |
| `trading_day`, `subperiod` | §4.3, §10.7 |
| `labels` | setup class (from `against.htf_class` inputs at `C`), context type (sr: sweep / POI / confluence; bo: anchor kind), anchor and target timeframes. Copied from the ledger, never recomputed. |
| `codes` | every applicable code, primary first (empty for a trade) |

Additional fields by kind:

| `kind` | Additional fields |
|---|---|
| `excluded` | `codes` (§3) |
| `blocked` | `codes` (§4.3), plus `blocking_trade` (the open trade's candidate id) or `day_entries` / `day_realised_r` |
| `cancelled` | `codes` (§5), `bar` (`pre_entry` / `eligible`), `pre_entry_bar` OHLC, `eligible_open`, and the `recheck` block (`room'`, `sd'`, `atr_15m`, the checks with exact values) when it was reached |
| `trade` | `entry {at, price}`, `one_r`, `room_at_fill`, `recheck {…}`, `exit {at_bar_open, known_at, price, reason, ambiguous, gap_fill, gap_through_target}`, `bars_held`, `mfe {points, r}`, `mae {points, r}`, `gross {points, r}`, `fees {<model>: {entry, exit}}`, `unknown_costs {spread: null, funding: null}`, `rows` (below) |
| `unresolved` | everything a trade has up to the last bar walked, `reason` (`DATA_GAP` / `PERIOD_END` / `END_OF_DATA`), `mark {at, price}`, `mark_gross {points, r}`. **No net rows count** in any metric. |

`rows` holds one object per (fee model × slippage row):
`{fee_model, slippage_per_fill, market_fills, fees_points, slippage_points, net_points, net_r, outcome}`, where
`outcome` is `win` / `loss` / `breakeven` (§10.2).

### 8.2 `metrics.json`

For each book, cost row and slice (§10): the counts, formulas' inputs and results, the reconciliation block (§10.8),
the S-row results (§12), and a copy of the P4 run's decision-instant counts (WAIT / WATCH / SETUP and UNEVALUABLE by
reason). That copy is taken from `summary.json` by reference, not recomputed.

---

## 9 · Cost model

### 9.1 What is confirmed, what is not

| Component | Value | Status | Source |
|---|---|---|---|
| Exchange fee | 0.01% of notional per fill (`coindcx-fee-1`) | **Confirmed by the trader** | lq-0.1 §4; Stage 0 §1.1; `instrument/coindcx_xau.FEES` |
| Exchange fee, alternative | 0.0118% per fill (`coindcx-fee-gst-1`): the listed `maker = taker = 0.0118%`, read as 0.01% + 18% GST | **Unconfirmed.** Reported in its own rows, never in place of the base. | same |
| Slippage | 0.00 / 0.10 / 0.25 / 0.50 points per market fill | **Assumed** (P33). No bid/ask history exists. | lq-0.1 §4; Stage 0 §2 item 5 |
| Spread | — | **Unknown**, recorded as `null` and never read as 0. One minute of order-book samples (0.01) is not a distribution. | `04_D7_…`; arch §11.1; `CostComponent.points = None` |
| Funding | — | **Unknown and unmodelled (G-18).** `B-XAU_USDT` is a perpetual (`kind perpetual`), and the ticker carries `fr` / `efr`. No approved document models funding, and no historical funding series exists in the archive. Recorded as `null`. | `04_D7_…` |
| Contract multiplier | `None` (`unit_contract_value 1.0`, not reconciled with a fill) | **Unverified.** So there is no currency P&L, no leverage and no position size. | lq-0.1 §4 "Sizing"; arch §6 |

### 9.2 Calculation (per trade, per fee model `f`, per slippage row `s`)

| Quantity | Formula | Tag |
|---|---|---|
| `dir` | +1 long, −1 short | — |
| `gross_points` | `(exit_price − entry_price) × dir` | F |
| `fee_entry`, `fee_exit` | `rate_f × model fill price`, in points per unit; the model price is before slippage | F (rate), D (price basis; G-17) |
| `market_fills` | 1 (entry) + 1 if the exit is `stop` (with or without gap), `time` or `session_close`; + 0 for `target` | F (lq-0.1 §4) |
| `slippage_points` | `s × market_fills`, always adverse | F |
| `net_points` | `gross_points − fee_entry − fee_exit − slippage_points` | F ("never merged": every term is its own field) |
| `gross_r`, `net_r` | `gross_points / 1R`, `net_points / 1R` | F (§4 "R multiple") |

**Why each fill gets its slippage** (lq-0.1 §4, F):
- **Entry:** a market order at the eligible open. The bar's open is a later price than a real fill (§3.1 item 4), but
  queue and depth are unknown, so it carries the row.
- **Stop:** a stop becomes a market order when touched, so it carries the row. A gap fill is already at the worse
  open and still carries the row, which is conservative.
- **Time and session close:** discretionary market exits.
- **Target:** a resting limit order fills at its price or better, so it has 0 in the base rows. Queue risk is covered
  by the S row "trade-through 0.10" (§6.1 rule 9), which changes the trigger, not the price.
- **Unresolved:** there is no fill, so there is no slippage. Its net rows are not used.

**Units and rounding (G-19):**
- Prices, fees and points are exact `Decimal`. Addition, subtraction and multiplication are exact.
- Division (R multiples, means, ratios) uses the engine's arithmetic context: Python's default `Decimal` context, 28
  significant digits, as `engine/risk.py` uses for `rr_gross`. The context is recorded in the plan.
- Records store full-precision strings. Every displayed value is **truncated, never rounded**, to 2 dp (arch §5.2; the
  CLAUDE.md bcmath rule).
- Nothing is in currency.

**Relation to the engine's `rr_net`.** The ledger's `rr_net` charges slippage on both fills, including a target exit,
as a deliberate conservative ranking input (arch §5.2). P6 outcomes charge 0 slippage on target exits, per lq-0.1 §4.
These are different quantities, and both are kept.

---

## 10 · Metrics and evaluation (development only; no verdict)

Notation:
- `S` = eligible SETUPs in the book. Then `X` excluded, `B` blocked, `K` cancelled, `T` triggered, `N` closed, `U`
  unresolved.
- Each closed trade `i` has, for row `r`: `g_i` (gross points), `f_i` (fees), `m_i` (market fills), `R_i` (1R) and
  `n_i,r` (net R).
- A denominator of 0 gives `n/a (n = 0)`. A metric is never hidden (CLAUDE.md "insufficient sample" rule).

### 10.1 Funnel

| Metric | Formula | Edge cases |
|---|---|---|
| Identities | `S = X + B + K + T` and `T = N + U`. By code: `B = Σ B_code` (primary code), `K = Σ K_code`, `N = Σ N_reason` | must hold exactly; a failure fails the run (§10.8) |
| Conversion | `T / (S − X)` | — |
| Block share | `B / (S − X)`, by primary code; every code is also counted as "applicable" | — |
| Cancel share | `K / (S − X − B)` (entries attempted) | — |
| Exit mix | counts per `exit_reason`; `ambiguous`, `gap_fill` and `gap_through_target` counts | ambiguous trades are reported, not excluded (§4) |

### 10.2 Outcomes (closed trades only; never unresolved)

| Metric | Formula | Edge cases |
|---|---|---|
| Classification per row | win `n_i,r > 0`, loss `< 0`, breakeven `= 0` exactly. Gross classification uses `g_i`. | G-22 |
| Win rate | `W_r / N` | `N = 0` → n/a |
| Average win / loss | the mean of `n_i,r` over wins / losses, in R and in points | no wins → n/a |
| R multiples | the sorted list of `n_i,r` (and `g_i / R_i`), with min and max | small n: the list is the evidence |

### 10.3 Expectancy

| Metric | Formula |
|---|---|
| Gross expectancy | `E_g = Σ (g_i / R_i) / N` (R); also `Σ g_i / N` (points) |
| Net expectancy per row | `E_r = Σ n_i,r / N` (R); also points |
| Profit factor per row | `Σ_{n>0} n_i,r / |Σ_{n<0} n_i,r|`. No losses → `undefined (no losing trade)`; no wins → 0. **Basis: R (recommended), with points also reported (G-21).** |
| Bootstrap interval | 90% interval of `E_r` for every row: resample the `N` closed trades with replacement, `B` times, with a seeded `random.Random` (stdlib). Percentile method, a deterministic seed in the plan (lq-0.1 §5: "the only randomness allowed"). **`B` and the method are G-23** (recommended: `B = 10,000`, percentile). |

### 10.4 Drawdown and streaks

- Order closed trades by (`exit_known_at`, `entry_at`, candidate id). Let `C_0 = 0` and `C_k = C_{k−1} + n_k,r`.
- `MDD_r = max_k (max_{j≤k} C_j − C_k)`, in R and in points. `C_0 = 0` counts as a peak, so an opening loss is a
  drawdown. The peak and trough trades are named.
- Maximum losing streak: consecutive losses in that order. A breakeven ends a streak (G-22).
- Every value is per row.

### 10.5 Cost sensitivity

- The table of `E_r`, `PF_r` and `MDD_r` over all rows (2 fee models × 4 slippage rows).
- **Break-even slippage per fill**, which is exact because net is linear in `s` once the trade set is fixed (needs
  G-5 gross basis):
  - points: `s*_pts = Σ (g_i − f_i) / Σ m_i`;
  - R: `s*_R = Σ ((g_i − f_i) / R_i) / Σ (m_i / R_i)`;
  - per fee model; `n/a` when `Σ m_i = 0`.
- Fee share: `Σ f_i / Σ |g_i|`, reported, never as a cut-off.

### 10.6 Baselines (lq-0.1 §5; arch §7.3)

| Baseline | Defined in | Status in P6 |
|---|---|---|
| **Mirror** (engine-supplied) | lq-0.1 §5: "the same entry times and stop/target distances in the opposite direction" | **Proposed in scope.** For each triggered trade: same `E` and entry price; stop and target reflected through the entry price using `sd'` and `room'`; the same exit rules and costs; no gates or recheck (it inherits the original's admission); `kind: "trade"` in book `baseline:mirror:<module>`. G-24 |
| Sweep-only (sr) | lq-0.1 §5 baseline 2; sr §12 | **Not designed.** It needs its own entry generation from facts: a new module or a straight-line generator, with its own spec. G-24 |
| Run-only (bo) | bo §12 | **Not designed**, as above. G-24 |
| Coach v1.0 | lq-0.1 §5 baseline 3, "context only" | **Out of scope.** Isolation forbids importing the coach. |

### 10.7 Breakdowns

Required by this task:
- **Module.** One book per module.
- **Direction.** Long / short.
- **Development subperiod (G-20).** Recommended: keep the lq-0.1 boundaries 2026-03-24 and 2026-05-09 IST. With
  D1's development start that gives `[02-19, 03-24)`, `[03-24, 05-09)` and `[05-09, 06-24)` IST, the first about
  5 weeks long. A trade belongs to the subperiod of its `C`.

Reported where the label exists in the ledger (lq-0.1 §5 "Breakdowns"; small cells are reported, never concluded
from):
- setup class (WITH_TREND / COUNTERTREND / TRANSITION);
- context type (`CTX_SWEEP` / `CTX_POI` / confluence; bo anchor kind);
- anchor and target timeframe;
- the 4H state.

Not in P6:
- **The ATR(4H) tercile regime split.** It needs a new derived computation; deferred unless approved.
- **Session (Asia / London / New York).** lq-0.1 gives no hours, and `sess-0.1` is a display overlay with overlapping
  local-zone windows (`11_LIVE_VIEWER.md` §8). G-26.

Every slice reports `n` beside every number. The slices of each breakdown sum to the book total, which is checked.

### 10.8 Reconciliation (a run fails if any identity fails)

- **Per trade and row:** `gross_points − fee_entry − fee_exit − slippage_points = net_points`, exactly, and
  `net_r = net_points / one_r`.
- **Per book:** the §10.1 identities. Every aggregate equals an independent recomputation from `sim.jsonl` alone,
  using a second function that shares no code with `metrics.py` (§14 SIM-ME-9).
- **Across files:**
  - every SETUP in the ledger appears exactly once in each module book and once in the combined book;
  - every trade's `ledger_seq` points to an ACTIONABLE transition;
  - the 45 SETUPs split exactly into sr 7 and bo 38.

### 10.9 What P6 does not do

- **No thresholds, no verdicts.** It gives no "promising", "rejected" or "inconclusive". The lq-0.1 §5 rejection
  and promotion criteria are approved and unchanged; they are applied in P7, not here.
- **Consequence, stated plainly.** Development has 7 sr and 38 bo SETUPs before any block or cancellation, and 2 are
  already structurally `SESSION_END_NEAR` (§4.3). Both modules therefore have **fewer than 50 development trades**,
  which lq-0.1 §5 classifies as *inconclusive* whatever the outcomes are. P6 can still measure mechanics, costs and
  descriptive outcomes. It cannot make either module promotable on this sample.
- **Before anything is quoted (G-27).** The O-2 measurement and the ST-3 / BT-3 oracle are required before P7
  reports any metric (arch §18). The recommendation is that P6's development numbers are labelled
  "development · provisional · not evidence" until both are done.

---

## 11 · Determinism and causal safety

### 11.1 The plan and its hash (lq-0.1 §5 "Freeze"; arch §7.3)

`plan.json` holds, as canonical JSON (sorted keys, no whitespace, decimals as strings):
- IN-1 … IN-13, with every hash;
- the books;
- the S rows (§12);
- the metric list and the slices;
- the bootstrap seed and `B`;
- the decimal context;
- the requirement IDs of §14.

`plan_hash = sha256(canonical plan)[:16]`. A run refuses when:
- the plan file differs from its hash;
- any input identity differs (ledger sha, summary, snapshot facts sha, dataset id, gated cache identity, `tzdata`,
  periods id, cost or risk versions);
- any plan period overlaps validation or holdout.

### 11.2 Versioning and immutability

- `sim-0.1` is immutable. A rule change is `sim-0.2` and a new run directory beside the old.
- Outputs are write-once (§8). The P4 runs, verdicts and snapshots are read-only, and their hashes are verified
  before and after a run.

### 11.3 Causal rules

| # | Rule | How it is enforced |
|---|---|---|
| CS-1 | **Gates use only what is known by `C`.** B-2 and B-3 read trades with `exit_known_at ≤ C` only. B-1 reads the calendar only. | Perturbation test SIM-DT-3 |
| CS-2 | **The entry uses `P` and `E` only, and only after the decision is logged.** They are the first bars after `C`, read for outcome measurement (arch §7.1). | Code path plus test |
| CS-3 | **Exits read bars forward from `E` only, to the exit or the period end.** | Sealed-read guard CS-4 |
| CS-4 | **Sealed periods.** The 1M source used by the simulator raises on any request for a bar with `opened_at ≥` the development end, the coach's `SealedPeriod` pattern (re-implemented, not imported). | Test SIM-IN-3 |
| CS-5 | **Chronological processing.** SETUPs are processed in `C` order (§4.2). No record depends on a later SETUP. | Test SIM-DT-2 |
| CS-6 | **Nothing is re-detected.** The simulator never imports `modules/`, `facts/`, `live/`, `store/`, `viewer/` or the coach. Allowed: `engine.contracts`, `engine.risk`, `instrument/`, `data/`, `state/indicators`, and `research/`. | AST test SIM-DT-6 |

### 11.4 Required determinism tests

- **Repeatability:** two runs on identical inputs give byte-identical `sim.jsonl`, `metrics.json` and `manifest.json`.
- **Truncation invariance:** for a deterministic list of cut times (inside a trade, between `C` and `E`, at an exit
  bar, at a session close), cut the 1M source at the cut.
  - Every record whose last-read bar closes ≤ cut must be identical.
  - A trade open at the cut becomes `UNRESOLVED END_OF_DATA`. It is never closed.
  - A SETUP whose `E` is beyond the cut is `ENTRY_BAR_MISSING`.
- **Future perturbation:**
  - replacing every bar after a trade's exit bar with arbitrary values changes nothing in that trade;
  - replacing every bar after `C` changes no gate decision at `C`.
- **Frozen artefacts:** the ledger sha, the three P4 summaries, the 90 verdict files, the snapshots and
  `test_zero_core_edits_…eng_0_2_engine` are unchanged and pass.

---

## 12 · Sensitivity rows (development only)

| Row | Changes | In P6? | Tag |
|---|---|---|---|
| Slippage 0.00 / 0.10 / 0.25 / 0.50 × fee 0.01% / 0.0118% | costs only (§9) | **Yes, required** | F |
| `D = 60 s` | nothing: the same eligible bar by construction (§5) | Stated, not run | F |
| Max hold 1.5 h / 4 h (A2) | exits; B-1's cutoff moves with it | Proposed | F (row), G-25 (scope) |
| Target trade-through 0.10 (§4) | rule 9 trigger | Proposed | F (row), G-25 |
| Risk limits none (A3) | B-3 disabled | Proposed | F (row), G-25 |
| Limit entry at the zone's near edge, valid 5 3M bars (P29 S) | entry model; sr only (bo has no zone) | **Not in P6**: needs a limit-fill model that no document defines | G-25 |
| Module S rows (stage windows, buffers, zone stop P30, target skip P23, …) | candidate decisions, so a new engine run with a new `params_hash` | **Not in P6**: each is a new research run, which this task excludes | G-25 |

Each S row is its own full result set (§10), labelled `S:<row>`. No S row is ever chosen as "the" result.

---

## 13 · Dependency decisions

| Dependency | Classification | Justification | Approval requested |
|---|---|---|---|
| **Module-level `UNEVALUABLE` engine channel** (arch §17 item 2, §20) | **Non-blocking for P6.** Required before P8 (shadow). For P7, a precondition check, not a build item. | P6 consumes SETUPs only. Data problems inside a trade are handled by the simulator's own codes (E-4, E-8, §6.1 rule 2). The development run has `module_unevaluable_instants = 0` (`summary.json`), so WAIT and UNEVALUABLE counts are already separable from the summary. Live data has gaps, so shadow needs the channel. Validation passed the gate at 0% unevaluable, so P7 only needs to check the validation run's counter is 0, and treat the channel as blocking if it is not. | Accept the classification |
| **Version-independent rank tie-break** (arch §19, §20) | **Non-blocking for P6 and P7.** Required before any cross-version comparison of trade lists. | P6 orders same-instant SETUPs by the recorded `eng-0.2` `ranked` list (G-3). That is reproducible from the frozen ledger. Development has 1 same-instant same-module tie (2026-03-30 13:39, identical levels, so identical trade economics; only the attribution between two candidate ids differs) and 0 cross-module ties. P7 compares modules at fixed versions, where the id tie-break is stable. | Approve G-3 |
| **Full independent SR/BO oracle (ST-3 / BT-3)** | **Non-blocking for building P6. Required before P7** (as decided 2026-10-15). | P6's input is the 45 SETUPs, each with an owner-accepted `correct` verdict, and bo's 437 candidates already matched an independent replay. But a missing or extra sr SETUP changes the trade set, so P7 needs the oracle. **Separately, P6 needs its own simulator oracle** (SIM-OR-1) as a P6 acceptance item, so that the simulator is not checked only against itself. | Accept; approve SIM-OR-1 as part of P6 |
| **O-2 alternative-rule scratch measurement** | **Non-blocking for P6. Required before P7** (decided 2026-10-15). | It changes no P6 input: the frozen run is authoritative, and O-2 Option A is kept. It measures how many of the 20 absorbed contexts would reach SETUP under another rule, which bears on interpreting P7 metrics, not on P6 mechanics. | Accept |
| **New, from this review: where TRIGGERED lives (G-1)** | **Blocking.** It must be decided before implementation. | It decides between a ledger consumer and `eng-0.3` (§1). | Approve G-1 |
| **New, from this review: blocked SETUPs are not retried (G-2)** | **Blocking.** | It is a documented deviation from approved sr O-17. | Approve G-2 |

---

## 14 · Acceptance criteria and test matrix

**Mode:** **A** = automated test in `tests/test_sentinel_sim_p6*.py` (proposed). **O** = owner review. Fixtures use
`tests/helpers.py` conventions: deterministic hand-built 1M series and hand-built ACTIONABLE records, no network, no
MySQL. The real-data checks run on the 45 SETUPs (≤ 2 days of bars each, in line with the owner's testing-scope rule
for XAU work).

| ID | Requirement | Positive test | Negative test | Boundary test | Evidence to pass | Mode |
|---|---|---|---|---|---|---|
| SIM-IN-1 | The input run and ledger identity are verified | correct sha → run proceeds | one byte changed in a copied ledger → `refused: LEDGER_SHA` | a rebuilt summary that differs only in `seconds` → accepted (that field is excluded from the identity; HANDOVER §0 step 3) | refusal message names the field | A |
| SIM-IN-2 | The plan hash refuses any changed input | same plan → same hash | change one slippage row, period, cost rate or `B` → new hash; an old-hash run dir is refused | key order or whitespace changes → same hash (canonical JSON) | hash table in the test | A |
| SIM-IN-3 | Validation and holdout stay sealed | development plan runs | a plan period touching 2026-06-24 IST → refused; any bar request ≥ dev end → `SealedPeriod` error | a bar opening at dev end − 1 min is readable; at dev end it is not | the guard raises in the test | A |
| SIM-EL-1 | Only ACTIONABLE transitions of planned modules are eligible | 45 SETUPs found (sr 7, bo 38) | a WATCH-only candidate gives no record; an unplanned module gives `excluded` | a candidate with a second ACTIONABLE → `LEDGER_DEFECT` | counts equal `summary.json` | A |
| SIM-EL-2 | The risk at `C` reproduces the engine exactly | all 45 match | altered levels in a fixture → `RISK_MISMATCH` | stop sanity at exact equality passes (`≥`) | per-SETUP comparison table | A |
| SIM-BK-1 | Module books are independent | an sr SETUP during an open bo trade enters in the sr book | the same SETUP in the combined book → `POSITION_OPEN` | — | fixture records | A |
| SIM-BK-2 | POSITION_OPEN is causal | an exit in a bar closing at `C` frees the book at `C` | an exit in the bar opening at `C` → still open → `POSITION_OPEN` | an exit at a gap open of the bar opening at `C` → still open (`exit_known_at` = close) | fixture records | A |
| SIM-BK-3 | Same-instant order follows the recorded rank | 2026-03-30 13:39 (real data): `2ba8090b` (rank 1) is resolved first; `38703d2d` is then `POSITION_OPEN` if it triggered, or cancelled with the same code if not (identical levels and bars) | a fixture where id order and rank order differ → the rank order wins | a SETUP missing from `ranked` → id fallback | real-data record pair; fixture | A |
| SIM-BK-4 | SESSION_END_NEAR boundary | eligible open at `W − 3h` → allowed | `W − 3h + 1 min` → blocked; `845d5fe9` and `a76fc5ba` → blocked (real) | DST weeks; Good Friday's Thursday closure; Friday 17:00 closure | fixture plus real records | A |
| SIM-BK-5 | DAILY_LIMIT | the 4th entry of a day is allowed | the 5th → blocked; after −3R realised → blocked | realised exactly −3.00 → blocked (inclusive, G-5); the limits reset at 18:00 NY; cancelled entries do not count | fixture day | A |
| SIM-BK-6 | Combined book: one position across modules | — | an sr SETUP during a bo trade → `POSITION_OPEN` | cross-module same instant → rank order | fixture | A |
| SIM-EN-1 | Eligible open | `C` 10:45:00 → `E` 10:46 (sr E1) | the bar opening at `C` is never the entry | `D = 60 s` → same `E` | golden record | A |
| SIM-EN-2 | Pre-entry stop / target | sr E9 → `STOP_HIT_BEFORE_ENTRY`; bo B10 → the same | `P` touches neither → continues | `P.low == stop` → hit; both touched → STOP primary, both codes recorded | golden records | A |
| SIM-EN-3 | Gap at the eligible open | `E.open ≤ stop` → `STOP_HIT_BEFORE_ENTRY` | `E.open` inside → recheck runs | `E.open == target` → `TARGET_TAKEN_BEFORE_ENTRY` | fixture | A |
| SIM-EN-4 | Missing bars | missing `E` → `ENTRY_BAR_MISSING (eligible)` | — | missing `P` → `ENTRY_BAR_MISSING (pre_entry)` | fixture | A |
| SIM-EN-5 | Recheck | sr E1 recheck passes: room 18.30, `sd'` 10.95, 18.30 ≥ 16.425 | sr E5 → `ENTRY_RR_LOST` (14.60 < 21.975) | room' exactly 10.00 → passes; several failures → all recorded, primary by order a, b, c | golden records | A |
| SIM-EN-6 | 1R and fixed levels | sr E1: `1R = 10.95`; bo B0: entry 4234.00, `1R = 4.10` | a re-selected target after entry → test fails | — | golden records | A |
| SIM-PX-1 | Adverse-first | stop and target in one bar → `stop`, `ambiguous` | — | the entry bar walked from its open | fixture | A |
| SIM-PX-2 | Stop gap | bar opens below stop → fill at open, `gap_fill` | open above stop → no gap fill | `open == stop` → gap fill at open | fixture | A |
| SIM-PX-3 | Target fills | touch → target price | `high == target − 0.01` → no fill | gap above target → fill at the target price, flagged; S row needs `target + 0.10` | fixture | A |
| SIM-PX-4 | Stop fill price (if G-12 approved) | long exact stop 5124.9604… → fill 5124.96 | short → rounded up | a stop already on the tick → unchanged | fixture | A |
| SIM-PX-5 | Max hold | the 180th bar → exit at its close, `time` | the 179th → continues | counted in session entries | fixture | A |
| SIM-PX-6 | Session close | the last bar before 17:00 NY → exit at its open | — | entry exactly `W − 3h`: session_close beats time; a gap stop on that bar → `stop` | fixture | A |
| SIM-PX-7 | Data gap → unresolved | a missing minute mid-trade → `UNRESOLVED DATA_GAP`, mark at the last close | it never counts as a win or loss | a gap at the exit-bar position → unresolved | fixture | A |
| SIM-PX-8 | Period end / end of data | an open trade at dev end → `PERIOD_END` | no bar ≥ dev end is read | a truncated source → `END_OF_DATA` | fixture plus guard | A |
| SIM-PX-9 | MFE / MAE | values over `E…exit` | the session-close bar's range is excluded | — | fixture | A |
| SIM-CO-1 | Fees | 0.0001 × price per fill, both models, exact | a merged single cost field → schema test fails | — | fixture | A |
| SIM-CO-2 | Slippage | entry and stop: `s` each; target: 0 | no slippage on an unresolved mark | gap stop: `s` added | fixture | A |
| SIM-CO-3 | Net identity and unknowns | gross − fees − slip = net exactly | spread or funding emitted as `0` → fails | — | every record | A |
| SIM-CO-4 | No currency | — | any currency, leverage or multiplier field → fails | — | schema test | A |
| SIM-CO-5 | Truncated display | 1.746 → `1.74` | — | negative −1.746 → `-1.74` (toward zero) | unit test | A |
| SIM-ME-1 | Funnel identities | identities hold on fixtures and real data | an injected missing record → run fails | `N = 0` → n/a | metrics block | A |
| SIM-ME-2 | Classification, win rate | fixture of known nets | — | `net == 0` → breakeven | unit test | A |
| SIM-ME-3 | Expectancy | gross and net, R and points | unresolved trades excluded | one trade | unit test | A |
| SIM-ME-4 | Profit factor | known case | no losses → undefined; no wins → 0 | — | unit test | A |
| SIM-ME-5 | Drawdown, streaks | known sequence | — | an opening loss is a drawdown; exit-time ties ordered by entry then id | unit test | A |
| SIM-ME-6 | Break-even slippage | `s*` equals the slippage at which recomputed net is 0 | — | `Σ m = 0` → n/a | unit test | A |
| SIM-ME-7 | Bootstrap | same seed → identical interval | another seed → recorded as a different plan | `N = 1` → degenerate interval reported with n | unit test | A |
| SIM-ME-8 | Breakdowns | slices sum to the total | — | an empty slice is shown with `n = 0` | unit test | A |
| SIM-ME-9 | Reconciliation | an independent recompute equals `metrics.json` | a mutated aggregate → fails | — | test output | A |
| SIM-ME-10 | No verdict language | — | the words "promoted", "rejected", "edge", "profitable", "probability" or "confidence" in output → fails (forbidden-vocabulary guard, as in the app's insight layer) | — | guard test | A |
| SIM-DT-1 | Repeatability | two runs → byte-identical files | — | — | sha comparison | A |
| SIM-DT-2 | Truncation invariance | records before the cut are identical | — | cuts between `C` and `E`, at an exit bar, at a session close | test | A |
| SIM-DT-3 | Future perturbation | after-exit and after-`C` perturbations change nothing they should not | — | — | test | A |
| SIM-DT-4 | Write-once outputs | a new run dir is created | an existing dir → refused; a partial write → nothing published | — | test | A |
| SIM-DT-5 | Frozen artefacts unchanged | ledger, summaries, 90 verdict files, snapshots, the core-freeze test | — | — | hashes before and after | A |
| SIM-DT-6 | Isolation | allowed imports only | importing `modules/`, `facts/`, `viewer/` or the coach → AST test fails | — | AST test | A |
| SIM-OR-1 | Independent simulator oracle | a straight-line implementation written only from lq-0.1 §3.1 / §4 and this spec, over the 45 real SETUPs, equals `sim.jsonl` record for record | any difference stops P6 sign-off | — | oracle report | A |
| SIM-OR-2 | Golden fixtures (the canonical P6 scenarios, G-28) | sr E1, E5, E9; bo B0, B10; plus one fixture per code in §4.3, §5 and §6.1 | — | — | fixture list | A |
| SIM-OW-1 | Owner spot-check | the owner, or a delegated reviewer, checks ~5 trade records against the chart in the existing viewer (entry bar, exit bar, prices) | a mismatch re-opens `sim-0.1` | — | review note | O |
| SIM-OW-2 | Owner acceptance of the gap decisions and the provisional label | — | — | — | the decision record in this doc | O |

---

## 15 · Scope and safety exclusions

P6 excludes:
- **Live trading, broker integration, credentials, order types and any order path.** TRIGGERED is simulated (arch §2
  rule 6, §11.3).
- **Changes to `eng-0.2`, `engine/`, `context/`, `instrument/` or `modules/`.** The P3-freeze guard must keep
  passing. This includes not adding `session_end_before` to the adapter (G-4).
- **Changes to the approved sr-0.2 / bo-0.2 behaviour,** or to any lq definition, snapshot, fact or regime row.
- **Changes to historical ledgers** (`p4_7450d0eebdb9`, `p4_5578c0e3c26b`, `p4_fbb36b5102a1`) or their summaries.
- **Changes to P5 verdict files.** P6 writes no verdict.
- **Validation and holdout evaluation,** and any read of their bars.
- **New research runs of the engine** (module S rows), new modules, baselines needing entry generation (sweep-only,
  run-only), and the coach baseline.
- **Schema changes.** Files first (U4); DDL is P10.
- **UI work.** A viewer overlay for trades is not in P6 (arch §11.3).
- **Unapproved architectural redesign:** OE-1, the database, LLM use.

---

## 16 · Gap and decision register

"Decide first" means the choice changes the architecture, the trade set or a P7 criterion. "Batch" means the
recommendation is a conservative default that can be approved together with the others.

| # | Topic | Conflict or silence | Options | Recommendation | Weight |
|---|---|---|---|---|---|
| G-1 | Where TRIGGERED / CANCELLED / CLOSED live | arch §4.1, §7.1, §16 (engine) vs the fixed `eng-0.2` baseline and the freeze guard | A. A ledger consumer (this spec). B. `eng-0.3` with engine-owned entries (new ledger, new run). | **A.** Equivalent for this run (§1 evidence). Re-assess as `eng-0.3` before P8, where live entry state is needed. | Decide first |
| G-2 | A blocked SETUP is not retried | sr O-17 (approved) vs a frozen ledger | A. Accept as a documented limitation and count it. B. `eng-0.3` with position-aware blocking. C. Re-detect in the simulator (forbidden, arch F8). | **A**, with the count reported in `metrics.json`. | Decide first |
| G-3 | Order of same-instant SETUPs | lq-0.1, arch silent for books | A. The recorded `eng-0.2` `ranked` order. B. A new P6 tie-break. C. Block both. | **A** (single source of truth; 1 case in development, identical levels) | Batch |
| G-4 | Computing the closure for SESSION_END_NEAR | arch §6 `session_end_before` not built (§15) | A. Simulator-local, over `calendar.closed`. B. Add it to `instrument/` (breaks the freeze guard). | **A** | Batch |
| G-5 | Daily −3R basis and equality | lq-0.1 A3 silent | A. Gross R, inclusive. B. Net R per cost row. | **A** (same trade set across rows; exact `s*`) | Decide first |
| G-6 | An unresolved trade and the book | lq-0.1 silent | Release at the mark time, 0 realised R | as stated (0 cases expected in development) | Batch |
| G-7 | `P` reaches both stop and target | §3.1 item 6 silent | STOP first (adverse-first) / TARGET first | **STOP first**, both recorded | Batch |
| G-8 | `E` opens at or beyond the stop or target | §3.1 item 7 says "caught by item 6", which is not literally true | A. Map to STOP_HIT / TARGET_TAKEN. B. Let the recheck codes fire. | **A** | Batch |
| G-9 | `P` missing | §3.1 item 5 covers `E` only | `ENTRY_BAR_MISSING` with `bar: pre_entry` / a new code | **the existing code with an attribute** (no new code) | Batch |
| G-10 | Recheck code precedence | §3.1 item 7 lists, does not rank | The item 7 order (room, stop sanity, RR) / the `risk.py` order | **The item 7 order**, all recorded | Batch |
| G-11 | ATR(15M) source at the recheck | not recorded as a field (only in a detail string) | Recompute with the existing function and cross-check the string / parse the string | **Recompute and cross-check** | Batch |
| G-12 | Stop fill price off the tick grid | lq-0.1 silent; 44 of 45 stops have 24 decimal places | A. Exact. B. Adverse tick rounding (1R stays exact). | **B** (a tradable price; ≤ 0.01 worse) | Decide first |
| G-13 | Gap through the target | lq-0.1 silent | Fill at the target / at the open | **At the target**, flagged | Batch |
| G-14 | The last bar before a closure | §1.11 (open) vs §4 max hold (close) | The earliest event wins; the open checks first | as stated | Batch |
| G-15 | A trade open at development end | lq-0.2 §5 "belongs to the period of its decision" vs the seal | A. `UNRESOLVED PERIOD_END`, no validation read. B. Walk into validation up to max hold. | **A** (0 cases in this run: no SETUP after 2026-06-17) | Decide first |
| G-16 | MFE / MAE definition | lq-0.1 names them, does not define them | as §6.3 | as stated | Batch |
| G-17 | Fee price basis | lq-0.1 "notional" | The model price before slippage / the slipped price | **Before slippage** (coach and `risk.py` convention; difference ≤ 0.00005 points) | Batch |
| G-18 | Funding on a perpetual | no document mentions it | Unknown, `null`, disclosed / model it | **Unknown and disclosed.** Modelling needs a sourced funding history and its own decision. | Decide first |
| G-19 | Arithmetic context | CLAUDE.md truncation rule vs the engine's default context | The engine's context, truncated display / a ROUND_DOWN context | **The engine's context** (identical to `risk.py`) | Batch |
| G-20 | Subperiod boundaries after D1 | lq-0.1 §5 used a 02-01 start | Keep 03-24 and 05-09 / three equal parts | **Keep** (unchanged by D1) | Batch |
| G-21 | Profit factor basis | lq-0.1 §5 (and its P7 criterion PF < 1.15) silent | R / points | **R**, points also shown | Decide first |
| G-22 | Breakeven class and streaks | silent | Exact zero = breakeven; ends a streak | as stated | Batch |
| G-23 | Bootstrap parameters | lq-0.1 §5 gives only "90%, seeded" | `B`, method | **`B = 10,000`, percentile, i.i.d. trades, stdlib `random.Random(seed)`** | Batch |
| G-24 | Baselines in P6 | lq-0.1 §5 requires them; sweep-only and run-only are undesigned | Mirror now; the others as a separate spec before P7 / all in P6 / none | **Mirror now; the others before P7** | Decide first |
| G-25 | Sensitivity scope | lq-0.1 ~22-row grid; this task excludes new research runs | §12 table | **Cost rows plus three simulator-only rows**; module rows as a separately authorised step before P7 | Decide first |
| G-26 | Session breakdown hours | lq-0.1 "by New York hours" undefined; `sess-0.1` is display-only and overlapping | Defer / adopt `sess-0.1` | **Defer** | Batch |
| G-27 | Status of P6 development numbers | arch §18: O-2 and the oracle are needed "before P7 reports any metric" | Label as provisional / withhold entirely | **Label "development · provisional · not evidence"** | Decide first |
| G-28 | No Sentinel canonical-scenarios document | the task lists one | The P6 fixture set (SIM-OR-2) becomes the canonical P6 scenarios | as stated | Batch |
| G-29 | Output location and Git tracking | arch §8.1 (research folder) | `research/p6_<plan_hash>/`; track the small files, gitignore none | as stated. Size is small: 45 SETUPs × 3 books, plus mirrors. | Batch |

---

## 17 · Decision record (owner, 2026-10-15)

**P6 `sim-0.1` is approved for implementation, strictly within this specification.**

The owner approved:
- every recommendation in `16_P6_READINESS_REVIEW.md`, including G-1, G-2, G-5, G-12, G-15, G-18, G-21, G-24, G-25
  and G-27;
- the remaining 19 gap defaults as documented in §16;
- by approving the readiness review, the §13 dependency classifications and the §14 test matrix.

`sim-0.1` is frozen from this point: any later rule change is `sim-0.2`. lq-0.1 … lq-0.5, sr-0.2, bo-0.2, `eng-0.2`
and the architecture text are not edited by these decisions.

### 17.1 "Decide first" items — approved

| # | Decision | Rationale |
|---|---|---|
| G-1 | P6 is a **read-only consumer** of the frozen ledger `p4_fbb36b5102a1`. TRIGGERED / CANCELLED / CLOSED live in P6's own records; no `eng-0.3`. Re-assess before P8. | Keeps the fixed `eng-0.2` baseline and the freeze guard. Measured equivalent for this run: 0 of 381 holds affected; 7 assessment labels only (§1). |
| G-2 | A SETUP blocked by `POSITION_OPEN` or `DAILY_LIMIT` is **final for that book**; it is not retried. A **P6-only owner decision**: the sr O-17 rule text is unchanged. The count is reported by code. | Retrying would mean re-detecting module conditions (arch F8). `SESSION_END_NEAR` blocks cannot retry anyway (§4.3). |
| G-5 | The daily −3R limit uses **gross R**, inclusive (≤ −3 blocks). | The same trade set in every cost row; exact break-even slippage (§10.5). |
| G-12 | A non-gap stop fills at the stop **rounded to the tick against the trade** (long down, short up). The trigger is unchanged; 1R stays exact. | A tradable price, never better than the level; at most 0.01 worse. |
| G-15 | A trade still open at the development end is `UNRESOLVED PERIOD_END`. **No validation bar is read.** | The seal holds absolutely; 0 cases in this run. |
| G-18 | **Funding is unknown**, recorded as `null`, disclosed, and not modelled. | No approved definition and no sourced history. |
| G-21 | **Profit factor in R**, with points also reported. | Consistent with R expectancy and drawdown. |
| G-24 | **Mirror baseline in P6.** Sweep-only and run-only need a separate spec before P7. | Mirror is a pure simulator transformation; the others need entry generation. |
| G-25 | **S rows in P6:** 2 fee models × 4 slippage rows, plus max hold 1.5 h / 4 h, target trade-through 0.10, and no risk limits. `D = 60 s` is stated, not run. Module S rows and the P29 limit-entry row are not in P6. | Simulator-only rows need no new engine run; this task excludes new research runs. |
| G-27 | P6 development numbers are labelled **"development · provisional · not evidence"** until the O-2 measurement and the ST-3 / BT-3 oracle are done. | arch §18: both are required before any reported metric. |

### 17.2 Batch defaults — approved as documented in §16

G-3, G-4, G-6, G-7, G-8, G-9, G-10, G-11, G-13, G-14, G-16, G-17, G-19, G-20, G-22, G-23, G-26, G-28 and G-29, each
with the recommendation in its §16 row. They are not restated here, to avoid a second text.

### 17.3 Consistency check before coding (2026-10-15)

Each approved decision was checked against `01_DEFINITIONS.md` (lq-0.1) and lq-0.2, sr-0.1 / sr-0.2,
bo-0.1 / bo-0.2, arch §4–§8 and §14–§20, and the authoritative run.

- **G-2 against sr O-17** is the only decision that departs from an approved rule's *behaviour*. The owner approved it
  explicitly as a P6-only limitation, so the sr text stays and the departure is disclosed in every metrics file.
- **G-1** departs from the architecture's *placement* of TRIGGERED (arch §4.1, §7.1). That is an owner decision under
  the fixed `eng-0.2` baseline, not a rule change.
- **No other material conflict exists.**
  - G-12 and G-13 define fill prices that lq-0.1 leaves open.
  - G-15 extends lq-0.1 §4 "Unresolved" with the seal.
  - G-5, G-21, G-22 and G-23 define what lq-0.1 names but does not define.

**Implementation clarifications** (no rule change; recorded so that nothing is implicit):

- **C-1. The S row "target trade-through 0.10"** applies to both target triggers: §6.1 rule 5 (a gap open) and rule 9
  (the touch). The target still fills at the target price. Applying it to only one would let a gap open fill where a
  touch would not, which is less conservative.
- **C-2. Each record carries a `variant`** (`base` or the S-row id). §8.1's "one record per (book, SETUP)" holds per
  variant.
- **C-3. The bootstrap** (G-23) runs for every book and cost row of the `base` variant. Each (book, row) gets its own
  `random.Random`, seeded from `sha256(plan seed, book, row)`.
  - Percentile bounds: the sorted means at indices `floor(0.05·B)` and `ceil(0.95·B) − 1`.
  - S variants report no interval.
- **C-4. The 1M and 15M series** are built only from bars opening before the development end.
  - The existing cache loader reads the raw file whole, as the P4 replay did. Bars at or after the end are discarded
    immediately after loading, so no simulator structure or function ever receives one.
  - The guard of §11.3 CS-4 also refuses any request at or after the end.
- **C-5. The sr context type** (`sweep` / `poi`) is the candidate's seed phase: `take` = the sweep path S1;
  `context_confirmed` = the POI path S2 (sr §5.1). An O-2 confluence context has no separate label in the ledger at
  the SETUP, so **confluence is not broken down in P6.**
- **C-6. The target and sr anchor timeframes** are read from the lq-0.5 snapshot by fact id: a lookup, never a
  recomputation.
- **C-7. An exit at a bar's open** (rules 4, 5 and 6) ends the trade at that open, so that bar adds only its open to
  MFE / MAE. §6.3 states this for `session_close`; it applies equally to the gap exits.
- **C-8. Every record carries `reads_until`:** the close of the last 1M bar it read (`C` for a blocked or excluded
  SETUP). It is an audit field, used by the truncation test (SIM-DT-2).
- **C-9. EL-1 `MODULE_NOT_IN_PLAN`** is recorded at run level (`metrics.json` → `excluded_not_in_plan`), because such
  a SETUP has no book. None exist in the authoritative run.

---

## 18 · P6 implementation record (2026-10-15, office)

`sim-0.1` is built and run over the development period. **The metrics are provisional:** "development · provisional
· not evidence" (G-27). Nothing in `engine/`, `context/`, `instrument/` or `modules/`, and no fact, snapshot, ledger,
P4 summary, verdict or review file, was changed. No Git operation was performed.

### 18.1 Files (all new)

| File | Content |
|---|---|
| `research/simulate.py` | The simulator: `Setup`, `Variant` (base + 4 S rows), `Minutes` (sealed 1M series), `Simulator` (gates B-1…B-3, entry E-1…E-12, walk rules 1–10, costs, mirror) |
| `research/plan.py` | Plan constants, `build`, `plan_hash` (sha256[:16] of the canonical JSON), `verify` (refusals §11.1) |
| `research/metrics.py` | Funnel, outcomes per cost row, expectancy, profit factor, drawdown, streaks, break-even slippage, bootstrap, breakdowns, `reconcile` |
| `research/p6.py` | The driver: input verification, EL-1…EL-6, the run of every book × variant, cross-checks, the vocabulary guard, write-once publish |
| `tests/p6_oracle.py` | SIM-OR-1, an independent straight-line simulator. It shares only the calendar with `research/`. |
| `tests/test_sentinel_sim_p6.py` | 61 fixture tests (the §14 matrix on hand-built bars, including the sr E1 / E5 / E9 and bo B0 / B10 goldens) |
| `tests/test_sentinel_sim_p6_real.py` | 14 real-data tests: the oracle over all 5 variants and 5 books, its sensitivity, reconciliation, the seal, repeatability, the plan hash, frozen artefacts |

### 18.2 The run

```
bots\.venv\Scripts\python.exe -I -u -c "import sys, runpy; sys.path.insert(0, r'E:/laragon/www/tradegenome'); sys.argv=['p6']; runpy.run_module('bots.tradegenome_sentinel.research.p6', run_name='__main__')"
```

The run took about 25 s. It wrote `storage/bot-sentinel/research/p6_682c7a465b785170/`:

| Item | Value |
|---|---|
| `plan_hash` | `682c7a465b785170` |
| `plan.json` | `3923b143a8165c3b487ced3e8da402899073eeba08c4b26866894dfd712615ca` |
| `sim.jsonl` | `5f51a89312451fc0d773ae5987de4cbe3329fb4c85cc2a49192435112df21d6c` (641 records) |
| `metrics.json` | `113c07f76bb5f62b75704795484657243e42d4dcbf7330f6f81ef74b41cd2024` |
| `manifest.json` | `48deb1835ee606f362212a13e1c54c98f056bf4834bf8734f91214b0a9c113cb` |
| Input ledger | `p4_fbb36b5102a1`, `232fc39c…7f4345` (verified before and after) |
| Frozen artefacts | 129 files (3 P4 ledgers and summaries, the snapshot, every review and verdict file), identical before and after |
| Re-run into the same directory | refused (`FileExistsError`) |

### 18.3 Reconciliation (base variant)

| Book | SETUPs | Blocked | Cancelled | Triggered | Closed | Unresolved | Exits |
|---|---|---|---|---|---|---|---|
| sweep_reclaim | 7 | 1 (`SESSION_END_NEAR`) | 0 | 6 | 6 | 0 | stop 3, time 3 |
| breakout_retest | 38 | 3 (`POSITION_OPEN` 2, `SESSION_END_NEAR` 1) | 3 (`STOP_HIT_BEFORE_ENTRY` 2, `ENTRY_RR_LOST` 1) | 32 | 32 | 0 | stop 24, target 3, time 5 |
| combined | 45 | 4 (`POSITION_OPEN` 2, `SESSION_END_NEAR` 2) | 3 | 38 | 38 | 0 | stop 27, target 3, time 8 |

Every §10.1 identity holds, and every per-trade net identity holds exactly. The cross-file checks pass: every SETUP
appears once per module book and once in the combined book; every record points to an ACTIONABLE transition; the split
is 7 / 38. There were 0 ambiguous bars, 0 gap fills, 0 unresolved trades and 0 excluded SETUPs. The vocabulary guard
reports 0 hits.

**G-2 consequence:** 2 bo SETUPs were blocked by `POSITION_OPEN` and are not retried.

### 18.4 Tests

| Suite | Result |
|---|---|
| Sentinel Python | **461 passed** in 9 min 45 s: the 373 baseline, the 75 new P6 tests, and 13 `test_sentinel_viewer_nearby.py` tests belonging to a concurrent session's uncommitted viewer work |
| PHP Sentinel | **13 passed** |

### 18.5 Not done or open

- ~~**SIM-OW-1, the owner's spot-check of ~5 trade records against the chart.**~~ **Closed 2026-10-15 with a
  documented limitation; see §18.6.** (A viewer-only P6 Trade Review panel was added later for this check;
  `11_LIVE_VIEWER.md` §11.)
- **Before any number is quoted (G-27):** the O-2 scratch measurement and the ST-3 / BT-3 module oracle.
- **The sweep-only and run-only baselines** need a separate spec (G-24).
- **The module-parameter S rows and the P29 limit-entry row** are not in P6 (G-25).
- **Before P8:** G-1 (`eng-0.3`) and the module-level UNEVALUABLE channel.
- **`HANDOVER.md` and `todo.md` are not updated** by this record.

### 18.6 SIM-OW-1 closure (owner decision, 2026-10-15)

**Owner decision: SIM-OW-1 is closed as an owner-reviewed mechanics check, with a documented limitation.** This
decision is not acceptance of P6 as a whole, and it does not authorise P7.

**Basis:** the owner's review records plus Claude's read-only audit of them.

| Trade | Module, exit | Latest owner result |
|---|---|---|
| `0231caf3e4addb45` | sr, time | **Pass** |
| `77b7bf87dd0797ea` | sr, stop | **Unable to verify** |
| `605d467449395610` | bo, target | **Pass** |
| `2ba8090bdbdc7547` | bo, stop | **Unable to verify** |
| `f43e31f631d68181` | bo, time | **Pass** |

- **Totals:** 3 Pass, 2 Unable to verify, 0 Discrepancy, 0 Missing. All five trades have saved review records.
- **History:** 8 append-only files in `storage/bot-sentinel/p6-reviews/p6_682c7a465b785170/`. Every file names run
  `p6_682c7a465b785170` and plan hash `682c7a465b785170`. The files are preserved as written: none is edited,
  deleted or superseded by this closure.
- **Integrity at closure:** the P6 run files and the 129 frozen P4/P5 files (134 files in all) are byte-identical to
  their recorded hashes.

**Documented limitation: the two stop exits.**
- Both stop-exit records (`77b7bf87`, `2ba8090b`) state that they were checked against CoinDCX's 1M historical chart,
  that the entry and stop-touch sequence corroborate the P6 record, and that re-fetched CoinDCX candles agree.
- That is **same-vendor corroboration from repeated CoinDCX data**. They were **not** verified independently against a
  different market-data provider, and none was available.
- **Both results stay "Unable to verify".** This closure does not convert them to Pass.

**What this closure does not establish:**
- It does not prove that either strategy is profitable.
- It does not independently validate the underlying market feed.
- It does not accept P6. P6's overall acceptance is a separate owner decision, still pending.

**Still mandatory before P7:** the O-2 scratch measurement (`12_…` §18) and the full ST-3 / BT-3 independent module
oracle. The other open items in §18.5 are unchanged. The P6 results keep the label "development · provisional · not
evidence" (G-27).
