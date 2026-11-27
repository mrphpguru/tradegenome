---
name: feedback-fix-every-error
description: "Any error or failing test found gets fixed, whoever caused it; never sort errors into \"mine\" and \"not mine\""
metadata:
  node_type: memory
  type: feedback
  originSessionId: 134b77c5-3f17-4c9d-b5b3-c9dd0460ccaa
  modified: 2026-11-19T08:33:54.924Z
---

When a check finds an error or a failing test, fix it. Do not first decide whether my change caused it, and never leave
one because it "predates" my work or is "someone else's".

**Why:** owner, 19 Nov 2026, after I wrote "One trade-view test fails; checking whether it's mine": "Never think mine or
others error found means need to fix always".

**How to apply:** report it and fix it in the same pass (with a test where it fits). Only if a fix needs an owner
decision (a rule change, money, deleting data), say what it is and ask. Related: [[run-targeted-tests-only]].
