# Senior EMA Coach — Historical Candle-by-Candle Trade Simulator

**Status:** implemented 2026-10-10 (engine, data loader, in-cockpit Simulator mode); stop policy + chart context
added 2026-10-11 (accuracy audit). Not committed.
**Nature:** historical simulation only — it never places, modifies or cancels an order. Separate from the backtest's
+5/+15 **pip** strategy, which is unchanged: everything here is measured in **price points** (1.00 = 100 pips).

## Where

Cockpit history mode → a BUY/SELL candle → **Simulate trade ▸** (in the "What happened next" strip). The left
panel becomes the simulator; the Market Map column shows the simulated trade; the live question bar stays at the
bottom. **✕ Back** returns to the historical candle; a new live candle always returns the cockpit to LIVE.

## Approved rules (as implemented in `backtest/ladder.py`)

Since Stage 3 (2026-10-11) every value below comes from the **pinned rulebook version** of the replay (the active one
when it was loaded, or a Ladder Backtest trade's own) — see `TRADING_RULEBOOK.md`. The table shows rulebook v1.0. The
panel names the rule set and hash and flags it when another version has been activated since.

| Rule | Implementation |
|---|---|
| Entry 1 | 0.30 at S = the next 15-minute candle's open (the first price after the signal); never inside the signal candle |
| Entries 2 and 3 | 0.30 limit orders at S ∓ 3.00 and S ∓ 6.00 (adverse; always from S, never from the average); active once Entry 1 has filled; filled at their exact limit price, even when a 1-minute bar opens beyond them (no price improvement) |
| Maximum quantity | 0.90 (three 0.30 entries) |
| Initial stop | an explicit **stop policy** (see below); default **Fixed 10.00**: BUY E1 − 10.00, SELL E1 + 10.00 |
| Stop scope | one stop, set from Entry 1, protects every filled entry (E1, E2, E3); it does not move when E2/E3 fill or the average changes, only at the milestones; entries at or beyond the initial stop are cancelled at the start |
| +5.00 | book 30% of the original filled quantity (frozen then), freeze the weighted-average reference entry, cancel pending entries, stop → reference − 5.00 (BUY) / + 5.00 (SELL) |
| TP1 +10.00 | book another 30%, stop → reference + 5.00 (BUY) / − 5.00 (SELL) |
| D1 | stops never loosen (Fixed, Structural, Wider, Manual): each proposed stop is kept only if it is more protective than the active stop; the event log shows both candidates and the selected level (`stop_move` / `stop_keep`) |
| TP2 +15.00 | per-replay choice: **Close All** (close the rest at TP2) or **Trail** |
| Trail | activates only at TP2; exits the rest when a **completed** 15-minute candle closes across EMA5 against the trade (a close condition, not a stop price); evaluated at 15-minute closes only; the protective stop is unchanged while trailing (the milestone 2 stop) |
| Rounding | bookings rounded down to 0.01 lot: 0.90 → 0.27 / 0.27 / 0.36; 0.60 → 0.18 / 0.18 / 0.24; 0.30 → 0.09 / 0.09 / 0.12 |
| Arithmetic | exact `Decimal` throughout |
| P&L | authoritative unit: **price points × lots ("point-lots")**, per entry (bookings close the earliest entries first) and in total: realized, unrealized (marked at the candle close), combined gross, the result at the active stop for the filled lots, and the extra result if still-pending entries filled first |
| USDT | shown only as an illustration, labelled an unverified convention: 1.00 lot = 1 troy oz per the CoinDCX instrument API (not reconciled with a real fill), so 1 point-lot ≈ 1 USDT. Gross: no fees, spread, slippage or funding |

## Initial stop policy (2026-10-11)

Selected in the panel ("Initial stop:"), applied by `ladder.plan_stop(side, entry, structural, policy, manual)`.
A policy that cannot be applied raises `StopPolicyError`; the panel shows why and replays nothing. **No policy is ever
replaced by another.**

| Policy | BUY | SELL | Cannot be applied when |
|---|---|---|---|
| **Fixed 10.00 (default)** | E1 − 10.00 | E1 + 10.00 | never |
| Structural | the engine's structural swing low | swing high | missing, or not beyond E1 on the protective side |
| Wider of fixed and structural | the lower of the two | the higher | the structural stop is missing / invalid (no fallback) |
| Manual | the entered price, below E1 | above E1 | empty, not a number, at or beyond E1 |

Before the replay (step 0) the panel shows the selected stop, its distance from E1, and the loss at the stop with
E1 only and with every entry the stop does not cancel filled (Fixed 10.00: −3.00 / −6.30 point-lots = 10 + 7 + 4
points × 0.30). The wider policy states that the distance and the loss at the stop can increase. Changing the
policy returns to step 0. Regression: BUY E1 4197.76 → 4187.76 (the structural 4195.64 is shown, not used); SELL
E1 4197.76 → 4207.76. On the real 2026-10-10 06:15 BUY the structural stop was hit at step 3 (−0.636); the fixed
stop was still open after 104 candles.

## Event order inside one 1-minute bar (the true tick order is unknown)

1. **The open:** pending limit entries the open has already passed fill at their limit price; if the open has passed
   the active stop, everything closes **at the open** (gap-through-stop).
2. **The adverse leg:** pending limit entries fill in level order; if the stop is reached, everything closes at the
   stop and every pending entry is cancelled. Touching a level exactly counts as reaching it.
3. **The favourable leg:** +5.00, then TP1, then TP2, each at its exact level.
4. **A moved stop takes effect from the next 1-minute bar.**
5. **Ambiguity:** a bar with a stop and a reachable milestone, or with limit fills and a milestone, is flagged in the
   event log ("order unknown — … assumed first"). The adverse path is always assumed first (conservative).
6. **At a 15-minute close:** the Trail EMA5 condition is checked only if the position is still open, so a stop
   touched during the candle always wins over the candle's close.

## Data (Checkpoint A — `coach/simulator.py`)

- The signal: the Stage 1 replay of the candle (exact or refused); WAIT or unreconstructable candles are refused.
- 15-minute candles: one read-only request covering the 299-candle warm-up plus up to 14 days after the entry, never
  past now. EMA5 per candle: the engine's `ema()` over the same 299-candle window.
- 1-minute bars: the backtest cache when it covers the whole period, else read-only CoinDCX requests; either way
  through the existing validation (alignment, duplicates, OHLC, gaps, 1m→15m parity). Only minutes inside fully
  verified 15-minute candles reach the engine.
- Ends: **closed** (exit reached); **incomplete** (a missing 15-minute candle or unverified minutes — the replay stops
  there, no exit is invented); **still open** (the 14-day maximum, or the end of verified data).
- Caches: in-process per signal (switching Close All / Trail or re-simulating costs no request); disk files are only
  read. Loading runs off the Tk thread; request errors, rate limits, empty and malformed responses are reported.

## Replay (Checkpoint B — `coach/simulator_view.py`)

- Controls: ⏮ Reset · ◀ Previous · Next ▶ · ▶ Play / ■ Pause (1 s, 2 s, 5 s) · At TP2: Close All / Trail · ✕ Back.
  Play pauses when TP2 is reached so the choice can be made.
- Every step is one engine snapshot (one per 15-minute candle); navigation only moves an index, so a state is
  identical however it is reached. The two TP2 choices are precomputed and identical until TP2.
- Shown: the entries table (planned price, quantity, status/reason, fill time, open quantity, realized, unrealized),
  initial / active stop and stop moves, milestones, reference and average entry, filled / open / pending quantity,
  P&L and stop exposure, data checks, ambiguous-candle count, and the chronological event log (ambiguity in amber,
  data gaps in red).
- Chart (candles up to the current step only; "later candles hidden"): EMA5 per candle (each value from its own
  299-candle window — no later close), confirmed swing highs/lows found in the visible known candles only (a swing
  needs 2 later candles, so it appears 2 steps after it forms, as it would have live), the engine's structural level
  at the signal, E1/E2/E3 (solid filled · dashed pending · dotted cancelled), initial and active stop, +5.00 / TP1 /
  TP2 (planned from E1 until a fill), reference / average entry, fill dots, the signal candle and the shaded current
  step.

## Simulator vs backtest (audit 2026-10-11)

They are **two different strategies on two engines**, by design: the backtest (`backtest/simulate.py`) is the locked
Phase 1 rule set in **pips** (one 100% position, −100 pip stop, +5/+15 pip bookings of 30%/20%, 1-minute-sampled
live-EMA5 exit of the last 50%); the simulator (`backtest/ladder.py`) is the approved 3-entry ladder in **points**.
No figure from one is comparable to the other. What is shared and tested equal
(`test_simulator_inputs_equal_the_backtest_inputs_for_the_same_signal`): the signal (same six-rule engine via the same
299-candle window), Entry 1 price and time, the structural stop, EMA5 per candle, and the 1-minute bars (same
`validate()`). Differences in data policy: the simulator uses only minutes inside parity-verified 15-minute candles
and stops at the first unverified one; the Phase 1 backtest uses every clean minute and stops only at a missing
minute (unchanged, by decision).

**Option A (2026-10-11): the Ladder Backtest** runs every historical signal through this simulator's engine, through
the same door (`backtest/ladder_inputs.run_signal`), with the simulator's data policy — see `LADDER_BACKTEST.md`.
Simulator and Ladder Backtest snapshots are tested identical for the same signal and configuration. A Ladder
Backtest trade opens here with the backtest's own inputs, stop policy and TP2 choice. A still-open replay now says
"14-day replay limit reached" when the limit, not the data, ended it (message only; the status is unchanged).

## Tests

`tests/test_xau_ladder.py` (51), `tests/test_xau_simulator_loader.py` (14), `tests/test_xau_simulator_view.py` (18),
`tests/test_xau_ladder_backtest.py` (43).

## Known limitations

- Before Stage 3 the stop after +5.00 sat exactly at the +5.00 level (zero room) and was loosened to +3.00 at TP1;
  rulebook v1.0 replaced both (−5.00, then +5.00). Results produced before 2026-10-11 used the old moves.
- If +5.00 and TP1 are reached in the same minute, the milestone 1 stop never becomes active (the milestone 2 stop
  is the one that applies from the next minute).
- 1-minute OHLC cannot show the tick order; results in flagged minutes depend on the adverse-first policy.
- The parity check only detects 1-minute errors that change a 15-minute candle's OHLC.
- The replay ends at the exit; the candles after an exit are not shown.
