---
name: feedback-restart-viewers-via-feed-guard
description: RULE 30 Nov — deploys restart chart viewers ONLY through the Feed Guard (one at a time), never systemctl restart all six
metadata:
  type: feedback
---

Restart the Sentinel chart viewers (sentinel@viewer-*) only with
`bots/.venv/bin/python -m bots.tradegenome_sentinel.feedguard restart-viewers [all | xau natgas xag cl btc eth]`
in the T40 live checkout. The Feed Guard restarts them one at a time, the next only once the previous answers with fresh
data, and follows any that does not come back (incident + repair). It prints progress and waits; `--no-wait` to skip.

**Why:** 30 Nov 2026 21:45 and 21:47 IST two deploys ran `systemctl restart` on all six viewers at once: load 10 on the
4-core T40, every market "feed late" on the home page for ~4 min, and the owner asked why the Feed Guard did nothing
("this must take care feed guard").

**How to apply:** every deploy that changes viewer code. Other units (decisions, account, auto, home, feedwatch) are
restarted as before. A direct restart is still caught (the guard shows it as "restarting" for 3 min, then treats it as
a fault at once), but it is not the way. See [[feedback-feed-100-every-session]].

Full deploy checklist (pull, this restart, which other units, checks): [[deploy-procedure]].
