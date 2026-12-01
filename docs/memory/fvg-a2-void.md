---
name: fvg-a2-void
description: "1 Dec 2026: FVG after CHoCH rule A2 live — pending limit VOID when the 1R target is touched first; cards PENDING/ENTERED/VOID; chart levels start at the setup"
metadata:
  type: project
---

Owner 1 Dec 2026 (crude 07:48 IST limit 82.86 never filled; price ran through target 83.27 to 84.11 while the card said open).
Research `research_fvg_wait_2026-12-01` (exp/fvg-wait, 750 fills): late fills after the target was touched lost in all 4
market-halves; time-based voids removed winners; once filled, early exit on a 3M close beyond the FVG was worse in 12/12 cells.
Built + deployed 1 Dec (6f3580e7, ce38f98b): `alerts/ngfvg.py VOID_FROM_MS`, stage "void", void card; mark() from_ms/to_ms
so chart lines start at the setup and end at void/cancel/result; paper_daily.py same rule (parity); doc 58 §A2.

**Why:** the owner's price-action rule, confirmed by data. **How to apply:** every limit-entry strategy should get the same
pending → entered / void story and lines bounded by the setup; check new strategies for a "target before fill" void.
Related: [[strategy-research-lessons]], [[alert-cards-rule]], [[trade-story]].
