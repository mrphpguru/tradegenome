---
name: ema-buy-reverse-status
description: EMA buy research (experiment only) — current candidate = 15M EMA34 mirrored setup + skip stop > 4 ATR + trail exit (owner kept the skip 2026-11-01)
metadata:
  node_type: memory
  type: project
  originSessionId: 419c229a-8ba3-4046-8471-79ad89174fa3
  modified: 2026-11-01T17:52:34.097Z
---

Owner 2026-11-01 asked for a separate buy strategy ("EMA buy on reverse"). Research in tg-ema5 worktree, folder docs/AiBot/TradeGenomeSentinel/research_ema_buy_reverse_2026-11-01 (REPORT.md §1–17, scripts/, results/; committed on exp/ema5-snapback 1025899). Run scripts with D:\laragon\www\tradegenome\bots\.venv\Scripts\python.exe, PYTHONPATH=. from the main repo root.

History: 0.1 failed-sell buy (val+hold PASS small), 0.2 near-EMA and 5M/15M/1H MTF buy FAIL cross-market; mirror of sell 0.6 on 3M loses; TF × Fibonacci-EMA grid (§11): only 15M EMA34 positive on gold (+0.079R) and natgas (+0.029R exact), silver −0.066R.
Losers (§12): no early exit helps; no robust entry pattern. Winners (§13–14): trail after 1R (stop→entry, then under the lowest low of the last 3 15M candles) gold +$313 vs +$176 same entries; worse in Sep/Oct.
Stop cap (§15–17): skip when stop > 4 × ATR(14, 15M): gold same $ (+$284 vs +$293) but worst month −$51→−$12, drawdown $126→$79; silver/natgas turn positive. Skipped trades on gold were net profitable — it's a risk control, not a loser filter. Owner chose to KEEP it.
Final candidate (§15.3): 15M, EMA34, mirrored 0.6 setup, stop = setup low − 1, skip if stop > 4 ATR, exit at 1R → trail 3-candle low. Chart: results/chart_final_all.html (scripts/chart_final.py).
Bug fixed: engine net_pts is rounded to 0.01 — distorts natgas R; mirror.py now computes exact.

2026-11-01 late: owner asked to put it on Sentinel "as you did previous one" → built on main (committed 3089188): alerts/emabuy.py (reuses ema5.scan/m3_candles/ema with optional step/alpha), pass_emabuy in the loop (forming/ready/skipped/void/1R reached/result), settings.emabuy, /api/alerts/emabuy/past, app.js "EMA buy 15M signals" panel (S.ebp, ?ebpast=&ebsel=), registry ema-buy-15m 1.0 (engine emabuy, live since 2026-11-02), baseline 83 trades +$285, tracker.ENGINES, tests/test_sentinel_emabuy.py, doc 50_EMA_BUY_15M.md. Engine parity with research exact (87 trades +$284.15). Viewer 8766/8768 + alert loop restarted 2026-11-01 23:14 IST.

**How to apply:** live paper on gold is the clean test; research files stay in tg-ema5. Related: [[ema5-status]]
- 24 Dec 2026: EMA 34 now from the Mark Library (emabuy.ema; first-close line only before warm-up). Trade-for-trade 120 days: 45/45 same. ATR unchanged (owner).
