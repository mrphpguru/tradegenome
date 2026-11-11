# 69 · Fixed timeframe EMA (fema-0.1)

Status: **built 11 Nov 2026** (owner: "200 candles … EMA fixed time frame … with colour and thickness … I can create as
many as possible; the only difference from the normal EMA is it always calculates on the fixed time I select").
Display only. It is never a fact, a signal or an input to any rule.

## Where

Chart **⚙ menu → Indicators**, under the normal EMA rows: **Fixed timeframe EMA**, **+ Add fixed timeframe EMA**.

Each row has:
- show
- colour
- timeframe (1M 3M 5M 15M 30M 1H 2H 4H 1D)
- length (2–1000 candles)
- source (close, open, high, low, hl2, hlc3, ohlc4)
- thickness (1–4 px)
- remove

There is no limit on the number of rows. The new row defaults to 15M · 200 · close · orange · 2 px. Rows are saved in
this browser, beside the chart type and the normal EMAs, so a phone and the PC each keep their own.

## How it is calculated

- **Server** (`viewer/fixed_ema.py`, `GET /api/fema?tf=15M&n=200&src=close&from=&to=`): the EMA runs over the viewer's
  **full** candle history of that timeframe. The chart itself holds only a short window per day, which is too short
  for 200 × 15M candles.
  - Live viewers use the newest facts build plus the fresher completed bars.
  - Seed: the mean of the first n sources, then alpha = 2/(n+1), the same as the normal EMA (ind-0.1).
  - 30M, 2H and 1D merge the largest native timeframe into epoch-aligned buckets, as the chart's own derived
    timeframes do. A bucket counts only after its whole span has closed.
- **Closed candles only.** A value exists at its candle's close time and never changes later.
- **Drawing** (`indicators.js` `femaLine`): each chart candle carries the newest value whose candle closed at or
  before that chart candle's close **and** the replay time.
  - On a lower timeframe chart the line is a staircase: it steps when the 15M candle closes.
  - On a higher timeframe chart each candle shows the value at its close.
  - Replay never shows a value early.
- **Same candles as the chart.** The 15M EMA200 equals what the chart's own 15M candles give. Check on 11 Nov
  (crude, 29 Oct): 94 of 94 values matched an EMA built from the chart's 15M bars, to within 0.000001.

Tests: `tests/test_sentinel_fixed_ema.py`, plus the display-only guard in `test_sentinel_chart_tools.py`, which allows
this one GET.
