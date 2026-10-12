# Senior EMA Coach — Ladder Backtest (Option A)

**Status:** implemented 2026-10-11. Not committed. Historical simulation only — no orders, no live trading.

> **Stage 3 (2026-10-11):** every run pins ONE rulebook version (the active one, or `--rules <id>` on the CLI): its
> Rule 5 room decides the replayed signals and its rules every trade decision. Each report names the version and hash,
> every CSV row carries `rule_set` / `rule_hash`, and the folder holds `rules_<id>.json` — the full immutable rules.
> Rulebook v1.0 moves the stop to reference −5.00 at +5.00 and to +5.00 at TP1, with D1 (stops never loosen). The
> results section below was produced **before** the rulebook (stop +5.00 then +3.00, Room 1.00) and is kept as history.
> The Phase 1 Backtest is now the **LEGACY pip strategy (v0)** ("Legacy Backtest" button; `run` command).

### Results under rulebook v1.0 (2026-10-11, cache 2026-01-09 → 2026-10-10, Fixed 10.00)

| | Close All | Trail |
|---|---|---|
| Signals (Room ≥ 10.00) | 1,688 (894 BUY / 794 SELL) | same |
| Trades | 1,188 (500 skipped while a trade was open) | 980 |
| Realized | **−288.80** point-lots (mean −0.24) | **−204.50** point-lots |
| Exits (Close All) | initial stop 31.0% · milestone 1 stop 24.4% · milestone 2 stop 19.8% · TP2 24.8% | |

Per exit the engine matches the rule arithmetic exactly: an initial-stop loss always has all three entries filled
(−6.30), a milestone 1 stop with E1 only −0.60, milestone 2 stop +1.95, TP2 +3.15 (E1 only) up to +9.45 (0.90).
Under the old rules (Room 1.00, stop +5.00 then +3.00) the same engine gave +48.27 / −18.47 on 4,063 signals; the two
rule sets are different strategies and are not equivalent.

## Analysis dashboard (window, 2026-10-11)

The Ladder Backtest window shows a run as a dashboard. Every figure is read from that run's `LadderResult`
(`backtest/ladder_analysis.py`, pure); nothing is simulated or recomputed outside the engine. Historical simulation
only — gross point-lots, no USDT/INR, not brokerage P&L.

- **Summary:** trades, closed / not closed (by end type), realized point-lots of closed trades, win rate
  (winners / closed), average closed P&L, BUY vs SELL and filled-position (0.30 / 0.60 / 0.90) tables, exit reasons
  (count, share of closed, combined realized) with incomplete replays listed separately, data quality (period,
  validation incl. 1m→15m parity, gaps, verified minutes, ambiguous minutes, gap fills, skipped / refused signals).
  The full text report sits under **Technical details**, collapsed by default.
- **Incomplete trades** (replay-window limit, end of data, data gap) are never realized results: their bookings
  before the replay ended and their unrealized mark are shown separately. "Report total realized" = closed realized
  + those bookings, exactly as the text report's `Total: realized`.
- **Equity & drawdown:** cumulative realized point-lots of closed trades in exit order, drawdown from the running
  peak (starting at 0), ALL / BUY / SELL; trades not closed are not on the curve and are listed below it.
- **Trades & lifecycle:** filter by side, outcome, filled quantity, P&L (winners / losers / not closed) and signal
  date; click a heading to sort (date, side, outcome, filled, realized); every row shows its rule-set hash. Selecting a
  trade replays it with the same engine call (`LadderTrade.snapshots()`); the dashboard refuses to draw it unless the
  replay ends in the recorded final snapshot. The chart (15-minute candles + EMA5, or the verified 1-minute bars the
  engine replayed) shows executed events as solid markers — fills, bookings (price, lots), cancelled entries (○),
  each D1 comparison (proposed ○ and active stop), stop hits and gapped fills at the open (✕), Close All / EMA5 exits
  — and the active stop as a solid step line; E1/E2/E3 plan levels, the initial stop, the frozen reference and the
  +5 / TP1 / TP2 levels are dashed **calculated** levels. The event log lists every engine event with time, price
  and lots.
- **Export:** *Download shown trades CSV + rule snapshot* writes exactly the rows shown (filter and order), each with
  `rule_set` / `rule_hash`, plus `rules_<id>.json` (never overwriting a different file).
- **Event data:** engine events now also carry their values as structured fields (`price`, `qty`, `level`,
  `proposed`, `active`, `entry`) — the same numbers the engine already wrote in the event text; no rule changed and
  the reports / CSVs are byte-identical.

### Plain-language Summary (Phase 1, 2026-10-11)

The Summary tab is the default view after every run (`backtest/ladder_story.py`, pure, reading only
`ladder_analysis` and `ladder_journey`): headline cards (closed trades, did not close, realized, profitable share,
average closed trade, maximum drawdown of closed trades in exit order), a few descriptive "What happened" sentences
(counts and point-lots only; a test guards against causal wording), BUY vs SELL, the trade-journey funnel (+5.00 →
milestone 1 stop / TP1 → milestone 2 stop / TP2 → Close All or Trail, plus touched-by-price vs booked), the entry ladder
(0.30 / 0.60 / 0.90 lots, from the rule set) and how trades closed. Break-even is defined as the average entry, separate
from the +5.00 milestone. Data quality, every group and the full report sit under **Technical details**, collapsed.

## Trade Journey Analysis (2026-10-11)

`backtest/ladder_journey.py` (pure) — written with every run as `ladder_journey_<policy>_<tp2>.txt` and shown in the
dashboard's *Trade journeys* tab. For ALL / BUY / SELL it counts how far each trade got and how it ended, from the
trade's recorded engine events (never from exit-reason totals), with count, % of all trades, % of the preceding stage
and realized point-lots:

- **Booked** milestone = the engine's `book` event (m1 +5.00, m2 TP1 +10.00) or the TP2 execution (`close_all` /
  `trail_on`, m3) — events now carry a structured `milestone` tag. **Touched** = booked, or reached by price in the
  1-minute candle where the engine assumed the stop came first (the `ambiguous` event's structured `touched`
  milestones) — the only unbooked touch the canonical intrabar order allows; touches after the exit don't count.
- Journeys: +5 / +10 / +15 touched and reached; never reached +5 → initial stop; +5 → milestone 1 stop; +10 →
  milestone 2 stop / any stop before TP2; TP1 → TP2; TP2 → Close All / Trail EMA5 exit / Trail → stop; each milestone →
  initial stop (only possible when D1 keeps a tighter Structural / Manual stop); the stop moved to ≥ break-even; BE exits.
- **Break-even** = the weighted-average fill price of all filled entries (= the frozen reference after +5.00). BE exit =
  realized exactly 0.0000; stop exit at BE = a stop hit at exactly that level.
- Journeys use closed trades; trades not closed are listed separately. Every report ends with a reconciliation of the
  events against the engine's own state (milestone flags, reference, order).

v1.0, Fixed 10.00, Close All (ALL): +5.00 touched 840 / booked 819 (21 touched only, stop assumed first); +10.00 touched
539 / booked 529; +15.00 touched 301 / executed 294; never +5.00 → initial stop 368; +5.00 → milestone 1 stop 290;
+10.00 → milestone 2 stop 235; TP1 → TP2 294 (55.6%); stop at ≥ break-even 529; BE exits 0; 1 incomplete (booked +5).

## What it is

The Ladder Backtest runs **every historical signal** through the **same canonical ladder engine** the Trade Simulator
replays (`backtest/ladder.py`). It is a separate backtest. The **Phase 1 Backtest** (`backtest/simulate.py`, the
`run` command and the "Backtest" window) is unchanged in strategy, units and baseline results.

| | Phase 1 Backtest | Ladder Backtest |
|---|---|---|
| Strategy | one 100% position at the next open | E1 0.30 at the next open; E2/E3 0.30 limits 3.00 / 6.00 adverse |
| Units | pips (1 pip = 0.01) | price points × lots ("point-lots") |
| Stop | −100 pips | stop policy: Fixed 10.00 (default), Structural, Wider of the two |
| Bookings | 30% at +5 pips, 20% at +15 pips | 30% at +5.00, 30% at TP1 +10.00, TP2 +15.00 Close All or Trail |
| Last part | 1-minute-sampled live-EMA5 exit after +15 pips | Trail: a completed 15-minute close across EMA5 (Trail only) |
| 1-minute data | every clean 1-minute bar (incl. candles that fail 1m→15m parity) | only bars inside fully verified 15-minute candles |
| Entry point | header **Backtest**; CLI `run` | header **Ladder Backtest**; CLI `ladder` |

**The two results are never equivalent and must not be compared as if they were.**

## One engine, one door

- `backtest/ladder_inputs.py` is the only module that calls the engine's `simulate()` (enforced by
  `test_only_the_shared_door_calls_the_engine`). Both paths build a `SignalInput` and call `run_signal(...)`:
  - Trade Simulator: `coach/simulator.py` → `SimulationData.signal_input()` → `run_signal`.
  - Ladder Backtest: `backtest/ladder_backtest.py` → `LadderData.signal_input(point)` → `run_signal`.
- Also shared: `WindowEma` / `window_emas` (EMA5 per candle from its own 299-candle window) and `verified_minutes`
  (the verified-candle minute filter).
- No ladder rule exists outside `ladder.py`. The backtest only loops over signals, applies one-position-at-a-time,
  classifies the engine's final snapshot and reports.

## Inputs (reused)

- History: the backtest cache (`storage/bot-backtest/xau_usdt_15m.json`, `xau_usdt_1m.json`), validated by
  `history.validate` (alignment, duplicates, OHLC, gaps, 1m→15m parity).
- Signals: `replay.replay` — the six-rule engine on the 299 completed candles a live fetch holds, the next open as
  the live proxy and Entry 1 price. `Point` now also carries the engine's structural stop (an additive field; the
  Phase 1 Backtest does not use it).
- Per signal: the 15-minute candles from the entry up to the 14-day limit, the verified minutes, EMA5.

## Rules of the run

- **Configuration:** stop policy (`fixed` default, `structural`, `wider`) × TP2 (`close_all`, `trail`). Manual stops
  are per signal and only in the simulator.
- **Refused signals:** Structural / Wider without a valid structural stop refuse that signal; it is counted with
  its reason ("structural stop missing" / "on the wrong side of Entry 1") and never given another policy.
- **One position at a time:** a signal decided (close + 20 s) while a ladder trade is open is counted and skipped.
  Exit time = the end of the exit minute (stop, Close All) or the 15-minute close (Trail exit).
- **Ends:** `closed` · `still open — 14-day limit` (blocks signals until the limit) · `still open — end of data`
  (blocks the rest) · `incomplete — data gap` (a missing or unverified candle; no exit is invented; blocks signals
  until the gap — after it the true position is unknown).
- **Exit reasons** (closed): Initial stop · Milestone 1 stop · Milestone 2 stop · Milestone 2 stop after TP2 (Trail) · TP2 Close All ·
  Trail EMA5 exit; plus the count of stops filled at a gapped 1-minute open.

## Report and CSV

Every report starts with the strategy name, the "not comparable" note, the full configuration and the assumptions
(event order inside a minute, data policy, gross point-lots, USDT not reported, skip rule), then the data validation,
signal counts (evaluated, WAIT, not evaluable, skipped while open, refused), and per ALL / BUY / SELL: ends, closed
realized total / mean / above-below-zero counts, exit reasons, gap fills, the not-closed marks (a mark, not an exit),
filled-quantity distribution, E1/E2/E3 filled / cancelled (with reasons) / pending, ambiguous minutes, totals.

CSV (`ladder_trades_<policy>_<tp2>.csv`): one row per trade — signal, side, entry, policy, TP2, initial stop, source,
distance, end, exit reason, exit time, steps, filled / open quantity, realized / unrealized / combined, gap fill,
ambiguous minutes, reference entry, and E1–E3 price / status / fill time / reason.

## Where

- **Desktop:** header **Ladder Backtest** → choose the stop policy and TP2 → ▶ Run (off the Tk thread, with
  progress: reading the cache → validating → replaying the six-rule engine → running the ladder engine). The data is
  prepared once per window; switching the configuration re-runs only the ladder engine. Tabs: **Report** (copyable)
  and **Trades** (double-click / *Open in Trade Simulator ▸*: the cockpit shows the signal candle in history mode and
  the simulator replays that trade with the backtest's own inputs, policy and TP2 choice). *Download Trades CSV*.
- **CLI:** `python -m bots.xau_screenshot.backtest ladder [--policy fixed|structural|wider] [--tp2 close_all|trail|both]
  [--out DIR]` → `storage/bot-backtest/ladder_reports/<time>/` (text report + CSV per TP2 choice).

## First real run (cache 2026-01-09 → 2026-10-10, Fixed 10.00)

26,304 15-minute candles (26,271 verified, 27 parity mismatches), 4,063 signals, ~50 s for both TP2 choices.
Close All: 2,923 trades (2,920 closed, 3 incomplete), realized +48.27 point-lots. Trail: 2,660 trades, realized
−18.47. In both, ~30% of the closed trades in each mode exit at the initial stop and ~58% at the +5.00 stop; 866 of
the 874 gap fills (Close All) are the +5.00 stop — the documented limitation that this stop sits exactly at the
+5.00 level, so the next minute opening at or through it closes the rest at that open. Historical simulation only;
not a prediction.

## Tests

`tests/test_xau_ladder_backtest.py` (43): the one-door AST guard and a call spy on both paths; end-to-end parity on
raw rows (every trade's full snapshot list equals the simulator's replay of the same signal, for 3 policies × 2 TP2 ×
BUY / SELL); failed-parity minutes never processed and the trade ends incomplete with no exit (and the Phase 1
policy still sees them, unchanged); crafted BUY/SELL cases through both paths (the 4197.76 → 4187.76 regression,
ladder fills and the whole-position stop, gap-through fills, +5 / TP1 / TP2 Close All and Trail with the EMA5 close,
cancellation beyond the stop, refused policies, ambiguous minutes, incomplete history, end of data and the 14-day
limit); one position at a time; the panel's Reset / Previous / Next on a backtest trade equal the trade's own
snapshots; the window (run, progress off the Tk thread, errors, report, CSV, inspection); report, CSV and CLI.

## Limitations

- Same as the simulator: adverse-first order inside a minute; the +5.00 stop at the +5.00 level; +5.00 and TP1 in
  one minute; parity only catches 1-minute errors that change the 15-minute OHLC; gross P&L; USDT unverified.
- One-position-at-a-time and the skip / block rules above are assumptions of this backtest; the simulator replays
  any single signal in isolation (per trade the results are identical).
- An incomplete replay releases new signals after the gap although the real position might still have been open.
- The cockpit's history view of a trade's candle comes from its own read-only fetch; the simulator replay shown is
  always the backtest's own inputs.
