# TradeGenome — Senior EMA Coach: Master Roadmap

> **Source of truth for the evolution of the Senior EMA Coach** (`bots/xau_screenshot/`).
> Location: `docs/AiBot/SENIOR_EMA_COACH_ROADMAP.md` — all bot docs live in `docs/AiBot/`. Created 2026-10-10 from `docs/AiBot/todo.md`. Implementation happens **one phase at a time**,
> each phase approved before it starts. This file is updated when a phase actually completes.

---

## Phase workflow (applies to every phase)

1. Read this roadmap.
2. Implement **only** the approved phase.
3. Do not implement future phases.
4. Preserve all previous behavior.
5. Run the complete test suite.
6. Report files changed and tests.
7. Update this roadmap (status table + change log).
8. **STOP** and wait for approval before the next phase.

---

## Part 1 — Core principles (permanent)

1. **The existing engine is authoritative.** The six-rule engine is the only source of BUY / SELL / WAIT.
   The coach may explain, visualize and teach. It must never override the engine, and no UI feature may
   independently generate a BUY or SELL.
2. **No prediction.** Never: price will rise / fall, a reversal / breakout will happen, a target will be
   reached. Use observable evidence only.
3. **Completed candle vs live state — always distinct.**
   - *Completed candle:* market control, completed close, EMA relationship at close, structure, room,
     structural SL, phase/context.
   - *Live:* current price, current EMA5, live price vs EMA5, a live decision change caused by Rule 2.
   - Never rewrite completed-candle facts because live price changed.
4. **No hindsight.** Every event is calculated only from information available at that candle.
5. **No new indicators without explicit approval.** No RSI, MACD, VWAP, Bollinger Bands, stochastic,
   extra EMAs or arbitrary indicators unless a phase explicitly approves them.
6. **No trading execution.** Advisory/educational only: no order placement, order modification, stop
   placement or position closing.
7. **No AI dependency.** The core coach stays deterministic. AI may be considered later as an optional
   layer, never as a dependency.
8. **User decision ≠ engine decision.** "Engine: BUY / User: I don't want to enter, price already moved
   too far" is not an engine failure. The coach teaches the difference between *system conditions*,
   *entry location*, *trader preference* and *risk decision*.
9. **Calm coaching.** Never: BUY NOW, SELL NOW, don't miss, hurry, FOMO language, prediction pressure.
   The Senior is calm, objective and educational.

---

## Part 2 — The six rules (LOCKED)

| # | Rule | Definition |
|---|------|------------|
| 1 | Market control | BUYERS or SELLERS (completed candle bullish/bearish, close in the upper/lower third of its range, close beyond the previous close; otherwise UNCLEAR) |
| 2 | Live price vs 5 EMA | Live price above (BUY) / below (SELL) the live EMA5 |
| 3 | Completed close vs 5 EMA | Completed close above (BUY) / below (SELL) EMA5 |
| 4 | Structure | HH/HL (bullish), LH/LL (bearish), or TRANSITION with a confirmed break direction |
| 5 | Room | ≥ 100 pips clear space before the major opposing confirmed level; YES (`BREAKOUT_NO_RESISTANCE` / `BREAKDOWN_NO_SUPPORT`) when no confirmed opposing level exists in the 96-bar lookback |
| 6 | Structural SL | BUY = recent confirmed swing low; SELL = recent confirmed swing high |

**Pip:** 1 pip = 0.01 XAU price movement; 100 pips = 1.00 XAU.
Swings: 2-bar confirmation each side (strict). EMA5: standard, source close, offset 0.

These rules are not changed by any phase in this roadmap.

---

## Part 3 — Current system (baseline 2026-10-10, before Phase 1)

### Conceptual flow

```
CoinDCX public 15M candles (read-only GET)
   ↓
Existing market engine (candles → facts → six-rule evaluation)
   ↓
BUY / SELL / WAIT  (engine only)
   ↓
Senior Coach (context, E1/E2/E3 labels, senior text, watch-this)
   ↓
Desktop UI (Tkinter)  /  console
   ↓
One coaching question → user answer (Rule 1–6 buttons + optional reason)
   ↓
Grading → learning log (append-only JSONL)
   ↓
Live EMA check (one more read-only GET)
   ↓
Notification (live change: Rule 2 / decision change)
```

### Architecture (files)

| Area | Module | Role |
|---|---|---|
| Data | `market_data/coindcx_client.py` | Public CoinDCX candle endpoint only; no credentials |
| Engine | `market_data/candles.py`, `structure.py`, `facts_builder.py`, `rules.py`, `models.py` | Candles, EMA5, swings, structure, levels → facts → six-rule evaluation (**authoritative**) |
| Diagnostics | `market_data/diagnostics.py` | Read-only 17-item explanation of the engine's evaluation |
| Coach context | `coach/context.py` | E1/E2/E3 labels, structure context, rule failures, sideways observation, "what changed" |
| Coach text | `coach/coach.py` | Senior report, compact report, coach summary, forbidden-phrase list |
| Questions / grading | `coach/questions.py`, `coach/grading.py` | Contest scenarios, rule question, grading, bias detection, learning log |
| Auto loop | `coach/auto.py` | Once-per-candle loop, duplicate protection, live check, presenter interface |
| Desktop | `coach/desktop.py` | Tkinter window (waiting/active panels), Senior/Watch text, live notification |
| CLI | `coach/cli.py` | `senior`, `contest`, `auto`, `desktop` |
| Other CLIs | `harness.py`, `live_check.py` | Engine harness with diagnostics; single live evaluation |

### Current commands

```powershell
cd D:\laragon\www\tradegenome
.\bots\.venv\Scripts\python  -m bots.xau_screenshot.coach desktop     # primary user experience
.\bots\.venv\Scripts\pythonw -m bots.xau_screenshot.coach desktop     # same, no console window
.\bots\.venv\Scripts\python  -m bots.xau_screenshot.coach auto        # console loop
.\bots\.venv\Scripts\python  -m bots.xau_screenshot.coach auto --once
.\bots\.venv\Scripts\python  -m bots.xau_screenshot.coach senior
.\bots\.venv\Scripts\python  -m bots.xau_screenshot.coach contest
.\bots\.venv\Scripts\python  -m bots.xau_screenshot.live_check
.\bots\.venv\Scripts\python  -m pytest bots/xau_screenshot/tests -q
```

### Local files (gitignored)

- `storage/bot-coach/attempts.jsonl` — append-only learning log.
- `storage/bot-coach/auto_state.json` — last processed candle (duplicate protection, shared by `auto` and `desktop`).
- `storage/bot-captures/` — screenshots (vision fallback).

### Current constraints

- Python 3.14 in `bots/.venv`; Tkinter (stdlib) is the only UI toolkit.
- No AI API, no database, no web dashboard, no scheduler/service, no notifications outside the desktop window.
- No order/trading code anywhere (enforced by tests: only GET to the public candle endpoint; no order tokens in the coach package).
- Laravel app, `sidecar/` and `sidecar-fyers/` are untouched by this bot.
- All bot documentation lives in `docs/AiBot/`.
- **Candle timestamps:** CoinDCX stamps each 15M bar with its **open** time (verified live: the bar stamped 10:15 is
  still forming at 10:15:43). The engine, `CoachContext`, the log's `candle` field and duplicate protection keep
  that open time. Coach displays name a completed candle by its **close** time with its span —
  "Completed candle closed 10:15 (10:00–10:15) · next close 10:30" — via `context.completed_label` / `next_close`.
- An unanswered question pauses the loop (catches up on the newest candle afterwards).

### Current test baseline

`408 passed, 1 skipped` (`bots/xau_screenshot/tests`). The skip is the replay test for
`fixtures/market/live/`, which runs once a live capture is saved.

### Existing behavior that later phases build on (already implemented)

| Item | Where | Status of its definition |
|---|---|---|
| E1 / E2 / E3 labels (E2 window 6 candles, 20-pip retest tolerance, E3 = close beyond E2 candle's high/low) | `coach/context.py` | Approved by owner (V1) |
| Structure context (BREAKOUT/BREAKDOWN ACCEPTANCE / ATTEMPT, INSIDE STRUCTURE) | `coach/context.py` | Derived from existing engine break levels |
| Sideways observation (≥ 3 EMA side flips in the last 8 candles, WAIT only) | `coach/context.py` | **Numbers chosen during V2, not explicitly ratified — to be confirmed in Phase 2** |
| Candle control sentences ("buyers attempted but did not hold…") | `coach/coach.py` | Derived from the Rule 1 facts |

---

## Phase 1 — Visual Market Map

**Status:** COMPLETE (2026-10-10) — approved by owner, implemented, live validated.

**As built.** `coach/market_map.py` (pure `build_market_map(ctx)` model + `draw_market_map(canvas, …)` on a
Tkinter `Canvas`, no new dependency), shown as a MARKET MAP column to the right of the existing Senior panel
in `coach/desktop.py` (window 1110×800). It draws the last 40 completed candles + the forming bar (dashed),
the EMA5 line (+ dashed live EMA point), the LIVE price line, the latest confirmed swing high/low with ▼/▲
markers, the structural SL (merged into one line when it equals the swing), the nearest opposing level and
the 100-pip mark (`room_close ± 1.00`) on the side the engine measured room, a structure label and the
engine's room explanation. After a live check only the LIVE line and live EMA point are redrawn.
Every value is read from the engine/diagnostics (`CoachContext` now also keeps the evaluated candle series;
the EMA line is the engine's own `ema()` over the same closes). No new market calculation.

**Goal.** Turn the Senior Coach from a text-heavy panel into something where the user can see:
*Where is price? What is the structure? Where is EMA5? Where are the important levels? Why is the engine
saying BUY / SELL / WAIT?*

**First version is small:** a compact chart inside the desktop coach showing:
- recent 15M candles
- EMA5
- current (live) price
- latest confirmed swing high and swing low
- structure direction
- structural SL when applicable
- nearest opposing level
- 100-pip room reference where appropriate

**Constraints.**
- Uses the **same engine data** (the `CoachContext` / diagnostics already produced). No second
  market-analysis implementation; the chart is a visualization of existing facts.
- No drawing tools, indicator menu, trading buttons, order entry or complicated zoom.
- Planned approach (to confirm at phase start): Tkinter `Canvas`, no new dependency.

**Tests.** Candles match source data; EMA5 matches the engine; swing levels match the engine; SL matches
the engine; no signal can be generated by chart code; chart does not alter the engine result.

**STOP after Phase 1.**

---

## Phase 2 — Market State

**Status:** COMPLETE (2026-10-10) — design approved by owner, implemented, live validated.

**As built (approved definition, no thresholds).** `coach/context.py` → `MarketState`, `market_state(e)`,
`market_state_note(e)`, `market_state_line(e)`. A one-to-one reading of the engine's existing result:

| Engine `evaluation.structure` / `transition_direction` | Market State |
|---|---|
| `HH_HL` | TRENDING BULLISH |
| `LH_LL` | TRENDING BEARISH |
| `TRANSITION` + `BULLISH` / `BEARISH` | TRANSITION (shown as "(bullish break)" / "(bearish break)") |
| `TRANSITION` + `UNCLEAR` | SIDEWAYS / NO COMMITMENT |
| `UNCLEAR` (insufficient confirmed swings) | UNCLEAR |

- Approved qualifier (trending states only): "close is below EMA5 inside a bullish structure" /
  "close is above EMA5 inside a bearish structure", from the existing `close_vs_ema`.
- The 3-of-8 EMA-flip classifier and its constants (`SIDEWAYS_WINDOW`, `SIDEWAYS_MIN_E1`,
  `sideways_observation`) were **removed**. No raw flip count is displayed.
- The observation-time Senior sentence is now triggered by SIDEWAYS / NO COMMITMENT (same position in the
  Senior text). SIDEWAYS is always WAIT by construction (the engine needs a break direction to signal from
  TRANSITION). Its first sentence now states the structural fact: "Swing highs and lows disagree and the close
  is inside both; neither side has structural commitment." followed by "This is observation time, not decision
  time." The unreachable "Structure is in transition as well" branch was removed.
- Displayed as one MARKET STATE line in the desktop coach (under the decision banner), console `auto`
  (under `Decision:`) and console `senior` (after Context).
- Reads only `RuleEvaluation`; nothing in the engine imports the coach; no smoothing, no new numbers.

**Goal.** Teach what kind of environment the market is displaying. Descriptive states:
- TRENDING BULLISH
- TRENDING BEARISH
- TRANSITION
- SIDEWAYS / NO COMMITMENT

**Market State is descriptive — NOT a seventh rule.** It never overrides BUY/SELL/WAIT.

Examples:
- WAIT · Market state: TRANSITION — "Price is moving around EMA5 while structure has not confirmed a
  directional change."
- WAIT · Market state: SIDEWAYS / NO COMMITMENT — "Candles are alternating around EMA5 without clear
  directional control."

**Thresholds.** Must be evidence based. Any threshold required (including ratifying the existing
sideways numbers 3-of-8) is **identified, proposed, and approved before implementation** — no silently
chosen numbers. Phase 2 starts with a decision request, then STOP.

**Tests.** Each state is deterministic.

---

## Phase 3 — EMA Journey (E1 / E2 / E3)

**Status:** COMPLETE (2026-10-10) — design approved by owner, implemented, live validated.

**As built.** `coach/journey.py` reads the existing `phase_timeline` marks and sequence (now kept on
`CoachContext.marks` / `.sequence`) — no second E1/E2/E3 calculation; definitions unchanged; labels only.
- Journey = the current EMA sequence since its latest E1, plus "this candle: NONE/E1/E2/E3".
- Step states: `✓` observed (time + the engine's EMA5/candle values) · `○ E2 not observed (E1 is this candle /
  candle k of 6 after E1)` · `✗ E2 not observed within 6 candles after E1` (approved window) ·
  `– E3 needs E2 first` · `○ E3 not observed (no completed close above the E2 high X / below the E2 low X)` —
  E3 has no time window and stays open until a new opposite E1.
- A new opposite E1 starts a new journey; a **Previous** line reports the prior journey ("bearish journey from
  16:30 lasted 1 candle (E1 only) / (reached E2) / (complete: E1 → E2 → E3)").
- Structure changes never cancel the journey; one factual alignment line: "Bullish EMA journey inside
  <Market State> structure." The forming candle is never part of the journey.
- Every output carries: "E1/E2/E3 describe the EMA path. BUY/SELL/WAIT comes only from the six rules."
- Desktop: EMA JOURNEY block under WHAT I'M SEEING (window 1110×900). Console `senior`: the same block.
  Console `auto`: one line, e.g. `EMA journey: E1 ✓ 16:45 → E2 ✓ 17:00 → E3 ✓ 17:45 (this candle: E3)`.
- Market Map (current journey only, visible completed candles only): E1/E2/E3 tags, an E2 ring on the engine
  EMA5 value at the E2 candle, and the E3 reference (E2 high bullish / E2 low bearish) drawn from the E2 candle
  to the right edge, labelled "E2 high X (E3 ref)" — explanatory only, never a target, level or trigger.

**Goal.** Make the existing E1/E2/E3 concept visually understandable:

```
E1 ✓  EMA acceptance
  ↓
E2 ○  Pullback / retest
  ↓
E3 ○  Continuation
Current: E1
```

Example: "E1 ✓ Price closed below EMA5. · E2 ○ Retest not observed. · E3 ○ Continuation not observed."

**Constraints.** Use the existing implemented definitions. E1/E2/E3 remain **labels**, unless explicitly
approved as trading gates. BUY/SELL logic never changes because E1/E2/E3 are displayed. The user should
understand: *"Where am I in this setup?"*

**Tests.** E1/E2/E3 calculations stay hindsight-safe and deterministic.

---

## Phase 4 — Candle Psychology

**Status:** COMPLETE (2026-10-10) — design approved by owner, implemented, live validated.

**As built.** `coach/psychology.py` → `candle_psychology(ctx)`. Retrospective wording from existing facts only:
the current and previous candle's Rule 1 `evaluation.control` (the previous candle's existing evaluation is now
kept on `CoachContext.previous`), `diagnostics.latest / previous / close_position`, Market State, close vs EMA5
and the existing break context. No Rule 1 recalculation, no wick/body ratios, no "traded on both sides of EMA5".
- Close location uses **Rule 1's own boundaries** (upper ≥ ⅔, lower ≤ ⅓, else middle), wording only.
- Sentence 1 — control (always): "Buyers/Sellers controlled this completed candle (bullish/bearish, closed at P% of
  its range — upper/lower third — above/below the previous close X)" **only** when `evaluation.control` is
  BUYERS/SELLERS, + "; buyers/sellers kept control" or "; control shifted from … to … on this candle" (previous
  candle full Rule 1 control on the other side). When UNCLEAR: "Control was unclear: …" or, when the previous
  candle was controlled, "Buyers/Sellers did not keep control: …" with the failed Rule 1 part (pushed beyond the
  open but closed in the middle/opposite third · closed in the right third but not beyond the previous close ·
  open = close · no range), plus "; it traded above the swing high X but closed back below it" (or the bearish
  mirror) on an existing BREAKOUT/BREAKDOWN ATTEMPT.
- Sentence 2 — what the candle did not prove (controlled candles only, first match): structure unchanged against
  a trending state → still SIDEWAYS → close stayed on the other side of EMA5 → close did not break the swing level.
- Console `senior`: replaces the old V1 control sentence (no duplicate). Console `auto`: one `Candle:` line.
- Desktop: a ≤ 2-line CANDLE row merged into the "What changed" area (the control change moved into it); window
  stays 1110×900 — spacing tightened, the live banner shows only when there is a live note, and the reason box
  gives its place to the grade after an answer (worst-case content 890 px).

**Goal.** Teach candle reading. For each relevant completed candle explain:
1. Who controlled the candle?
2. Where did it close?
3. Who lost control?
4. Is there evidence of changing control?
5. Did structure change?
6. What did NOT change?

Example:

```
CANDLE PSYCHOLOGY
Who controlled?  SELLERS
Evidence:        bearish candle · close near lower part of range · close below previous close
What changed?    Seller pressure increased.
What has NOT changed?  Structure remains HH/HL.
Senior: "Sellers won the candle, but they have not won the structure."
```

**Constraints.** Every statement traces to existing candle facts. No prediction. Any new descriptive
threshold (e.g. wick/body ratios) requires approval first.

---

## Phase 5 — Battle Map

**Status:** COMPLETE (2026-10-10) — design approved by owner, implemented, live validated.

**As built.** `coach/battle.py` → `build_battle(ctx)` + `draw_battle(canvas, …)`, shown as a CURRENT BATTLE strip
(440×205) under the Market Map in the right column (chart 780 → 575 px, so the column and the 1110×900 window are
unchanged). Every value is an existing CoachContext / diagnostics fact — latest confirmed swing high/low
(`bullish/bearish_break_level`), completed candle, live price, EMA5 (close + live), nearest opposing level
(`room_level`), 100-pip mark (`room_close ± 1.00`, same as the Phase 1 map), break recognition (`structure_context`)
and the previous candle's existing context. No swing/structure/EMA/level/decision logic; distances are plain
differences in pips (truncated). No "approaching" label, no threshold.

| Completed-candle state | Exactly when |
|---|---|
| INSIDE RANGE | `structure_context` = INSIDE STRUCTURE |
| TRADED ABOVE / BELOW, CLOSED BACK INSIDE | BREAKOUT / BREAKDOWN ATTEMPT |
| CLOSED ABOVE SWING HIGH / BELOW SWING LOW | BREAKOUT / BREAKDOWN ACCEPTANCE (engine counts the close as a break) |
| RETURNED INSIDE | previous candle's existing context was ACCEPTANCE at the **same** swing price and this close is back inside (takes precedence; notes a re-trade beyond it) |
| RANGE UNAVAILABLE | a latest confirmed swing high or low does not exist — shown as unavailable, never replaced |

- Live overlay (forming candle only, never changes the completed state): inside / above the swing high (not a
  completed close) / below the swing low / "back inside the range while the completed close remains above it".
- Strip: state chip, range bar (swing low → swing high), markers ▼ close · ● LIVE · │ EMA5 (dotted = live) ·
  ◆ opposing level · ┊ 100-pip mark · ▲/▼ candle high/low on attempts, distance line, LIVE line, explanation, and a
  structure line (from Market State) with the engine note "a close beyond a swing is counted as a break; the
  structure state changes only when new swings confirm". A live check moves only the LIVE marker / line.

**Goal.** Teach where the important price battle is happening:

```
CURRENT BATTLE
Swing high  4212.42   SELLER SIDE
────────────
Current price  4195
────────────
Swing low   4181.72   BUYER SIDE
```

Identifies the relevant EMA, swing high, swing low, opposing level and current price, and explains
"The current structural range is between X and Y." When price breaks a level, it explains whether the
engine recognizes that break under its existing rules (close-based).

**Constraints.** No liquidity concepts unless supported by existing engine evidence.

---

## Phase 6 — Entry Location / Chasing Coach

**Status:** 6A COMPLETE (2026-10-10) — design approved by owner, implemented, live validated. Phase 7 not started.

**As built (6A).** `coach/location.py` → `build_location(ctx)` (BUY/SELL only; `None` for WAIT) from existing facts
only — EMA journey, Battle Map state and `_returned`, snapshot (live price, live/completed EMA5), structural SL,
room/opposing level. No threshold, score, ATR/volatility, reward:risk or indicator; no "good/bad/late/safe/
extended" wording; numbers are never turned into a judgment (source checks enforce it).
- Card (3 facts): EMA path (E1 this candle · E2 observed · E3 observed · no new phase, N candles since E1) +
  "Price has moved N pips since the E1 close X"; structural location (inside range / beyond swing high or low
  (engine-counted break) / traded beyond, closed back inside / returned inside); distances (live → EMA5,
  live → SL, room → opposing level or "no opposing level in 96 bars"); plus "Live is closer to the completed-candle
  EMA5 than the close was" only when true. `live_closer_to_ema(close, completed_ema5, live)` =
  `abs(live − completed_ema5) < abs(close − completed_ema5)` — exact distances, one common reference (the
  completed-candle EMA5, never the live EMA5), equal → false, any missing input → null. (Corrected 2026-10-10: the
  first 6A build compared truncated whole pips, which treated two distances inside the same pip as equal.)
- Teaching line (SENIOR second sentence for BUY/SELL): "System conditions are bullish/bearish. That does not mean
  you must enter here. Choosing not to chase is an entry-location decision, not a failure of the six-rule system."
- WAIT: "No valid engine setup: entry location does not apply." — no decision row.
- Ungraded "Your decision" (BUY/SELL only): Enter · Skip — location · Skip — other, optional reasoning (existing bias
  detection + observable-evidence challenge). Asked after the existing graded Rule question (unchanged) and after
  the live check, so it never delays it. Never graded; never fed back to the engine.
- Log enrichment (append-only, new records only; old records untouched): `context` = accepted rules, failing
  rules, engine decision, Market State, journey (direction, this candle, since E1, E1/E2/E3 times), battle state,
  Candle Psychology control/previous/relation, location (close→EMA5, live→EMA5, live→SL, room, room reason,
  opposing level, E1 close, moved since E1, live_closer_to_ema; `null` for WAIT); plus `user_decision`
  (enter / skip_location / skip_other / none), `decision_reasoning`, `decision_bias`. `score` is `null` when only
  the ungraded decision was given.
- Console `senior`: "Entry location:" block (or the not-applicable line). Console `auto`: one `Location:` line and
  an ungraded decision prompt on BUY/SELL.
- Desktop (1110×900 kept, worst-case content 895 px): compact 3-line ENTRY LOCATION card under SENIOR, decision row
  under the Rule row, reason hint moved into the input box; SENIOR 10 pt, EMA JOURNEY 8 pt, WHAT I'M SEEING rows
  tightened; the answered Rule row gives its place to the grade.
- Desktop popup fixes (existing behaviour): (1) a display error inside the event poll no longer stops the loop
  (previously one failed draw froze every later candle, invisibly under `pythonw`); (2) an unanswered question or
  decision is skipped when the next candle is due, so the next candle always pops up.
- Files: new `coach/location.py`, `tests/test_xau_entry_location.py`; modified `coach/auto.py`, `coach/grading.py`,
  `coach/coach.py`, `coach/desktop.py`, and tests `test_xau_coach.py`, `test_xau_coach_presence.py`,
  `test_xau_market_state.py`, `test_xau_coach_desktop.py` (approved wording / new flow).
- Limitations: "Skip — other" was exercised by tests, not on a live candle (only two live signals occurred);
  a signal candle's log record is written after the decision (or after the next-candle skip); large moves are
  described only as raw pips — any "extended" label still needs an approved threshold (Phase 6+7 design Y1/Y2).

**Goal.** Teach the difference between an **engine signal** and a **good personal entry location**.

Example: ENGINE BUY, all six rules PASS, but price is extended from EMA. Senior:
"System conditions are bullish. That does not mean you must enter here. Your decision to avoid chasing is
an entry-location decision, not a failure of the six-rule system."

**Constraints.** Never turn "price already moved" into "market will reverse". Helps prevent chasing,
emotional entries, FOMO, and confusing a valid signal with a mandatory trade. **No new numerical
entry-quality rule without explicit approval.**

---

## Phase 7 — Personal Learning Profile

**Status:** PLANNED / DEFERRED UNTIL ENOUGH DATA

Built from the existing `storage/bot-coach/attempts.jsonl` only. Not built until enough real attempts
exist. Proposed minimum: **20 graded attempts**; below it: "Not enough data yet."

After the minimum, for example:

```
Attempts: 42
Strong:      Market control 86% · EMA reading 91%
Needs work:  Structure 64% · Candle psychology 61%
Recurring mistake: Calling reversal before structure changes.
Recent improvement: Structure accuracy 52% → 64%
```

**Constraints.** No invented statistics; every number comes from logged attempts. Append-only and
deterministic.

---

## Phase 8 — Senior Coach Cockpit

**Status:** B1 (layout) COMPLETE · B2 NOT AUTHORIZED

Combines the previous components into one compact desktop cockpit:

```
┌──────────────────────────────────────────────┐
│ 🧠 SENIOR EMA COACH      XAU-USDT | 15M     │
├───────────────────────┬──────────────────────┤
│     MARKET MAP        │       SENIOR         │
│ Candles               │       WAIT           │
│ EMA5                  │ Sellers won candle   │
│ HH / HL               │ but structure has    │
│ Swing levels          │ not changed.         │
│ Current price         │                      │
├───────────────────────┴──────────────────────┤
│ MARKET STATE: TRANSITION                     │
│ Control ✓  EMA ✓  Close ✓  Structure ✗      │
│ Room ✓     SL ✓                              │
│ EMA JOURNEY: E1 ✓ → E2 ○ → E3 ○             │
│ CANDLE PSYCHOLOGY                            │
│ Sellers controlled the completed candle.     │
│ Structure remains HH/HL.                     │
│ CURRENT BATTLE                               │
│ 4212.42 ───────── Swing High                 │
│                  PRICE 4195                  │
│ 4181.72 ───────── Swing Low                  │
│ WATCH THIS: Structure                        │
│ QUESTION: Which rule is blocking the signal? │
│ [1] [2] [3] [4] [5] [6]                      │
└──────────────────────────────────────────────┘
```

Must remain compact — not a complex trading terminal.

### As built — Stage B1 (layout only, 2026-10-10)

Option B ("Unified cockpit") was approved in stages; **B1 = layout only**. B2 (wording consolidation) is not authorized.

- **Left column, top to bottom:** completed-candle band (time span · next close, decision banner, MARKET STATE,
  WATCH THIS) → **LIVE NOW** strip → WHAT I'M SEEING as a 2×3 grid in rule order (1 2 3 / 4 5 6, Phase/Context
  below) → CANDLE → SENIOR → ENTRY LOCATION → detail tabs **EMA Journey** (default) | **What changed** | **Notes** →
  docked **action bar** (QUESTION, Rule 1–6 + Skip, ungraded decision on BUY/SELL, reason box, grade).
- **Right column:** Market Map + CURRENT BATTLE, unchanged (575 + 205 px). Window 1110×900; measured worst case
  892 px for all 256 scenarios in the question, graded, decided and live states.
- **Completed vs live contract:** a live check no longer rewrites the decision banner, the six rule cells, SENIOR or
  WATCH THIS. It updates LIVE NOW ("Now: WAIT — Rule 2 failing (live). Completed-candle decision above: BUY
  (unchanged)."), the map/battle live markers, the Notes tab (the live senior note, plus the live evaluation's
  SENIOR/WATCH text) and the toast. The Entry Location card's live values carry their analysis time.
- **Identity:** the title bar shows `started HH:MM:SS · build MM-DD HH:MM`, and flags newer code on disk (restart).
- **Learning log:** new records add `decision_time` (`decided_at`, `facts_source` = `analysis` | `live_check`,
  `facts_at`, live price/EMA5, `price_vs_ema`, engine decision, location facts of that fetch); `None` when no
  ungraded decision was made. `context` stays the completed-candle analysis snapshot. Old records are not rewritten.
- Live checks remain one per candle. Engine, rules and the market-data client are unchanged.

---

## Phase 9 — Future / NOT APPROVED

Documented as possibilities only. **Do not implement** without separate approval:
AI API · automated trading · order execution · broker credentials · Telegram · WhatsApp · cloud service ·
database · mobile app · advanced indicators · autonomous strategy changes · predictive models · automatic
strategy optimization.

---

## Phase 10 — Future Adaptive Coach

Only after enough real usage. Possible capabilities: identify recurring mistakes; adjust question
difficulty; more questions on weak areas, fewer on strong ones; targeted drills; replay difficult market
situations; compare user decision vs engine decision; teach candle psychology from real historical
examples. Must remain educational.

---

## Part 4 — Phase governance

```
DISCOVER → DESIGN → IMPLEMENT → TEST → LIVE VALIDATE → DOCUMENT → STOP
```

- No phase silently expands into another phase.
- If implementation reveals a need for a new rule or threshold: **STOP and document the decision required.**
- Every phase keeps the engine authoritative, the six rules locked, and the completed/live distinction explicit.

---

## Part 5 — Roadmap status table

Updated only when a phase is actually completed.

| Phase | Name | Status | Tests | Live validated | Approved |
|------|------|--------|-------|----------------|----------|
| 1 | Visual Market Map | COMPLETE | 484 passed, 1 skipped | YES (2026-10-10, 00:30 candle) | YES |
| 2 | Market State | COMPLETE | 824 passed, 1 skipped | YES (2026-10-10, 00:45 candle) | YES |
| 3 | EMA Journey E1/E2/E3 | COMPLETE | 1044 passed, 1 skipped | YES (2026-10-10, 01:00 candle) | YES |
| 4 | Candle Psychology | COMPLETE | 1353 passed, 1 skipped | YES (2026-10-10, 01:15 candle) | YES |
| 5 | Battle Map | COMPLETE | 1810 passed, 1 skipped | YES (2026-10-10, 01:15 candle) | YES |
| 6 | Entry Location / Chasing Coach | 6A COMPLETE | 1893 passed, 1 skipped | YES (2026-10-10, 02:15 + 02:30 SELL) | YES |
| 7 | Personal Learning Profile | DEFERRED | — | — | NO |
| 8 | Senior Coach Cockpit | B1 COMPLETE (B2 not authorized) | 2222 passed, 1 skipped | YES (2026-10-10, 13:45 candle) | YES |
| 9 | Future Integrations | DEFERRED | — | — | NO |
| 10 | Adaptive Coach | FUTURE | — | — | NO |

---

## Part 6 — Change log

Never delete previous entries. Newest at the bottom.

| Date | Phase | Change | Test result | Live result | Decision | Next approved phase |
|------|-------|--------|-------------|-------------|----------|---------------------|
| 2026-10-10 | — (baseline) | Roadmap created from `docs/AiBot/todo.md`. Baseline recorded: Senior EMA Coach V1 (senior/contest), V2 (auto loop, live check, duplicate protection), V3 (desktop window, Rule 1–6 buttons), V4 UI slice (senior presence: waiting/active panels, SENIOR / WATCH THIS, live-change notification). | 408 passed, 1 skipped | Desktop coach validated live by owner (V3); live smoke runs OK | Roadmap pending owner review | None yet — awaiting review |
| 2026-10-10 | 1 — Visual Market Map | Added `coach/market_map.py` (chart model + Tkinter Canvas drawing) and a MARKET MAP column in the desktop coach; `CoachContext.series` keeps the evaluated candles; live checks move only the LIVE line / live EMA point. Tests: `tests/test_xau_market_map.py` (candles, EMA5, swings, SL, opposing level, room reference all equal engine values; decision identical before/after drawing; no decision code in the module). | 484 passed, 1 skipped | Live CoinDCX run (00:30 candle, WAIT): chart matched the panel — SL = swing high 4206.06, support 4198.81, 100-pip mark 4202.32, LIVE 4203.47 | Phase 1 complete | None — Phase 2 awaits owner approval |
| 2026-10-10 | 2 — Market State | Added the approved five-state mapping + EMA5 opposite-side qualifier (`coach/context.py`), MARKET STATE line in desktop / console auto / console senior; removed the 3-of-8 EMA-flip classifier and constants; observation-time Senior sentence retriggered from SIDEWAYS. Tests: `tests/test_xau_market_state.py` (exact mapping, qualifier, all scenarios keep the engine decision, SIDEWAYS always WAIT, determinism, no hindsight, wording, 3-of-8 removed, no feedback into the engine); 3 Senior examples re-pointed (those candles are now SIDEWAYS) and the senior golden output gained the MARKET STATE line. | 824 passed, 1 skipped | Live CoinDCX 00:45 candle: structure HH/HL, close 4200.38 below EMA5 4202.00 → "MARKET STATE: TRENDING BULLISH — close is below EMA5 inside a bullish structure"; decision WAIT unchanged (desktop + console senior) | Phase 2 complete | None — Phase 3 awaits owner approval |
| 2026-10-10 | 3 — EMA Journey | Added `coach/journey.py` (journey view over existing `phase_timeline` marks), `CoachContext.marks`, EMA JOURNEY block (desktop + console senior), one-line journey (console auto), map E1/E2/E3 tags, E2 ring and E3 reference line. Tests: `tests/test_xau_ema_journey.py` (exact correspondence with phase_timeline, no second algorithm, no hindsight, E1-only / in-window / window expiry / E2-without-E3 / reset + previous, structure change keeps journey, forming excluded, decision + Market State unchanged, map values, E3 reference explanatory only, wording, outputs); senior golden output gained the EMA JOURNEY block. | 1044 passed, 1 skipped | Live CoinDCX 01:00 candle: desktop journey 'bullish since 01:00, this candle E1, E2 pending, E3 needs E2, previous bearish 00:45 lasted 1 candle' matched phase_timeline on the same response; map showed only the E1 tag; decision WAIT unchanged | Phase 3 complete | None — Phase 4 awaits owner approval |
| 2026-10-10 | 4 — Candle Psychology | Added `coach/psychology.py` and `CoachContext.previous`; console senior uses it in place of the V1 control sentence; console auto `Candle:` line; desktop CANDLE row (≤ 2 lines) in the What-changed area with 900 px kept (tighter spacing, conditional live banner, reason box replaced by the grade after answering). Tests: `tests/test_xau_candle_psychology.py` (proposal examples, every wording case incl. synthetic no-body/no-range, control follows evaluation.control, previous evaluation reused, Rule 1 third boundaries, no hindsight, forming candle, decision / Market State / EMA Journey unchanged, no wick/body thresholds, vocabulary, 900 px fit, console outputs); senior golden output now carries the new control sentence. | 1353 passed, 1 skipped | Live CoinDCX 01:15 candle: bearish, close position 0.688 (upper third) → Rule 1 UNCLEAR after a BUYERS candle, BREAKDOWN ATTEMPT of 4198.81 → "Buyers did not keep control: bearish, 68% (upper third) · traded below swing 4198.81, closed back"; window content 890 px | Phase 4 complete | None — Phase 5 awaits owner approval |
| 2026-10-10 | 5 — Battle Map | Added `coach/battle.py` (battle model + Tkinter strip) and the CURRENT BATTLE strip under the Market Map (chart 575 + strip 205 = 780 px column; window 900 px kept). Tests: `tests/test_xau_battle_map.py` (every state with approved wording, RETURNED INSIDE against raw previous-candle facts incl. new-swing negative cases, missing swings shown unavailable, live separation, exact truncated pips, values equal CoachContext / Phase 1 map, no second engine, no hindsight, decision / Market State / EMA Journey / Candle Psychology unchanged, vocabulary, strip fits in every scenario, 900 px, live update moves only LIVE). | 1810 passed, 1 skipped | Live CoinDCX 01:15 candle (response 01:43): CoachContext BREAKDOWN ATTEMPT, swing low 4198.81 / high 4207.92, close 4201.15, live 4201.33 → strip "TRADED BELOW, CLOSED BACK INSIDE", 234 / 677 pips, LIVE 252 / 659 pips — exact match; window content 892 px | Phase 5 complete | None — Phase 6 awaits owner approval |
| 2026-10-10 | 6A — Entry Location | Added `coach/location.py` (card, teaching line, learning context), ungraded decision step (auto presenter + desktop row + console prompt), log enrichment, console senior/auto output; desktop popup fixes (poll survives display errors; unanswered question auto-skips at the next candle); layout kept at 900 px. Tests: `tests/test_xau_entry_location.py` (BUY/SELL/WAIT, E1/E2/E3/no new phase, inside/beyond/returned/no opposing level, closer flag, exact pips, missing live, no hindsight, forming candle, all layers + rule question unchanged, ungraded decision, bias, old records untouched, deterministic context, ≤ 900 px, popup + auto-skip + display-error recovery, source checks). | 1893 passed, 1 skipped | Live CoinDCX: popup + beep + raise on each candle (02:00 WAIT 02:17, 02:15 SELL 02:30:20, 02:30 SELL 02:45:20); an unanswered 01:45 question auto-skipped and the 02:00 candle popped at 02:15:21; both SELL cards matched CoachContext exactly (e.g. 113 / 161 / 131 / 362 / 118 pips); Enter and Skip — location logged ungraded with context equal to learning_context() | Phase 6A complete | None — Phase 7 awaits owner approval |
| 2026-10-10 | 6A correction | `live_closer_to_ema` now compares exact absolute distances to the completed-candle EMA5 (pure function in `coach/location.py`); previously truncated whole pips. Hand-calculated tests (100/90 with live 95, 105, 80, 100, 90), unavailable inputs, a sub-pip case, and formula equality in build_location. No other Entry Location calculation changed. | 1903 passed, 1 skipped | No change on the 52 recorded signals or the two live SELLs (02:15 / 02:30) | Phase 7 readiness checked: real log has 4 graded records, 0 with Phase 6A context, 0 contest, 0 free text — not ready | None — Phase 7 not started |
| 2026-10-10 | Bug fix — completed-candle time display | Root cause: the header showed the completed bar's OPEN time ("Completed candle 09:45") beside a CLOSE time ("next close 10:15"), so it read as 15 minutes off. Both values were arithmetically right (bar 09:45–10:00; next close 10:15). Coach displays now name the completed candle by its close time with its span (desktop header, console senior/auto, live-check line, contest scenario header); engine/log/state keep open time. Tests: `tests/test_xau_candle_times.py` (CoinDCX open-time semantics, boundaries 17:59:59 / 18:00:00 / 18:00:20 / 18:14:59, the 09:45 screenshot case, midnight rollover, next close always the following candle, desktop header, console labels, log keeps open time). | 1939 passed, 1 skipped | Live CoinDCX 10:15:43: forming bar 10:15, last completed 10:00–10:15 → header "Completed candle closed 2026-10-10 10:15 (10:00–10:15) · next close 10:30" | Fixed | None — Phase 7 not started |
| 2026-10-10 | Copy coach text | Copy button in the title bar, Ctrl+C (outside the reason box) and right-click > Copy all text copy the window text (read-only). Tests: `tests/test_xau_coach_copy.py`. | 1945 passed, 1 skipped | — | Done | None |
| 2026-10-10 | 8 B1 — Cockpit layout | Unified cockpit layout in `coach/desktop.py` (decision band, LIVE NOW, 2x3 rules grid, tabs, docked action bar); live checks no longer overwrite completed-candle content; Entry card live values labelled with the analysis time; start/build identity. Log: additive `decision_time` (`coach/location.py` `decision_time_facts`, `coach/auto.py`), `CoachContext.as_of`. Tests: `tests/test_xau_cockpit.py`; presence/copy tests updated to the new contract. | 2222 passed, 1 skipped (2223 collected) | Live CoinDCX 13:56: 13:30-13:45 WAIT candle, popup, question, live check, 892 px | Done | B2 needs approval |
