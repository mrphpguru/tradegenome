# Chart v5 Migration — Visual Smoke Checklist (release gate)

> Run this in a session with the Claude-in-Chrome browser tools attached (they load at startup, so
> enable the extension then start a fresh session). This is the final gate before the Lightweight
> Charts **v5 freeze** is finalized in `CHART_LIBRARY_DECISION.md`. Everything non-visual already
> passed: Vite resolves all v5 named exports, 23 chart-feeding server tests green, all v4 API calls
> converted (`addSeries`, `createSeriesMarkers`), API-conformant to the official v4→v5 guide.

## Login
`carol@tradegenome.test` / `password`. App is served (tradegenome.test → 200).

## Data caveats (so an empty chart isn't misread as a v5 regression)
- Local candle data ends **2026-06-25**; the context anchors near today, so **5m/1m render the empty
  "Collecting price data…" state**. Use **1D** (or 15m/1h/4h) — those have candles.
- **BANKNIFTY** is the richest target: `ChartReadModel` returns 544 candles + volume **and** the
  Option Walls overlay (3 lines: call 60000 / put 58000 / max pain 58100) at 1D. Use it for the
  Market Detail surface so every bullet lands on one screen.

## Surfaces & checks

### 1. Market Detail — `/admin/markets/BANKNIFTY`, switch to **1D**
- [ ] Candles render
- [ ] Volume renders
- [ ] Time axis in IST (session boundaries 09:15 / 15:30)
- [ ] Crosshair tracks
- [ ] Zoom / pan works, tail preserved
- [ ] Window resize reflows the chart
- [ ] Option Wall price lines draw (call/put/max-pain) + legend toggles them
- [ ] No console errors (esp. no `addCandlestickSeries is not a function` — that would mean v4 code on v5)

### 2. Price Terminal
- [ ] Candles + volume
- [ ] Live update (wire:poll tail)
- [ ] Crosshair
- [ ] No console errors

### 3. Structure Validator (`/admin/structure/...`, a symbol with structure facts)
- [ ] Candles
- [ ] Structure markers (`createSeriesMarkers` primitive)
- [ ] Zone boxes (canvas overlay)
- [ ] "selected" price line on focusing a fact
- [ ] No console errors

## On completion
- Capture a screenshot of each surface + console.
- Report PASS/FAIL per surface, console logs, runtime observations, final release recommendation.
- If all PASS → finalize the freeze: in `CHART_LIBRARY_DECISION.md` change the migration note from
  "(Runtime visual smoke … is a manual eyeball step)" to smoke-passed, and the freeze is complete.
- Only then may Sprint 10 (first pane overlay / Price Structure) begin.
