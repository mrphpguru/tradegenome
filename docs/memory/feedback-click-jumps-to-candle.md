---
name: feedback-click-jumps-to-candle
description: "Sentinel UI rule — clicking any listed event/trade must land directly on its candle, highlighted, in one click"
metadata:
  node_type: memory
  type: feedback
  originSessionId: 419c229a-8ba3-4046-8471-79ad89174fa3
  modified: 2026-11-01T05:07:28.253Z
---

Any clickable list item on the Sentinel chart pages (setups, trades, alerts) must take the chart straight to the candle where it formed, zoomed in and visibly highlighted, in ONE click. No intermediate "open in Replay" link, no empty chart, no wide view the owner has to search through.

**Why:** the owner flagged an EMA5 past-setup click that left an empty Live chart plus a link ("see how bad it is"), and asked for "when click on event must take to candle where trade setup formed ... easy identification" (2026-11-01). The same request came earlier for the 41-trade review (ref.png).
**How to apply:** if the data isn't in the current view, load the needed day yourself (e.g. Replay), frame the formation first, and mark it with a band or label. Verify with a real click (headless CDP) before reporting. Related: [[ema5-status]]
