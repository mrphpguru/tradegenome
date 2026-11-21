# 14 · Module specification — `breakout_retest` `bo-0.1`

> **Removed 21 Nov 2026 (owner):** the P4 modules, the opportunity engine core, the P4 ledgers, the P6 simulation and the gold page's P4 candidate and P6 review panels are deleted from main (doc 81 §7). This document is kept as the record of that research.

Written 2026-10-14 (P1 of `12_OPPORTUNITY_ENGINE_ARCHITECTURE.md` §10). Status: **approved by the owner on
2026-10-14**: every recommended resolution in §15 is accepted, and so are the remaining D choices of §17.3 (approved
with the P3 authorisation). The decision record is §17. Documentation only. No code, schema, definition, snapshot, cache or review record was changed. P2 and later phases
are not authorised by this document.

- **Contract:** `12_OPPORTUNITY_ENGINE_ARCHITECTURE.md` ("arch") §3–§7.
- **Fact sources:** `01_DEFINITIONS.md` ("lq-0.1") §1.4–§1.5, §1.10, §3, §3.1, §4; `01_DEFINITIONS_LQ_0_2.md`
  ("lq-0.2") §1.5, §2, §3.3; `_LQ_0_4`; `01_DEFINITIONS_LQ_0_5.md` ("lq-0.5").
- **Companion:** `13_MODULE_SWEEP_RECLAIM_SR_0_1.md` ("sr-0.1"). This spec reuses its tag convention (§0), take-group
  identity (§11) and engine-wide rules (§12).

**Status of the rules.** No existing document specifies a breakout-and-retest strategy. lq-0.1 records a `run` only as
"evidence of continuation … never a reversal context" (§1.5). Therefore:
- every rule below that is not a fact-layer rule, an engine rule or the shared risk policy is **D**: a new design
  choice;
- where no existing document determined a number, §15 recommended a value. The owner approved those values on
  2026-10-14 (§17), and they are now in force for bo-0.1.

Recommended values reuse lq-0.1 numbers where an analogous rule exists, and say so. They are not new tuning.

---

## 0 · Tags and conventions

Tags (owner brief, 2026-10-14):
- **F** — inherited from an approved specification;
- **D** — new design choice needing approval;
- **S** — sensitivity, only under a registered plan.

Conventions: UTC unless marked; XAU-USDT price points (tick 0.01); "session entry" = lq-0.2 §0.3. Rule owners as in
sr-0.1 §0: module, risk policy, engine, fact layer, instrument.

---

## 1 · Identity

| Field | Value | Tag |
|---|---|---|
| `module_id` | `breakout_retest` | D (arch §3.1) |
| `version` | `bo-0.1`, immutable; any rule or default change → `bo-0.2` | D (arch) |
| `family` | Master plan 2.1(b), "breakout & retest"; owner decision D4; arch U5 (approved 2026-10-14) | F |
| Facts consumed | `lq-0.5` liquidity (= lq-0.4) and zones; `regime-0.2` (recorded only) | F |
| Instrument | `coindcx:B-XAU_USDT` | F |
| `params_hash` | over §10.1 (arch §3.1) | D (arch) |

---

## 2 · Purpose, hypothesis and exclusions

**Purpose.** Test a **continuation** hypothesis through the same engine, facts, costs, periods and risk policy as
sr-0.1, so the two can be compared fairly (master plan 2.3), and so the engine can be shown to need no change for a
second module (arch §13).

**Hypothesis** (a research hypothesis to be tested, never a claim):
- **Break and hold.** Inferred liquidity at an active 1H/4H swing level, a pool, or PDH/PDL is taken, and price holds
  beyond it for all three 15M judging closes (an lq-0.1 `run`).
- **Expected move.** Price may continue in the direction of the run.
- **Entry being tested.** Price returns to the broken level without a 15M close back through it, and a 3M candle then
  closes away from the level. That may offer a continuation entry, with:
  - a stop beyond the retest extreme;
  - a target at the next liquidity in the run direction.
- **Whether it survives costs** is for the lq-0.1 §5 discipline to decide.

**How a `run` differs from a `sweep`.** All three outcomes come from the same fact and the same take; bo-0.1 consumes
only `run`.

| Outcome of one take (fact layer, `facts/liquidity.py`) | Rule | Hypothesis family | Module |
|---|---|---|---|
| `sweep` | a 15M close back on the original side within `W = 3` | reversal toward opposing liquidity | `sweep_reclaim` |
| `run` | all `W = 3` judging 15M closes beyond the level | **continuation** | **`breakout_retest`** |
| `sweep` then `sweep_failed` | after a sweep, a 15M close beyond `sweep_extreme` (within 96 entries, lq-0.4) | two-sided trap resolution | `trap_sequence` (arch §4.3), **not** bo-0.1 |

- The fact layer emits **either** `sweep` **or** `run` for a take, never both.
- After `run` the level has no further lifecycle event: its state stays `run` (`facts/model.py`).
- bo-0.1's retest, hold and invalidation are therefore **as-of computations on bars**, never new facts. No fact builder
  is duplicated and no market fact is persisted (brief §4; arch F8).

**Explicitly excluded behaviours:**

| Excluded | Why |
|---|---|
| Entry at the take, during `W`, or at the run close (momentum entry) | A take is undecided until `W` ends (lq-0.1 §1.5, F). bo-0.1 tests the *retest* hypothesis only. |
| Breakouts of 15M/5M structure swings, or of FVG/OB zones | Anchors are 1H/4H liquidity facts only (§3). Other breakout kinds are other modules or versions. |
| Delayed breakouts after a sweep (`sweep_failed`) | `trap_sequence` (O-B8) |
| A second retest entry after an invalidation or expiry | One attempt per take group (arch §4.1 rule 5) |
| Regime, trend or range filters as gates | Recorded as counter-evidence only in bo-0.1 (O-B7) |
| Volume, spread, order-book inputs; limit entries; partials, trailing, break-even | As for sr-0.1 §2 (lq-0.1 §4, §7) |
| Any score, probability or confidence; any order | arch §5.3, §2 rule 6 |

---

## 3 · Inputs

### 3.1 Facts (existing; read through `MarketContext.at(t)`)

| Fact | Timeframes | Events read | Used for | Source |
|---|---|---|---|---|
| `liq.level`, `liq.pool` | 1H, 4H | `taken` (attribute `minute_utc`), `run`, `sweep`, `gap`, `pooled`, `expired` | anchor (§5.1), targets (§6.3) | lq-0.1 §1.4–§1.5; `facts/liquidity.py` |
| `liq.pdh`, `liq.pdl` | 1D | same | anchor, targets | same |
| `fvg`, `ob` | 1H, 4H | state at `t` (`active`, `touched`, `invalidated`, `mitigated`) | obstacle check (§8) | lq-0.5 §1 |

### 3.2 Bars and derived context

| Input | Read for | Provider (existing function) |
|---|---|---|
| 1M | retest detection, retest extreme | session series `upto(t)` |
| 3M | hold candle, entry reference | session series |
| 15M | invalidation closes | session series |
| ATR(5M) | stop buffer | `state/indicators.atr_through` |
| ATR(15M) | stop sanity (engine), recorded extension | `state/indicators.atr_through` |
| 4H / 1H structure state | recorded class (§8) | `state/structure` / regime rows |
| 15M / 1H regime label | recorded (§8) | `regime-0.2` rows |

### 3.3 Warm-up and evaluability (requirements declared to the engine)

| Code | Requirement | Source | Tag |
|---|---|---|---|
| `HTF_FACTS_INCOMPLETE_1H`, `HTF_FACTS_INCOMPLETE_4H` | ≥ 137 entries closed by `t` (anchor and target sets complete) | lq-0.2 §3.3 | F |
| `PREVIOUS_DAY_INCOMPLETE` | the previous trading day starts at or after `R` | lq-0.2 §3.3 | F |
| `ATR_WARMUP_5M` | ≥ 16 entries closed by `L` | lq-0.2 §3.3 | F |
| `ATR_WARMUP_15M` | ≥ 16 15M entries closed by `L` (stop sanity). lq-0.2 has no such code because `EMA_WARMUP_15M` (50 entries) implied it; bo-0.1 has no EMA. | lq-0.2 §3.3 (same rule shape) | D (code name) |
| `DATA_GAP`, `AFTER_DATA_GAP_RESET`, `PARITY_EXCLUDED`, `FLAT_DATA` | as sr-0.1 §3.4 | lq-0.1 §2.7; lq-0.2 §3.3 | F |
| 4H state unknown | **not a requirement.** The class is recorded as `unknown` (§8). | — | D (O-B7) |

`L` and `R` are as in lq-0.2 §3.3.

---

## 4 · Phases and the generic lifecycle

| # | Phase | Generic state (arch §4.1) | Meaning |
|---|---|---|---|
| 1 | `break` | `DETECTED` | An anchor is taken; the run or sweep is undecided. |
| 2 | `run_confirmed` | `DEVELOPING` | The anchor's `run` event is visible; waiting for a retest. |
| 3 | `retest` | `AWAITING_CONFIRMATION` | A 1M bar after the run has returned to the level, a target exists, and the levels are proposed. Only the hold candle is missing. |
| 4 | `hold` | `ACTIONABLE` | A hold candle closed at `C`, and the risk-policy checks passed. |

- This matches arch §4.2 exactly (`break → run_confirmed → retest → hold`).
- After phase 4, the engine alone moves the candidate to `TRIGGERED`, `CANCELLED` or `CLOSED` (arch §4.1; lq-0.1 §3.1,
  §4).
- Engine decisions: phases 1–2 → `WAIT`; phase 3 → `WATCH`; phase 4 → `SETUP` (arch §5.4).

---

## 5 · Seeds and transitions

### 5.1 Seed

At an evaluation instant `t`, for each liquidity fact `F` meeting **S1 conditions 1–3 of sr-0.1 §5.1**:
- kind 1H/4H level or pool, or PDH/PDL;
- a `taken` event visible at `t`;
- active immediately before the take.

| # | Further condition | Tag |
|---|---|---|
| 4 | `t < take.at + lifetime` (BO-7 = 240 open-market minutes; O-B4, approved) | D, approved |
| 5 | Direction **with** the take: `buy_side` taken → **long**; `sell_side` taken → **short** | D (the definition of a continuation hypothesis) |
| 6 | `F` is the primary anchor of its **take group** (sr-0.1 §11, the same rule and the same group id) | D (shared with sr; O-2b of sr-0.1) |

Seed: phase `break` (`DETECTED`), `start = take.at`. A take is open-market by construction (lq-0.2 §1.5), so no seed
starts inside a closed window. A seed on a used take group is refused: `bo.ANCHOR_USED` (arch §4.1 rule 5).

### 5.2 Transitions

Let `L` be the anchor price, `run_at` the anchor's `run.at`, and direction `long` (mirror everything for `short`).
Transitions are stamped `at = t` by the engine. Several phases may pass at one instant, as sr-0.1 §5.2 (arch
conflict C3).

| From | Condition | To | Reason code | Becomes true at | Tag |
|---|---|---|---|---|---|
| `break` | no `run` / `sweep` / `gap` on the anchor yet | stay | `bo.RUN_UNDECIDED` | — | F (fact layer: undecided, lq-0.1 §1.5) |
| `break` | anchor `run` event | `run_confirmed` | — | `run.at` (the 3rd judging 15M close) | F (fact) |
| `break` | anchor `sweep` event | end `INVALIDATED` | `bo.SWEPT_NOT_RUN` | `sweep.at` | F (fact) / D (code) |
| `break` | anchor `gap` event | end `UNEVALUABLE` | `DATA_GAP` | `gap.at` | F |
| `run_confirmed`, `retest` | a session 15M entry opening ≥ `run_at` closes **≤ `L`** | end `INVALIDATED` | `bo.CLOSE_BACK_INSIDE` | that 15M close | D (O-B5, O-B13) |
| `run_confirmed` | no retest yet (§6.1) | stay | `bo.NO_RETEST` | — | D |
| `run_confirmed` | retest seen, but no target (§6.3) | stay | `bo.NO_TARGET` | — | D |
| `run_confirmed` | retest seen and a target exists | `retest` (levels proposed) | — | the retest minute's close | D |
| `retest` | the 3M bar closing at `t` is not a hold candle (§6.2) | stay | `bo.NO_HOLD_CANDLE` | — | D |
| `retest` | the 3M bar closing at `t` is a hold candle | propose `hold` → engine risk check (§6.4) | — | `C = t` | D |
| `retest` | the hold window (BO-6 = 10 session 3M entries from the retest's 3M bucket; O-B3, approved) ended without a SETUP | end `EXPIRED` | `bo.HOLD_EXPIRED` | close of the last window entry | D |
| 1–3 | `t ≥ start + lifetime` (BO-7; O-B4, approved) | end `EXPIRED` | `bo.LIFETIME_EXPIRED` | the first instant at or after the boundary | D |
| any | lq-0.2 reset | end `UNEVALUABLE` | `DATA_GAP` + `AFTER_DATA_GAP_RESET` | the invalid entry's close | F |
| any | another requirement (§3.3) fails | stay | that code | — | F (as sr-0.1 O-15) |

**Order inside one instant (D):**
1. data and evaluability;
2. anchor terminal events (`sweep`, `gap`);
3. `bo.CLOSE_BACK_INSIDE`;
4. lifetime and hold-window expiries;
5. phase progress.

As in sr-0.1, at a window's last entry the pass test runs before that window's expiry.

---

## 6 · Levels: entry, stop, target, invalidation and expiry

### 6.1 Retest (D)

- **Retest:** the first 1M session entry with `opened_at ≥ run_at` and `low ≤ L + tol`.
  - Short: `high ≥ L − tol`.
  - `tol` is BO-3 = **0.00**, a touch of the level itself (O-B1, approved).
  - The retest becomes known at that minute's close.
- **Retest extreme** at `t`: the lowest 1M low (long) or highest high (short) from the first retest minute through the
  last 1M entry closed by `t`. It is updated until `C` (O-B12).
- A dip below `L` is allowed. Only a **15M close** at or below `L` invalidates (§5.2), mirroring the fact layer, where
  the judging timeframe is 15M (lq-0.1 P9).

### 6.2 Hold candle and entry (D, shape borrowed from lq-0.1 P28)

- **Hold candle:** the 3M session entry closing at `t` with:
  - `opened_at ≥` the open of the 3M bucket containing the first retest minute (the retest bar itself may qualify,
    O-B11);
  - `close > open`;
  - `close > L`.

  Short: `close < open` and `close < L`.
- **Decision:** `C = t`; `A = C + 20 s`. Entry is market at the earliest eligible open-market 1M open at or after `A`,
  with the lq-0.1 §3.1 recheck. This is engine-owned, **F**, and identical for every module.
- **Entry reference:** the hold candle's close (the lq-0.1 P24 convention; D for bo).

### 6.3 Target (D, the selection rule borrowed from lq-0.1 P23)

- **Candidates:** active liquidity facts on the **run side**, beyond the entry reference.
  - Long: `buy_side` 1H/4H levels and pools, and PDH, above the entry reference.
  - The anchor itself is excluded: its state is `run`, not active.
- **Selection:** the nearest candidate.
- **Re-selection:** at every instant before the trigger; fixed after entry.
- **No candidate:** `bo.NO_TARGET`.

For a breakout, the "next pool" in the run direction is on the *same* side as the anchor. lq-0.1 §1.10 calls targets
"opposing" relative to a reversal; this is the continuation reading of the same "nearest pool" rule (O-B14).

### 6.4 Stop and risk-policy checks

| Item | Rule | Owner | Tag |
|---|---|---|---|
| Stop | `retest extreme − buffer` (long), `+ buffer` (short); `buffer = max(0.10 × ATR(5M), 0.20)`, with ATR known at `C` (sr-0.1 O-11) | module | D (buffer borrowed from P30; basis O-B6) |
| Minimum room 10.00, minimum risk-reward 1.5 (gross), stop sanity 0.25 × ATR(15M) | identical to sr-0.1 §6.4. These are **risk policy**, shared by every module in a research round (arch §7.3). | risk policy | F (lq-0.1 §1.10, P25, A4) |
| After a failed check | stay `retest` with `RISK.*` (WAIT); a later hold candle inside the window may pass | engine | F (arch §5.2) |

### 6.5 Invalidation and expiry summary (all before `TRIGGERED` only; after entry the simulator governs exits, lq-0.1 §4)

| Condition | Phases | Result |
|---|---|---|
| anchor `sweep` | 1 | `INVALIDATED bo.SWEPT_NOT_RUN` |
| a 15M close ≤ `L` after `run_at` | 2–3 | `INVALIDATED bo.CLOSE_BACK_INSIDE` |
| hold window | 3 | `EXPIRED bo.HOLD_EXPIRED` |
| lifetime from the take | 1–3 | `EXPIRED bo.LIFETIME_EXPIRED` |

`Levels.invalidation` = `[{"close_at_or_beyond": L, "tf": "15M", "side": "below"}]` (long). `expires_at` = the earliest
of the hold-window end and the lifetime end known at `t`.

---

## 7 · Reason codes

Kinds as sr-0.1 §7.

| Code | Kind | Raised by | Tag |
|---|---|---|---|
| `bo.RUN_UNDECIDED` | WAIT | module | D |
| `bo.SWEPT_NOT_RUN` | END-I | module | D |
| `bo.NO_RETEST` | WAIT | module | D |
| `bo.NO_TARGET` | WAIT | module | D |
| `bo.NO_HOLD_CANDLE` | WAIT | module | D |
| `bo.CLOSE_BACK_INSIDE` | END-I | module | D |
| `bo.HOLD_EXPIRED` | END-E | module | D |
| `bo.LIFETIME_EXPIRED` | END-E | module | D |
| `bo.ANCHOR_USED` | seed refused (logged) | engine (rule 5) | D |
| `RISK.TARGET_TOO_CLOSE`, `RISK.RR_TOO_LOW`, `RISK.STOP_TOO_TIGHT` | WAIT | engine (risk policy) | F |
| `ENTRY_ROOM_LOST`, `ENTRY_RR_LOST`, `ENTRY_STOP_TOO_TIGHT`, `STOP_HIT_BEFORE_ENTRY`, `TARGET_TAKEN_BEFORE_ENTRY`, `ENTRY_BAR_MISSING` | CANCELLED | engine | F (lq-0.1 §3.1) |
| `MARKET_CLOSED`, `SESSION_END_NEAR`, `POSITION_OPEN`, `DAILY_LIMIT`, `CONFLICT_DIRECTION`, `NO_CANDIDATE` | WAIT | engine | F (lq-0.1 §1.11, §4; arch §5.4) |
| `DATA_GAP`, `AFTER_DATA_GAP_RESET`, `PARITY_EXCLUDED`, `FLAT_DATA`, `HTF_FACTS_INCOMPLETE_1H`, `HTF_FACTS_INCOMPLETE_4H`, `PREVIOUS_DAY_INCOMPLETE`, `ATR_WARMUP_5M` | U | engine | F |
| `ATR_WARMUP_15M` | U | engine | D (name) |

---

## 8 · Counter-evidence checks (all record-only in bo-0.1; none blocks; O-B7)

Each runs on every `step` from phase 2. If it finds nothing, it records `absence` with what was checked (arch §5.1).

| Check | Records `against` when | Source of the observation | Tag |
|---|---|---|---|
| `against.htf_class` | class (lq-0.1 §2.1 table, applied to bo's direction) is COUNTERTREND; `unknown` is recorded as neutral | 4H state at `t` | D |
| `against.h1_state` | 1H state opposes the direction | 1H state at `t` | D |
| `against.regime` | the 15M or 1H `regime-0.2` label is `ranging`, or a trend opposite to the direction | regime rows ≤ `t` | D |
| `against.obstacle_poi` | an opposing, unmitigated 1H/4H POI (bearish for a long) lies between the entry reference and the target | zone facts' state at `t` | D (lq-0.1 §1.10 "obstacle" reused) |
| `against.dealing_range` | long in 4H premium / short in discount | 4H references at `t` | D |
| `neutral.extension` | — (always neutral): the furthest price beyond `L` between `run_at` and the retest, in points and in ATR(15M) | 1M bars ≤ `t` | D |
| `neutral.anchor_kind` | — (always neutral): pool vs level vs PDH/PDL, timeframe, members (`also_taken`) | fact attributes | D |

Record-only keeps bo-0.1 the smallest testable continuation hypothesis. Any check promoted to a gate is a new version
(`bo-0.2`), decided from development-period breakdowns, never from validation.

---

## 9 · Evaluation cadence and timestamps

- **Cadence:** `evaluate_on = {3M}`, the same instants as sr-0.1 §9.
  - The `run` (a 15M close) coincides with a 3M close.
  - A retest minute is usable at the next 3M close.
  - Using one cadence for both modules is D; it is borrowed from lq-0.1 §3.1.
- **No evaluation inside a closed window** (`MARKET_CLOSED`; lq-0.2 §3.3). F.
- **Timestamps:**

| Observation | Timestamp | First usable at |
|---|---|---|
| take | `taken.at` (close of the take minute) | the next 3M close ≥ it |
| run / sweep | the judging 15M close | that instant |
| retest | close of the first retest minute | the next 3M close ≥ it |
| invalidation | the 15M close | that instant |
| hold candle | `C` = its 3M close | `C`; actionable at `A = C + 20 s` |

- **Evidence `observed_at`:** a fact item uses `event.at`; a derived item uses `ctx.t`. Runtime rejection follows arch
  T2.

---

## 10 · Parameters

### 10.1 Module parameters (hashed into `params_hash`)

| # | Parameter | Value | Unit | Tag | Source / basis | Sensitivity rows (S) |
|---|---|---|---|---|---|---|
| BO-1 | Anchor kinds | 1H/4H `liq.level`, `liq.pool`; `liq.pdh` / `liq.pdl` | — | D | the same set as sr-0.1 SR-1 (lq-0.1 P3), for comparability (O-B9) | — |
| BO-2 | Run definition | the fact layer's `run` (`W = 3` session 15M closes, strictly beyond) | — | F | lq-0.1 §1.5, P8; lq-0.2 §1.5 | (fact-layer version only) |
| BO-3 | Retest tolerance `tol` | **0.00** (O-B1, approved) | price points | D, approved | none in existing docs | 0.10 × ATR(15M); pool tolerance `max(0.10 × ATR(tf), 0.20)` |
| BO-4 | Invalidation | a session 15M close ≤ `L` (long) / ≥ `L` (short) after `run_at`, until `TRIGGERED` | — | D | mirrors the fact layer's sweep test (`facts/liquidity.py`); P9 | 1H close instead of 15M |
| BO-5 | Hold candle | `close > open` and `close > L` (long) | — | D | shape of lq-0.1 P28 | close > `L + 0.10 × ATR(15M)` |
| BO-6 | Hold window | **10** session 3M entries, starting with the retest's 3M bucket (O-B3, approved) | session 3M entries | D, approved | the number of lq-0.1 P31 | 5 / 20 |
| BO-7 | Lifetime | **240** open-market minutes from the take (O-B4, approved) | open-market minutes | D, approved | the number of lq-0.1 §2.6 "overall expiry" | — |
| BO-8 | Stop | retest extreme ∓ `max(0.10 × ATR(5M), 0.20)` | ATR ratio / price points | D | buffer from lq-0.1 P30; basis O-B6 | `L` ∓ buffer |
| BO-9 | Target | nearest active run-side liquidity beyond the entry reference | — | D | lq-0.1 P23 rule (O-B14) | skip 1H levels closer than 10.00 |
| BO-10 | Entry reference | hold candle close | — | D | lq-0.1 P24 convention | from the fill |

### 10.2 Risk policy, engine and instrument

Identical to sr-0.1 §10.2–§10.3 (RP-1 … RP-5, EN-1 … EN-4, IN-1, IN-2), all **F**. They are plan-level values, so both
modules are judged on the same room, risk-reward, stop-sanity, max-hold, fee, slippage and delay rules.

### 10.3 Fact-layer rules consumed

As sr-0.1 §10.4. bo-0.1 owns none of them.

---

## 11 · Anchor identity, deduplication and competition with `sr-0.1`

| Item | Rule | Tag |
|---|---|---|
| Primary anchor | the take group's primary fact (sr-0.1 §11, the same function) | D (shared) |
| `candidate_key` | `hash(module_id, version, params_hash, instrument, direction, primary anchor id)` | D (arch §8.1) |
| One attempt | a terminal bo candidate blocks any new bo seed on that take group (`bo.ANCHOR_USED`) | F (arch §4.1 rule 5, approved) |
| `overlap_group` | `hash(direction, sorted(primary anchor ids))`, as sr-0.1 | D (arch §5.5) |

**Competition on a shared anchor (one take group, two hypotheses):**

| Stage | `sweep_reclaim` | `breakout_retest` | Engine |
|---|---|---|---|
| take visible | seeds `take`, **opposite** to the take side | seeds `break`, **with** the take side | Two candidates on one primary anchor, opposite directions: conflict recorded (`CONFLICT_DIRECTION`); both are `DETECTED`, so the decision is `WAIT` |
| `sweep` | advances to `context_confirmed` | ends `bo.SWEPT_NOT_RUN` | conflict resolved |
| `run` | ends `sr.LIQUIDITY_RUN` | advances to `run_confirmed` | conflict resolved |
| `gap` | ends `UNEVALUABLE` | ends `UNEVALUABLE` | — |

- **Guarantee:** the fact layer emits at most one of `sweep` and `run` per take. So the two modules can never both
  reach `AWAITING_CONFIRMATION` on the same anchor. This is proven by test BT-10 / ST-10.
- **Kept separate:** candidates, ids, transitions, evidence and outcomes are never merged. The losing hypothesis's
  terminal record is a research data point: how often takes become sweeps versus runs.
- **Different anchors, opposite directions:** for example, an sr long from a sell-side sweep while a bo short runs
  through a different sell-side level. If both reach `AWAITING` or later, the result is `WAIT CONFLICT_DIRECTION` and
  neither is promoted (arch §5.5). Same direction: a cluster, each kept.
- **Books:** each module simulates on its own book (arch U7, approved), plus a combined report. A bo trade never
  blocks an sr SETUP in the module comparison.

---

## 12 · Engine-wide rules relied on

As sr-0.1 §12:
- UNEVALUABLE vs WAIT;
- `MARKET_CLOSED`, `SESSION_END_NEAR`;
- decision availability, eligible open, recheck, cancellation;
- simulation;
- costs and risk limits;
- experiment discipline.

bo-0.1 restates none of them and changes none.

**Baseline** (lq-0.1 §5 requires module baselines):
- **run-only:** enter at the eligible open after the `run` close, stop `L` ∓ buffer, same target and risk policy, with
  no retest or hold. This tests whether the retest adds anything. D.
- **mirror:** supplied by the engine.

---

## 13 · Deterministic examples

> **HYPOTHETICAL.** Invented prices, not market data. UTC, an EDT weekday (the daily break is 21:00–22:00 UTC). A 1H
> buy-side `liq.level` `L` = **4231.40** is active. ATR(5M) = 2.00 → buffer = max(0.20, 0.20) = **0.20**. ATR(15M) =
> 6.40 → stop sanity ≥ **1.60**. The nearest active buy-side liquidity above is a 1H level at **4247.00**. Values
> use the approved resolutions (§17: `tol` = 0.00; hold window 10 × 3M; lifetime 240 min).

**B0 — main path.**

| `t` | Observation | `sweep_reclaim` | `breakout_retest` | Engine |
|---|---|---|---|---|
| 14:09 (3M) | 1M bar 14:07 high 4231.52 ≥ `L` + 0.01 → `taken` at 14:08 (take minute 14:07, in 15M bucket 14:00–14:15) | seed `take`, **short** | seed `break`, **long** | conflict recorded; `WAIT` |
| 14:15, 14:30 | 15M closes 4233.10, 4234.00 (beyond) | stay `sr.TAKE_UNDECIDED` | stay `bo.RUN_UNDECIDED` | `WAIT` |
| 14:45 | 15M close 4236.20: the 3rd judging close beyond → `run` at 14:45 | end `INVALIDATED sr.LIQUIDITY_RUN` | → `run_confirmed`; `bo.NO_RETEST` | `WAIT` |
| 15:00, 15:15 | 15M closes 4235.00, 4233.90 (> `L`) | — | stay | — |
| 15:21 (3M) | 1M bar 15:20 low **4231.40** ≤ `L` + 0.00 → retest (known 15:21). 3M bar 15:18–15:21: open 4233.00, close 4232.30 (bearish). | — | → `retest` (`AWAITING`). Levels: entry ref 4232.30, retest extreme 4231.40, stop **4231.20**, target 4247.00; `bo.NO_HOLD_CANDLE` | `WATCH`. RiskView (display): stop distance 1.10 < 1.60 → `RISK.STOP_TOO_TIGHT` would block; room 14.70 |
| 15:24 (3M) | 3M bar 15:21–15:24: open 4231.80, low **4230.10**, close **4233.60** (> open, > `L`) | — | hold candle → propose `hold` | Retest extreme 4230.10 → stop **4229.90**; stop distance 3.70 ≥ 1.60 ✓; room 13.40 ≥ 10.00 ✓; 13.40 ≥ 1.5 × 3.70 = 5.55 ✓ → `ACTIONABLE`, `SETUP`; `rr_gross` shown **3.62**. `C` = 15:24:00, `A` = 15:24:20. |
| 15:25 (1M) | The 15:24 1M bar: high 4234.10, low 4232.90 (neither level reached). 15:25 open **4234.00**. | — | — | Eligible open ≥ `A`; recheck room 13.00 ✓, stop distance 4.10 ✓, 13.00 ≥ 6.15 ✓ → `TRIGGERED` (simulated), 1R = 4.10 |

**Boundary and failure cases** (each changes one thing in B0):

| # | Change | Result |
|---|---|---|
| B1 | The 15:20 1M low is 4231.41 (0.01 above `L`) and no later bar reaches `L` | No retest under `tol` = 0.00; stays `bo.NO_RETEST`. Under the S row `tol` = 0.10 × ATR(15M) = 0.64, it would be a retest. |
| B2 | The 15:15 15M close is exactly 4231.40 | `INVALIDATED bo.CLOSE_BACK_INSIDE` at 15:15 (≤ `L`, O-B13) |
| B3 | The 15:24 3M bar closes exactly 4231.40 | Not a hold candle (needs `> L`); stays `bo.NO_HOLD_CANDLE` |
| B4 | The 14:30 15M close is exactly 4231.40 | The fact layer records a **sweep** at 14:30 (an equal close is "not beyond"; sr-0.1 A1) → `bo.SWEPT_NOT_RUN`; sr advances to `context_confirmed` |
| B5 | A 4H swing high at 4231.40 is also active and is taken by the same 1M bar | One take group → one bo candidate. The primary anchor is the 4H level (4H before 1H); the 1H level is recorded as `also_taken`. |
| B6 | No hold candle by the 10th 3M entry from the retest bucket (15:18–15:21 is #1, so #10 closes 15:48) | `EXPIRED bo.HOLD_EXPIRED` at 15:48 |
| B7 | The lifetime runs from the take at 14:08 + 240 open-market minutes = 18:08 | The last instant at which a SETUP is possible is the 18:06 3M close; at 18:09, `bo.LIFETIME_EXPIRED` |
| B8 | The take minute is 16:59 NY (20:59 UTC) | Taken at 21:00 UTC, which is a closed instant. The seed is proposed at 22:03 UTC. The `W` judging closes are 21:00, 22:15 and 22:30 UTC (the break is not in the series). |
| B9 | At 15:21 the only buy-side liquidity above is 4240.00 | Room from 4233.60 at 15:24 = 6.40 < 10.00 → stays `retest` with `RISK.TARGET_TOO_CLOSE`. A nearer pool is never skipped. |
| B10 | The 15:24 1M bar's low is 4229.90 | Stop reached between `C` and the eligible open → `CANCELLED STOP_HIT_BEFORE_ENTRY` (engine). The take group is used. |
| B11 | An sr long from another anchor reaches `AWAITING` at 15:21 | Opposite directions, both `AWAITING` → `WAIT CONFLICT_DIRECTION`; neither is promoted until one ends |

---

## 14 · Tests required (P4 acceptance)

| # | Test | Establishes |
|---|---|---|
| BT-1 | Golden fixture: B0 with exact timestamps, levels and codes | specification fidelity |
| BT-2 | One fixture per bo reason code in §7, with an exact `at` | completeness |
| BT-3 | Independent oracle: a straight-line implementation written only from this document, run over the development period on the lq-0.5 snapshot; per-instant decisions must equal engine + bo-0.1 | correctness of the module |
| BT-4 | Boundaries B1–B9, including window counts across the daily break and the weekend | exact rules |
| BT-5 | Purity (arch T5): byte-identical steps on two runs; an AST import whitelist (`engine.contracts`, `context` only) | module purity |
| BT-6 | Truncation invariance (T1), with cuts inside `W`, between the run and the retest, between the retest and the hold, between `C` and `A`, and between `A` and the eligible open | causality |
| BT-7 | No future evidence (T2); forming 15M / 3M / 5M bars replaced with arbitrary values change no transition before their close (T3) | causality |
| BT-8 | No instrument literal (T6) outside `params.py` (only BO-8's 0.20 floor) | instrument-free core |
| BT-9 | Take-group dedup (B5); a replay restart gives identical candidate keys | identity |
| BT-10 | **Mutual exclusion with sr-0.1** on every take group in the development period (shared with sr-0.1 ST-10) | competition |
| BT-11 | No new persisted fact: snapshot hashes unchanged; no write path from module or engine to facts | brief §4 |
| BT-12 | **Zero core edits:** `git diff` of `engine/`, `context/`, `instrument/` between the P3 freeze and P4 = 0 lines | reuse proof (arch §13) |

---

## 15 · Questions and contradictions (all recommendations approved 2026-10-14, §17)

### 15.1 Questions (the recommended resolution of each was approved)

| # | Question | Recommended resolution | Why |
|---|---|---|---|
| O-B1 | Retest tolerance `tol` | **0.00**: the 1M range must reach the level itself. S rows 0.10 × ATR(15M) and the pool tolerance. | No existing rule; a touch is the only tolerance-free definition. Arch §12's example implies a 0.20 tolerance (C-B1). |
| O-B2 | Can a retest occur during `W`, before the run is confirmed? | **No.** Only 1M entries opening at or after `run_at`. | Before `run_at` the take is undecided (lq-0.1 §1.5). |
| O-B3 | Hold window | **10 session 3M entries**, starting with the 3M bucket of the first retest minute | Reuses the lq-0.1 P31 number for an analogous trigger timeout. S 5 / 20. |
| O-B4 | Lifetime | **240 open-market minutes from the take** | Reuses lq-0.1 §2.6 "overall expiry". One limit instead of a separate retest window. |
| O-B5 | Invalidation timeframe and test | **A session 15M close at or beyond `L` on the original side** | The same judging timeframe and test as the fact layer's reclaim (P9) |
| O-B6 | Stop basis | **Retest extreme ∓ the P30 buffer.** S: `L` ∓ buffer. | Mirrors sr's "beyond the protected extreme". `L` alone ignores a deep retest. |
| O-B7 | Gates on 4H class, regime or the dealing range | **None in bo-0.1**; all record-only | Smallest testable hypothesis; any gate must earn its place from development breakdowns, as a new version |
| O-B8 | Do delayed breakouts (`sweep` → `sweep_failed`) belong to bo? | **No:** `trap_sequence` (arch §4.3) | Keeps "run" and "failed sweep" as distinct, separately reported hypotheses |
| O-B9 | Anchor set | **The same as sr-0.1**, including PDH/PDL | Fair comparison on shared anchors |
| O-B10 | Require an extension beyond `L` before a retest counts | **No:** record it (`neutral.extension`) | No source for a threshold |
| O-B11 | May the retest bar itself be the hold candle? | **Yes** | A bar that dips to `L` and closes up is the purest "hold" |
| O-B12 | Does the retest extreme update until the trigger? | **Yes**, through the last 1M close ≤ `C` | The stop must sit beyond every price seen since the retest |
| O-B13 | Equality conventions | retest `low ≤ L + tol` (inclusive); invalidation `close ≤ L` (inclusive, mirrors the fact layer); hold `close > L` (strict) | Consistent with `facts/liquidity.py` and lq-0.1 P28 |
| O-B14 | Target side for a continuation | **The next active liquidity on the run side** beyond the entry (buy-side above, for a long) | P23's "nearest pool in the trade direction", read for continuation |
| O-B15 | Entry type | **Market at the engine's eligible open** (no limit), as sr-0.1 | Same timing rules for both modules; limit entries are an S row of P29 only |

### 15.2 Contradictions found (recommendations approved; recorded in arch §14)

| # | Contradiction | Recommendation |
|---|---|---|
| C-B1 | Arch §12's example is not consistent with the fact layer or with any stop rule. **(a)** The take is at 14:07, but the run is placed at the "3rd close beyond" at 15:00. The fact layer judges the 15M bucket containing the take minute plus the next two (14:15, 14:30, 14:45), so the run would be at 14:45. **(b)** A 1M low of 4231.60 "touches" `P` = 4231.40, which implies a 0.20 tolerance that no rule defines. **(c)** The stop 4228.90 is described as "retest low − buffer", yet sits 2.70 below the retest low. | Treat arch §12 as illustrative. This document's B0 supersedes it for bo behaviour. Correct arch §12 when the owner allows an architecture edit. |
| C3 / C4 | (shared with sr-0.1 §15.2) several phases per instant; same-module versus cross-module conflict scope | as sr-0.1 |

---

## 17 · Owner decision record (2026-10-14)

The owner approved every recommended resolution in §15. These rules govern bo-0.1 from P3/P4 onward. No historical
definition (`01_DEFINITIONS*.md`) is edited.

### 17.1 Questions — approved

| # | Decision | Rationale | Sources |
|---|---|---|---|
| O-B1 | Retest tolerance `tol` = 0.00: a 1M range must reach `L` itself. S rows: 0.10 × ATR(15M); the pool tolerance. | The only tolerance-free definition; no existing rule | §6.1; lq-0.1 §1.4 (pool `T`, S row only) |
| O-B2 | A retest counts only on 1M entries opening at or after `run_at` | Before `run_at` the take is undecided | lq-0.1 §1.5 |
| O-B3 | Hold window = 10 session 3M entries, starting with the 3M bucket of the first retest minute (S 5 / 20) | Reuses the lq-0.1 P31 number for an analogous trigger timeout | lq-0.1 P31; lq-0.2 §2 |
| O-B4 | Lifetime = 240 open-market minutes from the take; no separate retest window | Reuses lq-0.1 §2.6 "overall expiry" | lq-0.1 §2.6; lq-0.2 §2 |
| O-B5 | Invalidation: a session 15M close at or beyond `L` on the original side (long: `close ≤ L`), after `run_at`, until `TRIGGERED` | The same judging timeframe and test as the fact layer's reclaim | lq-0.1 P9; `facts/liquidity.py` |
| O-B6 | Stop = retest extreme ∓ `max(0.10 × ATR(5M), 0.20)`, ATR known at `C`. S: `L` ∓ buffer. | Mirrors "beyond the protected extreme" | lq-0.1 P30; sr-0.1 O-11 |
| O-B7 | No gates on 4H class, regime or dealing range: all record-only | Smallest testable hypothesis; a gate is a new version decided from development data | arch §5.1 |
| O-B8 | Delayed breakouts (`sweep` → `sweep_failed`) are not bo; they belong to `trap_sequence` | Keeps run and failed sweep as distinct hypotheses | arch §4.3; lq-0.4 |
| O-B9 | Anchor set = sr-0.1's (1H/4H levels and pools, PDH/PDL) | Fair comparison on shared anchors | lq-0.1 P3; sr-0.1 SR-1 |
| O-B10 | No extension threshold before a retest; the extension is recorded (`neutral.extension`) | No source for a threshold | — |
| O-B11 | The retest bar itself may be the hold candle | A bar that dips to `L` and closes away is the plainest hold | — |
| O-B12 | The retest extreme updates through the last 1M close ≤ `C` | The stop sits beyond every price seen since the retest | — |
| O-B13 | Equalities: retest `low ≤ L + tol` (inclusive); invalidation `close ≤ L` (inclusive); hold `close > L` (strict) | Consistent with the fact layer and P28 | `facts/liquidity.py`; lq-0.1 P28 |
| O-B14 | Target = the nearest active liquidity on the run side, beyond the entry reference | P23's "nearest pool in the trade direction", read for continuation | lq-0.1 P23 |
| O-B15 | Entry = market at the engine's eligible open (no limit) | The same timing rules as sr-0.1 | lq-0.1 §3.1, P29 |

### 17.2 Contradictions — approved

| # | Decision |
|---|---|
| C-B1 | `12_…` §12 is illustrative and is not a specification of bo behaviour. §13 B0 of this document supersedes it. Recorded in arch §14; §12's text itself is left unchanged. |
| C3, C4 | As sr-0.1 §17.2 |

### 17.3 D choices in the body — approved (owner, 2026-10-14, with the P3 authorisation)

These had no recommendation row in §15. The owner approved them, as proposed in the body, when authorising P3.

| Item | Where | Approved value | Rationale |
|---|---|---|---|
| Seed direction | §5.1 #5 | **With** the take: `buy_side` taken → long; `sell_side` taken → short | The definition of a continuation hypothesis |
| Hold candle | §6.2, BO-5 | `close > open` **and** `close > L` (long; mirrored for short) | The lq-0.1 P28 shape: a close in the direction and beyond the near edge |
| Entry reference | §6.2, BO-10 | The hold candle's close | The lq-0.1 P24 convention, so room and risk-reward are measured as in sr-0.1 |
| Reason-code names | §3.3, §7 | `bo.RUN_UNDECIDED`, `bo.SWEPT_NOT_RUN`, `bo.NO_RETEST`, `bo.NO_TARGET`, `bo.NO_HOLD_CANDLE`, `bo.CLOSE_BACK_INSIDE`, `bo.HOLD_EXPIRED`, `bo.LIFETIME_EXPIRED`, `bo.ANCHOR_USED`; U code `ATR_WARMUP_15M` (≥ 16 15M entries closed by `L`) | One code per distinct condition, namespaced (architecture §3.1); the U code follows lq-0.2 §3.3's rule shape |
| Order of checks inside one instant | §5.2 | data and evaluability → anchor terminal events → `bo.CLOSE_BACK_INSIDE` → expiries → phase progress (pass test before expiry at a window's last entry) | Determinism, matching sr-0.1 O-13 |
| Counter-check list | §8 | `against.htf_class`, `against.h1_state`, `against.regime`, `against.obstacle_poi`, `against.dealing_range`, `neutral.extension`, `neutral.anchor_kind` — all record-only (O-B7) | Reuses sr-0.1's checks where they apply, and records the two continuation-specific facts |
| Evaluation cadence | §9 | `evaluate_on = {3M}` | The same instants as sr-0.1, so both modules see identical evaluation times (U8) |
| Baseline | §12 | Run-only: enter at the eligible open after the `run` close, stop `L` ∓ buffer, same target and risk policy | Tests whether the retest adds anything; the engine supplies the mirror baseline |

---

## 18 · `bo-0.2` (owner-approved 2026-10-14): implementation correction, rules unchanged

`bo-0.2` is `bo-0.1` with **every rule, threshold, window, phase, reason code and parameter unchanged**. Only the
implementation of `against.dealing_range` (§8: "4H references at `t`"; lq-0.1 §1.3) changed, so that it now
conforms to this specification: it uses the current 4H structure references (a consumed reference is gone until a
newer swing confirms; with either side missing there is no range, recorded as `absence`, `range: none`), not the
latest confirmed swings that bo-0.1 used. The check is record-only (O-B7), so no decision, level or rank changes.
The bo-0.1 run `p4_7450d0eebdb9` stays the historical record; see `12_OPPORTUNITY_ENGINE_ARCHITECTURE.md` §19. Code:
`BreakoutRetest02` in `modules/breakout_retest/module.py`.
