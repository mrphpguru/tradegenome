---
name: commit-directly-to-main
description: "In this repo, commit straight to main — no feature branches or PR branches"
metadata:
  node_type: memory
  type: feedback
  originSessionId: 07c42eaa-03e2-4872-b85b-ad953aa16249
  modified: 2026-10-10T09:41:21.786Z
---

Commit directly to `main` in the tradegenome repo; do not create feature branches. Only `main` should exist (locally and on origin).

**Why:** The user deleted the `xau-coach` branch after merging PR #1 (2026-10-10) and said "we do not want any branch, all in main" and "commit directly to main from now on".

**How to apply:** When the user asks for a commit, commit on `main` without branching first (this overrides the default "branch first if on the default branch" habit). Still commit/push only when asked. Git here needs `-c safe.directory=D:/laragon/www/tradegenome` (dubious ownership); for `gh`, pass it via `GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0=D:/laragon/www/tradegenome`. Related: [[bot-docs-location]].
