"""ST-3 / BT-3 independent module oracle (19_ST3_BT3_MODULE_ORACLE.md).

A straight-line re-implementation of sr-0.2 / bo-0.2 under eng-0.2, written from the documents named in doc 19 §2
only. It imports nothing from the Sentinel package outside this folder (enforced by test); its inputs are the gated
1M cache and the lq-0.5 snapshot as files. Times are integer epoch minutes (UTC); prices are exact decimals.
"""
