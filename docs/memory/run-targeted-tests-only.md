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
