---
name: mtf-bias-doc72
description: "Doc 72 (12 Nov 2026): 1D/3M/1M bias rows (regime-0.4 beside regime-0.3), trader view panel, Telegram /bias; LIVE on T40 at 5de2bc70"
metadata:
  node_type: memory
  type: project
  originSessionId: 7644c9bc-a25e-52b0-9e59-426418090049
  modified: 2026-11-12T14:40:57.716Z
---

Built and deployed 12 Nov 2026 (commit 5de2bc70; viewers and decisions restarted on the T40 at about 13:30 IST).

Owner decisions:
- 1M and 3M are shown but don't vote.
- 1D uses the CME trading day (18:00 → 17:00 New York), the same day as PDH/PDL.
  10 Dec 2026 (045f3994): the 1D day now follows the market's active calendar (`Calendar.trading_day_open`): CME unchanged, NSE 09:15–15:30. NIFTY 4H / 1H stayed 'unknown' because days before 7 Dec miss closing minutes; they fill from whole days since 7 Dec (1H live 14 Dec, 4H about 16 Dec, 1D about end of Dec).

What was built:
- regime-0.4 serves 1M/3M/1D as `regime_x`, beside regime-0.3, never inside it.
- regime-0.3, its artifact, the MySQL loader and the 9-part rotation stay untouched. Changing `compute()` broke 19 loader/rotation tests, so the extras live beside it.
- The bias-0.1 headline and default are unchanged, because the Stage A setup chain uses the same rule.

**Why:** the owner wanted multi-timeframe bias that a trader can read at a glance, with no 'chart data unavailable' on 1D.

**How to apply:**
- Extend the trader view in both `context/trader_view.py` and `mtf.js`. A parity test checks they match.
- Known cosmetic issue: the 1M and 3M rows show "stale" and "unverified", because the chart's candles are about one candle fresher than the per-minute build. Possible fix: allow a one-candle lag for timeframes shorter than the build interval.
- Gold record on 12 Nov (179 trades, last 90 days): every 4H cohort was negative in P&L. These are descriptive counts only.

Related: [[telegram-light-status]], [[t40-server]].
