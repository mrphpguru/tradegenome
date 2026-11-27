---
name: news-risk-engine
description: "News Risk Engine (doc 62, news/): built and live 2026-11-07 as supervisor job 'news'; DDL 0020-0029 applied 2026-11-07 (check intact), queue replayed into MySQL"
metadata:
  node_type: memory
  type: project
  originSessionId: fe9355c6-fe38-4a74-9f47-b6f93dbabc4d
  modified: 2026-11-07T07:32:06.319Z
---

Owner 2026-11-07 after the 6 Nov 19:00 IST jobs-report spike: "always warn, if trade open warn multiple times, red warning"; Forex Factory as feed, official calendars as check; keep everything in MySQL "to understand why" in reviews; "Follow the proper migration rule" = Sentinel's DDL files + `sentinel_db.php` run by the owner, never Laravel migrations.

Built 2026-11-07, live without a test week (owner: "from today live"):
- Code: `bots/tradegenome_sentinel/news/`.
- Tests: `tests/test_sentinel_news.py`, 29 tests.
- DDL: `0020-0029` (9 append-only tables plus triggers). The schema test now counts 29 files.
- Started with `start_sentinel.ps1 -Once` and added to the supervisor's job list.
- `lots.view` gained a `position_tpsl` field.
- FF raw files, `calendar.json`, `sent.json` and `pending.jsonl` are gitignored; `news/records/` is synced to git without FF text.

**Why:** a warning only helps in the moment; the stored record lets the owner see in a later review what happened around a trade.

**How to apply:** DDL applied 2026-11-07 by Claude at the owner's request (root, empty password on this machine); queue replayed (428 reactions, 932 shocks). grant/verify/backup skipped: runtime sentinel_* accounts are not set up here, Python writes as the Laravel .env root user. BLS list now has all 2026 jobs + CPI dates (search-sourced, some third-party, each tagged). Past impact per event type and market lives in news/reactions.json (backfilled 9 Jan-7 Nov, 408 reactions), shown in /news (Telegram, decisions listener) and the warnings; works without MySQL. Committed c5dd9c1d (code) and 4fbe1aca (data), pushed 2026-11-07. Review command: `python -m bots.tradegenome_sentinel.news review --market xau --open "YYYY-MM-DD HH:MM" --close ...` (IST).

The 6 Nov fills: gold long 15:25 @ 4082.46, SL 4042.05 filled at 4045.91 at 19:00:09; natgas SL 3.067 hit at 21:52:35. Related: [[place-sl-pin]], [[trade-decisions]].

2026-11-07 stop comparison built (doc 62 §15). Owner rule: each strategy's own rule stop, news gives risk assessment only, never suggests a stop, size or action. DDL 0030-0031 applied. 427 excursions backfilled (`news/excursions.json`). Typical rule stops (`news/rule_stops.json`, refreshed daily 06:45 IST in a subprocess): EMA5 gold 11.41 (n 640), EMA buy 27.89 (108), FVG natgas 0.035 (79), FVG crude 1.05 (86). Shown in `/news`, the warnings and the review. Committed a89abc2b, pushed.

2026-11-07 severity added (owner: "I want severity of news always to take decision"). It is the median release minute × a normal minute, per market, from our CoinDCX history: ≥8× HIGH, ≥4× MEDIUM, else LOW, n<5 not rated (`impact.severity`). Shown on all four markets, hardest first, in /price, /news, the digest and every warning. Values: jobs/CPI/Fed HIGH on gold+silver, EIA gas HIGH on natgas only, EIA oil LOW even on crude (2.3×). Uncommitted at time of writing.
