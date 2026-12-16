---
name: feedback-chart-big-candles
description: RULE (owner 19 Nov 2026): every chart load shows big candles (~18 px a bar, ~18 candles on a phone), never squeezed to fit; whole-range only on an explicit button
metadata:
  type: feedback
---

Owner, 19 Nov 2026: "on load small candles, I do not like; it must be big, full page. This must be our default size."
The size they approved: the Story view's setup on the phone, about 18 candles across.

**Why:** small squeezed candles hide the story; the owner reads the chart on a phone first.

**How to apply:**
- Any chart load uses ChartNav's density (`recentView()` / `bigCandles()` in viewer/static/app.js, PX_PER_BAR 18):
  Live, Replay days, timeframe switches, the Story view, and links that open a moment.
- Never `fitContent()` on load. "Whole trade"/fit-all only on a button the trader presses.
- The PRICE axis too: candles decide the range. Never widen it to keep an SL / target / far level on screen (19 Nov:
  the owner rejected the natgas story squeezed that way); draw an edge chip instead ("SL 3.784 ↑ above the chart").
  A bigger-timeframe candle over the chart's candles = dashed outline, no fill.
- Check the visible bar count on a 400 px phone (≈18) before shipping a chart change.

Related: [[trade-story]], [[feedback-click-jumps-to-candle]].
- 16 Dec 2026: the Story's entry is kept in the axis only while the entry's candles are on screen (`Story.prices()`,
  visible time range); past the story it never squeezes the newer candles.
