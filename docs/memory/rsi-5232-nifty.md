---
name: rsi-5232-nifty
description: "6 Dec 2026: developer's RSI 52/32 NIFTY option rule (1h RSI, sell quarterly, 500-pt monthly hedge) — his trade list checked: real prices, skipped losing stretches; our close-price estimate ≈ +1,300 pts after costs in 4.7 yrs"
metadata:
  type: project
---

Owner shared a strategy from an outside developer (IBBM video): NIFTY 1h RSI(14) closes >52 → sell PE, <32 → sell CE,
stop-and-reverse; sold leg = next quarterly expiry, 500-multiple strike, premium 200–500 (farthest strike ≥ 200);
hedge = monthly option 500 pts further, rolled after the 18th; sold leg rolls too in its expiry month; events ignored
in backtests. Owner chose: test only with real intraday prices → impossible (we never capture quarterly/next-monthly
intraday). Then checked the developer's PDF (141 trades, Dec 2021–Aug 2026, +5,321 pts, no costs) on
`exp/nifty-rsi-5232` (`research_nifty_rsi_5232_2026-12-06/README.md`): prices real (bhavcopy + 6 live hedge quotes
match), 120/141 on our signal candle, ~12 losing signals never traded (≈ −560), one wrong price (5.38 vs 69.25),
costs ≈ 1,040. Close-price estimate of every signal ≈ +2,400 before / +1,300 after costs. An .xlsx from the same
developer is a different, monthly credit-spread version (owner: ignore); the 2 Dec ~/work/nifty-rsi-backtest study
tested that credit-spread version (≈ break-even).

**Why:** first outside strategy with a full trade list; the gaps (skipped choppy weeks, intraday fills we can't check)
are the lesson. **How to apply:** next step is the owner's choice (full EOD backtest + paper-forward; capture of next
monthly + quarterly NIFTY expiry needs owner's yes). Related: [[nifty-edge-scan]], [[strategy-research-lessons]].
