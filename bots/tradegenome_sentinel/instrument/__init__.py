"""Instrument adapters (12_OPPORTUNITY_ENGINE_ARCHITECTURE.md §6): the only layer that knows a market.

spec.py, calendar.py, sources.py, costs.py and risk.py are instrument-neutral contracts. coindcx_xau.py is the one
adapter, and it wraps the existing Sentinel functions without changing them.
"""
