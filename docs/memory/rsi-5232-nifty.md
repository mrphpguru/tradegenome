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

**Trade story (BUILT 6 Dec 2026, owner: "a story any layman understands", "do end to end work"):** every backtest trade
(`rsi5232|bt|<n>`, n = CSV trade = baseline row) and paper position (`rsi5232|<PE|CE>|<ms>`) opens the NIFTY chart's Story
view (doc 104 §3): `alerts/rsi5232.story()`, bhavcopy closes `options/kotak_chain.closes()`, viewer `_story_rsi5232`,
story.js options parts (bet, result, legs, charts, words — any option engine may send them). Signal times: the RSI
candle closing at 14:15 is the 13:15 bucket. Parity test: trade 149 = CSV to the paisa. Related: [[chart-story-doc102]]. Story views (6 Dec): KEY DAYS by default (keydays-0.1,
why + quiet days), Every day, Hour by hour (option prices only where captured or NSE close — never filled in). Position box (6 Dec): follows the replay clock; latest
REAL price per option with its source; best/worst only from fills + NSE closes (never mix a live capture with another
leg's older close). NIFTY Play skips closed hours and continues into the next day. Pre-2025 days (6 Dec): read on request by the NIFTY
viewer (candles only); never load the whole history into the viewer (T40 RAM). v0.2 study 6 Dec (exp/rsi5232-v02): confirm / daily /
wider levels, take profit / lock, event-day skips — none qualifies (island, cuts winners, fragile); the rule is very
path-sensitive. Don't re-test these without new data (forward paper). Charges (6 Dec): owner's Kotak rates in
config/option_charges.json → options/charges.py (one owner for every NSE option calc); baseline +685 pts; slippage
assumption (935 pts) dwarfs charges (283). Stop 2× test (6 Dec): the sold quarterly closed ≥ 2×
only on RSI exit days (7 times) → a close-checked stop changes nothing; only an intraday stop could matter (no history). Why 2025–26 failed (6 Dec): Feb–Mar 2026 chop (−832),
not a regime break; 2025 was +413. Entry filter a1 (sit out the next signal after a ≤5-day trade) passed the
pre-registered line (+685 → +1,535) — a candidate 0.2 for paper; trend EMA / ADX filters fail. v0.2 ON PAPER beside 0.1 from 7 Dec 2026 (doc 104 §7):
same engine, `skip_short_days` 5 (sit out a signal ≤5 calendar days after the previous one), registry rsi-5232-nifty-02,
state rsi5232_v02, cards "v0.2"; baseline +1,534.55 (97 trades, real charges).
