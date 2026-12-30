---
name: run-targeted-tests-only
description: Run only the tests for the changed files; full suite only when the user asks or it is genuinely required
metadata:
  node_type: memory
  type: feedback
  originSessionId: 5481cd39-e0d3-4d97-b8ed-2c58a9f00ae3
  modified: 2026-10-12T16:03:45.246Z
---

Run only the targeted test file(s) covering what changed. Do not run the full suite (e.g. the ~5-minute XAU bot suite under bots/xau_screenshot/tests) unless the user asks for it or the change is broad enough that it is genuinely required.

**Why:** The user stopped a full-suite run after a small UI change (candle countdown, 2026-10-12): "why everytime running full suite . do full suite when i ask...or required".

**How to apply:** After an edit, run the test file for the touched module (e.g. test_xau_coach_desktop.py for desktop.py) and report. Offer the full run in one line instead of starting it.

**Added 2 Dec 2026 (T40 lessons):**
- The work copy runs on the live server (T40, 4 cores, ~2 cores already used by the six viewers). Never run big test
  sets in parallel there: three heavy pytest processes pushed load to 12-14 and the gold + silver chart pages stopped
  answering (15:20 IST). One process at a time; heavy sets in the background at low priority (`nice -n 15`).
- Full real-history proofs are marked `slow` and skipped by default (`--slow` runs them); they run nightly at 04:40 IST
  (`ops/linux/run_slow_tests.sh`). Don't start them by hand unless an engine changed.
- Read pytest summaries for "failed"/"error" explicitly: a filter on "passed" hid "1 failed, 10 passed" lines on 2 Dec.
- Before calling a failure "pre-existing", run the same tests on the old code (a temporary `git worktree` of HEAD).
- Profiling / measuring on the T40 (3 Dec 2026): a separate process that rebuilds a market's FULL history (gold from
  Jan, ~460k minutes) pushed the T40 into swap (3.6 GB swapped, 30 % disk wait, the process stuck in disk sleep) —
  stopped after 12 min. Measure live costs from the viewers' own `/api/live/build` timings; profile offline on a
  short window (e.g. from 1 Aug, ~180k minutes, done in seconds). Watch `free -m` / `vmstat` and stop at any swap-in.
- 30 Dec 2026: a failed night is told with the commit that broke it, then a short reminder every day until it passes (`ops/slow_report.py`; owner: "we might miss it prob remain"). Three tests had failed every night from
  9-10 Dec to 30 Dec and nobody acted: when a change makes a slow test fail, run that test with `--slow` and fix it the same day.
