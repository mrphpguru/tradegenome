# Opus Implementation Brief: Historical Candle Inspector — Stage 1

**Project:** TradeGenome Senior EMA Coach  
**Repository:** `D:\laragon\www\tradegenome`  
**Documentation:** `docs/AiBot/`  
**Scope:** Save the approved plan and implement Stage 1 only. Do not implement Stages 2–4.

## 1. Objective

Allow the trader to click a completed candle on the existing Market Map and inspect:

1. What the six-rule engine decided at that historical candle.
2. Why it generated BUY, SELL, or WAIT.
3. What happened afterward, simulated under the existing historical trade-management rules when applicable.
4. What the trader answered in the coach at that time, if a matching record exists.

This is a read-only educational feature. It must never execute or modify a live order.

## 2. Save the plan first

Create a suitable Markdown brief under `docs/AiBot/` documenting:

- The four-stage roadmap.
- The approved Stage 1 scope.
- Historical replay and data-integrity requirements.
- The additional 340-candle history request.
- The user-interface decisions below.
- Testing and acceptance criteria.
- Explicit approval gates for Stages 2–4.

Inspect the existing documentation and naming conventions before choosing the filename. Do not overwrite unrelated documentation.

## 3. Approved UI decisions

### Inspector window
- Open a separate, small Candle Inspector window when the user clicks a completed candle.
- Keep the existing Senior EMA Coach cockpit, Market Map, CURRENT BATTLE strip, and approximately 900px cockpit layout unchanged.
- Highlight the selected candle on the Market Map.
- Clearly show the selected candle's timestamp and that the window is displaying a historical inspection, not a live signal.

### Historical signal markers
- Do not implement past-signal markers in Stage 1.
- Markers will be introduced in Stage 2, with a Show Past Signals toggle and hidden-by-default behaviour.

### Historical data
- Use an additional read-only 15-minute candle request with 340 candles for historical replay, as recommended in the plan.
- Keep the existing live fetch and live coaching behaviour unchanged.
- Fetch one-minute history for the outcome only when the selected candle has a relevant simulated trade, unless suitable validated history is already cached.
- Handle missing, incomplete, malformed, or unverified history without inventing a result.

## 4. Historical decision inspector

For the selected completed candle, display:

- Candle timestamp and OHLC values.
- EMA5 value and price/EMA relationship.
- Market control.
- Market structure and transition direction.
- Room to the nearest opposing level.
- Structural stop-loss level.
- Each of the six rules, with its result and factual explanation.
- The final historical BUY, SELL, or WAIT decision.
- Market state and EMA phase where supported.
- The source and reliability of the reconstructed decision.

Reuse the existing engine and backtest replay functionality wherever possible. Do not create new rules, thresholds, or alternative signal logic.

Label the result as replayed. If the same candle has a corresponding live coaching record, show the original live decision alongside the replayed decision and flag any discrepancy.

If the historical decision cannot be reproduced reliably, show an explicit unavailable or approximation status. Do not present an approximation as exact parity.

## 5. Historical correctness and look-ahead prevention

The inspector must use only information that would have been available at the selected candle's decision time.

In particular:

- Never use future candles to establish the historical decision.
- Respect the existing swing confirmation requirement of two candles on each side. A swing cannot be treated as known until its required confirmation candles have closed.
- Verify the replay's candle window and warm-up history against the live engine.
- Preserve the existing six-rule decision logic.
- The 340-candle request must be read-only and must not alter the existing live fetch.
- Do not silently substitute future-confirmed swing points or later market information into an earlier decision.

The existing replay reportedly matched 16 of 16 recorded live decisions. Treat this as useful evidence, not a guarantee that every historical case will match. Add appropriate tests.

## 6. Historical outcome simulation

For a historical BUY or SELL signal, display the outcome only when sufficient validated one-minute history exists.

Reuse the existing simulator and trade-management rules. Do not change their assumptions.

Show, where available:

- Entry time and entry price.
- Stop-loss and booking milestones.
- Partial bookings and stop movements.
- Exit time, exit reason, and gross result in pips.
- Maximum favourable and adverse excursion if already supported.
- Whether the outcome is completed, still open/unknown, or unavailable because of data limitations.

Label all outcomes as historical simulations, not actual executed trades.

Explicitly warn that the order of events inside a one-minute candle is unknown when stop and target are both touched. Preserve the simulator's existing conservative handling and disclose the ambiguity.

For WAIT decisions, show the blocking rules and do not invent a trade outcome.

## 7. Trader's recorded answer

Read `storage/bot-coach/attempts.jsonl` without modifying it.

If a matching record exists, show the original question/answer, decision, and recorded reasoning where available. If no matching record exists, state that no recorded answer was found.

Do not manufacture an answer or infer the trader's reasoning.

## 8. Strict isolation requirements

- Do not modify the six-rule engine or BUY/SELL/WAIT decisions.
- Do not alter the live coaching question flow, popup behaviour, or current live marker.
- Do not change `attempts.jsonl` or `auto_state.json`.
- Do not place or modify orders.
- Do not change existing backtest assumptions or historical results.
- Do not add AI APIs, paid dependencies, databases, schedulers, or background services.
- Keep the feature within the existing Python/Tkinter architecture.
- Do not commit changes unless explicitly instructed.

## 9. Tests and acceptance criteria

Add tests for:

1. Clicking a candle selects the correct candle and timestamp.
2. The selected candle is visually highlighted.
3. Historical decisions match the existing engine when the same complete input history is supplied.
4. Historical inspection does not use future information.
5. Swing confirmation timing is respected.
6. Missing or insufficient history is handled explicitly.
7. BUY, SELL, and WAIT inspections display the appropriate information.
8. Trade outcomes use the existing simulator without changing its assumptions.
9. Matching live coaching records are shown accurately; missing records are handled.
10. Inspecting a candle does not change the live decision, question flow, or learning log.
11. The cockpit dimensions and existing Market Map remain intact.

Run the complete test suite and report exact pass/fail/skip counts. Inspect the diff for unintended changes.

## 10. Delivery and approval gates

After Stage 1, report:

- The documentation file created.
- Files changed and created.
- A screenshot or clear description of the Candle Inspector.
- How historical data is fetched and validated.
- Replay parity results and known limitations.
- Test counts and any failures.
- Confirmation that live coaching and learning logs remain unchanged.

**Stop after Stage 1.**

Do not implement Stage 2 historical signal markers, Stage 3 today's timeline, or Stage 4 the Backtest trade explorer until the user separately reviews and approves the completed Stage 1 implementation.