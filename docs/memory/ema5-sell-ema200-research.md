---
name: ema5-sell-ema200-research
description: "9 Nov 2026: owner's idea 'EMA5 sell works when gold is above 15M EMA200' tested on full CoinDCX data — FAILS (above −25.8R/297, below +10.6R/217); only Sep–Oct fit"
metadata:
  node_type: memory
  type: project
  originSessionId: fe9355c6-fe38-4a74-9f47-b6f93dbabc4d
  modified: 2026-11-09T12:32:34.574Z
---

Branch exp/ema5-sell-ema200 (5f2fe1a9), worktree ../tg-ema5-200, folder research_ema5_sell_ema200_2026-11-09 (README with pre-registered checks, scripts/split.py, parity.py, page.py, results/index.html).
Live rule 0.6 via Sentinel's own ema5.scan (parity 130/130 with ema5.past). All 4 pre-registered checks failed; silver and crude agree (above worse). Above was good only Sep–Oct 2026 (+8.9R in 41), the weeks the owner watched. Sells 0–1.5 ATR above EMA200 worst (−21.4R/62). Below +10.6R is unplanned and gold data is fully used for EMA5, so not a claim.

**Why:** owner asked for a full-data check; nothing changed in Sentinel.
**How to apply:** don't propose an "above EMA200" filter for EMA5; possible next step offered: show above/below EMA200 as a fact in live EMA5 messages so forward data builds the split. Related: [[ema5-status]], [[feedback-research-pattern]].

**10 Nov 2026 — forward tag built (owner: "tag it, keep records, analyse after 1 month"):** `ema5.ema200_side` (same label as split.py; parity 28/28 on gold live minutes) + `ema200_tag` in alerts/__main__.py. Each EMA5 ready message shows "15M EMA200: ABOVE/BELOW …"; the tag is stored on the state trade (`ema200`) and on fired.jsonl ready + result rows; result message shows the running above/below live split (`ema5.ema200_split`). Tag only, never a filter. Uncommitted at time of writing; alert loop restart was blocked for Claude — owner restarts. Review the split around 10 Dec 2026 (need ~30 below trades).
