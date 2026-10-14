"""Point-in-time market context (architecture §2, §7.1): the only reader of the fact layer for engines and modules.

`snapshot.load` verifies an Observer snapshot. `market_context.MarketHistory(...).at(t)` returns the context at `t`.
"""
