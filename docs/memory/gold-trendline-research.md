---
name: gold-trendline-research
description: "9 Nov 2026 gold trendline-breakout study (15m EMA200 trend) — sloped lines lose, flat-level breaks +0.15R but not proven vs random"
metadata:
  node_type: memory
  type: project
  originSessionId: fe9355c6-fe38-4a74-9f47-b6f93dbabc4d
  modified: 2026-11-09T05:01:55.260Z
---

Owner strategy (2026-11-09): 15m EMA200 trend (owner: "MA is EMA", NO daily 200 EMA), trendline on 2–3 swings, breakout with trend, 1m entry, ≥1:2, ride.
Branch exp/gold-trendline (4fae348c), worktree D:/laragon/www/tg-trendline. Result in docs/AiBot/TradeGenomeSentinel/research_gold_trendline_2026-11-09/: sloped lines negative in every variant; 1m stops worst; flat top/bottom breakouts +0.15–0.18R (ride, 15m structural stop), ~18/month, 15-loss streaks, random baseline beats it 12–19% → not proven; shorts carried it. EMA filter adds ~nothing.

**Why:** owner wanted a detailed test before trading it.
**How to apply:** October chart: http://127.0.0.1:8760/x/research_gold_trendline_2026-11-09/results/oct_2026_chart.html. No rule/alert changed; a paper record of the flat rule is the offered next step (owner decision). Related [[gold-upmoves-research]].

**9 Nov later:** owner asked stop at 15m breakout candle + buffer → worse than pullback-swing stop at every buffer (Oct flat ride −3.5R to −19R vs +10.0R; 10 months −5R to −45R; wider buffer loses less). Built interactive lab: results/lab.html + lab_engine.js (JS port, parity with Python exact on 6 Oct settings via scripts/parity.cjs), saves owner lines/Take-Skip/notes to results/owner_marks.json via scripts/lab_server.py on port 8777 (tailscale serve 8777), NOT supervised → scripts/start_lab.ps1 after reboot. Links: http://127.0.0.1:8777/ and https://desktop-eulmnmo.taila10275.ts.net:8777/. Read owner_marks.json at the start of the next trendline session. Branch commits e6591230, 6014bccb.

**9 Nov evening (a0c5dc29):** owner rule (ref.png/ref1.png on Desktop): above 15m EMA200 buy only, below sell only, AND the whole line (every 15m close point 1 → break) on that side — lab option lineSide='all', now default with swing stop. 10 months: sloped −39.6R → +10.0R (late half still −3.3R), flat +26.8R → +33.3R (+0.28R/trade, both halves positive, ~12/month); random baseline under this rule not yet run. Lab got trade IDs (S/T/F/M+DD-HHMM, e.g. S01-1030), lines L1.., candle notes N1.. (marks.months[m].pins), free drawing, Delete/Clear/Undo. Owner refers to trades by these IDs.

**9 Nov night (b0651fe5):** management test (results/management_test.txt): flat+owner rule — ride +33.3R, step locks (1R@2R, 2R@3R) +34.1R best, half at 1R +18.1R (55% won, no 1R→0), fixed 1:1 +4.5R. Owner obs 1 (trade while one open) → "one trade at a time" option, default on. Obs 2 (line near EMA) → EMA-gap filter does nothing; "wait for 2nd 15m close" lifts sloped to +52.7R (random 9%). Flat+ride random check 2% (was 12–19% before owner rule). ~20 variants on same data → forward paper record is the real test.

**9 Nov (9cf2aaab) timeframes + paper T1:** same rule on 3m/5m/15m/30m/1h (results/timeframe_test.txt): edge only on 15m (+37.0R, random 8%); 3m −274R, 5m −114R (no edge even at zero cost); 30m/1h small positive but random-level. Paper record T1 FROZEN in scripts/paper_run.cjs (15m flat+sloped, owner EMA rule, 2nd close, one at a time, swing stop, step locks 1R@entry/2R→+1R/3R→+2R), forward from 2026-11-09 00:00 UTC; paper_daily.py reads main archive read-only, page results/paper.html (8760 /x/research_gold_trendline_2026-11-09/results/paper.html), state results/paper/ (gitignored), Telegram daily; first message sent 9 Nov 08:02 UTC. First look at 30 finished trades. Scheduled task "TradeGenome Trendline Paper" 06:30 → scripts/paper_daily.cmd: creation was BLOCKED by permission classifier; owner must create it (check `schtasks /query /tn "TradeGenome Trendline Paper"`). Not in run_archive.cmd on purpose (no research in Sentinel). Must move with T40 migration.

**9 Nov other markets (results/instruments_test.txt):** same rule on silver / natgas / crude, all timeframes, cost scaled by 15m ATR: no edge anywhere (15m T1: silver −23.7R, natgas −31.4R, crude −17.9R, random 49–70%). Gold's rule choices were made on gold; failing on all three unseen markets weakens the gold result → the gold paper T1 decides; nothing added for other markets.

**9 Nov ETH/BTC:** Sentinel archive now collects eth + btc from 2026-01-09 (main 1580ec6c, always_open gaps; CoinDCX has them back to 2024, not archived to keep git small). Trendline rule on them (results/instruments_test_ether_bitcoin.txt): ETH 15m T1 +43.5R but all Jan–Jul and −44R at realistic fee (~0.1% round trip); BTC 15m T1 −60.6R. Only lead: 1h flat levels + step positive on both (ETH +38.6R/44 tr, BTC +18.2R/43 tr, random 10–13%, survive 2× cost) — multiple-testing caveat.

**9 Nov OOS crypto:** 1h flat + step, fixed before looking, ETH/BTC 2024–2025 (CoinDCX, data/crypto gitignored), 0.1% fee: ETH −9.3R (random 77%), BTC +1.9R (32%) → both FAIL; the 2026 lead was one quarter (Q3). Gold has no 2024–25 on CoinDCX (contract from 9 Jan 2026); Dukascopy XAUUSD answered once then 503s.

**9 Nov — 9/20 EMA test (79c1963c, README "9 and 20 EMA"):** owner asked if 9/20 EMA improve the EMA200 rule. Stack 9>20>200, slope, pullback to 20, fresh cross, 1m 9/20 entries and 9/20 exits all fail (exits 5–27R worse than step). Only keeper: flat, skip break if 15m close within 1 ATR of EMA20 → +48.8R vs +34.1R, both halves, random 0%; same as "break candle range ≥ 1 ATR" (+47.8R) = break strength. In-sample after ~20 tries; offered as a shadow paper variant next to T1 (T1 unchanged).

**9 Nov — strong-break validated (CoinDCX only; owner: "test on coindcx data only", no Dukascopy):** flat + skip break within 1 ATR of EMA20 → 102 tr, 45% won, +48.8R, PF 2.17, dd 7.6R; dropped trades won 5% (permutation 0%), walk-forward +8.4/+1.6/+7.5R, random 0.2%, +41.3R at 2 pt cost. Hurts T1/sloped (+37 → +9.1R). Other markets mixed. Rule in RULE.md (research folder).
