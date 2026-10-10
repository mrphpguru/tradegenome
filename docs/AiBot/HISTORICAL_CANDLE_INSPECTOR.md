# Senior EMA Coach — Historical Candle Inspector

**Status:** Stages 1–4 COMPLETE (2026-10-10).
**Purpose:** let the trader click a completed candle on the Market Map and see, read-only, what the six-rule engine
decided there, why, what happened afterwards under the existing backtest trade rules, and what the trader answered in
the coach at that time. Educational only — it never places, modifies or cancels an order.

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
  4. For BUY/SELL only: the simulated outcome under the existing backtest rules (entry, bookings, stop moves, exit,
     gross pips, MFE/MAE, ambiguity), or an explicit open / unavailable status. For WAIT: the blocking rules, no
     outcome.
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
- **Outcome data:** one-minute candles are fetched (read-only) only for BUY/SELL inspections, from the entry to now.
  They are validated (alignment, duplicates, OHLC, gaps) and checked against the 15-minute candles; only minutes of
  15-minute candles that match exactly are used. Unverifiable minutes end the simulation as "open / unknown" or
  "data gap", never as a result.
- **Simulator:** the existing `simulate_trade` with its locked rules and the baseline policy (pessimistic
  sensitivity shown as one separate line). All outcomes are labelled historical simulations; same-minute stop/target
  ambiguity is disclosed.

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
6. Outcomes come from the existing simulator with unchanged assumptions.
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
  and E1/E2/E3 tags, clamped inside the plot, and never wider than their candle's slot (so a click always selects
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
  simulated with the backtest rules; WAIT "no trade"), and the trader's logged answer (rule ✓/✗, decision).
- **Data:** one read-only history request covering the day plus the 299-candle window (≤ 396 candles) and one
  1-minute request shared by all of the day's signals — outcomes are identical to simulating each signal alone
  (tested). Candles without a full window are shown as n/a with the reason; nothing is approximated.
- **Overlap:** each signal is simulated on its own; a signal decided while an earlier simulated position was still
  open is marked "overlaps the position entered HH:MM" (the backtest would skip it). WAIT rows never carry it.
- **Inspect:** double-click a row (or *Inspect selected candle*) → the Stage 1 Candle Inspector, reusing the
  timeline's day history so morning candles are reconstructable too.
- **Tests:** `tests/test_xau_timeline.py` (12).

## 9. Stage 4 — Backtest trade explorer (as built, 2026-10-10)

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
