# TradeGenome Sentinel — Definitions `lq-0.2` (session-aware data policy)

Version **`lq-0.2`**, adopted by the owner on 2026-10-13 (Stage 2.2 decision: Proposal S plus the January history
cut). It supersedes `lq-0.1` for all new research.

- `01_DEFINITIONS.md` (`lq-0.1`, including its 2026-10-13 execution-timing correction §3.1) stays **unchanged as the
  historical record**. So do its reports (`02_…`, `02_1_…`).
- **Everything not restated here is unchanged from `lq-0.1`:** every parameter value, threshold, stage rule, cost
  rule and experiment rule.
- This document changes **what the rules read and how they behave across time**, not the strategy.

Implementation:
- `bots/tradegenome_sentinel/data/sessions.py` (calendar) and `data/session_series.py` (series).
- `bots/tradegenome_sentinel/state/` (indicators, swings, structure, lifecycle timing).
- `data/gate_lq02.py` (gate).
- Tests: `tests/test_sentinel_lq02.py`, `tests/test_sentinel_sessions.py`.

---

## 0 · Data policy

### 0.1 History start (the January cut)

**`HISTORY_START = 2026-01-19 12:00:00 UTC`.** No candle, indicator value, swing, structure state, level, pool, POI or
any other derived state from before this instant is used.

- A bucket that opens before the cut is not used, even if it closes after it.
- Raw files are not modified. The cut is applied when reading and is part of the dataset identity (§7).

Why: unexplained material open-price discrepancies between CoinDCX's 1M and native series, all within 2026-01-09 →
01-18 (`02_1_STAGE2_GATE_RESOLUTION.md` §2). The cut is the first 4H boundary after the last excluded minute.

### 0.2 Session calendar

Time zone `America/New_York`, DST-aware (IANA data from `tzdata==2026.5`, pinned in
`bots/tradegenome_sentinel/requirements.txt`).

| Window | New York time | UTC, EST / EDT |
|---|---|---|
| Weekend closure | Fri 17:00 → Sun 18:00 | Fri 22:00 → Sun 23:00 / Fri 21:00 → Sun 22:00 |
| Daily break | Mon–Thu 17:00 → 18:00 | 22:00 → 23:00 / 21:00 → 22:00 |

- **A minute belongs to the window that contains its open time.** The 1M bar opening 16:59 NY (closing 17:00) is
  open-market. The bar opening 17:00 is closed. The bar opening 17:59 Sunday is closed; the one opening 18:00 is
  open-market. The intervals are half-open: `[17:00, 18:00)`.
- **Trading day D** runs 18:00 NY on the previous calendar day → 17:00 NY on D. Sunday's 18:00 opens Monday.
- **US exchange holidays and early closes are *not* modelled** in `lq-0.2` (§9).

### 0.3 Session series (what every rule reads)

For each timeframe, the input series is the ordered list of **entries** from `HISTORY_START` onward.

| Bucket | Treatment |
|---|---|
| **Wholly inside a closed window** | **Omitted.** It is never an input, valid or not. Missing minutes inside it have no effect. |
| **Wholly open-market** | An entry. It is a valid bar if all its 1M bars exist, otherwise an **invalid** entry. |
| **Mixed** (some open, some closed minutes) | **An ordinary entry, built from all its minutes, closed ones included.** A missing minute *anywhere* in it, including its closed part, makes it invalid. Whole-bucket omission is **not** extended to mixed buckets. On this calendar, the only mixed buckets are the **4H buckets opening 20:00 UTC** (the daily break, the Friday close and the Sunday reopen all fall inside them). The 3M/5M/15M/1H buckets are never mixed, because the windows start and end on whole hours. |

- For **1M**, the series is every open-market minute (closed minutes omitted). A missing open-market minute is an
  invalid entry.
- **No bar is created by the series.** Every valid entry is the exact bar produced by complete-bucket aggregation of
  the 1M data (lq-0.1 §9). Nothing is interpolated, forward-filled or substituted.

Consequences:
- A scheduled closure is **continuous**: the first bar after the reopen follows the last bar before the close.
- The weekend price jump appears as an ordinary bar-to-bar change, e.g. in a true range or a 3-bar gap.

### 0.4 Invalid open-market entries (strict)

An invalid entry on timeframe `tf`:

1. **Is never skipped, filled or bridged.**
2. **Restarts every series rule on `tf`:**
   - ATR needs 15 new contiguous valid entries before use.
   - EMA5 needs 50.
   - No swing window may contain it.
   - The structure state is reset (§1.3).
3. **Is a history reset for liquidity and zone lifecycles** when it is a 1M entry, i.e. any open-market minute is
   missing:
   - Every level, pool and zone whose lifecycle depends on 1M events is dropped. Its taken, touched or invalidated
     status is unknowable.
   - All evaluability requirements of §3.3 restart from the reset instant, as they do from `HISTORY_START`.

A missing open-market minute invalidates its bucket on every timeframe, so in practice an open-market gap is a full
reset.

---

## 1 · Market model changes

### 1.1 Swings

- **Definition unchanged:** k = 2; `high[i] >= the k entries before` and `> the k entries after`; mirror for lows;
  plateaus give their rightmost bar.
- **The 2k + 1 entries are consecutive entries of the session series**, so a swing may straddle a scheduled closure.
  They must all be valid, inside one contiguous run.
- **`confirmed_at` = close of entry `i + k`.** Over a weekend that can be days after the pivot.
- **The lq-0.1 `thin_market` flag is retired.** Closed buckets are not in the series. Mixed buckets are ordinary
  inputs.

### 1.3 Structure state across time

The transition table is unchanged from lq-0.1 §1.3. What changes is how the state is carried through time.

- **Unknown start.** At `HISTORY_START` and after every reset, the state is the **set** of all five states. The
  history before the cut would have fixed one of them, but it is not available.
- **Each break maps every member** through the table. The state is **known** only when the set has exactly one
  member. In practice that takes two consecutive same-direction breaks. One up-break gives
  `{BULLISH, TRANSITION_UP}`; a second gives `{BULLISH}`.
- **References** are only swings confirmed inside the current contiguous run, and only after their confirming close.
  A bar never breaks a reference confirmed at its own close. Until a reference exists on a side, no break on that
  side can be detected.
- **A close beyond both references** (an `ambiguous` event) resets the set to all five.
- **An invalid entry** resets the set to all five and clears both references.
- **Every event is stamped** with the close of the bar that produced it.

### 1.4 Levels and ages

- **Ages are counted in session bars** of the fact's own timeframe: the 120-bar maximum (P5), POI age, and so on.
  Closed buckets do not age a fact.
- **PDH/PDL** come from the previous complete **trading day** (§0.2), which must lie wholly after the history start
  or last reset.
- **Levels formed before `HISTORY_START`, or before a reset, do not exist.**

### 1.5 Taken, sweep, run

- **Taken** is detected only on **open-market 1M entries**, with the unchanged rule: at least one tick beyond.
- **A level crossed during a closed window** is taken at the **close of the first open-market minute whose range is
  still beyond it**. If the first open-market minutes are back inside, the weekend excursion is invisible and the level
  stays untaken until a later open-market minute trades beyond it.
- **Boundaries** (tested):

  | Minute | Status |
  |---|---|
  | 16:59 NY (Friday) | counts, taken at 17:00 |
  | 17:00 NY (Friday) | never counts |
  | 17:59 NY (Sunday) | never counts |
  | 18:00 NY (Sunday) | counts, taken at 18:01 |

  The same holds for sell-side.
- **An invalid open-market minute before the take** makes the outcome `gap`, and the level is dropped (§0.4).
- **The sweep / run window W = 3** counts consecutive **session 15M entries**.

### 1.6 / 1.7 Zones (FVG, OB) and their lifecycle

- **Formation** uses consecutive session entries (unchanged definitions). An FVG whose three entries straddle a
  closure is allowed and flagged `spans_closure = true`. **S** (sensitivity): exclude such FVGs.
- **Touch, CE, fill:** first **open-market 1M** entry, as in §1.5.
- **Invalidation:** first **session close of the zone's own timeframe** beyond the far side. A closed bucket can never
  invalidate a zone, because it is not in the series. A mixed 4H bucket can.
- **Gaps:** an invalid entry before the event gives the `gap` outcome, and the zone is dropped.

### 1.8 POIs

- **Usable window** (P21): **480 open-market minutes** after the first touch. Closures do not count.
- **Maximum age:** 120 session bars of its own timeframe.

### 1.11 Closed windows

Replaced by §0.2 – §0.4. These lq-0.1 rules remain:

- no context start or entry trigger inside a closed window;
- no entry within max hold of a closure;
- forced exit before a closure.

---

## 2 · Stage windows

Each window keeps its lq-0.1 length but is now measured in a different unit.

| lq-0.1 window | lq-0.2 unit |
|---|---|
| Stage-3 window: 8 completed 15M bars | 8 session 15M entries |
| Stage-4 window: 12 5M bars | 12 session 5M entries |
| Trigger timeout: 10 3M bars | 10 session 3M entries |
| Context expiry: 4 h | 4 h of open-market time |
| Max hold: 3 h | 3 h, never across a closure |
| Entry timing (§3.1 of lq-0.1, corrected) | Unchanged. The earliest eligible 1M open must also be an open-market minute. |

---

## 3 · Point-in-time and evaluability

### 3.1 Unchanged

Every rule reads the session series through `upto(t)` (entries closed by `t`) and the as-of view. No entry, fact or
event is visible before its close or confirmation.

### 3.2 Resets

The history start and every invalid open-market 1M entry are **reset instants R**. Everything derived restarts at the
last R ≤ t.

### 3.3 Evaluability requirements (new — counted against the 2% limit)

**What is never counted:**
- A decision instant `t` inside a closed window is **WAIT `MARKET_CLOSED`** by rule. It reads no data and is never
  unevaluable.
- Closed instants are reported in the denominators and never in the numerator.

**What is counted.** Let `R` be the last reset ≤ t, and `L = max(t − 4 h, session start of t, R)`, the earliest
instant a context could have started. An open-market decision is **UNEVALUABLE** when any requirement fails:

| Code | Requirement (all counts are session entries opened at/after R) |
|---|---|
| `ATR_WARMUP_3M` / `ATR_WARMUP_5M` | ≥ 16 entries closed by L (ATR of a zone or break leg that can begin at L) |
| `EMA_WARMUP_15M` | ≥ 50 15M entries closed by L (EMA5 of the stage-3 bar) |
| `HTF_FACTS_INCOMPLETE_1H` / `_4H` | ≥ **137** entries of that timeframe closed by t = 15 (ATR warm-up for qualifying FVG/OB/pool) + 2 (confirmation lag) + 120 (maximum age). Before that, a fact that formed before R (or before its ATR existed) and would still be active cannot be known, so the active 1H/4H level, pool and POI sets are incomplete. |
| `PREVIOUS_DAY_INCOMPLETE` | The previous trading day starts at/after R |
| `HTF_STATE_UNKNOWN_4H` | The 4H state set at t has more than one member (§1.3) |
| `AFTER_DATA_GAP_RESET` | Tag added when R is a data-gap reset, not the history start |

The lq-0.1 codes `DATA_GAP`, `ATR_WARMUP`, `EMA_WARMUP` and `HTF_UNKNOWN` are realised through these requirements.

### 3.4 Gate arithmetic

- Exclusion share = unevaluable ÷ decision instants, computed for **both** denominators: all 3M closes, and
  open-market 3M closes.
- The **2% limit applies to both**, and is compared on the **exact ratio**, never on a rounded percentage.

---

## 5 · Periods

**Amendment D1 (owner, 2026-10-13):** development starts **2026-02-19 00:00 IST** (= 2026-02-18 18:30 UTC), after the
measured 4H fact-set completeness instant (2026-02-18 16:00 UTC). The other boundaries are unchanged. `periods_id`
is `ef5d6df58cda`.

| Period | From | To | Notes |
|---|---|---|---|
| Warm-up | `HISTORY_START` (2026-01-19 12:00 UTC) | 2026-02-19 IST | facts only, no decisions measured |
| Development | 2026-02-19 IST | 2026-06-24 IST | |
| Validation | 2026-06-24 IST | 2026-08-17 IST | |
| Holdout | 2026-08-17 IST | end of data | sealed |

**Chronological separation** (checked by the gate):
- The periods are ordered, contiguous and non-overlapping, start at the history cut, and stay inside the data.
- Development opens only after every measured warm-up milestone.
- Each period's decisions read history carried forward from earlier periods. Its own results come only from decisions
  inside it: a decision (or trade) belongs to the period of its decision instant.

The superseded dates (development from 2026-02-01) are kept in `02_2_STAGE2_GATE_LQ_0_2.md`. The passing result is in
`02_3_STAGE2_GATE_PASS.md`.

---

## 7 · Data-quality gate under lq-0.2

These pass conditions change from lq-0.1 §7. The rest are unchanged.

| Gate | lq-0.2 pass condition |
|---|---|
| DQ-1 | Identity = source dataset id + file hashes + `HISTORY_START` + session calendar (zone, `tzdata` version, windows) + definition, hashed into `lq02_dataset_id` |
| DQ-2 | No missing **open-market** 1M bar after the cut. Closed-window gaps are reported. |
| DQ-3 / DQ-4 | No **unexplained material** mismatch in a bucket that is an lq-0.2 **input** after the cut |
| DQ-5 | Every session entry is at/after the cut and aligned; invalid and mixed entries listed |
| DQ-7 | §3.3 – §3.4: development and validation ≤ 2% on both denominators |
| DQ-8 | §0.2 windows (adopted by the owner 2026-10-13) with session evidence |
| DQ-9 | Coach cache unchanged; every session bar is an aggregation object (no synthetic prices) |

---

## 9 · Known limitations of lq-0.2

- **US exchange holidays and early closes** (e.g. 2026-01-19, Martin Luther King Jr. Day, the history-start date) are
  treated as normal sessions.
- **Mixed 4H buckets** include closed-window minutes in their OHLC (by rule, §0.3).
- **The weekend market on CoinDCX** is thin but not empty. Omitting it is a rule, not a claim that nothing traded.
