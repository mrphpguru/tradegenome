# Senior EMA Coach — Historical Candle Inspector

**Status:** Stage 1 approved 2026-10-10 (implementation). Stages 2–4 NOT approved.
**Purpose:** let the trader click a completed candle on the Market Map and see, read-only, what the six-rule engine
decided there, why, what happened afterwards under the existing backtest trade rules, and what the trader answered in
the coach at that time. Educational only — it never places, modifies or cancels an order.

---

## 1. Four-stage roadmap

| Stage | Feature | Status |
|---|---|---|
| 1 | **Candle Inspector** — click a completed Market Map candle; separate window with the replayed decision, the six rules, the simulated outcome and the trader's recorded answer | **APPROVED — this brief** |
| 2 | Past-signal markers on the Market Map (▲ BUY / ▼ SELL, outcome-shaded), behind a *Show Past Signals* toggle, hidden by default | NOT APPROVED |
| 3 | Today's timeline: chronological list of the session's candles (decision · outcome · your answer), click to inspect | NOT APPROVED |
| 4 | Backtest trade explorer: browse/filter the trade CSV in the Backtest dashboard; click a trade for a mini chart | NOT APPROVED |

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
