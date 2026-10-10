# Opus Implementation Brief — Historical Signal Markers (Stage 2)

**Project:** TradeGenome Senior EMA Coach  
**Repository:** `D:\laragon\www\tradegenome`

## Current status

Stage 1 — Historical Candle Inspector is implemented and manually verified working.

- Clicking a completed candle opens the separate Candle Inspector.
- Historical replay, six-rule explanations, simulated outcomes and learning-log lookup work.
- The existing live coaching decision and question flow must remain unchanged.
- Stage 1 documentation is at `docs/AiBot/HISTORICAL_CANDLE_INSPECTOR.md`.

Implement **Stage 2 only**. Stages 3 and 4 are not approved.

## 1. Objective

Add historical BUY and SELL signal markers to the existing Market Map so the trader can see where the six-rule engine generated signals on historical candles.

The trader must be able to click a marker and open the existing Stage 1 Candle Inspector for that exact candle.

## 2. Chart behaviour

- Add small, visually distinct BUY and SELL markers above or below the corresponding completed candles.
- Use ▲ for BUY and ▼ for SELL, or another clear visual distinction consistent with the current chart.
- Do not overcrowd or obscure candles, EMA5, swing points, stop-loss levels, resistance/support levels, the live marker or CURRENT BATTLE.
- Highlight the selected candle consistently with the existing Stage 1 orange dashed outline.
- Clicking a signal marker must open the existing Candle Inspector for its associated candle.
- Reuse the existing candle-selection and inspector-opening implementation wherever possible.

## 3. Visibility toggle

Add a **Show Past Signals** toggle.

- Historical signal markers must be OFF by default.
- Turning the toggle ON displays the markers for the supported historical candles.
- Turning it OFF hides the markers without affecting candles, the live decision, the live marker or the inspector.
- Do not persist this preference unless an existing approved settings mechanism already supports it.

## 4. Signal correctness

Use the existing six-rule engine and the existing historical replay implementation. Do not create new signal rules, thresholds or alternative decision logic.

- Only show markers for historical candles whose BUY or SELL decision can be reconstructed reliably.
- Do not show markers for WAIT candles.
- Do not use future candles to calculate what the engine would have known at the selected candle's decision time.
- Respect the existing swing-confirmation timing.
- If history is insufficient, broken or unverified, omit the affected marker and make the coverage limitation clear to the user.
- Distinguish historical replayed decisions from the current live decision.
- If a corresponding logged live decision exists and differs from the replay, do not silently treat them as identical. Use the existing Stage 1 discrepancy handling or provide an appropriate indicator.

## 5. Data fetching and performance

- Reuse the Stage 1 historical-data request, cache and replay facilities where practical.
- Do not add a separate redundant request for every marker.
- Do not change the existing live 300-candle fetch or live coaching timing.
- Avoid blocking the Tkinter UI while loading or reconstructing historical signals.
- Do not silently display stale markers as if they were current.
- Keep the current chart dimensions and overall cockpit layout unchanged.

## 6. Safety and architecture constraints

- Historical analysis only; never place or modify orders.
- Do not modify the six-rule engine or BUY/SELL/WAIT decisions.
- Do not change the live coaching question flow, popup behaviour or learning log.
- Do not modify `attempts.jsonl` or `auto_state.json`.
- Do not implement Stage 3 (today's timeline) or Stage 4 (historical trade explorer).
- Do not commit changes unless explicitly instructed.

## 7. Tests

Add tests for:

1. Markers are hidden by default.
2. Enabling and disabling the toggle shows and hides markers correctly.
3. BUY and SELL markers map to the correct candle and timestamp.
4. WAIT decisions never produce signal markers.
5. Clicking a marker opens the existing inspector for the correct candle.
6. Unavailable or unverified history does not produce fabricated markers.
7. Historical swing confirmation does not introduce look-ahead bias.
8. The live marker and current live decision remain unchanged.
9. Existing candle selection, highlighting and chart items still work.
10. The toggle does not change the learning log or question flow.
11. The UI remains responsive during historical reconstruction.

Run the complete test suite and report exact collected, passed, failed and skipped counts. Inspect the diff for unintended changes.

## 8. Deliverables

Report:
- Files created and changed.
- A screenshot showing the chart with Show Past Signals ON and OFF.
- How markers are mapped to historical candles.
- How unavailable history and replay discrepancies are handled.
- Full test results and any known limitations.

Update `docs/AiBot/HISTORICAL_CANDLE_INSPECTOR.md` with Stage 2 completion and tests, but do not mark Stages 3 or 4 as implemented.

Stop after Stage 2. Wait for the user's review and explicit approval before starting Stage 3.