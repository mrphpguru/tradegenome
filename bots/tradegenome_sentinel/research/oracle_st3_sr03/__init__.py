"""ST-3 / BT-3 independent module oracle for sr-0.3 (19_… method; 13_… §19; 21_SR_0_3_FIX_PLAN.md §5 step 3).

A versioned copy of `oracle_st3` (which stays unchanged, so its published sr-0.2 report remains reproducible), changed
only where the amended text 13_… §19 requires: §19.4 POI-group identity, §19.3 the reason before the first stage-3
bar, and (S-2) both same-instant hold orders evaluated for a two-candidate tie.

A straight-line re-implementation of sr-0.2 / bo-0.2 under eng-0.2, written from the documents named in doc 19 §2
only. It imports nothing from the Sentinel package outside this folder (enforced by test); its inputs are the gated
1M cache and the lq-0.5 snapshot as files. Times are integer epoch minutes (UTC); prices are exact decimals.
"""
