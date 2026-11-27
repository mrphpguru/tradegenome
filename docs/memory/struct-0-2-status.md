---
name: struct-0-2-status
description: "Sentinel struct-0.2 (Option A CH boundaries + ATR internal breaks) built beside struct-0.1, committed and pushed, awaiting owner acceptance"
metadata:
  node_type: memory
  type: project
  originSessionId: 1147d600-b0ed-420c-b4c2-f3e72da89884
  modified: 2026-10-27T01:08:58.140Z
---

struct-0.2 was implemented 2026-10-27 per docs/AiBot/TradeGenomeSentinel/39_STRUCT_0_2_CHOCH_SPEC.md (§9 = implementation record). It lives in `state/structure_events_v2.py` plus a mirror in `state/resumable.py`, served as `events_v2` and selectable in the viewer. struct-0.1 is still the default and drives regime/modules/zones/Stage A. Committed to main 2026-10-27 as 423f3f3 and pushed.

**Why:** the owner questioned minor-swing CH markers inside ranges (XAU 3M 2026-10-26). Decisions O-1..O-6: m = 2.75 provisional, boundaries fixed after wick sweeps, minor internals listed in evidence only, Option B deferred, struct-0.1 stays default until formal acceptance.

**How to apply:** promotion of 0.2 (default switch, or feeding structure.py/regime/zones/Stage A) is a separate owner decision. Never do it unasked. Open spec point: a two-sided internal close is recorded as `unevaluable` (0 occurrences on XAU). Two Sentinel tests failed before this work (review_register hook string; P3 freeze vs instrument/*); don't treat them as struct-0.2 regressions. Related: [[sentinel-owner-decisions]], [[run-targeted-tests-only]].

**21 Nov 2026: DELETED (owner "yes remove"):** branch, GitHub branch and T40 worktree removed; one line in doc 81 §7. Nothing of it is left to run.
