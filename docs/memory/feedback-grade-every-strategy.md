---
name: feedback-grade-every-strategy
description: THUMB RULE 10 Dec 2026 — every live strategy × market (now and every new deploy) has a grade study: a recipe of facts that held in both backtest halves (+ paper), or a dated "studied" line; page table + drift alert follow
metadata:
  type: feedback
---

Owner, 10 Dec 2026: "we must implement it for all, and it is a thumb rule for every strategy we have and every new one
we deploy" (after the gold + silver EMA5 grades, the Grade A / B / C page card and the daily drift alert).

- Recipes and studies live in `config/setup_grades.json` (`recipes` + `studied`); facts from one catalog
  (`context/setup_grade.py`). A fact qualifies only if it beat its absence per trade in both backtest halves with
  ≥ 10 trades a side, and on paper too once paper has 10 a side (else "provisional"). Nothing borrowed between markets.
- 14 Dec 2026 state: recipes ema5|xau (a_min 3), ema5|xag, asiabo|xau, trend200|xau; studied (none held yet) ema5|cl,
  emabuy|xau, ngfvg|natgas, ngfvg|cl (4H nearest), newsbr|xau, newsbr|xag, asiafvg|xau, rsi5232|nifty (not graded).
- The registry `conditions` carry "grade" → the Strategies page grade card, `tracker.grade_checks` in health, Lens
  `grade_watch` pushes a drifting grade once a day from 08:00 IST.

**Why:** the owner sizes by grade (⭐ Full / Half) and wants each cell's own evidence, kept honest by its benchmark.
**How to apply:** going live (doc 81 §4 step 5) = run the study the same day and add the recipe or the studied line;
the test `test_every_live_strategy_market_has_a_grade_study` fails otherwise. Recipe changes need the owner's OK.
Recheck studied cells every ~30 new paper trades. Related: [[bias-record-rule]], [[strategy-lifecycle]].
