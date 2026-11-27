---
name: telegram-light-status
description: "Telegram /price, /trades, /price <market> with a 🔄 refresh: the low-network way to see markets and trades (status/now.py, built 2026-11-07)"
metadata:
  node_type: memory
  type: project
  originSessionId: fe9355c6-fe38-4a74-9f47-b6f93dbabc4d
  modified: 2026-11-07T10:24:26.194Z
---

Owner 2026-11-07: on a weak network the phone could not load the heavy viewer, and wanted "best way to get market and trade information". Telegram kept working.

Built in `bots/tradegenome_sentinel/status/now.py`, handled by the decisions listener, tests in `tests/test_sentinel_status.py`. Committed 635203da, pushed 2026-11-07.
- **`/price` (also `/now`):** about 300 bytes, covering four prices with today's change and a stale flag, your CoinDCX lots with P&L before fees, SL / target distance and R, Sentinel's open rule trades, and the next news.
- **`/price gold`:** today's range, the current 15M candle, and a setup from the last 20 minutes.
- **`/trades`:** the trades only.
- **🔄 button:** edits the same message (`editMessageText`).
- A near-SL / near-target warning already existed in the alerts job (journal trades), so none was added.

**Why:** Telegram text works where the viewer does not.

**How to apply:** for any "what's happening now" need on the phone, extend `/price` instead of adding a page. Read-only and facts only, no advice.

Same day: the phone's Tailscale had been offline for a day (`oneplus-nord-ce-3-lite-5g`) while the machine side was fine. Advised Always-on VPN and unrestricted battery for Tailscale. Related: [[news-risk-engine]], [[feedback-urls-machine-and-mobile]].
