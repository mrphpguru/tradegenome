---
name: rsi-5232-nifty
description: "RSI 52/32 NIFTY options LIVE ON PAPER from 7 Dec 2026 (doc 104): 1H RSI stop-and-reverse, quarterly strike by delta 0.30, 500-pt monthly hedge, 18th roll; backtest confirmation FAILED after costs; Kotak orders not built"
metadata:
  type: project
---

Outside developer's rule (owner 5 Dec). Owner 6 Dec: paper only, strike by probability (delta 0.30 picked by a
pre-registered backtest of 6 rules), 1 lot, bid/ask fills, gold's Telegram chat. Backtest at NSE closes 2021–26: +575 pts
after costs, but 2025–26 confirmation −210 (FAIL), costs 70 % of gross; owner chose paper anyway. Developer's own list
(+5,321) has real prices but skips ~12 losing signals.

Code: alerts/rsi5232.py (rule), alerts/rsi5232_live.py (paper step), options/kotak_chain.py (Kotak tokens from
instrument_master + sidecar /quotes), pass_rsi5232 in alerts/__main__.py, tracker branch (₹). Library entry
strategy_library/entries/rsi-5232-nifty (research, PREREGISTRATION, LEARNINGS). Engine signals = research 172/173.

**Why:** first NSE option strategy; the first option code in Sentinel. **How to apply:** next steps are the owner's:
Kotak answers (doc 104 §6) → sidecar order placement → One-click; auto only after ~30 paper trades positive after real
costs. New option strategies extend options/ and the rsi5232 strike helpers. Related: [[nifty-into-sentinel]],
[[auto-trading-development-rule]], [[strategy-research-lessons]].

**Trade story (6 Dec 2026, owner: "a story any layman understands"):** mockup
`docs/AiBot/TradeGenomeSentinel/mockups/104_rsi5232_trade_story_mockup.html`, backtest trade 149 with real numbers
(plain-word steps, NIFTY 1H marks + strike segments, RSI 52/32, money by day with / without insurance, legs = backtest_d30.csv
to the paisa). WAITING for the owner's OK + 3 questions (fill at 3:30 PM close; "before charges" mid-days; all 173 +
paper). After OK: build in the Story view (`viewer/static/story.js` + engine `story()` in `alerts/rsi5232.py`, doc 102 §3
contract) with a parity test — never a separate page. Signal times: the RSI candle that closes at 14:15 (13:15 bucket), not 15:15.
