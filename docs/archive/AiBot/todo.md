# TradeGenome — Historical Candle-by-Candle Trade Simulator

**Repository:** `D:\laragon\www\tradegenome`  
**Application:** Senior EMA Coach — XAU-USDT 15M  
**Task:** Implement the approved historical trade simulator using the existing architecture and the specification below.

## 1. Approved scope

The implementation plan has been reviewed. The following decisions are approved:

- Simulator opens inside the existing cockpit in a dedicated **Simulator mode**.
- Maximum planned position: 1.00 lot; three entries of 0.30 each, maximum total 0.90.
- Entry 2 and Entry 3 are spaced 3.00 price points apart in the adverse direction, measured from the preceding planned entry.
- Initial stop: the nearer valid protective stop of the fixed 10.00 price-point stop and the existing structural swing stop.
- Profit milestones: +5.00, +10.00 and +15.00 price points.
- At +5.00, book 30% of the original filled quantity, move the stop to +5.00, cancel pending entries, and freeze the weighted-average reference entry.
- At +10.00 (TP1), book another 30% and move the stop to +3.00. This deliberate loosening is approved.
- At +15.00 (TP2), offer the trader a per-replay choice: **Close All** or **Trail**.
- Trail activates at TP2 and exits the remaining quantity when a completed 15-minute candle closes across EMA5 against the trade.
- The trailing decision updates only at completed 15-minute candle closes.
- Stops must never loosen under the trailing policy.
- Gap-through-stop fills occur at the next available candle open.
- Maximum replay duration: 14 days, subject to validated data availability.
- Exact limit-price fills, with no assumed price improvement.
- Historical simulation only; no live order execution.

## 2. Inspect the existing implementation first

Before editing, inspect:

- `bots/xau_screenshot/coach/inspector.py`
- `bots/xau_screenshot/coach/inspector_view.py`
- `bots/xau_screenshot/coach/history_mode.py`
- `bots/xau_screenshot/backtest/history.py`
- `bots/xau_screenshot/backtest/replay.py`
- `bots/xau_screenshot/backtest/simulate.py`
- Existing trade explorer and chart rendering modules
- Existing tests and `docs/AiBot/HISTORICAL_CANDLE_INSPECTOR.md`

Reuse the existing validated history, structural stop calculation, historical signal replay and chart infrastructure where appropriate.

Do not modify the existing six-rule engine, live decisions, live coaching flow, question/popup behaviour, `attempts.jsonl` or `auto_state.json`.

Do not change the existing backtest's +5/+15 pip strategy. This new simulator has separate rules measured in price points.

## 3. Entry ladder

For a SELL signal with initial entry price S:

- Entry 1: SELL 0.30 at S, filled at the next 15-minute candle open.
- Entry 2: SELL 0.30 at S + 3.00.
- Entry 3: SELL 0.30 at S + 6.00.

For BUY, reverse the direction:

- Entry 1: BUY 0.30 at S, filled at the next 15-minute candle open.
- Entry 2: BUY 0.30 at S − 3.00.
- Entry 3: BUY 0.30 at S − 6.00.

Each subsequent entry is 3.00 price points adverse to the preceding planned entry. Calculate the ladder from the original entry price, never from a changing weighted average.

The initial entry cannot fill inside the signal candle before the signal becomes available. Subsequent entries become eligible only after Entry 1 fills.

Additional entries fill at their exact limit prices when the historical price reaches those levels. Do not grant price improvement.

Track each entry separately with its planned price, status, quantity, fill timestamp, fill price and cancellation reason.

## 4. Initial stop-loss

Calculate two candidates:

- Fixed stop: Entry 1 price ±10.00, using + for SELL and − for BUY.
- Structural stop: the existing engine's structural swing high for SELL or swing low for BUY, provided it is valid and protective relative to Entry 1.

Select the nearer valid protective stop:

- SELL: the lower valid protective stop.
- BUY: the higher valid protective stop.

If the structural stop is missing or on the wrong side, use the fixed stop and display the reason.

Show both candidate levels and identify the selected stop.

The stop protects the entire open position. It must not move merely because another entry fills or the weighted average changes. It moves only under the approved milestone rules.

Cancel planned ladder entries at or beyond the initial stop, and explain why they were cancelled. When a stop closes the position, cancel every remaining pending entry.

Display filled quantity, pending quantity, weighted-average entry and stop exposure after every state change.

## 5. Profit milestones and quantity calculations

All milestones are measured in **price points**, not pips.

Use the weighted-average entry of the currently filled position to determine the favourable price levels until the first booking. At the first booking, freeze that weighted-average price as the reference entry for subsequent milestone and stop calculations.

For SELL, favourable movement is downward; for BUY, it is upward.

### At +5.00

- Book 30% of the original filled quantity.
- Move the stop to secure +5.00 price points relative to the frozen reference entry.
- Cancel all unfilled ladder entries.
- Freeze the reference entry.

### At +10.00 (TP1)

- Book another 30% of the original filled quantity.
- Move the stop to secure +3.00 price points relative to the frozen reference entry.
- This move from +5.00 back to +3.00 is intentional and approved.
- Record the reduction in protected profit in the event log.

### At +15.00 (TP2)

Present a choice:

**Close All:** close all remaining quantity at TP2.

**Trail:** retain the remaining position and exit when a completed 15-minute candle closes across EMA5 against the trade.

For Trail, the stop must never loosen. Maintain a protective stop at the most protective approved level and use the EMA5 close condition as an additional exit condition. Clearly show the difference between a stop order level and an EMA-based exit condition; do not label the EMA condition as a stop price.

The Trail policy is activated at TP2 only. Do not silently activate trailing earlier.

### Quantity rounding

Book 30% and 30% of the original filled quantity, with each partial booking rounded down to the supported 0.01 lot increment. Close all remaining quantity at TP2 or at the final exit.

Expected examples:

- 0.90 filled: book 0.27, then 0.27, leaving 0.36.
- 0.60 filled: book 0.18, then 0.18, leaving 0.24.
- 0.30 filled: book 0.09, then 0.09, leaving 0.12.

Use exact decimal arithmetic for quantities and monetary calculations.

## 6. Candle-by-candle replay interface

Integrate a dedicated **Simulator mode** into the existing cockpit without disrupting the live coaching layout.

The simulator must display:

- The historical 15-minute candlestick chart.
- The selected candle and current replay timestamp.
- Entry 1, Entry 2 and Entry 3 levels, with filled/pending/cancelled states.
- Initial and current protective stop.
- +5.00, +10.00 and +15.00 price-point milestones.
- The frozen reference entry after the first booking.
- Filled quantity, remaining quantity and weighted-average entry.
- Realized gross P&L and unrealized gross P&L separately.
- Worst-case exposure at the current state.
- Each fill, partial booking, stop movement and exit in a chronological event log.
- Ambiguous events and data gaps.

Controls:

- Previous candle
- Next candle
- Play/Pause
- Reset to signal
- Replay speed
- Close All / Trail selection at TP2

Previous/Next/Reset must reproduce deterministic snapshots. Each candle step must update the chart, entries, position, stops and P&L from one consistent simulation state.

The simulation must never use future candles to calculate the current state.

## 7. Trailing policy details

Approved trailing policy:

- Activation: TP2 at +15.00.
- Rule: exit the remaining quantity when a completed 15-minute candle closes across EMA5 against the trade.
- Evaluation frequency: completed 15-minute candle close only.
- Never loosen the protective stop.
- Gap-through-stop fill: next available candle open.

Do not implement an intrabar EMA-cross exit. Do not claim that the EMA exit is a stop-price fill.

If both the protective stop and EMA exit condition are relevant at the same candle close, define and test a deterministic event priority. A protective stop touched during the candle must not be ignored merely because the candle later closes across EMA5.

## 8. Execution order and ambiguity

Use validated one-minute history to simulate the path inside each 15-minute candle where available. The 15-minute replay state must advance only after processing the corresponding validated one-minute data.

Use a conservative, documented event-order policy when a one-minute candle touches multiple relevant prices and the exact intrabar sequence is unknown.

- Do not use future data to resolve ambiguous events.
- Do not claim a target occurred before a stop unless the data establishes the order.
- Record every ambiguous candle in the event log.
- If the stop is crossed at a candle open, fill at that open.
- Do not bridge missing or unverified data.
- Stop the replay at a data gap and label the result incomplete/unavailable as appropriate.
- Maximum replay horizon is 14 days from entry, or the end of validated data if earlier.

Document how limit entries, stops, profit milestones and stop movements interact when several events occur within the same one-minute bar.

## 9. P&L and risk display

For each entry and exit, calculate gross P&L using the actual simulated fill price, side and quantity.

Under the project's stated convention, 1.00 XAU × 1.00 price-point movement = 1.00 USDT before costs. Verify this convention against the current simulator data model before coding; if the product's actual contract multiplier differs, do not silently assume this conversion.

Display:

- Per-entry realized and unrealized gross P&L.
- Total realized gross P&L.
- Total unrealized gross P&L.
- Combined gross P&L.
- Remaining quantity.
- Worst-case stop exposure for filled positions.
- Additional exposure if pending entries were still eligible to fill.

Do not claim results are net of fees. Fees, spread, slippage and funding are excluded unless separately modelled and clearly disclosed.

## 10. Testing and acceptance criteria

Add tests for:

- BUY and SELL entry ladders and correct 3.00 adverse spacing.
- Entry 1 fills at the next open, never inside the signal candle.
- Entry 2/3 activation only after Entry 1 fills.
- Exact limit-price fills without price improvement.
- Fixed versus structural stop selection.
- Wrong-side or missing structural stop handling.
- Ladder entries cancelled at or beyond the stop.
- Stop closes the whole position and cancels pending entries.
- +5 booking, pending-entry cancellation, and frozen reference entry.
- +10 TP1 booking and the intentional stop loosening to +3.
- +15 Close All behaviour.
- +15 Trail activation and EMA5 exit only on a completed 15-minute close.
- Protective stop never loosens in Trail mode.
- Stop and EMA exit interaction on the same candle.
- Rounding for 0.30, 0.60 and 0.90 filled quantity.
- Realized/unrealized P&L, average entry and exposure calculations.
- Gap-through-stop and gap-through-limit behaviour.
- Ambiguous same-minute events and missing data.
- 14-day replay limit.
- Deterministic Previous/Next/Reset behaviour.
- No look-ahead bias.
- No changes to live decisions, question flow or learning logs.
- Full existing test suite passes.

## 11. Documentation, delivery and Git

Update `docs/AiBot/HISTORICAL_CANDLE_INSPECTOR.md` or create a dedicated simulator document consistent with project conventions.

Document the exact entry, stop, booking, trailing, rounding and ambiguous-candle policies.

Before finishing, report:

- Files created and modified.
- Screenshot or clear description of Simulator mode.
- Exact simulation assumptions.
- Test counts: collected, passed, failed and skipped.
- Live-isolation checks.
- Known limitations and unresolved issues.

Do not commit or push changes unless explicitly instructed.

Implement only this simulator. Do not add unrelated features or modify the live signal engine.