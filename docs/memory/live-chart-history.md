---
name: live-chart-history
description: "Doc 77 (16 Nov 2026): Live windows in market hours, scroll-back, ld-0.1 patches, \"Include Sat & Sun\" chart option; live on all 6 viewers"
metadata:
  node_type: memory
  type: project
  originSessionId: 5b493cd6-7efb-4f6e-beae-d44c11ee51d0
  modified: 2026-11-16T09:15:18.261Z
---

Doc 77 live on all six viewers on 16 Nov 2026 (commits a1bc8948 + 709ee036).

- Live windows count market hours.
- Scrolling left loads older candles (/api/live/older).
- 5 s polls are patches (ld-0.1): about 0.5 KB instead of about 450 KB gzipped.
- ⚙ Chart has two options, both off by default (market hours, like TradingView OANDA), for Live candles and the fixed
  EMA only:
  - "Include Sat & Sun" (hours=weekend): weekend candles only.
  - "Include holidays & daily break" (hours=all): every CoinDCX candle, 24/7.

**Why:** the owner saw few candles on Monday, and Sentinel's EMA200 below price while CoinDCX's was above. CoinDCX counts
weekend candles; Sentinel and OANDA don't. On 16 Nov the 15M EMA200 was 3910.58 (market hours) vs 3864.43 (24/7).

**How to apply:**
- Alerts, facts and labels still use market hours. Moving them to 24/7 would be a rule change and needs the owner.
- A test viewer started from ~/work on the T40 can't finish its first build. This Claude session is CPU-capped
  (claude-hub.service, doc 71), and gold also needs the live checkout's .env for MySQL.
- So test by deploying to the natgas viewer first as a canary. Chrome is at /usr/bin/google-chrome; use playwright-core
  from a scratch npm install.

Related: [[ema5-status]] [[ema-buy-reverse-status]] [[four-markets-same]]

**Clear all (24 Dec 2026, owner):** ⚙ Chart › "✕ Clear all" hides every drawing on that market's chart, "↩ Undo clear" brings it back. While cleared, the switches live in a per-market copy (`sentinel.clear.<market>`, `keepGet` / `keepSet` in app.js); the usual settings are never touched. A new drawing switch must read and save through `keepGet` / `keepSet`, and a new automatic drawing must check `S.clear`; an open trade's lines never do (the owner's position, and a strategy's running trade via `strategyTradeOpen`). `PAL` colours already follow light / dark: never wrap them in `TH.c`.
