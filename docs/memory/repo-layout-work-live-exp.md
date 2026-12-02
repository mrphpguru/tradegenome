---
name: repo-layout-work-live-exp
description: "T40 folders: ~/work/tradegenome = work copy (edit+test), ~/sentinel/tradegenome = live (pull+restart only), ~/sentinel/tg-<name> = experiments; two Python venvs"
metadata:
  type: reference
---

One git repo (mrphpguru/tradegenome, branch main), three kinds of checkout on the Ubuntu T40:

| Folder | Role | Python |
|---|---|---|
| `~/work/tradegenome` | WORK copy: write code, run tests, commit, push | its own `bots/.venv` |
| `~/sentinel/tradegenome` | LIVE copy: systemd runs it; only `git pull` + restart ([[deploy-procedure]]) | live `bots/.venv` |
| `~/sentinel/tg-<name>` | experiments (doc 81), worktrees of the LIVE repo on `exp/<name>`; the home page lists them | no venv: use the live one |

Two venvs: when `bots/tradegenome_sentinel/requirements.txt` changes, update BOTH
(`uv pip install --python <checkout>/bots/.venv/bin/python -r bots/tradegenome_sentinel/requirements.txt`; the venvs
have no pip). 2 Dec 2026: the work venv (made 11 Nov) missed the 22 Nov mysqlclient switch and 9 tests failed there only.
Sessions must START inside `~/work/tradegenome` (or read docs/START_HERE.md first): a session started in `~/work` loads
no CLAUDE.md and rebuilt existing work ([[feedback-check-existing-first]]).
