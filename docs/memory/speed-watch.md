---
name: speed-watch
description: "Sentinel speed/memory watch in the Feed Guard (10 Dec 2026): limits, what it restarts by itself, what it only reports, how to profile"
metadata:
  type: project
---

Owner 10 Dec 2026: "assign this job to a bot ... if Sentinel hangs, is slow or uses too much resource".
`bots/tradegenome_sentinel/feedguard/speed.py` (SpeedWatch), ticked every 30 s by `ops/linux/feed_watch.py`
(unit `sentinel-feedwatch`), writes `storage/bot-sentinel/logs/speed_health.json`, Telegram board "speed".

- Heavy chart: viewer RSS > 2,600 MB for 5 min → Feed Guard rolling restart of that viewer (max once / 3 h / viewer).
- Low memory: MemAvailable < 1,500 MB, or < 3,000 MB while really reading back from swap (≥ 1 MB/s), for 5 min; used swap
  alone never counts (28 Dec: 6 restarts for nothing with 5 GB available) → restart the biggest viewer (max once / 30 min).
- Slow pages: /api/live/status ≥ 3 s in 4 of the last 20 looks → message with CPU/RSS/busiest; restart only if also
  heavy (CPU work returns after a restart → needs a code fix).
- CPU hog (non-chart process ≥ 90 %): named, never killed.
- Never restarts while an auto offer is offered/placing or a rolling restart runs; ≤ 6 automatic restarts a day.

Profiling a slow viewer (read-only): `uv pip install --python ~/work/tradegenome/bots/.venv/bin/python py-spy`, then
`sudo -n ~/work/tradegenome/bots/.venv/bin/py-spy record -d 300 -r 20 --pid <MainPID> -f raw -o /tmp/x.txt --nonblocking`.
10 Dec findings: strategies tracker refresh from the home page = half of gold's CPU (fixed); MTF self-checks (cadence cut);
market sheet waited for busy viewers (cached). Remaining ~1 s stalls = in-process builds → doc 96 W2.

**Why:** the owner saw every page slow; restarts were done by hand. **How to apply:** change limits in speed.py
constants with a test; a slow-but-not-heavy incident means profile + code fix, not more restarts. Related:
[[deploy-procedure]], [[feedback-restart-viewers-via-feed-guard]], [[chart-memory-w2]].
