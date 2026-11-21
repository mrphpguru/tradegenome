# 13 · Module specification — `sweep_reclaim` `sr-0.1`

> **Removed 21 Nov 2026 (owner):** the P4 modules, the opportunity engine core, the P4 ledgers, the P6 simulation and the gold page's P4 candidate and P6 review panels are deleted from main (doc 81 §7). This document is kept as the record of that research.

Written 2026-10-14 (P1 of `12_OPPORTUNITY_ENGINE_ARCHITECTURE.md` §10). Status: **approved by the owner on
2026-10-14**: every recommended resolution in §15 is accepted, and so are the remaining D choices of §17.3 (approved
with the P3 authorisation). The decision record is §17. Documentation only. No code, schema, definition, snapshot, cache or review record was changed. P2 and later phases
are not authorised by this document.

- **Contract:** `12_OPPORTUNITY_ENGINE_ARCHITECTURE.md` ("arch"): §3 module contract, §4 lifecycle, §5 evidence, risk,
  rank and WAIT, §7 causality.
- **Source rules:** `01_DEFINITIONS.md` ("lq-0.1") §1.9–§2.7, with §0, §1.3–§1.8, §1.10–§1.11, §3, §3.1, §4, §5 and §8
  where §1.9–§2.7 refer to them.
- **Amendments in force:**
  - `01_DEFINITIONS_LQ_0_2.md` ("lq-0.2"): §1.5, §2 window units, §3.3 evaluability;
  - `01_DEFINITIONS_LQ_0_3.md` (Good Friday closed);
  - `01_DEFINITIONS_LQ_0_4.md` (96-bar `sweep_failed` window);
  - `01_DEFINITIONS_LQ_0_5.md` ("lq-0.5") §1 zones.

**Preservation rule.** `sr-0.1` is lq-0.1 §1.9–§2.7, as amended by lq-0.2 §2 and §3.3, restated as one module behind
the arch contract. **It changes no inherited rule, threshold or window.** Where lq-0.1 is ambiguous, contradictory or
silent, §15 records the problem with the resolution the owner approved on 2026-10-14 (§17). The approved
resolutions are module rules for sr-0.1. They do not amend lq-0.1 … lq-0.5, which stay unchanged as historical
records.

---

## 0 · How to read this specification

| Tag | Meaning (owner brief, 2026-10-14) |
|---|---|
| **F** | Frozen rule inherited from an approved existing specification. Cited by section. |
| **D** | New design choice. All D choices in this document were approved on 2026-10-14 (§17). |
| **S** | Sensitivity parameter. May be varied only under a registered research plan (lq-0.1 §5 "Sensitivity"). |

- **What F means here.** lq-0.2 was adopted by the owner on 2026-10-13 and states that "everything not restated here
  is unchanged from lq-0.1: every parameter value, threshold, stage rule, cost rule and experiment rule". So the
  lq-0.1 stage rules are owner-adopted, and they are **F** here.
  - F means "inherited and not changed by this spec". It does **not** mean validated.
  - lq-0.1 labelled most of these values **D**, its own term for "provisional default", and that label still
    describes their evidence status.
- **Owners of a rule:**
  - **module:** this spec;
  - **risk policy:** the research plan, per instrument (arch §3.3, §6);
  - **engine:** arch §4–§7, the same for every module;
  - **fact layer:** lq-0.2 … lq-0.5, consumed and never recomputed;
  - **instrument:** the CoinDCX adapter, arch §6.
- **Times** are UTC unless marked IST or NY (`America/New_York`). **Prices** are XAU-USDT price points (tick 0.01).
- **"Session entry"** is lq-0.2 §0.3: closed-window buckets are not in the series, so counts never include closures.

---

## 1 · Identity

| Field | Value | Tag |
|---|---|---|
| `module_id` | `sweep_reclaim`. Stable forever; a different idea gets a different id (arch §3.1). | D (arch) |
| `version` | `sr-0.1`. **Immutable:** any change to a rule or default is `sr-0.2` and a full re-run (lq-0.1 §5 "Versions"). | D (arch) |
| `family` | Master plan 2.1(a), "liquidity sweep & reclaim"; owner decision D4 (master plan §5). | F |
| `spec_doc` | this file | — |
| Facts consumed | `lq-0.5` (liquidity = lq-0.4, unchanged; zones = lq-0.5 §1); regime `regime-0.2` (recorded only, §8) | F |
| Instrument | `coindcx:B-XAU_USDT` only. The point-denominated values in §10 are XAU-specific (arch U6). | F |
| `params_hash` | `sha256(module_id, version, sorted(module params of §10.1))[:16]` (arch §3.1) | D (arch) |

**Name.** lq-0.1 §1.9 has two context types: `CTX_SWEEP` and `CTX_POI`, plus their confluence. Preservation requires
both, so this module also runs POI-touch contexts even though its name says "sweep". Whether POI-only contexts should
later become a separate module was **O-1**. Approved: they stay in sr-0.1, reported separately by context type (§17).

---

## 2 · Purpose, hypothesis and exclusions

**Purpose.** Run the lq-0.1 4H → 3M strategy through the engine, unchanged, so that it can be:
- compared with other modules on the same data, costs and periods (master plan 2.3);
- validated under lq-0.1 §5;
- shadowed live (lq-0.1 P35).

**Hypothesis** (a research hypothesis to be tested, never a claim):
- **Trigger.** Either:
  - inferred liquidity at an active 1H/4H swing level, an equal-highs/lows pool, or PDH/PDL is taken by at least one
    tick, and a 15M close returns to the original side within three 15M bars (a sweep); or
  - price first touches a displacement-qualified 1H/4H FVG or order block (a POI).
- **Expected move.** Price may then travel toward the nearest opposing liquidity.
- **Filter being tested.** A staged confirmation selects entries whose net result survives costs better than the
  baselines in lq-0.1 §5:
  - a 15M EMA5 close;
  - a displacing 5M break;
  - a 3M zone retest with a confirming close.

lq-0.1 §0 applies throughout: liquidity is *inferred*, and no output says "stops were hit" or names who traded.

**Explicitly excluded behaviours** (each one, if wanted, is a new module or a new version):

| Excluded | Why / where it lives |
|---|---|
| Continuation after a `run` | `breakout_retest` bo-0.1 (`14_…`). A run ends this module's hypothesis (`sr.LIQUIDITY_RUN`). |
| Acting on an undecided take | Forbidden (lq-0.1 §1.5 "Undecided", F). |
| Acting on a failed sweep (`sweep_failed`), or a second sweep of the same anchor | `sweep_failed` invalidates the context (lq-0.1 §2.3). Trap sequences are `trap_sequence` (arch §4.3). |
| Session highs/lows, 15M swings as contexts or targets | Not in lq-0.1 (P3). 15M swings are internal liquidity only (§1.4). |
| Entry other than market at the eligible open | Limit entries are an **S** row of P29 only. |
| Partial exits, break-even moves, trailing stops, re-entry after exit | lq-0.1 §4 (smallest testable set). |
| Volume, spread or order-book inputs | Not used by lq-0.1 (§7 DQ-6; `04_D7_ORDERBOOK_FINDINGS.md`). |
| Any score, probability or confidence | arch §5.3, §11.3. |
| Any order, credential or broker call | arch §2 rule 6. `TRIGGERED` is simulated. |

---

## 3 · Inputs

All inputs reach the module through `MarketContext.at(t)` (arch §7.1). The module never reads a series, a snapshot or
a live cache directly (arch §2 rule 3).

### 3.1 Facts (existing, `lq-0.5` snapshot; never recomputed)

| Fact kind (`facts/model.py`) | Timeframes | Events read | Used for | Source |
|---|---|---|---|---|
| `liq.level`, `liq.pool` | 1H, 4H | `taken`, `sweep` (attributes `sweep_extreme`, `depth`), `run`, `sweep_failed`, `sweep_unresolved`, `expired`, `pooled`, `gap` | sweep contexts (§5.1), targets (§6.3) | lq-0.1 §1.4–§1.5, §1.9–§1.10; lq-0.2 §1.4–§1.5; lq-0.4; `facts/liquidity.py` |
| `liq.pdh`, `liq.pdl` | 1D | same | sweep contexts, targets | same |
| `fvg`, `ob` (POIs; `attributes.top/bottom`) | 1H, 4H | `touch`, `invalid`, `mitigated`, `expired`, `gap` (`ce` and `fill` are recorded only) | POI contexts (§5.1), obstacle check (§8) | lq-0.1 §1.6–§1.8; lq-0.5 §1; `facts/zones.py` |

A fact is visible at `t` iff `confirmed_at ≤ t`. Its state is `Fact.state_at(t)`, and only events with `at ≤ t` are
visible (lq-0.1 §3, F).

### 3.2 Bars

| Timeframe | Read | Source |
|---|---|---|
| 4H | structure state at `t` | lq-0.1 §2.1, §2.2 |
| 1H | structure state at `t` (recorded only) | lq-0.1 §2.1 |
| 15M | closes, EMA5, structure events, the POI far-side test | lq-0.1 §2.3–§2.4 |
| 5M | swings, structure events, break leg, ATR, FVGs | lq-0.1 §2.5–§2.6 |
| 3M | FVGs, OBs, the confirming candle, ATR | lq-0.1 §2.6 |
| 1M | the retest (a 1M bar trading into the zone) | lq-0.1 §2.6 |

Only completed session entries with `closes_at ≤ t` are read (lq-0.1 §3; lq-0.2 §3.1, F).

### 3.3 Derived context (as-of computations; never persisted)

lq-0.5 §1 already reserves these as "a candidate-layer use of the same functions". The context provider must call the
**existing** functions on the session series truncated at `t`. It must not re-implement them.

| Provider | Function (exists) | Rule | Source |
|---|---|---|---|
| `atr(tf)` | `state/indicators.atr_through` / `atr_as_of` | Wilder 14 | lq-0.1 §0, A1 |
| `ema5_15m` | `state/indicators.ema_at` | EMA5 on 15M closes, ≥ 50 contiguous entries | lq-0.1 §2.4 |
| `structure(tf)` (5M, 15M, 1H, 4H) | `state/structure.structure` (`up` / `down` events with `ref`; state set) | §1.3 table; lq-0.2 §1.3 history rules | lq-0.1 §1.3; lq-0.2 §1.3 |
| `fvg_ltf` (3M, 5M) | `facts/zones._fvgs` on the 3M / 5M series | P13, P14 | lq-0.1 §1.6; lq-0.5 §1 |
| `ob_ltf` (3M) | `facts/zones._order_blocks` on the 3M series | P17–P19, P18 | lq-0.1 §1.7; lq-0.5 §1 |
| `dealing_range_4h` | the current 4H reference high and low (`structure` references) | recorded only | lq-0.1 §1.3 |

The underscore functions are module-private today. Exposing them through `context/` is a P2 implementation detail
(arch M2) and must not change their behaviour.

### 3.4 Warm-up and evaluability (requirements declared to the engine)

The engine evaluates these at each instant. A failure makes the instant **UNEVALUABLE** for this module, never WAIT
(lq-0.1 §2.7; lq-0.2 §3.3). `L = max(t − 4 h, session start of t, R)`, and `R` is the last reset at or before `t`
(lq-0.2 §3.2–§3.3).

| Code | Requirement | Source | Tag |
|---|---|---|---|
| `ATR_WARMUP_3M`, `ATR_WARMUP_5M` | ≥ 16 entries closed by `L` | lq-0.2 §3.3 | F |
| `EMA_WARMUP_15M` | ≥ 50 15M entries closed by `L` | lq-0.2 §3.3 | F |
| `HTF_FACTS_INCOMPLETE_1H`, `HTF_FACTS_INCOMPLETE_4H` | ≥ 137 entries of that timeframe closed by `t` | lq-0.2 §3.3 | F |
| `PREVIOUS_DAY_INCOMPLETE` | the previous trading day starts at or after `R` | lq-0.2 §3.3 | F |
| `HTF_STATE_UNKNOWN_4H` | the 4H state set at `t` has more than one member | lq-0.2 §3.3 (realises lq-0.1 `HTF_UNKNOWN`) | F |
| `AFTER_DATA_GAP_RESET` | tag added when `R` is a data-gap reset | lq-0.2 §3.3 | F |
| `DATA_GAP` | a required bar is invalid | lq-0.1 §2.7, §3 "Gaps"; realised by lq-0.2 resets | F |
| `PARITY_EXCLUDED` | the instant is inside a window excluded by the data gate | lq-0.1 §2.7, §7 DQ-7 | F |
| `FLAT_DATA` | a 15M bar made entirely of flat 1M bars, for "any decision on it" | lq-0.1 §1.11 (not retired by lq-0.2) | F; scope per O-14 (approved): the latest completed 15M bar read at `t` and the sweep's `W` judging bars |

`max_lifetime_minutes` = 240 open-market minutes (§6.5). Engine checks follow arch §4.1 rule 6.

---

## 4 · Phases and the generic lifecycle

### 4.1 Phase table

| # | Phase (`sr-0.1`) | Generic state (arch §4.1) | Meaning | lq-0.1 stage |
|---|---|---|---|---|
| 1 | `take` | `DETECTED` | An anchor is taken; the sweep or run is undecided. | §1.5 "Undecided" (stage 2 `TAKE_UNDECIDED`) |
| 2 | `context_confirmed` | `DEVELOPING` | A sweep context, POI context or confluence is confirmed; stage 1–2 checks run. | §1.9, §2.2–§2.3 |
| 3 | `htf_confirmed` | `DEVELOPING` | Stage 3 passed (15M EMA5, plus the 15M break if countertrend). | §2.4 (lq-0.1 output `WATCH`) |
| 4 | `ltf_break` | `DEVELOPING` | Stage 4 passed: a displacing 5M break; the protected extreme `PX` is known. | §2.5 |
| 5 | `zone_set` | `AWAITING_CONFIRMATION` | Entry zone, stop and target are known; only the trigger is missing. | §2.6 (zone, stop, target) |
| 6 | `zone_retest` | `ACTIONABLE` | A confirming 3M candle closed at `C`, and the risk-policy checks passed. | §2.6 (trigger; lq-0.1 output `SETUP`) |

- After phase 6, the engine alone moves the candidate to `TRIGGERED`, `CANCELLED` or `CLOSED` (arch §4.1 rule 1;
  lq-0.1 §3.1, §4).
- A POI context seeds directly at phase 2. Its anchor has no take (§5.1).
- **Arch conflict C1.** arch §4.2 lists the sr phases as `take → sweep_confirmed → htf_confirmed → ltf_break →
  zone_retest`.
  - `sweep_confirmed` cannot hold the POI contexts that preservation requires, so this spec names that phase
    `context_confirmed`.
  - The spec also adds `zone_set`, because arch §4.1 requires full levels at `AWAITING_CONFIRMATION`, and lq-0.1
    allows stage 4 to pass with no 3M zone (`NO_3M_ZONE` is a WAIT).

  The owner approved this on 2026-10-14 (C1; arch §14).

### 4.2 lq-0.1 output states versus engine decisions

| lq-0.1 §2 | sr-0.1 phase | Engine decision (arch §5.4) |
|---|---|---|
| `WAIT` (stages 1–2 failing or pending) | 1–2 | `WAIT` |
| `WATCH` (stages 1–3 passed) | 3 or 4 | `WAIT` (the generic state is DEVELOPING) |
| — | 5 | `WATCH` |
| `SETUP` | 6 | `SETUP` |
| `UNEVALUABLE` | any | `UNEVALUABLE` |

**Arch conflict C2.** lq-0.1's `WATCH` (stages 1–3) does not equal the engine's `WATCH` (levels known). The stop is
undefined until stage 4, so lq-0.1 `WATCH` cannot map to `AWAITING_CONFIRMATION`. Preservation is kept in reporting:
sr-0.1 reports the "lq-0.1 WATCH" count as candidates in phases 3–4.

The behaviour that matters — when a SETUP occurs, and with which levels — is unaffected. Recommendation in §15, C2.

---

## 5 · Seeds and transitions

### 5.1 Seed conditions

Seeds are proposed at evaluation instants (§9). A seed whose `candidate_key` already exists is a no-op. A seed on an
anchor group that has already been used is refused, and the engine logs `sr.CONTEXT_USED` (arch §4.1 rule 5,
§5.5; lq-0.1 §1.9 "one attempt per context").

**S1 — sweep path (seeds at the take).** For each liquidity fact `F` visible at `t` with:

| # | Condition | Source | Tag |
|---|---|---|---|
| 1 | `F.kind ∈ {liq.level, liq.pool}` on 1H or 4H, or `F.kind ∈ {liq.pdh, liq.pdl}` | lq-0.1 §1.9 `CTX_SWEEP`, P3 | F |
| 2 | `F` has a `taken` event with `at ≤ t` | lq-0.1 §1.5 | F |
| 3 | `F.state_at(take minute open) == active`: not pending, pooled, expired or unknown immediately before the take | lq-0.1 §1.4 "Active"; `facts/model.py` | F (rule); D, approved (the projection instant — §17.3) |
| 4 | `t < take.at + 240 open-market minutes` (otherwise the context could never produce an entry) | lq-0.1 §2.6 "Overall expiry"; lq-0.2 §2 | F |
| 5 | Direction: `sell_side` taken → **long**; `buy_side` taken → **short** | lq-0.1 §1.9 | F |

- Seed: phase `take` (`DETECTED`).
- `context_start = take.at`, the close of the take minute (lq-0.1 §1.9 "start = take time"; §3 "take: the 1M close").
- The take minute is always open-market (lq-0.2 §1.5), so lq-0.1 §1.11 "no context may start inside a closed window"
  holds by construction.

**S2 — POI path (seeds at the first touch).** For each zone fact `Z` visible at `t` with:

| # | Condition | Source | Tag |
|---|---|---|---|
| 1 | `Z.kind ∈ {fvg, ob}`, 1H or 4H (the lq-0.5 zone facts are exactly the P20 POIs) | lq-0.1 §1.8 P20; lq-0.5 §1 | F |
| 2 | `Z` has a `touch` event with `at ≤ t` (lq-0.5 records only the first touch) | lq-0.1 §1.8 "Freshness", §1.9 `CTX_POI` | F |
| 3 | `t < touch.at + 240 open-market minutes` | lq-0.1 §2.6 | F |
| 4 | Direction: `bull` → **long**; `bear` → **short** | lq-0.1 §1.8 "Direction" | F |

- Seed: phase `context_confirmed` (`DEVELOPING`), with `context_start = context_confirmed_at = touch.at`
  (lq-0.1 §1.9).

**Confluence and simultaneous anchors** (lq-0.1 §1.8 "Ranking", §1.9 "Confluence", A5). lq-0.1 forms *one* context
from:
- a sweep and a POI touch within 1 h, in the same direction (earliest start, latest confirmation);
- several POIs touched at once (the rank picks the reported POI).

Under the candidate model these components can be seeded at different instants. **They become one candidate by the
approved O-2 rule (a), with the take group of O-2b (§11, §15, §17):**
- A sweep and a same-direction POI touch within 1 h of each other (measured between `sweep.at` and `touch.at`) are
  one context. The candidate seeded first survives (on a tie, the sweep path). The other one ends with
  `sr.CONFLUENCE_ABSORBED`, which links it to the survivor.
- `context_start` is the earliest start and `context_confirmed_at` the latest confirmation. Windows not yet passed
  run from the latter.
- Same-direction POIs first visible at the same instant form one candidate. Its primary anchor is the top lq-0.1
  §1.8 rank: 4H > 1H, then fresh, then confluence, then newer.

### 5.2 Transitions

Every transition is stamped by the engine with `at = t`, the evaluation instant (arch §4.1 rule 2). The "becomes
true at" column gives the timestamp of the underlying observation, which becomes usable at the first evaluation
instant at or after it (§9).

| From phase | Condition | To | Reason code | Becomes true at | Source | Tag |
|---|---|---|---|---|---|---|
| `take` | no `sweep` / `run` / `gap` on the anchor yet | stay | `sr.TAKE_UNDECIDED` | — | lq-0.1 §2.3 | F |
| `take` | anchor `sweep` event | `context_confirmed` | — | `sweep.at` (the judging 15M close) | lq-0.1 §1.5, §1.9 | F |
| `take` | anchor `run` event | end `INVALIDATED` | `sr.LIQUIDITY_RUN` | `run.at` | lq-0.1 §2.3 | F |
| `take` | anchor `gap` event | end `UNEVALUABLE` | `DATA_GAP` (+ `AFTER_DATA_GAP_RESET`) | `gap.at` | lq-0.2 §0.4, §3.3 | F |
| 2–5 | sweep path: anchor `sweep_failed` (a 15M close beyond `sweep_extreme`) | end `INVALIDATED` | `sr.CONTEXT_INVALIDATED` | `sweep_failed.at` | lq-0.1 §1.5, §2.3; lq-0.4 | F |
| 2–5 | POI path: a session 15M close beyond the POI's far side (long: `close < bottom`) | end `INVALIDATED` | `sr.CONTEXT_INVALIDATED` | that 15M close | lq-0.1 §1.8 P22, §2.3 | F |
| 2–5 | POI path: POI `invalid` event | end `INVALIDATED` | `sr.POI_INVALIDATED` | `invalid.at` | lq-0.1 §2.3; lq-0.5 §1 | F |
| 2–5 | POI path: POI `mitigated` event (480 open-market minutes after the touch) | end `EXPIRED` | `sr.POI_EXPIRED` | `mitigated.at` | lq-0.1 §2.3 P21; lq-0.2 §1.8 | F (unreachable while the lifetime is 240 min; kept for completeness) |
| 1–5 | `t ≥ context_start + 240 open-market minutes` | end `EXPIRED` | `sr.CONTEXT_EXPIRED` | the boundary instant | lq-0.1 §2.6 "Overall expiry"; lq-0.2 §2 | F (rule); D, approved (code name; lq-0.1 names none — §17.3); boundary per O-12 (approved): expired when `t ≥` the boundary, so a decision needs `C <` it |
| 2–5 | opposite-direction sr candidate open at phase ≥ 2 | stay (no stage is evaluated) | `sr.CONFLICT_CONTEXT` | — | lq-0.1 §2.3 | F (rule); mechanism **C4** |
| 2 | POI-only context and class `COUNTERTREND` | stay | `sr.COUNTERTREND_NEEDS_SWEEP` | — | lq-0.1 §2.1(a) | F |
| 2 | no provisional target (§6.3) | stay | `sr.NO_TARGET` | — | lq-0.1 §1.10, §2.3 | F |
| 2 | stage 3 passes (§5.3) | `htf_confirmed` | — | the passing 15M close | lq-0.1 §2.4 | F |
| 2 | latest completed 15M close in the window is on the wrong side of EMA5 | stay | `sr.EMA_AGAINST` | — | lq-0.1 §2.4 | F |
| 2 | countertrend, EMA condition met, no 15M break yet | stay | `sr.COUNTERTREND_NEEDS_15M_BREAK` | — | lq-0.1 §2.1(b), §2.4 | F |
| 2 | stage-3 window ended without a pass | end `EXPIRED` | `sr.CONFIRMATION_EXPIRED` | close of the 8th window entry | lq-0.1 §2.4; lq-0.2 §2 | F |
| 3 | stage 4 passes (§5.3) | `ltf_break` | — | the 5M break close | lq-0.1 §2.5 | F |
| 3 | no 5M break in the setup direction yet | stay | `sr.NO_5M_BREAK` | — | lq-0.1 §2.5 | F |
| 3 | 5M break(s) exist, but none has displacement | stay | `sr.NO_DISPLACEMENT` | — | lq-0.1 §2.5 | F |
| 3 | stage-4 window ended without a pass | end `EXPIRED` | `sr.SETUP_EXPIRED` | close of the 12th 5M window entry | lq-0.1 §2.5; lq-0.2 §2 | F (rule); terminal by lq-0.1 §1.9 "or expires"; counting **O-19** |
| 4 | entry zone (§6.1) and target (§6.3) both exist | `zone_set` | — | `t` | lq-0.1 §2.6 | F |
| 4 | no 3M FVG or OB qualifies | stay | `sr.NO_3M_ZONE` | — | lq-0.1 §2.6 | F |
| 4 | zone exists, no target | stay | `sr.NO_TARGET` | — | lq-0.1 §1.10 | F |
| 5 | no 1M bar has traded into the zone since its `confirmed_at` | stay | `sr.NO_RETEST` | — | lq-0.1 §2.6 | F |
| 5 | retest seen; the 3M bar closing at `t` is not a confirming candle | stay | `sr.NO_CONFIRMING_CANDLE` | — | lq-0.1 §2.6 P28 | F |
| 5 | the 3M bar closing at `t` is a confirming candle (§6.2) | propose `zone_retest` → engine risk check (§6.4) | — | `C = t` | lq-0.1 §2.6, §3.1 item 1 | F |
| 5 | a session 3M close beyond the zone's far side | end `INVALIDATED` | `sr.ZONE_INVALIDATED` | that 3M close | lq-0.1 §2.6 | F (the trigger); terminal per O-10 (approved) |
| 4–5 | 10 session 3M entries after the 5M break closed without a SETUP | end `EXPIRED` | `sr.TRIGGER_EXPIRED` | close of the 10th 3M entry | lq-0.1 §2.6 P31; lq-0.2 §2 | F ("the context is consumed"); counting **O-19** |
| any | lq-0.2 reset (missing open-market 1M entry) | end `UNEVALUABLE` | `DATA_GAP` + `AFTER_DATA_GAP_RESET` | the invalid entry's close | lq-0.2 §0.4, §3.2 | F |
| any | an evaluability requirement (§3.4) fails without a reset | stay | that code (kind UNEVALUABLE) | — | lq-0.1 §2.7; lq-0.2 §3.3 | F (classification); stay, per O-15 (approved) |

**Order inside one instant (O-13, approved).** At each `t`, the module evaluates the following in this order and reports
the first applicable code:
1. data and evaluability (engine);
2. anchor terminal events (`run`, `gap`, `sweep_failed`, the POI's far side, `invalid`, `mitigated`);
3. the zone's far side;
4. lifetime and window expiries;
5. conflict;
6. stage progress.

Exception: at a window's last entry, the pass test runs before that window's expiry, because the window is inclusive
(lq-0.1 "within 8 completed 15M bars").

**Several phases in one instant.** lq-0.1 lets stages pass together. For example, stage 4 may already hold when stage
3 passes ("the break may come before the 15M confirmation", §2.5), and the confirming 3M candle may close at the same
instant.
- The engine must re-apply `step` within the same `t` until the module returns `stay` or `end`.
- Each transition is recorded separately with the same `at`.
- Arch §4.1 rule 1 ("no skipping") holds, because each move is one phase.

**Arch conflict C3:** arch §4.1 and §7.1 describe one step per instant. See §15.

### 5.3 Stage conditions (exact)

**Stage 3 — 15M** (lq-0.1 §2.4, P26; lq-0.2 §2). F, except where marked.

- **Window:** the first 8 session 15M entries with `closes_at ≥ context_confirmed_at`.
  - The sweep's own 15M bar counts as entry 1 (O-3, approved). lq-0.1 §6 evaluates EMA5 at the sweep close.
- **EMA condition:** the latest completed 15M close in the window lies on the setup side of EMA5 at that bar
  (`ema_at`):
  - long: `close > EMA5`; short: `close < EMA5`.
  - Equality is not the setup side (O-4, approved).
  - The test is applied to the **latest** completed 15M close, at the instant all other stage-3 conditions hold
    (O-5, approved).
- **Context check:** the passing bar does not invalidate the context. If it did, row 2–5 of §5.2 has already ended the
  candidate.
- **Countertrend only:** a 15M structure break in the setup direction (`up` event for a long) is also required. Its
  event's `at` must satisfy `context_start ≤ at ≤ t`, inside the stage-3 window (O-6, approved).

**Stage 4 — 5M** (lq-0.1 §2.5, P27; lq-0.2 §2). F, except where marked.

- **Break:** a 5M structure event in the setup direction (`structure()` `up` / `down`, the §1.3 close-beyond rule,
  break distance 0.00, P12) with:
  - `closes_at ≥ context_start`;
  - `closes_at ≤` the close of the 12th session 5M entry after the stage-3 pass.
- **Leg:** `[O, b]`.
  - `b` = the break entry; the leg starts at the broken reference swing's pivot entry (`event.ref`).
  - `O` = the entry with the lowest low (long) or highest high (short) in the leg, rightmost on ties (lq-0.1 §1.7;
    tie rule from lq-0.5 §1).
- **Displacement:** the leg contains a qualified same-direction FVG on 5M or 3M (P13, P14). What "inside the leg"
  means that all three FVG bars lie in `[O, b]` (O-8, approved).
- **Several qualifying breaks:** use the most recent qualifying break at the first instant stage 4 holds. It is
  fixed from then on (O-7, approved).
- **Counting "after":** count entries opening at or after the event (O-19, approved).
- **Protected extreme:** `PX` = low of `O` (long) or high of `O` (short).

**Stage 5 — 3M** (lq-0.1 §2.6, P28–P31). Entry zone: §6.1. Confirming candle: §6.2.

### 5.4 Setup class (lq-0.1 §2.1, F)

The class is computed **at every evaluation instant** from the 4H state at `t` ("at the decision time"), so it can
change during a candidate's life.

| 4H state at `t` | Long | Short |
|---|---|---|
| BULLISH | WITH_TREND | COUNTERTREND |
| BEARISH | COUNTERTREND | WITH_TREND |
| TRANSITION_UP | TRANSITION | COUNTERTREND |
| TRANSITION_DOWN | COUNTERTREND | TRANSITION |
| unknown (the set has more than one member) | UNEVALUABLE `HTF_STATE_UNKNOWN_4H` | same |

- **COUNTERTREND requires:**
  - (a) a sweep context or a confluence (`sr.COUNTERTREND_NEEDS_SWEEP` otherwise);
  - (b) the stage-3 15M break.
- **1H state:** recorded and never required (lq-0.1 §2.1).

---

## 6 · Levels: entry, stop, target, invalidation and expiry

All levels are proposed by the module in a `Levels` record (arch §5.2), first at phase `zone_set`. Risk numbers are
computed by the engine, never by the module.

### 6.1 Entry zone (lq-0.1 §2.6, F; selection details per O-8 and O-9, approved)

1. The most recent (by `confirmed_at`) qualified 3M FVG in the setup direction **inside the 5M break leg**.
   "Inside" means all three bars lie in `[O, b]` (O-8).
2. If there is none: the 3M OB "from the same leg" (lq-0.1 §1.7 applied on 3M: P17 full candle range, P18
   displacement, P19 no doji, origin window `[O − 3, O]`). Per O-9, this is the most recent 3M OB in the setup
   direction whose candle opens inside `[O, b]` and which is confirmed by `t`.
3. If neither: stay `sr.NO_3M_ZONE`.

Once set at `zone_set`, the zone does not change.

### 6.2 Confirming candle and entry

- **Retest:** after the zone's `confirmed_at`, a 1M bar trades into the zone: `low ≤ top` and `high ≥ bottom`
  (lq-0.1 §2.6, F; the same intersection test as `state/lifecycle.touched`).
- **Confirming candle (P28, F):** the 3M bar closing at `t` traded into the zone, closes in the setup direction
  (long: `close > open`), **and** closes beyond the near edge (long: `close > top`; short: `close < bottom`).
- **Decision:** evaluation instant `C = t`; availability `A = C + D` with `D = 20 s` (lq-0.1 §2.6, §3.1, F).
- **Entry:** market at the earliest eligible 1M open at or after `A`, which must be an open-market minute
  (lq-0.1 §3.1; lq-0.2 §2). This is engine-owned (§12).
- **Entry reference** for room and risk-reward at `C`: the confirming 3M close (P24, F). `room_at_fill` is also
  reported.

### 6.3 Target (lq-0.1 §1.10, P23, F)

- **Candidates:** active (`state_at(t) == active`) liquidity facts on the trade side. For a long, these are
  `buy_side` levels and pools on 1H and 4H, plus `liq.pdh`, above the entry reference; mirrored for a short.
  - Pooled members are not active, so a pool is a single candidate (`facts/model.py`).
- **Selection:** the **nearest** candidate in the trade direction, whatever its timeframe. A nearer pool is never
  skipped to manufacture room.
- **Provisional target** (stage 2): the same rule, measured from the latest completed 3M close at `t`.
  - If there is none: `sr.NO_TARGET`.
- **Re-selection:** before entry, the target is re-selected at every instant. A target taken before the trigger
  therefore drops out automatically, as lq-0.1 requires.
  - Between `C` and the eligible open, a target that is reached cancels the entry (`TARGET_TAKEN_BEFORE_ENTRY`,
    engine) and is not re-selected.
  - After entry, the target is fixed.

### 6.4 Stop and risk-policy checks

| Item | Rule | Owner | Source | Tag |
|---|---|---|---|---|
| Stop | long `PX − buffer`, short `PX + buffer`; `buffer = max(0.10 × ATR(5M), 0.20)` | module | P30 | F; ATR through the last completed 5M bar with `closes_at ≤ C` (O-11, approved) |
| Minimum room | `room = |target − entry_ref| ≥ 10.00`, else WAIT `RISK.TARGET_TOO_CLOSE` | risk policy | lq-0.1 §1.10 (brief) | F |
| Minimum risk-reward (gross) | `room ≥ 1.5 × stop_distance` (identical to `room / stop_distance ≥ 1.5` for a positive stop distance), else WAIT `RISK.RR_TOO_LOW` | risk policy | P25; arch §5.2 | F |
| Stop sanity | `stop_distance ≥ 0.25 × ATR(15M)`, else WAIT `RISK.STOP_TOO_TIGHT` | risk policy | A4 | F; ATR through the last completed 15M bar with `closes_at ≤ C` (O-11, approved) |
| After a failed check | stay in `zone_set` (`AWAITING_CONFIRMATION`). A later confirming candle inside the trigger timeout may still pass. | engine | lq-0.1 §2.6 (these are WAIT codes, not consumption); arch §5.2 | F |
| Display | `rr_gross` and `rr_net` truncated to 2 dp. The check always compares exact decimals. | engine | arch §5.2; CLAUDE.md "bcmath truncates" | D (display only) |

### 6.5 Invalidation and expiry summary

| Condition | Applies in phases | Result |
|---|---|---|
| anchor `run` | 1 | `INVALIDATED sr.LIQUIDITY_RUN` |
| anchor `sweep_failed` / POI far-side 15M close | 2–5 | `INVALIDATED sr.CONTEXT_INVALIDATED` |
| POI `invalid` | 2–5 | `INVALIDATED sr.POI_INVALIDATED` |
| POI `mitigated` | 2–5 | `EXPIRED sr.POI_EXPIRED` |
| 3M close beyond the zone's far side | 5 | `INVALIDATED sr.ZONE_INVALIDATED` (terminal, O-10) |
| stage-3 window (8 × 15M) | 2 | `EXPIRED sr.CONFIRMATION_EXPIRED` |
| stage-4 window (12 × 5M after the stage-3 pass) | 3 | `EXPIRED sr.SETUP_EXPIRED` |
| trigger timeout (10 × 3M after the 5M break) | 4–5 | `EXPIRED sr.TRIGGER_EXPIRED` |
| overall lifetime (240 open-market minutes from `context_start`) | 1–5 | `EXPIRED sr.CONTEXT_EXPIRED` |

`expires_at` in `Levels` = the earliest of the trigger timeout and the overall lifetime, as known at `t`.

After `TRIGGERED` none of these apply. Exits are the simulator's: stop, target, max hold, session close, unresolved
(lq-0.1 §4).

---

## 7 · Reason codes

Kinds:
- **WAIT** — stay, counted as WAIT;
- **END-I / END-E** — terminal `INVALIDATED` / `EXPIRED`, reported as WAIT with that code at the instant it happens,
  as in lq-0.1;
- **U** — UNEVALUABLE, never folded into WAIT;
- **CANCELLED** — counted separately from WAIT and from trades (lq-0.1 §2.6, §3.1 item 8).

| `sr-0.1` code | lq-0.1 code | Kind | Raised by | lq-0.1 § |
|---|---|---|---|---|
| `sr.TAKE_UNDECIDED` | `TAKE_UNDECIDED` | WAIT | module | §2.3 |
| `sr.LIQUIDITY_RUN` | `LIQUIDITY_RUN` | END-I | module | §2.3 |
| `sr.NO_CONTEXT` | `NO_CONTEXT` | WAIT | engine, when sr holds no open candidate (reported as `NO_CANDIDATE` + module) | §2.3 |
| `sr.CONTEXT_INVALIDATED` | `CONTEXT_INVALIDATED` | END-I | module | §2.3 |
| `sr.POI_INVALIDATED` | `POI_INVALIDATED` | END-I | module | §2.3 |
| `sr.POI_EXPIRED` | `POI_EXPIRED` | END-E | module | §2.3 |
| `sr.CONTEXT_USED` | `CONTEXT_USED` | seed refused (logged; no candidate) | engine (rule 5) | §1.9, §2.3 |
| `sr.COUNTERTREND_NEEDS_SWEEP` | `COUNTERTREND_NEEDS_SWEEP` | WAIT | module | §2.1(a), §2.3 |
| `sr.NO_TARGET` | `NO_TARGET` | WAIT | module | §1.10, §2.3 |
| `sr.CONFLICT_CONTEXT` | `CONFLICT_CONTEXT` | WAIT | engine, per the module declaration (C4) | §2.3 |
| `sr.EMA_AGAINST` | `EMA_AGAINST` | WAIT | module | §2.4 |
| `sr.COUNTERTREND_NEEDS_15M_BREAK` | `COUNTERTREND_NEEDS_15M_BREAK` | WAIT | module | §2.1(b), §2.4 |
| `sr.CONFIRMATION_EXPIRED` | `CONFIRMATION_EXPIRED` | END-E | module | §2.4 |
| `sr.NO_5M_BREAK` | `NO_5M_BREAK` | WAIT | module | §2.5 |
| `sr.NO_DISPLACEMENT` | `NO_DISPLACEMENT` | WAIT | module | §2.5 |
| `sr.SETUP_EXPIRED` | `SETUP_EXPIRED` | END-E | module | §2.5 |
| `sr.NO_3M_ZONE` | `NO_3M_ZONE` | WAIT | module | §2.6 |
| `sr.NO_RETEST` | `NO_RETEST` | WAIT | module | §2.6 |
| `sr.NO_CONFIRMING_CANDLE` | `NO_CONFIRMING_CANDLE` | WAIT | module | §2.6 |
| `sr.ZONE_INVALIDATED` | `ZONE_INVALIDATED` | END-I (terminal, O-10) | module | §2.6 |
| `sr.TRIGGER_EXPIRED` | `TRIGGER_EXPIRED` | END-E | module | §2.6 |
| `sr.CONTEXT_EXPIRED` | — (lq-0.1 names no code for the 4 h limit) | END-E | module | §2.6 "Overall expiry" (D: name) |
| `RISK.TARGET_TOO_CLOSE` | `TARGET_TOO_CLOSE` | WAIT | engine (risk policy) | §1.10, §2.6 |
| `RISK.RR_TOO_LOW` | `RR_TOO_LOW` | WAIT | engine | §1.10, §2.6 |
| `RISK.STOP_TOO_TIGHT` | `STOP_TOO_TIGHT` | WAIT | engine | §2.6 |
| `ENTRY_ROOM_LOST`, `ENTRY_RR_LOST`, `ENTRY_STOP_TOO_TIGHT`, `STOP_HIT_BEFORE_ENTRY`, `TARGET_TAKEN_BEFORE_ENTRY`, `ENTRY_BAR_MISSING` | same | CANCELLED | engine | §2.6, §3.1 |
| `MARKET_CLOSED`, `SESSION_END_NEAR` | same | WAIT | engine (calendar) | §1.11, §2.6; lq-0.2 §3.3 |
| `POSITION_OPEN`, `DAILY_LIMIT` | same | WAIT | engine (risk policy; one book per module, arch U7) | §2.6, §4 |
| `HTF_STATE_UNKNOWN_4H` | `HTF_UNKNOWN` | U | engine (requirement) | §2.1, §2.2; lq-0.2 §3.3 |
| `DATA_GAP`, `AFTER_DATA_GAP_RESET` | `DATA_GAP`, `DATA_GAP_4H` | U | engine | §2.2, §2.7; lq-0.2 §3.3 |
| `ATR_WARMUP_3M`, `ATR_WARMUP_5M` | `ATR_WARMUP` | U | engine | §2.7; lq-0.2 §3.3 |
| `EMA_WARMUP_15M` | `EMA_WARMUP` | U | engine | §2.4, §2.7; lq-0.2 §3.3 |
| `HTF_FACTS_INCOMPLETE_1H`, `HTF_FACTS_INCOMPLETE_4H`, `PREVIOUS_DAY_INCOMPLETE` | — (added by lq-0.2) | U | engine | lq-0.2 §3.3 |
| `PARITY_EXCLUDED`, `FLAT_DATA` | same | U | engine | §1.11, §2.7 |
| — | `HTF_FORMING_ONLY` | **not emitted** (O-16, approved: covered by `HTF_STATE_UNKNOWN_4H`, `NO_CONTEXT` and `NO_TARGET`) | — | §2.2 |
| `sr.CONFLUENCE_ABSORBED` | — | END-I (the absorbed candidate, linked to the survivor; O-2 (a), approved) | module | §1.9 "single context" |

---

## 8 · Counter-evidence checks

Every check runs on every `step` from phase 2 onwards. When a check finds nothing, it records an `absence` evidence
item naming what was checked (arch §5.1). No check carries a weight.

| Check (`counter_checks`) | Records `against` when | Records `absence` when | Blocking? | Source | Tag |
|---|---|---|---|---|---|
| `against.htf_class` | class is COUNTERTREND | WITH_TREND or TRANSITION (class recorded) | **Yes, only as the §2.1 gates** (needs a sweep; needs a 15M break) | lq-0.1 §2.1 | F |
| `against.h1_state` | 1H state is opposite to the direction | otherwise (state recorded) | no (recorded only) | lq-0.1 §2.1 | F |
| `against.obstacle_poi` | an opposing, unmitigated 1H/4H POI lies between the entry reference and the target | none between them | no ("not a gate in lq-0.1") | lq-0.1 §1.10 | F |
| `against.dealing_range` | long in 4H premium / short in 4H discount | otherwise (position recorded) | no ("not a gate") | lq-0.1 §1.3 | F |
| `against.conflict_context` | an opposite sr context is open (§5.2) | none | yes (WAIT) | lq-0.1 §2.3 | F |
| `against.regime` | the 15M or 1H `regime-0.2` label opposes the direction (`trending_down` for a long; mirrored) | otherwise (labels recorded) | no | lq-0.5 §3 ("descriptive … not a gate") | D (new, record-only) |
| `for.poi_confluence` (neutral when 0) | — | count of lq-0.1 §1.8 confluence items: FVG+OB overlap · a liquidity level within T of the zone · 4H discount/premium | no (reporting and rank only) | lq-0.1 §1.8 | F |

The checks change nothing in sr-0.1's behaviour except the two that lq-0.1 already gates (`htf_class`,
`conflict_context`). That is deliberate: preservation.

---

## 9 · Evaluation cadence and timestamps

- **Cadence:** `evaluate_on = {3M}`, every open-market session 3M close (lq-0.1 §3.1 item 1 "evaluation instant C";
  §3 "decision and entry timing").
  - 15M and 1H closes coincide with 3M closes.
  - A 5M close at :05, :10, :20, :25, :35, :40, :50 or :55 becomes usable at the next 3M close, 1–2 min later.
  - A fact confirmed at a 1M close inside a 3M bar becomes usable at the next 3M close (lq-0.1 §3, F).
  - arch U8 said "3M closes + 1M for retest". The 1M retest is an *input* read at 3M closes, not an evaluation
    instant, so `evaluate_on = {3M}` matches lq-0.1 exactly.
- **No evaluation inside a closed window.** An instant `t` with `SessionCalendar.closed(t)` set is WAIT
  `MARKET_CLOSED` by rule. It reads no data and does not call the module (lq-0.2 §3.3).
  - The windows are half-open, so the 3M close at exactly 17:00 NY is a closed instant.
- **Timestamp sources** (lq-0.1 §3 "Confirmation timestamps", F):

| Observation | Timestamp | First usable at |
|---|---|---|
| take | close of the take minute (`taken.at`) | the next 3M close ≥ it |
| sweep / run / `sweep_failed` | the judging 15M close | that instant (a 3M close) |
| POI touch | close of the touch minute | the next 3M close ≥ it |
| POI `invalid` | the zone's own-timeframe close | that instant |
| POI `mitigated` | touch + 480 open-market minutes | the next 3M close ≥ it |
| 15M EMA / structure | the 15M close | that instant |
| 5M break | the 5M close | the next 3M close ≥ it |
| 3M FVG / OB | close of bar `i + 1` / of the break bar | that instant |
| 4H / 1H state | that bar's close | that instant or later |
| confirming candle | `C` = its 3M close | `C`; actionable at `A = C + 20 s` |

- **Evidence `observed_at`:** a fact item uses the event's `at`; a derived item uses `ctx.t`. The engine rejects any
  item with `observed_at > t` (arch §7.2 T2).

---

## 10 · Parameters

The F/D/S tag is defined in §0. The "lq-0.1 tag" column keeps lq-0.1's own label for traceability. **sr-0.1
introduces no new numerical threshold.**

### 10.1 Module parameters (hashed into `params_hash`)

| # | Parameter | Value | Unit | Tag | lq-0.1 tag | Source | Sensitivity rows (S, registered plan only) |
|---|---|---|---|---|---|---|---|
| SR-1 | Sweep context sources | 1H/4H `liq.level`, `liq.pool`; `liq.pdh` / `liq.pdl` | — | F | D | P3, §1.9 | — (session highs/lows = later version) |
| SR-2 | POI context sources | 1H/4H `fvg`, `ob` (lq-0.5) | — | F | D | P20 | 4H only |
| SR-3 | Confluence pairing window | 1 | hours | F | D | A5, §1.9 | — |
| SR-4 | Context lifetime | 240 | open-market minutes from `context_start` | F | D | §2.6; lq-0.2 §2 | — |
| SR-5 | Stage-3 window | 8 | session 15M entries | F | D,S | P26; lq-0.2 §2 | 4 / 12 |
| SR-6 | Stage-3 condition | close on the setup side of EMA5 (length 5, warm-up 50) | — | F | D,S | P26, §2.4 | cross candle only |
| SR-7 | Countertrend extra conditions | sweep or confluence context; 15M BOS/CHoCH in the direction | — | F | — | §2.1 | — |
| SR-8 | Stage-4 window | 12 | session 5M entries after the stage-3 pass | F | D | P27; lq-0.2 §2 | — |
| SR-9 | 5M swing strength / break distance | k = 2 / 0.00 (strictly beyond) | bars / price | F | D / D,S | P1, P12 | break 0.10 × ATR(5M) |
| SR-10 | Displacement FVG (5M or 3M) | size ≥ 0.15 × ATR(tf); middle range ≥ 1.0 × ATR(tf), body ≥ 0.5 × range | ATR ratio | F | D,S | P13, P14 | size 0.10 / 0.25; range 0.8 / 1.3 |
| SR-11 | 3M OB | full candle range; last opposite candle in `[O − 3, O]`; no doji; displacement in the leg | bars | F | D,S | P17–P19, §1.7 | body only; window `O − 5` |
| SR-12 | Confirming candle | traded into the zone; close in direction **and** beyond the near edge | — | F | D | P28 | close beyond the midpoint |
| SR-13 | Trigger timeout | 10 | session 3M entries after the 5M break | F | D,S | P31; lq-0.2 §2 | 5 / 20 |
| SR-14 | Stop buffer | `max(0.10 × ATR(5M), 0.20)` | ATR ratio / price points | F | D,S | P30 | zone stop (zone far side ± buffer) |
| SR-15 | Target selection | nearest active trade-side 1H/4H level or pool, or PDH/PDL | — | F | D,S | P23 | skip 1H levels closer than 10.00 |
| SR-16 | Entry reference | confirming 3M close | — | F | D | P24 | from the fill |

### 10.2 Risk policy (research plan, per instrument; the same for every module in a round, arch §7.3)

| # | Parameter | Value | Tag | Source | S |
|---|---|---|---|---|---|
| RP-1 | Minimum room | 10.00 points | F | lq-0.1 §1.10 ("brief"); arch U6 | — |
| RP-2 | Minimum risk-reward | 1.5, gross | F | P25 | 1.0 / 2.0 |
| RP-3 | Stop sanity | `stop_distance ≥ 0.25 × ATR(15M)` | F | A4 | — |
| RP-4 | Max hold | 3 h, never across a closure | F | A2; lq-0.2 §2 | 1.5 h / 4 h |
| RP-5 | Risk limits | 4 entries per trading day; no entries after −3R realised | F | A3 | none |

### 10.3 Engine and instrument (not module parameters; listed so that nothing is implicit)

| # | Item | Value | Tag | Source |
|---|---|---|---|---|
| EN-1 | Decision delay `D` | 20 s | F | §2.6, §3.1 (S: 60 s) |
| EN-2 | Eligible open, entry recheck, cancellation codes | lq-0.1 §3.1 items 3–8 | F | §3.1 |
| EN-3 | Simulation | adverse-first, gap fill, max hold, session close, unresolved | F | §4 |
| EN-4 | Slippage rows | 0.00 / 0.10 / 0.25 / 0.50 points per market fill | F | P33 |
| IN-1 | Fee | 0.01% of notional per fill; second column 0.0118% | F | §4 |
| IN-2 | Tick | 0.01 | F | §0, P7 |

### 10.4 Fact-layer rules consumed (owned by lq-0.2 … lq-0.5, not by sr-0.1)

- P4 pool tolerance; P5 level age 120 bars;
- P7 take at 1 tick; P8 `W = 3`; P9 judging timeframe 15M; P10 reclaim = sweep close-back;
- lq-0.4 `sweep_failed` window of 96 session 15M entries;
- P13–P22 zone rules, with the lq-0.5 lifecycle.

Changing any of these is a new **definition**, not a new sr version (lq-0.1 §5 "Versions").

---

## 11 · Anchor identity, deduplication and overlap

| Item | Rule | Tag |
|---|---|---|
| Primary anchor | sweep path: the liquidity fact taken; POI path: the zone fact touched | F (lq-0.1 §1.9) |
| **Take group** (shared with bo-0.1) | Liquidity facts on the **same side** whose `taken` events have the **same take minute** form one take group. Its primary anchor is chosen deterministically: `liq.pool` before `liq.level` before PDH/PDL; then 4H before 1H; then the lowest fact id. The other members are secondary anchors, recorded as evidence (`also_taken`). | **D, approved (O-2b)** |
| Why a take group is needed | A 4H swing high is usually also a 1H swing high at the same price, and the two are separate facts. Without a group, one take would create two identical contexts. lq-0.1 does not say whether that is one context or two. | — |
| `candidate_key` | `hash(module_id, version, params_hash, instrument, direction, primary anchor id)` | D (arch §8.1) |
| One attempt | Once a candidate reaches a terminal state, no sr candidate may be seeded on its take group or its POI again (`sr.CONTEXT_USED`). This includes `CANCELLED`: "once a context produces a SETUP … it can never produce another". | F (lq-0.1 §1.9); arch §4.1 rule 5 |
| Pools | Members absorbed into a pool are `pooled` (not active), so only the pool can seed. A superseded pool is also `pooled`. | F (`facts/liquidity.py`, `05_OBSERVER_FACTS_V0.md` §2) |
| Same module, same direction, different anchors | Separate candidates, clustered by the engine when their entry zones overlap with an identical stop basis (arch §5.5). Each keeps its own id, evidence and outcome. | D (arch) |
| Same module, opposite directions | `sr.CONFLICT_CONTEXT` from phase 2 (§5.2; C4) | F |
| `overlap_group` | `hash(direction, sorted(primary anchor ids))` | D (arch §5.5) |
| Against `breakout_retest` on the same take group | Opposite directions, same anchor. The fact layer emits **either** `sweep` **or** `run` for one take, never both (`facts/liquidity.py` `lifecycle` returns after `run`). So at most one of the two hypotheses survives phase 1, and they can never both reach `AWAITING_CONFIRMATION` on the same anchor. Until the outcome, the engine records `CONFLICT_DIRECTION` (arch §5.5). | F (fact layer); tested (§14 ST-10) |

---

## 12 · Engine-wide rules this module relies on (not restated as module rules)

These rules appear in lq-0.1 but are not specific to sweep-and-reclaim. They belong to the engine, the risk policy or
the research plan, and apply identically to every module.

| lq-0.1 rule | Owner in the architecture | Notes |
|---|---|---|
| §2.7 UNEVALUABLE ≠ WAIT; §3 "Gaps" | engine requirements (arch §5.4) | §3.4 lists sr's declared requirements |
| §1.11 / lq-0.2 §3.3 "no decision inside a closed window" (`MARKET_CLOSED`) | engine + `SessionCalendar` | |
| §1.11 "no new entry later than max hold before a closed window" (`SESSION_END_NEAR`) | engine + `SessionCalendar.session_end_before` | entry at exactly closure − 3 h is allowed ("later than") |
| §3.1 decision availability, eligible open, recheck, cancellation | engine (arch §4.1 rule 1; §7.1 `trigger_and_entries`) | `D` from `DataSource.decision_delay` |
| §4 simulation, costs, risk limits, one position | simulator + risk policy; one book per module (arch U7) | |
| §5 experiment discipline, metrics, baselines, rejection, promotion | research plan (arch §7.3) | sr declares the **sweep-only** baseline (§5 baseline 2); the engine supplies the mirror baseline |
| §3 tests 1–5 | arch §7.2 T1–T4 | |

---

## 13 · Deterministic examples

> **HYPOTHETICAL.** Invented prices for illustration, not market data. E1–E5 restate lq-0.1 §6 (IST, as in the
> source) so the restatement can be checked line by line. E6–E11 are boundary and failure cases.

**E1 — lq-0.1 §6, as transitions** (4H BULLISH; 1H sell-side level 4158.06; bullish 4H FVG 4150.40–4156.90, fresh).

| `t` (IST) | Observation | Transition / decision |
|---|---|---|
| 10:09 (3M) | 1M bar 10:07 low 4156.10 → `taken` 4158.06 at 10:08; 4H FVG `touch` at 10:08 | Seed sweep candidate `take` (`DETECTED`, long, start 10:08) → `sr.TAKE_UNDECIDED`. The POI touch seeds a long POI candidate (seeded at the same instant). |
| 10:15 (15M) | 15M closes 4161.20 > 4158.06 → `sweep`, `sweep_extreme` 4155.70 | → `context_confirmed` (confirmed 10:15; WITH_TREND). The touch at 10:08 is within 1 h of the sweep, in the same direction: the POI candidate ends `sr.CONFLUENCE_ABSORBED`, and the sweep candidate (the sweep path wins the tie) carries the FVG as a secondary anchor with `confluence = true` (O-2). Provisional target 4184.60. Stage-3 entry 1 is the sweep bar (O-3): close 4161.20 < EMA5 4163.00 → `sr.EMA_AGAINST`. |
| 10:30 (15M) | close 4166.40 > EMA5 4163.90 | → `htf_confirmed` (stage-3 pass 10:30; lq-0.1 `WATCH`; engine `WAIT`) |
| 10:36 (3M) | 5M bar 10:30–10:35 closes 4167.80 > 5M swing 4165.20 (confirmed 10:25); leg origin low 4155.70; 3M FVG 4161.90–4163.70 from bars 10:27/10:30/10:33, confirmed 10:36 | → `ltf_break` (`PX` = 4155.70). Under the approved O-8 rule this FVG is **not** inside the leg: its third bar closes 10:36, after the 10:35 break. So lq-0.1's own example would give `sr.NO_3M_ZONE`. **The rows below assume a variant:** the same zone 4161.90–4163.70 from 3M bars 10:24/10:27/10:30, confirmed 10:33, all inside `[O, b]` → `zone_set`. |
| 10:36 | (variant) stop 4155.70 − max(0.10 × 3.5, 0.20) = **4155.35**; target 4184.60 | `zone_set` (`AWAITING`) → engine `WATCH` |
| 10:45 (3M) | bar 10:42–10:45: low 4163.10 (in the zone), open 4164.20, close **4166.00** > top 4163.70 | Confirming candle; `C` = 10:45:00. Room 18.60 ≥ 10.00 ✓; stop distance 10.65 ≥ 0.25 × ATR(15M) ✓; 18.60 ≥ 1.5 × 10.65 = 15.975 ✓ → `zone_retest` (`ACTIONABLE`) → `SETUP`. Displayed `rr_gross` = **1.74** (truncated; lq-0.1 printed the rounded 1.75; the check is unaffected). `A` = 10:45:20. |
| 10:46 (1M) | 10:45 1M bar: high 4166.90, low 4165.40 (no stop or target); 10:46 open 4166.30 | Engine: eligible open 10:46:00 ≥ `A`; recheck room 18.30 ✓, stop distance 10.95 ✓, 18.30 ≥ 16.425 ✓ → `TRIGGERED`, 1R = 10.95 |

**E2 — run instead of a sweep** (lq-0.1 §6 counterfactual). The 10:15, 10:30 and 10:45 15M closes are all below
4158.06 → `run` at 10:45. The candidate ends `INVALIDATED sr.LIQUIDITY_RUN` at 10:45. A `breakout_retest` short on the
same take group advances instead.

**E3 — `RR_TOO_LOW` is not consumption.** Same as E1, but the nearest 1H high is 4179.35. At 10:45: room 13.35 ≥
10.00 ✓, but 13.35 < 15.975 → stays `zone_set` with `RISK.RR_TOO_LOW` (WAIT).
- If a later 3M bar before the trigger timeout is again a confirming candle with room ≥ 1.5 × stop distance, that
  bar produces the SETUP.
  - The timeout is the 10th 3M entry after the 10:35 break: it closes 11:06 if counting starts at the first entry
    opening after the break (10:36–10:39), or 11:03 if it starts at the entry containing the break (10:33–10:36).
    This is O-19.
- Otherwise the candidate ends `EXPIRED sr.TRIGGER_EXPIRED` at 11:06.

**E4 — countertrend.** As E1 with 4H BEARISH: the class is COUNTERTREND, and the sweep context qualifies (2.1(a)). At
10:30 EMA5 is satisfied but no 15M up-break exists → `sr.COUNTERTREND_NEEDS_15M_BREAK` until one closes inside the
stage-3 window.
- A POI-only context in the same state stays `sr.COUNTERTREND_NEEDS_SWEEP` at phase 2.

**E5 — cancellation** (lq-0.1 §6). The 10:46 open is 4170.00:
- room 14.60;
- stop distance 14.65;
- 14.60 < 21.975 → `CANCELLED ENTRY_RR_LOST`.

It is not a trade, a WAIT or a loss. The context is used (§11).

**E6 — stage-3 window boundary** (O-3: the sweep bar is entry 1). The sweep is confirmed at 10:15, so entries
1–8 close at 10:15, 10:30, …, 12:00.
- **(a)** The 12:00 close is the first above EMA5 → passes at 12:00. The pass is evaluated before the window's expiry.
- **(b)** No close above EMA5 through 12:00 → `EXPIRED sr.CONFIRMATION_EXPIRED` at 12:00. A 12:15 close above EMA5 is
  irrelevant.
- **(c)** The window spans the daily break: the 15M entries inside the closure are not in the series, so entry 8 is
  later in clock time (lq-0.2 §2).

**E7 — a sweep close exactly at the level.** The 10:15 15M close is exactly 4158.06.
- lq-0.1 §1.5 text: "closes back on the original side (`close < level` for buy-side)". Read literally for a sell-side
  level, `close > level` is needed, so equality is neither a sweep nor beyond.
- The fact layer (`facts/liquidity.py`: `beyond = close < level` for sell-side, sweep = not beyond) records a
  **sweep** at 10:15.

sr-0.1 consumes the fact, so this is a sweep (§15 A1).

**E8 — conflict.** A buy-side 1H level is swept at 10:45 (a short context, phase 2) while E1's long candidate is at
phase 2. Both stay `sr.CONFLICT_CONTEXT`; no stage is evaluated for either; their windows and lifetimes keep running.
- When one ends (invalidated or expired), the other resumes at the next instant.
- If the long had already passed stage 3 (phase 3) when the short context confirmed, both are still held, because
  lq-0.1's rule applies to "simultaneous active … contexts" (C4).

**E9 — stop hit before entry.** E1, but the 10:45 1M bar's low is 4155.30 ≤ stop 4155.35 → `CANCELLED
STOP_HIT_BEFORE_ENTRY` (engine, lq-0.1 §3.1 item 6).

**E10 — data gap.** The 1M bar 10:21 is missing (an open-market minute). Under lq-0.2 §0.4 that is a reset:
- every open candidate ends `UNEVALUABLE DATA_GAP` + `AFTER_DATA_GAP_RESET` at 10:22;
- the lifecycle of the anchor facts is dropped;
- instants until the requirements of §3.4 hold again are `UNEVALUABLE`.

**E11 — closure** (NY time, EDT).
- A take in the 1M bar opening 16:59 Thursday is taken at 17:00. 17:00 is a closed instant, so the seed is first
  proposed at 18:03, the first open-market 3M close after the reopen.
- The `W = 3` judging bars are the 15M entries closing 17:00, 18:15 and 18:30. The break hour is not in the series.
- Any SETUP whose eligible open is later than 14:00 NY on a day whose closure starts 17:00 is WAIT
  `SESSION_END_NEAR` (engine).

---

## 14 · Tests required (before sr-0.1 output is reported; P4 acceptance)

| # | Test | Establishes | Source |
|---|---|---|---|
| ST-1 | **Golden example:** E1 as a fixture with exact timestamps, transitions, levels and codes (with the approved O-8 rule: lq-0.1's own FVG gives `NO_3M_ZONE`; the E1 variant gives the SETUP) | restatement fidelity | lq-0.1 §6 |
| ST-2 | **One fixture per reason code** in §7, each reached with an exact `at`; every code is reachable, or documented as unreachable (`sr.POI_EXPIRED` while SR-4 < P21) | completeness | lq-0.1 §2 |
| ST-3 | **Independent oracle:** a straight-line implementation of lq-0.1 §2 written only from `01_DEFINITIONS.md` and lq-0.2 (no engine, no module contract), run over the development period on the lq-0.5 snapshot. The per-instant decision, code and levels must equal engine + sr-0.1. Any difference is a defect or an ambiguity and stops P4. | **preservation** | pattern of the independent re-derivations in `09_…`, `10_…` |
| ST-4 | **Boundaries:** window counts across closures (8 / 12 / 10 session entries; E6c); EMA equality (O-4); the exact-level sweep (E7); 240-minute lifetime at the boundary (O-12); the 17:00 NY closed instant and the 16:59 take (E11); `SESSION_END_NEAR` at exactly closure − 3 h | exact rules | lq-0.2 §1.5, §2 |
| ST-5 | **Purity (T5):** two runs on identical inputs give byte-identical steps; an AST scan proves the module imports only `engine.contracts` and `context`, and nothing from `facts/`, `live/`, `store/`, `viewer/`, other modules or the Coach | module purity | arch §7.2 T5 |
| ST-6 | **Truncation invariance (T1)** on candidate transitions, with cut times inside `W`, inside each stage window, between `C` and `A`, and between `A` and the eligible open | causality | lq-0.1 §3 test 1; arch T1 |
| ST-7 | **No future evidence (T2)** and **HTF perturbation (T3):** replacing the forming 4H, 1H, 15M and 5M bars with arbitrary values changes no transition before their close | causality | lq-0.1 §3 tests 3–4 |
| ST-8 | **No instrument literal (T6):** the only price values in the module are SR-14's 0.20 floor in `params.py`; 10.00 and 1.5 come from the risk policy | instrument-free core | arch T6 |
| ST-9 | **Dedup:** a 1H and a 4H level at the same price taken in the same minute → one candidate (O-2b); pool supersession; a replay restarted mid-period yields the same candidate keys | identity | arch §5.5 |
| ST-10 | **Mutual exclusion with bo-0.1:** on every take group in the development period, sr and bo never both pass phase 1 | competition | §11 |
| ST-11 | **Fact layer untouched:** all four snapshots rebuild to their recorded hashes; no module or engine path writes facts | no regression | `OVERNIGHT_COMPLETION_REPORT.md` §3 |
| ST-12 | **Risk arithmetic:** the checks compare exact decimals (13.35 vs 15.975); the display truncates (1.74, not 1.75) | exactness | arch §5.2 |

Live = replay (T4) belongs to P8 (shadow), not P4.

---

## 15 · Ambiguities, contradictions and open questions (owner decisions)

**All recommended resolutions below were approved by the owner on 2026-10-14** (decision record §17). They are
sr-0.1 module rules. lq-0.1 … lq-0.5 are not amended.

### 15.1 Ambiguities in the inherited specification

| # | Issue | Where | Recommended resolution |
|---|---|---|---|
| A1 | A 15M close exactly at the level. lq-0.1 §1.5 says `close < level` (buy-side) is a sweep, and run needs all closes beyond. The implemented fact layer counts an equal close as a sweep (`not beyond`, with `beyond` strict). | lq-0.1 §1.5 vs `facts/liquidity.py` | **Keep the fact layer as authoritative** (lq-0.2 … lq-0.5 were built, reviewed and approved with it). Record the difference in the lq history docs; no change. |
| O-1 | sr includes `CTX_POI` contexts (POI-only), which are not sweeps | lq-0.1 §1.9 | **Keep them in sr-0.1** (exact preservation), reported separately by context type (lq-0.1 §5 breakdowns). A POI-only module would be a later, separate id. |
| O-2 | **Confluence and simultaneous POIs as one context**, under candidates seeded at different instants | lq-0.1 §1.8 "Ranking", §1.9, A5 | **(a)** When a sweep and a same-direction POI touch fall within 1 h (measured between `sweep.at` and `touch.at`), the earlier-seeded candidate (tie: the sweep path) absorbs the other. The absorbed one ends with `sr.CONFLUENCE_ABSORBED` and a link: explicit, never silent. `context_start` = the earliest, `context_confirmed_at` = the latest, and windows not yet passed run from the latter. Same-direction POIs first visible at the same instant form one candidate; its primary anchor is the top lq-0.1 §1.8 rank (4H > 1H → fresh → confluence → newer). **(b)** The alternative (arch default): keep both as separate candidates in one overlap group. That deviates from lq-0.1's "single context". Recommend (a). |
| O-2b | Several liquidity facts taken in the same minute (a 1H and a 4H level at one price; pool and level) | lq-0.1 silent | The **take group** of §11: one candidate, deterministic primary anchor |
| O-3 | Does the sweep's own 15M bar count as stage-3 window entry 1? | lq-0.1 §2.4 vs the §6 example (EMA tested at the sweep close) | **Yes:** the window is the first 8 entries with `closes_at ≥ context_confirmed_at` |
| O-4 | `close == EMA5` | lq-0.1 §2.4 "on the setup side" | **Not on the setup side** (strict), as `close > top` in P28 |
| O-5 | P26 "any completed close on the setup side within 8 bars" vs `EMA_AGAINST` "latest completed close on the wrong side". They differ when the stage is blocked (conflict, countertrend break pending) at the bar that was on the right side. | lq-0.1 §2.4, P26 | **Latest close at the instant all other stage-3 conditions hold.** "Not necessarily the cross candle" then means that a close already on the right side at context confirmation counts. |
| O-6 | When must the countertrend 15M break occur? | lq-0.1 §2.1(b) | Any 15M `up` / `down` structure event in the setup direction with `context_start ≤ at ≤ t`, inside the stage-3 window |
| O-7 | Several qualifying 5M breaks: which one defines the leg, `PX` and the trigger-timeout start? | lq-0.1 §2.5 | The **most recent** qualifying break at the first instant stage 4 holds; fixed thereafter |
| O-8 | "Inside the 5M break leg" for the displacement FVG (stage 4) and the 3M entry FVG (stage 5). Under the normative text ("by construction") all three bars lie in `[O, b]`, as lq-0.5 implements for OB displacement. The §6 example's FVG closes 10:36, after the 10:35 break. | lq-0.1 P15, §2.5, §2.6 vs §6 | **All three bars inside `[O, b]`** (normative text plus the lq-0.5 precedent). The §6 example is then illustrative and yields `NO_3M_ZONE` unless another FVG qualifies. If the owner prefers the example, the rule becomes "middle bar inside the leg". |
| O-9 | Which 3M OB is "the 3M OB from the same leg"? 3M OBs are triggered by 3M breaks, not by the 5M break. | lq-0.1 §2.6, §1.7 | The most recent 3M OB (lq-0.5 `_order_blocks` rule on 3M) in the setup direction whose candle opens inside `[O, b]` and is confirmed by `t` |
| O-10 | Does `ZONE_INVALIDATED` end the candidate? It is listed as WAIT. | lq-0.1 §2.6 | **Terminal** (`INVALIDATED`). The zone is fixed per leg and zone invalidation is permanent (§1.6). A new leg would mean a new break outside the context's single attempt. |
| O-11 | ATR instant for the stop buffer (ATR 5M) and stop sanity (ATR 15M) at decision `C` | lq-0.1 §0 ("as of" = the previous bar) | ATR through the last completed bar of that timeframe with `closes_at ≤ C` (the value known at `C`) |
| O-12 | Overall lifetime boundary: "never produce an entry more than 4 h after its start". Is it the decision time or the entry time? Strict? | lq-0.1 §2.6 | The decision instant `C` must satisfy `C < context_start + 240 open-market minutes` |
| O-13 | Which code is reported when several apply at one instant | lq-0.1 silent | The fixed order of §5.2 |
| O-14 | `FLAT_DATA` scope: "any decision on it" | lq-0.1 §1.11 | The latest completed 15M bar read at `t`, and the sweep's `W` judging bars |
| O-15 | Is an UNEVALUABLE instant (e.g. the 4H state becomes unknown after an `ambiguous` 4H event) terminal for an open candidate? | lq-0.1 §2.7; lq-0.2 §3.3 | **No.** The candidate stays, with the U code at that instant. It is terminal only on an lq-0.2 reset (lifecycles are dropped). |
| O-16 | `HTF_FORMING_ONLY` ("the only *nearby* 4H extreme is developing") has no definition of "nearby" | lq-0.1 §2.2 | **Do not emit** in sr-0.1. The cases it describes are already covered: no confirmed reference → `HTF_STATE_UNKNOWN_4H`; developing extremes are never levels or targets (§1.1) → `NO_CONTEXT` / `NO_TARGET`. |
| O-17 | Is a SETUP blocked by `POSITION_OPEN`, `DAILY_LIMIT`, `MARKET_CLOSED` or `SESSION_END_NEAR` a "produced" setup (context consumed)? | lq-0.1 §1.9, §4 | **No.** It stays `zone_set` with the engine code, and a later confirming candle inside the timeout may still produce the SETUP (these are WAIT codes). |
| O-18 | lq-0.1 gives one decision per instant without saying whose code is reported when several contexts are open | lq-0.1 §2 | The engine rank (arch §5.3) chooses the reported candidate; every candidate's own code is in the ledger |
| O-19 | Counting "N bars after X" (stage 4: 12 5M bars after the stage-3 pass; trigger timeout: 10 3M bars after the 5M break). Does the entry that contains X count, when X falls inside it (a 5M break at 10:35 lies inside the 3M entry 10:33–10:36)? | lq-0.1 §2.5, §2.6; lq-0.2 §2 | Count **entries opening at or after X**: the first entry lies wholly after the event. The E3 timeout then closes 11:06. Stage 3 keeps its own rule (O-3). |

### 15.2 Contradictions with `12_OPPORTUNITY_ENGINE_ARCHITECTURE.md` (recommendations approved 2026-10-14; recorded in arch §14)

| # | Contradiction | Recommendation |
|---|---|---|
| C1 | arch §4.2 sr phases (`take → sweep_confirmed → … → zone_retest`) cannot hold POI contexts and have no place for "stage 4 passed, no 3M zone" | Approve this spec's phases: `context_confirmed` in place of `sweep_confirmed`, plus `zone_set` (§4.1). The arch §4.2 table is illustrative; the module manifest is authoritative. |
| C2 | lq-0.1 `WATCH` = stages 1–3; engine `WATCH` = AWAITING (levels known, arch §5.4) | Keep the engine meaning, and report the lq-0.1 WATCH count from phases 3–4. No SETUP or level changes. |
| C3 | arch §4.1 / §7.1 imply one `step` per candidate per instant; lq-0.1 lets several stages pass at one instant | Engine rule: re-apply `step` within the same `t` until `stay` or `end` (bounded by the phase count), one recorded transition per phase |
| C4 | arch §5.5 blocks opposite directions only when both are AWAITING or later, and §12 records a conflict at `DETECTED`. lq-0.1 `CONFLICT_CONTEXT` blocks from context confirmation (phase 2) and stops stage evaluation. | Add a manifest field `conflict_from_phase` (sr-0.1: `context_confirmed`) for **same-module** conflicts. The engine then holds both candidates and does not call `step` for stage progress while terminal and expiry checks continue. Cross-module conflicts keep arch §5.5. Recording versus blocking should be stated separately in arch §5.5. |

---

## 16 · Preservation map (lq-0.1 → sr-0.1)

| lq-0.1 | sr-0.1 location | Change |
|---|---|---|
| §1.9 contexts, direction, start / confirmed | §5.1 S1, S2 | none; confluence mechanics O-2 |
| §1.9 one attempt per context | §11 (engine rule 5) | none |
| §1.10 targets, room, RR, re-selection, no target | §6.3, §6.4, RP-1, RP-2 | none (RR displayed truncated) |
| §1.11 closed windows (decisions, entries, session end) | §9, §12 (engine) | none |
| §2 output states | §4.2 | label mapping only (C2) |
| §2.1 class, countertrend | §5.4, §8 | none |
| §2.2 stage 1 | §3.4, §7 | `HTF_FORMING_ONLY` not emitted (O-16) |
| §2.3 stage 2 | §5.2, §7 | none |
| §2.4 stage 3 | §5.3 | O-3, O-4, O-5, O-6 |
| §2.5 stage 4 | §5.3 | O-7, O-8, O-19 |
| §2.6 stage 5 | §6, §5.2 | O-8 … O-12, O-19 |
| §2.7 unevaluable codes | §3.4, §7 (engine) | none |
| §3, §3.1 point-in-time and timing | §9, §12 (engine) | none |
| §4 simulation | §12 (engine) | none |
| §5 experiment discipline | §12 (research plan) | none |
| §6 example | §13 E1–E5 | O-8: lq-0.1's own FVG gives `NO_3M_ZONE`; E1 continues with a variant |
| §8 parameters | §10 | none |

---

## 17 · Owner decision record (2026-10-14)

The owner approved every recommended resolution in §15. These rules govern sr-0.1 behaviour from P3/P4 onward.
lq-0.1 … lq-0.5 (`01_DEFINITIONS*.md`) are not edited: they stay as historical records, and where they read
differently, this specification governs the module and the historical documents govern the facts.

### 17.1 Ambiguities in the inherited specification — approved

| # | Decision | Rationale | Sources |
|---|---|---|---|
| A1 | A 15M close exactly at the level is a **sweep**, as the fact layer records it. sr-0.1 consumes the fact and never re-tests it. | lq-0.2 … lq-0.5 were built, visually reviewed and approved with this behaviour; a module must not re-detect facts (arch F8). | lq-0.1 §1.5; `facts/liquidity.py` `lifecycle`; `05_OBSERVER_FACTS_V0.md` §2 |
| O-1 | POI-only contexts (`CTX_POI`) stay in sr-0.1, reported separately by context type | Exact preservation of lq-0.1 | lq-0.1 §1.9, §5 breakdowns |
| O-2 | Confluence rule (a): a sweep and a same-direction POI touch within 1 h are one context. The earlier-seeded candidate survives (tie: the sweep path); the other ends `sr.CONFLUENCE_ABSORBED` with a link. Start = earliest; confirmation = latest; windows not yet passed run from the latest. Same-direction POIs first visible at the same instant are one candidate, whose primary anchor is the top lq-0.1 §1.8 rank. | Preserves lq-0.1's "single context" without a silent merge: the absorption is an explicit, linked record. | lq-0.1 §1.8, §1.9, A5; arch §5.5 |
| O-2b | **Take group:** same-side liquidity facts taken in the same 1M minute form one candidate. Primary anchor: pool > level > PDH/PDL, then 4H > 1H, then the lowest fact id; the others are recorded as `also_taken`. | A 4H swing is usually also a 1H swing at the same price; without this rule one take would create duplicate contexts. | §11; arch §5.5 |
| O-3 | The stage-3 window is the first 8 session 15M entries with `closes_at ≥ context_confirmed_at`, so the sweep bar is entry 1 | Matches lq-0.1 §6, which evaluates EMA5 at the sweep close | lq-0.1 §2.4, §6 |
| O-4 | `close == EMA5` is not on the setup side | The same strictness as P28 `close > top` | lq-0.1 §2.4, P28 |
| O-5 | The EMA test applies to the latest completed 15M close, at the instant all other stage-3 conditions hold | `EMA_AGAINST` is defined on the latest close, and it is a point-in-time reading | lq-0.1 §2.4, P26 |
| O-6 | The countertrend 15M break is any 15M structure event in the setup direction with `context_start ≤ at ≤ t`, inside the stage-3 window | Ties the extra evidence to this context | lq-0.1 §2.1(b) |
| O-7 | The leg, `PX` and the trigger-timeout start come from the most recent qualifying 5M break at the first instant stage 4 holds, fixed thereafter | Uses the latest information once; no later re-selection | lq-0.1 §2.5 |
| O-8 | "Inside the 5M break leg" = all three FVG bars lie in `[O, b]`, for both the stage-4 displacement FVG and the 3M entry FVG. lq-0.1 §6's FVG therefore gives `NO_3M_ZONE`; §13 E1 continues with a labelled variant. | The normative text ("by construction") and lq-0.5's OB displacement rule agree | lq-0.1 P15, §2.5, §2.6, §6; lq-0.5 §1; `facts/zones.py` `_order_blocks` |
| O-9 | The 3M OB fallback = the most recent 3M OB (lq-0.5 rule on 3M) in the setup direction, whose candle opens inside `[O, b]`, confirmed by `t` | lq-0.1 names no 3M OB trigger for a 5M leg | lq-0.1 §1.7, §2.6 |
| O-10 | `ZONE_INVALIDATED` is terminal (`INVALIDATED`) | The zone is fixed per leg, and zone invalidation is permanent | lq-0.1 §1.6, §2.6 |
| O-11 | Stop buffer ATR(5M) and stop-sanity ATR(15M) = ATR through the last completed bar of that timeframe with `closes_at ≤ C` | The value knowable at `C` | lq-0.1 §0, P30, A4 |
| O-12 | The 4 h lifetime is tested on the decision instant: `C < context_start + 240 open-market minutes`; expired at the first instant `t ≥` that boundary | One unambiguous, causal test | lq-0.1 §2.6; lq-0.2 §2 |
| O-13 | Codes are reported in the fixed order of §5.2; at a window's last entry, the pass test runs before that window's expiry | Determinism | — |
| O-14 | `FLAT_DATA` scope = the latest completed 15M bar read at `t`, plus the sweep's `W` judging bars | The bars the decision rests on | lq-0.1 §1.11 |
| O-15 | An UNEVALUABLE instant without a reset leaves the candidate open (`stay` with the U code). It is terminal only on an lq-0.2 reset. | Lifecycles are dropped only on a reset | lq-0.1 §2.7; lq-0.2 §0.4, §3.3 |
| O-16 | `HTF_FORMING_ONLY` is not emitted; its cases are covered by `HTF_STATE_UNKNOWN_4H`, `NO_CONTEXT` and `NO_TARGET` | "Nearby" is undefined | lq-0.1 §1.1, §2.2 |
| O-17 | A SETUP blocked by `POSITION_OPEN`, `DAILY_LIMIT`, `MARKET_CLOSED` or `SESSION_END_NEAR` is not consumed; it stays `zone_set`, and a later confirming candle inside the timeout may produce the SETUP | These are WAIT codes in lq-0.1 | lq-0.1 §1.9, §2.6, §4 |
| O-18 | When several candidates are open, the engine rank (arch §5.3) chooses the reported code; every candidate's own code is in the ledger | lq-0.1 is silent | lq-0.1 §2; arch §5.3 |
| O-19 | "N bars after X" counts entries opening at or after `X` (E3's timeout closes 11:06). Stage 3 keeps O-3. | The first counted entry lies wholly after the event | lq-0.1 §2.5, §2.6; lq-0.2 §2 |

### 17.2 Architecture contradictions — approved (recorded in `12_…` §14)

| # | Decision |
|---|---|
| C1 | sr-0.1's phases are `take → context_confirmed → htf_confirmed → ltf_break → zone_set → zone_retest` (§4.1). The module manifest is authoritative; arch §4.2's table is illustrative. |
| C2 | The engine's `WATCH` keeps its arch meaning (levels known). The lq-0.1 `WATCH` count is reported from sr phases 3–4. |
| C3 | Within one instant, the engine re-applies `step` until `stay` or `end` (bounded by the phase count), recording one transition per phase, all with the same `at`. |
| C4 | The manifest gains `conflict_from_phase` for same-module opposite-direction conflicts (sr-0.1: `context_confirmed`). While such a conflict holds, the engine calls `step` for terminal and expiry checks only. Cross-module conflicts keep arch §5.5. A conflict is *recorded* from `DETECTED` and *blocks* per these rules. |

### 17.3 D choices in the body — approved (owner, 2026-10-14, with the P3 authorisation)

These had no recommendation row in §15. The owner approved them, as proposed in the body, when authorising P3.

| Item | Where | Approved value | Rationale |
|---|---|---|---|
| Reason code for the 4 h lifetime | §5.2, §7 | `sr.CONTEXT_EXPIRED` (END-E) | lq-0.1 §2.6 sets the limit but names no code. A distinct code keeps lifetime expiry apart from the window expiries in the WAIT counts. |
| `against.regime` counter-check | §8 | Added, **record-only**: `against` when the 15M or 1H `regime-0.2` label opposes the direction | Uses an approved descriptive fact (lq-0.5 §3) without changing any gate, so preservation holds |
| Projection instant for "active immediately before the take" | §5.1 S1 #3 | `F.state_at(take minute open)` | The last instant before the take minute's own events can count; an event stamped at the take close (e.g. `pooled`) is not seen early |

---

## 18 · `sr-0.2` (owner-approved 2026-10-14): implementation correction, rules unchanged

`sr-0.2` is `sr-0.1` with **every rule, threshold, window, phase, reason code and parameter unchanged**. Only the
implementation of one recorded input changed, so that it now conforms to this specification:

- **The 4H dealing range** (§3.3 `dealing_range_4h`: "the current 4H reference high and low (`structure`
  references)"; lq-0.1 §1.3) feeds `against.dealing_range` (§8) and the `htf_discount` / `htf_premium` item of the POI
  confluence count (§8 `for.poi_confluence`, and the O-2 POI rank). sr-0.1 computed it from the latest confirmed 4H
  swings, which kept a swing after a close had consumed it. sr-0.2 uses the current structure references: a reference
  consumed by a break (or cleared by an ambiguous close or a reset) is gone until a newer swing confirms, and while
  either side is missing there is no range (`absence`, `range: none`).
- Nothing here gates in sr-0.1 or sr-0.2, so no decision, level or rank changes. The P4 development run under sr-0.1
  (`p4_7450d0eebdb9`) stays the historical sr-0.1 record; its 0.2 run and the parity results are in
  `12_OPPORTUNITY_ENGINE_ARCHITECTURE.md` §19.
- Code: `SweepReclaim02` in `modules/sweep_reclaim/module.py`, `common.structure_references` / `reference_range`.

---

## 19 · `sr-0.3` (owner-approved 2026-10-16, S-1 … S-9): window expiry while held, stable POI-group identity

`sr-0.3` is `sr-0.2` with the corrections below. Every other rule, threshold, window, phase, reason code and parameter
is unchanged. They resolve oracle findings D1 and D2 (`19_ST3_BT3_MODULE_ORACLE.md` §5.1;
`21_SR_0_3_FIX_PLAN.md`). `sr-0.2` and its run `p4_fbb36b5102a1` are unchanged and remain the historical record.
Code: `SweepReclaim03` in `modules/sweep_reclaim/module.py`.

> **Status (recorded 2026-10-17).** The text of §19 below is kept as written on 2026-10-16; it is the specification of
> the sr-0.3 code and of its run `p4_e09d8d6df46b`, which both stay reproducible.
> - **Implemented 2026-10-16, uncommitted.** Validation records in `storage/bot-sentinel/research/sr03_validation/`;
>   its results were reconciled after the run by two owner-approved expectation amendments (A1, A2) and two
>   owner-approved test-change notes (O-5 parser, P6-2 exempted field). See `22_…` §6.
> - **CTO decision 2026-10-17:**
>   - §19.1 (D1) is **accepted**, and carried into sr-0.4 unchanged (§20).
>   - §19.4 (D2, time-invariant keys) is **not adopted**. It changed the governing zone of 4 development groups
>     (2026-04-23, -05-04, -05-11, -06-04). sr-0.4 replaces it with the seed-instant rank (§20.2).
>   - §19.3 is **not ratified**. Its statement "this states existing behaviour; there is no change" is withdrawn:
>     the documents did not define the reason before the first stage-3 bar (`19_…` §5.3). `sr.EMA_AGAINST` there is
>     the code's behaviour, not a defined rule. Those 265 candidate-instants stay **UNEVALUABLE** pending product-owner
>     decisions PO-1 … PO-3 (§20.3).
> - **S-10 stays open.** Neither sr-0.3 nor sr-0.4 is authoritative; `p4_fbb36b5102a1` (sr-0.2) remains the
>   authoritative run.

**§19.1 Window expiry (makes O-13 and E8 exact).**
- Applies to the stage-3 window (SR-5) and the stage-4 window (SR-8).
- Let `E` be the close of the window's last entry, and `T` the first evaluation instant at or after `E`.
- At `t < T`, the stage is evaluated as before.
- At `t = T`, the pass test runs before the expiry, on evidence inside the window only:
  - stage 3: the window's last 15M bar;
  - stage 4: 5M breaks with `closes_at ≤ E`.
- At `t > T`, the window has ended. The candidate ends `EXPIRED` (`sr.CONFIRMATION_EXPIRED` / `sr.SETUP_EXPIRED`)
  without a pass test, whether or not it is held.
- A pass at `T` that the engine holds under C4 is not a transition. The candidate stays held at `T` and ends at the
  next instant.
- The trigger timeout (SR-13) already follows this rule.

**§19.2 Stage-4 window start.** This states existing behaviour; there is no change.
- `X3` = the close of the last session 15M entry closed by the instant of the `htf_confirmed` transition.
- The stage-4 window is the first 12 session 5M entries opening at or after `X3`.

**§19.3 Before the first stage-3 bar.** *(Not ratified, CTO 2026-10-17; see the status note above and §20.3. Kept as
the sr-0.3 text.)* This states existing behaviour; there is no change. While no 15M entry of the
stage-3 window has closed, the EMA condition is unmet. Stage 3 reports the first applicable code in the §5.2 order,
which is `sr.EMA_AGAINST` when no earlier code applies.

**§19.4 POI group identity** (amends O-2 and the last bullet of §5.1). *(sr-0.3 only. Not adopted by the CTO on
2026-10-17; replaced in sr-0.4 by §20.2.)*
- **Group.** A POI group is the set of same-direction 1H/4H POIs whose first-touch seed instant is equal.
- **Primary.** Its primary anchor is fixed by time-invariant keys: 4H before 1H, then the newer `formed_at`, then the
  lowest fact id. The other members are secondary anchors.
- **Reporting.** The lq-0.1 §1.8 rank, including confluence, is computed at every instant and recorded as the
  record-only evidence item `sr.reported_poi` (identity, reported POI, rank order, confluence per member). It never
  changes the candidate, its anchors, its governing zone or its rules.
- **Re-proposals.** A re-proposal of the group is a no-op while its candidate is open, and is refused
  (`sr.CONTEXT_USED`) once it is terminal.
- **Governing zone.** It is the primary's, as in §5.2.
- **Tie-break.** In the lq-0.5 snapshot no two zones on one side and timeframe share a `formed_at`, so the id
  tie-break is a last resort. Fact ids include the fact-definition version, so the order of an exact tie may change
  under a later definition, but never under a module version.

**§19.5 Unchanged.** Every other sr-0.2 rule, parameter, phase and code. sr-0.3 also records the new evidence item
`sr.window_over` (`stage`, last entry close and instant) on a §19.1 expiry. It is record-only.

---

## 20 · `sr-0.4` (CTO decision 2026-10-17): window expiry as sr-0.3, POI-group primary frozen at the seed instant

`sr-0.4` is `sr-0.3` with §19.4 replaced by §20.2. It is **implemented and validated, not authoritative**: S-10 stays
open. Code: `SweepReclaim04`, `poi_groups_at_seed` and `AsOf` in `modules/sweep_reclaim/module.py`. sr-0.1 … sr-0.3,
their code and their runs are unchanged.

**§20.1 Window expiry (D1).** §19.1, unchanged. Accepted by the CTO on 2026-10-17.

**§20.2 POI group identity (D2 option (b); amends O-2 and the last bullet of §5.1).**
- **Group.** As §19.4: the same-direction 1H/4H POIs whose first-touch seed instant `s` is equal.
- **Primary.** The full lq-0.1 §1.8 rank, evaluated **once, as of `s`**:
  - the order is 4H before 1H, then the confluence count (O-2 items), then the newer `formed_at`, then the lowest
    fact id;
  - "as of `s`" means facts confirmed by `s` with their state at `s`, the 4H structure references at `s`, and ATR
    through the last entry closed by `s`. Nothing after `s` is read.
- **Frozen.** The primary never changes for the candidate's lifetime. Later zone states, active liquidity or
  dealing-range changes do not alter it, so the group always proposes the same key. A re-proposal is a no-op while
  the candidate is open, and `sr.CONTEXT_USED` once it is terminal. A group never yields a second candidate.
- **Governing zone.** The primary's (§5.2), for the whole lifetime.
- **Reporting.** `sr.reported_poi` records the *current* rank at every step, record-only, as in §19.4.
- **Relation to sr-0.2.** At `t = s` this is sr-0.2's rank at `t`, so a group seeded at its seed instant keeps
  sr-0.2's primary. sr-0.4 differs from sr-0.2 only in never re-ranking.
- **Confluence key.** The sources leave it underdetermined (`12_…` §17 item 7). The independent oracle therefore
  reports such primaries AMBIGUOUS. They are verified against the module's own rank at `s` (parity tests), not
  against an independent reading.

**§20.3 Before the first stage-3 bar: undefined, pending product-owner decisions.**
- **Module behaviour (unchanged code).** The candidate stays at `context_confirmed`, reports `sr.EMA_AGAINST`, and
  counts the EMA condition as unmet ("1 of 2", or "2 of 4" countertrend; rank key 4).
- **Specification.** The reason is **not defined** (`19_…` §5.3). The oracle classifies these instants
  **UNEVALUABLE**; no classification is adopted, and §19.3 is not ratified.
- **Measured** on `p4_fbb36b5102a1`:
  - 265 candidate-instants across 99 sr candidates, 1–4 instants each, at minutes :03 … :12 of a 15M bar;
  - decision WAIT at 261 instants, and another candidate's SETUP at 4;
  - ranked first at 218 instants, where `sr.EMA_AGAINST` was the leading decision reason.
- **Product-owner decisions required:**
  - **PO-1.** Is "pending / not yet evaluable" distinct from a failed condition in user-facing reasons?
  - **PO-2.** Does a pending condition count as unmet for candidate ranking (rank key 4)?
  - **PO-3.** How does the specification record the chosen definition? It is a new definition, so it belongs in a
    new module version with an effective date. It must not be written as a restatement of historical behaviour.
- Whatever is decided is a new sr version; the sr-0.2, sr-0.3 and sr-0.4 records stay as they are.
- *(2026-10-17)* A proposal with quantified alternatives is in `25_PENDING_CONDITIONS_PROPOSAL.md`. It is not
  adopted, and nothing in this section changes.

**§20.4 Unchanged.** Every other sr-0.3 rule, parameter, phase and code; `sr.window_over` and `sr.reported_poi` stay
record-only; bo-0.2 and eng-0.2 are unchanged.

**§20.5 Validation.** Recorded in `22_…` §6 and `storage/bot-sentinel/research/sr04_validation/`.

---

## 21 · `sr-0.5` (specification approved 2026-10-17; implemented 2026-10-17; accepted by the CTO 2026-10-18, not authoritative): pending stage-3 EMA condition, on eng-0.3

`sr-0.5` is `sr-0.4` (§20) with the approved pending-condition semantics (`26_PENDING_CONDITIONS_SPEC_DRAFT.md` §5).
It runs on `eng-0.3` (`12_…` §23). This is a **new definition**: sr-0.1 … sr-0.4 have no defined reason before the
first stage-3 window entry (§20.3), and their records stay as they are. Code: `SweepReclaim05` in
`modules/sweep_reclaim/module.py`. **Not authoritative**: `p4_fbb36b5102a1` (sr-0.2) remains authoritative until
the CTO approves an authority switch (`27_…` option C). The acceptance record is
`storage/bot-sentinel/research/sr05_validation/acceptance_sr05.json` (`22_…` §7.7); it sets no effective date,
which belongs to the authority decision.

**§21.1 Condition states (stage 3).**
- **PENDING:** no entry of the stage-3 window (§5.3) has closed by `t`. The EMA condition has nothing to judge, so it
  is neither met nor failed.
- **MET / UNMET:** the latest closed window entry closes on / not on the setup side of EMA5(15M).
- **Transitions:**
  - PENDING → MET or UNMET when the window's first entry closes; once only, never back.
  - MET ↔ UNMET may alternate at each later window entry.
  - Window expiry is §19.1, unchanged.
- **Scope.** Only the EMA condition can be PENDING. Every other stage-3 condition, and every stage-4 and stage-5
  condition, is evaluable from the first instant, unchanged.
  - The countertrend 15M break, the sweep-confluence check and the target are all evaluable from the first instant.
  - Stage 4's break is searched from the context start, so `sr.NO_5M_BREAK` before the first stage-4 window entry is
    an evaluated result (PO-4).

**§21.2 Reason precedence (stage 3).**
- **Order:**
  1. `COUNTERTREND_NEEDS_SWEEP`
  2. `NO_TARGET`
  3. **EMA slot:** `STAGE3_PENDING` if PENDING, `EMA_AGAINST` if UNMET
  4. `COUNTERTREND_NEEDS_15M_BREAK`
- **Reporting.** The first applicable code is reported (PO-1b).
- **The new code.** `sr.STAGE3_PENDING` is kind **WAIT**. `sr.EMA_AGAINST` is never reported while EMA is PENDING.
- **C4 hold.** Under a hold the reason is `sr.CONFLICT_CONTEXT` (engine C4, unchanged); the pending count is kept.
- **Evidence.** The `sr.stage3` item records `ema_state: pending | met | unmet` (record-only).

**§21.3 Condition count.** While EMA is PENDING the stage-3 step reports `(met, declared, 1)` with
`met = declared − blockers`. EMA is not counted as met. Otherwise it reports `(met, declared)` as before.

**§21.4 Unchanged.** Every other sr-0.4 rule, parameter, phase and code, including §20.1 (D1) and §20.2 (D2 option
(b)). Cross-phase ranking is unchanged (PO-5 is a separate decision).

**§21.5 Validation.** Pre-registered acceptance contract `26_…` §6 (AC-1 … AC-19), in
`storage/bot-sentinel/research/sr05_validation/`.
