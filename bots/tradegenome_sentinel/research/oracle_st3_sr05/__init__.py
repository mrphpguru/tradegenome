"""ST-3 / BT-3 independent module oracle for sr-0.5 (19_… method; 13_… §21; 26_ §5; CTO approval 2026-10-17).

sr-0.5 = the sr-0.4 oracle with one rule defined: before the first stage-3 window bar the reason is
`sr.STAGE3_PENDING` (it was UNSPECIFIED, reported UNEVALUABLE). The oracle does not model ranking (eng-0.3 changes
only rank key 4), so its decision and lifecycle readings are otherwise the sr-0.4 oracle's.


A versioned copy of `oracle_st3_sr03` (which, like `oracle_st3`, stays unchanged so its published report remains
reproducible). It keeps sr-0.3's S-2 hold-order handling and D1 (§19.1, already the original oracle's primary reading),
and reverts the two sr-0.3 readings the CTO did not adopt, back to `oracle_st3`'s document readings:
- POI-group identity (§20, D2 option (b)): one candidate per group, primary = the lq-0.1 §1.8 rank at the seed instant;
  the sources leave its confluence key underdetermined, so every top-timeframe member is admissible (AMBIGUOUS);
- the reason before the first stage-3 bar stays UNSPECIFIED, so those instants are UNEVALUABLE (§19.3 not ratified;
  product-owner decisions PO-1 … PO-3 pending).

A straight-line re-implementation of sr-0.2 / bo-0.2 under eng-0.2, written from the documents named in doc 19 §2
only. It imports nothing from the Sentinel package outside this folder (enforced by test); its inputs are the gated
1M cache and the lq-0.5 snapshot as files. Times are integer epoch minutes (UTC); prices are exact decimals.
"""
