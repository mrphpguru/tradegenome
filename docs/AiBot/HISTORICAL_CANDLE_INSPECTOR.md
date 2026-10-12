# Senior EMA Coach — Historical Candle Inspector

**Status:** Stages 1–4 COMPLETE (2026-10-10). **Outcomes moved to the canonical rulebook on 2026-10-11 (Stage 3).**
**Purpose:** let the trader click a completed candle on the Market Map and see, read-only, what the six-rule engine
decided there, why, what happened afterwards under the canonical ladder engine and the active rulebook version, and
what the trader answered in the coach at that time. Educational only — it never places, modifies or cancels an order.

> **Current behaviour (rulebook Stage 3, 2026-10-11).** The decision is reconstructed under the **active rulebook
> version** (Rule 5 room ≥ 10.00 price points in v1.0), resolved once per inspection, marker set or timeline. "What
> happened next" — in the Inspector, history mode, the Notes tab and Today's Timeline — is the **canonical ladder
> engine** (the Trade Simulator's, via `ladder_inputs.run_signal`) with that version's default stop policy and TP2
> choice: E1/E2/E3 0.30 each, initial stop 10.00, +5.00 → stop reference −5.00, +10.00 → stop reference +5.00, TP2
> +15.00 Close All, D1 stops never loosen. Results are **point-lots (price points × lots)**, gross, with the exit
> reason, the event log and the rule set named (`Rule set v1.0 · 4f12017437a9`). A test proves an Inspector outcome is
> exactly the Trade Simulator's replay of the same signal. EMA-sequence phases are shown as **EMA cross / retest /
> continuation** (E1/E2/E3 on screen mean ladder entries only). Sections below that mention pips, `simulate_trade`,
> baseline / pessimistic modes, "−100 / +5 / +15" levels or E1/E2/E3 tags describe the **legacy (pre-2026-10-11)**
> behaviour and are kept as history.

---

## 1. Four-stage roadmap

| Stage | Feature | Status |
|---|---|---|
| 1 | **Candle Inspector** — click a completed Market Map candle; separate window with the replayed decision, the six rules, the simulated outcome and the trader's recorded answer | **COMPLETE** |
| 2 | Past-signal markers on the Market Map (▲ BUY / ▼ SELL), behind a *Show past signals* toggle, hidden by default | **COMPLETE** |
| 3 | Today's timeline: chronological list of the session's candles (decision · outcome · your answer), click to inspect | **COMPLETE** |
| 4 | Backtest trade explorer: browse/filter the trade CSV in the Backtest dashboard; click a trade for a mini chart | **COMPLETE** |

Each later stage needs its own explicit approval after Stage 1 has been reviewed.

## 2. Stage 1 scope

- Clicking a completed candle on the Market Map highlights it and opens (or refreshes) one small, separate
  **Candle Inspector** window. The cockpit (≈900 px), Market Map, CURRENT BATTLE strip, popup, question flow and live
  marker are unchanged.
- The window says clearly that it is a **historical inspection, not a live signal**, and names the candle by its close
  time with its open–close span.
- Content:
  1. Candle facts: OHLC, EMA5 and close vs EMA5, market control, structure + transition direction, room to the
     opposing level, structural stop-loss, Market State, EMA phase / context.
  2. Each of the six rules with its result and the existing factual explanation; the final BUY/SELL/WAIT.
  3. Source and reliability of the reconstructed decision; the live coach's logged decision for the same candle
     beside it, with any discrepancy flagged.
  4. For BUY/SELL only: the simulated outcome under the canonical ladder engine and the active rulebook version
     (entries, bookings, each stop move or kept stop with both candidate levels, exit reason, realized / unrealized
     point-lots, ambiguity, rule set), or an explicit open / unavailable status. For WAIT: the blocking rules, no
     outcome. *(Legacy, before 2026-10-11: the Phase 1 pip strategy — gross pips, MFE/MAE, baseline + pessimistic.)*
  5. The trader's recorded answer from `attempts.jsonl` (read-only), or "no recorded answer".

## 3. Historical replay and data integrity

- **Engine:** the existing coach pipeline (`build_context` → `build_diagnostics` → `build_facts` → `evaluate`) on the
  same 299-completed-candle window a live 300-bar fetch holds, evaluated at the candle's close + 20 s. No new rule,
  threshold or signal logic.
- **History request:** one additional read-only request for 340 fifteen-minute candles (enough for a full 299-candle
  window behind every one of the 40 visible candles). The live fetch (300 bars) and live coaching are unchanged. The
  response is cached for the current 15-minute bar only.
- **No look-ahead:** the window ends at the selected candle. Swings need two confirmation candles on each side, and
  the engine only sees candles up to the selected close, so a swing confirmed later is never used.
- **Rule 2 live price:** history has no price from 20 s after the close; the replay uses the next candle's open (the
  approved backtest convention). The status says so. When the live coach logged that candle, its decision is shown
  beside the replay and any difference is flagged.
- **Unavailable instead of approximate:** fewer than 299 candles behind the selected one, a gap, an inconsistent or
  conflicting candle in the window, or no next-candle open → the decision is shown as unavailable with the reason.
- **Outcome data:** one-minute candles are fetched (read-only, the Inspector's own request — never the backtest
  cache) only for BUY/SELL inspections, from the entry to min(now, entry + the rule set's 14-day window). They are
  validated (alignment, duplicates, OHLC, gaps) and checked against the 15-minute candles; only minutes inside
  15-minute candles that match exactly are used, and only candles closed by the end of the window. Unverifiable
  minutes end the simulation as "data gap" (unavailable) and a still-running trade as "open — result not known yet",
  never as a result.
- **Simulator:** the canonical ladder engine (`backtest/ladder.py` through `ladder_inputs.run_signal`) under the
  active rulebook version; adverse-first order inside a minute, a moved stop from the next minute, same-minute
  ambiguity disclosed. *(Legacy, before 2026-10-11: `simulate_trade`, the Phase 1 pip rules, baseline with a
  pessimistic sensitivity line.)*

## 4. Approved UI decisions

| Decision | Choice |
|---|---|
| Where the inspection opens | Separate small Candle Inspector window |
| Selected candle | Highlighted on the Market Map |
| Past-signal markers | Not in Stage 1 (Stage 2, toggle, hidden by default) |
| Extra history | Read-only 340-candle 15m request; 1m only when a simulated trade is relevant |

## 5. Tests and acceptance criteria

1. A click selects the correct candle and timestamp; the candle is highlighted.
2. The replayed decision equals the existing engine on the same complete input history.
3. No future information: changing later candles cannot change the inspection; swing confirmation timing holds.
4. Missing or insufficient history is reported explicitly.
5. BUY, SELL and WAIT inspections show the right sections.
6. Outcomes come from the canonical ladder engine under the pinned rulebook version and equal the Trade Simulator's
   replay of the same signal (`test_buy_outcome_is_the_trade_simulator_replay`).
7. Matching live records are shown accurately; a missing record is stated.
8. Inspecting never changes the live decision, question flow or learning log; the cockpit and Market Map stay intact.

## 6. Isolation

Read-only throughout: no engine change, no change to the live coach, popup, question flow, `attempts.jsonl` or
`auto_state.json`, no orders, no new dependencies, no database, scheduler or background service. A short-lived worker
thread performs the two read-only requests so the window never freezes.

---

## 7. Stage 2 — Historical Signal Markers (as built, 2026-10-10)

- **Toggle:** *Show past signals* checkbox in the MARKET MAP heading row. Off by default, not persisted. Off removes
  only the markers; candles, EMA5, swings, levels, the live marker, CURRENT BATTLE and the inspector are untouched.
- **Markers:** ▲ BUY (green) below the candle's low, ▼ SELL (red) above its high, offset past the swing triangles
  and the EMA-path tags (cross / retest / cont.; E1/E2/E3 before 2026-10-11), clamped inside the plot, and never wider than their candle's slot (so a click always selects
  that candle). WAIT candles never get a marker.
- **Mapping:** every chart candle is matched to the Stage 1 history by open time, and its OHLC must equal the chart's
  candle; then the Stage 1 `reconstruct` (existing engine, 299-candle window, no look-ahead) decides the marker.
  A candle that is not in the history, differs from the chart, or cannot be reconstructed exactly gets no marker and
  is counted beside the toggle ("N not reconstructable").
- **Live log discrepancies:** if the live coach logged a different decision for a candle, an orange "!" is drawn
  there (even when the replay is WAIT) and counted beside the toggle; the inspector shows both decisions.
- **Data:** one shared `HistoryCache` (the Stage 1 read-only 340-candle request) serves the markers and the
  inspector and is renewed once a newer 15-minute candle has closed. Reconstruction runs on a short-lived worker
  thread; the status reads "loading past signals…" meanwhile. Markers belong to one chart (its newest candle): after
  a new candle they are hidden until recomputed, so stale markers are never shown. The live 300-bar fetch is
  unchanged.
- **Clicking a marker** uses the Stage 1 candle selection: orange dashed outline + the Candle Inspector for that
  candle.
- **Tests:** `tests/test_xau_past_signals.py` (14) — hidden by default; toggle on/off leaves every chart item
  identical; markers equal the backtest replay and never WAIT; correct candle and position; marker click opens the
  inspector and highlights; missing / broken / differing history gives no marker; no look-ahead; live-log
  discrepancy marked; one request per 15-minute candle; live update keeps markers and the live decision; new candle
  never shows stale markers; failure reported; UI responsive; no change to live state or the learning log.

---

## 8. Stage 3 — Today's Timeline (as built, 2026-10-10)

- **Where:** *Today* button in the cockpit title bar → separate window (the cockpit is unchanged).
- **Rows:** every completed 15-minute candle since 00:00 chart time, newest first: candle (close time and span),
  replayed decision, why (the engine's failing rules, or "all six rules hold"), what happened next (BUY/SELL
  through the canonical ladder engine under the active rulebook version, shown as exit reason · point-lots; WAIT
  "no trade"), and the trader's logged answer (rule ✓/✗, decision). One rule set for the whole timeline.
- **Data:** one read-only history request covering the day plus the 299-candle window (≤ 396 candles) and one
  1-minute request shared by all of the day's signals — outcomes are identical to simulating each signal alone
  (tested). Candles without a full window are shown as n/a with the reason; nothing is approximated.
- **Overlap:** each signal is simulated on its own; a signal decided while an earlier simulated position was still
  open is marked "overlaps the position entered HH:MM" (the backtest would skip it). WAIT rows never carry it.
- **Inspect:** double-click a row (or *Inspect selected candle*) → the Stage 1 Candle Inspector, reusing the
  timeline's day history so morning candles are reconstructable too.
- **Tests:** `tests/test_xau_timeline.py` (12).

## 9. Stage 4 — Backtest trade explorer (as built, 2026-10-10) — LEGACY

> Since 2026-10-11 this explorer belongs to the **Legacy Backtest** window: it browses the stored reports of the
> retired Phase 1 pip strategy (v0) and is labelled "LEGACY … not the current rules". Its pips, levels and modes below
> are that legacy strategy's. Current-rule trades are browsed in the Ladder Backtest window (Trades tab → open in the
> Trade Simulator).

- **Where:** a *Trades (explorer)* tab in the Backtest dashboard; it follows the dashboard's mode selector, so
  Baseline and Pessimistic trades are never mixed.
- **Table:** the selected mode's trade CSV exactly as written (signal candle, side, outcome, gross pips, +5, +15,
  MFE, MAE, exit), with Side / Outcome / Month filters and "Showing N of M" counts.
- **Mini chart:** the 15-minute candles around the trade (12 before the signal → 4 after the exit, at most 64) from
  the validated backtest cache, the signal candle outlined, the locked rule levels (entry, stop −100, +5, +15) and
  the CSV's fills (entry, bookings, stop, EMA5 exit). Missing candles stay missing; no cache → "Chart unavailable".
- **Inspect signal candle:** opens the Stage 1 Candle Inspector with a read-only history as of a few hours after the
  signal.
- **Tests:** `tests/test_xau_trade_explorer.py` (11).

---

## 10. History mode in the cockpit (2026-10-10, replaces the separate inspector window)

Owner feedback: no separate pop-up for historical inspection. Clicking a candle (or a past-signal marker) now shows
that candle **in the cockpit itself**, and the trader can step through history one candle at a time.

- **Navigation row** above the header: ◀ Previous · Next ▶ · ● Live · *Go to close* `YYYY-MM-DD HH:MM` (the
  candle's close time, chart time; `HH:MM` = today; rounded down to a 15-minute close) · mode label LIVE /
  HISTORY. ← / → keys step too (not while typing in a box).
- **History view:** the whole cockpit analysis (decision, Market State, WATCH THIS, rules grid, CANDLE, SENIOR,
  Entry Location, EMA Journey, What changed) is the Stage 1 replay of that candle, rendered by the cockpit's own
  code. The Market Map and CURRENT BATTLE end at that candle (no future candles); their "LIVE" label reads
  "NEXT OPEN" (the replay's live price). An amber "HISTORICAL · … replayed, not live" header marks the mode.
- **The LIVE NOW strip becomes "What happened next"** (ladder simulation under the active rule set: exit reason ·
  point-lots · exit time) and "Your answer then" (logged rule, decision, and whether the live coach's logged decision
  matches the replay). The Notes tab holds the compact simulation detail (fills, bookings, stop moves, exit, ambiguity,
  rule set, data checks, source). *(Legacy, before 2026-10-11: gross pips and a pessimistic sensitivity line.)*
- **Live always wins:** a new completed live candle returns to LIVE with its usual popup and beep; a live check that
  arrives while browsing still shows its corner notification and is applied when LIVE is shown again. The question
  bar at the bottom stays the live question in both modes, so the coaching flow is unchanged.
- **Data:** `coach/history_mode.py` `HistorySession` — one read-only history request reaching two days past the
  target (never past now) is reused while stepping; loads run off the Tk thread; an unreconstructable candle shows
  "UNAVAILABLE" with the reason.
- **Today's Timeline** rows and the Backtest **Trades** tab's *Inspect signal candle* now open the candle in the
  cockpit's history mode (the Inspector window remains only as a fallback when the Backtest window runs on its own).
- **Layout:** the detail tabs have a fixed height (108 px; the tallest EMA Journey is 107 px) so a long tab can never
  push the cockpit past 900 px; the decision banner is 20 pt. Measured worst case 898 px.
- **Tests:** `tests/test_xau_history_mode.py` (13).

### Auto-play (2026-10-10)

- **▶ Play / ■ Stop** in the navigation row with a speed choice (1 s, 2 s, 5 s per candle; default 2 s). Available
  in history mode: go to a candle (map click, ◀ Previous or Go to), then Play.
- Steps forward one candle at a time; the next step is scheduled only after the current candle has been shown, so a
  slow request never skips a candle. The mode label reads "PLAYING — not live".
- Stops on: Stop; reaching the newest completed candle (returns to LIVE); any manual navigation (◀, ▶, ● Live, Go to,
  map click, timeline or trade jump); a new live candle (shown live with its popup); a history error.
- Tests: 5 more in `tests/test_xau_history_mode.py` (18 in total).
