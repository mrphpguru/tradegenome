---
name: bot-data-in-git
description: All XAU bot data (storage/bot-*) is tracked in git and pushed so home and office machines sync by pull; secrets never
metadata:
  node_type: memory
  type: feedback
  originSessionId: 07c42eaa-03e2-4872-b85b-ad953aa16249
  modified: 2026-10-12T02:15:10.200Z
---

The owner works on a home machine and an office machine and syncs only through git ("i do not want to copy by hand
please push to git all and always", 2026-10-12). `storage/bot-backtest/`, `storage/bot-coach/`, `storage/bot-captures/`
and `storage/bot-rules/` are tracked (removed from .gitignore; `test_log_path_travels_with_git_but_secrets_do_not`
enforces it). `.env` files stay ignored — never commit secrets even though the repo is private.

**Why:** the owner tests on the office machine what was built at home and must not copy files by hand.

**How to apply:** when committing bot work, include new results in those storage folders and push to main
([[commit-directly-to-main]]). Never add `.env`, broker tokens, DB backups or Laravel caches. Experiment data is
pinned to dataset `fc03190649f0`; never re-fetch over the cache.
