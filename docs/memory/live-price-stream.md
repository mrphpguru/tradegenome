---
name: live-price-stream
description: "Sentinel live price (2026-11-03): trades relayed by the viewer, display only; CoinDCX refuses the stream from a browser origin; pill switches back to the 10 s feed"
metadata:
  type: project
---

Commit 52c1e798 on main, 2026-11-03. live/ticks.py holds CoinDCX's trade stream in the viewer; the page polls /api/live/ticks twice a second. It moves only the drawn forming candle, price line and P&L. Details: 11_LIVE_VIEWER.md section 12.

**Why:** owner lost trust because the chart moved in 10 s steps and differed from CoinDCX. Owner asked to keep the old feed switchable: tap the header pill.
**How to apply:** do not try a direct browser connection: wss://stream.coindcx.com answers HTTP 400 to a foreign Origin (checked 2026-11-03). Owner confirmed on the real phone 2026-11-03 that prices match CoinDCX. Not yet seen through a real outage of CoinDCX's stream. Viewer restarts pause alerts about 2 minutes, so check for an open position first.

**NIFTY (11 Dec 2026):** no exchange trade stream, so `sidecar-fyers/ticks.py` (unit `tradegenome-fyers-ticks`) puts Fyers
data-socket ticks on Redis `md:ticks:<pair>`; the viewer's `BusTicks` serves them on the same `/api/live/ticks`
(doc 11 §12.1). A market opts in with `live_ticks` in config/markets.json. Display only.
**Two page fixes 11 Dec:** a missed poll no longer drops the live price (`LiveTick.connectedAfter`); the ⚡ off choice
is no longer remembered (every chart opens live).

Related: [[sentinel-power-cut-2026-11-02]], [[ema5-status]]

**Option legs (27 Dec 2026):** the same Fyers job also subscribes the symbols in Redis `md:want` and keeps `md:quote:<symbol>` (bid, ask, last) and `md:ticks:alive`. Used by `sentinel@leg-watch`, the every-second check of open paper trades (doc 115 §2a). One socket for everything: add symbols there, never a second connection.
