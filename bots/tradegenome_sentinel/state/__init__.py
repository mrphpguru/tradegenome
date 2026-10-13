"""lq-0.2 history-dependent rules over session series: indicators (ATR, EMA5), swing confirmation, the structure
state machine and lifecycle timing (taken / touched / invalidated / aged). Pure functions; no I/O.

These are the causal *rules* the data gate must test and measure (initialisation, gap resets). They select no
levels, pools, FVGs, order blocks, POIs, contexts or setups — those are Stage 3.
"""
