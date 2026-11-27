---
name: ema5-crude-trail
description: 19 Nov 2026 study exp/ema5-crude-trail (~/sentinel/tg-ema5-crude-trail): book 50% at 1R + trail C/B/D vs rule on crude EMA5; no style passes (all lose in Jun–Jul); a few R of noise
metadata:
  type: project
---

Owner asked whether booking 50 % at target and trailing the rest changes crude EMA5's result. The study used the live
`trail/replay.simulate_book` and `styles`. Test fixed first: more R than the rule in both development halves and in
forward.

Result over 250 trades (rule 1R vs book + C / B / D):
- **Total:** −7.97R vs −3.88 / −6.97 / −2.82.
- **Every style loses to the rule in Jun–Jul**, so none passes. The live rule is unchanged.
- **Near misses (information):** book + C beat 1R in both development halves, but not in forward.

Same day: found that both studies' 2-day EMA warm-up read crude's sealed 1–3 Nov. Fixed (no warm-up on markets with a
sealed period); the near study was rerun.

**Why:** shows that the 💰 option is the owner's per-trade choice, not an improvement to the result.
**How to apply:** do not suggest booking-50 % as better for crude EMA5. Related: [[ema5-crude]], [[trailing-sl]],
[[ema5-near-research]].

**21 Nov 2026: DELETED (owner "yes remove"):** branch, GitHub branch and T40 worktree removed; one line in doc 81 §7. Nothing of it is left to run.
