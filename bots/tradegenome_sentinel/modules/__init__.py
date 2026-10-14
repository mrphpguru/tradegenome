"""Strategy modules (12_OPPORTUNITY_ENGINE_ARCHITECTURE.md §3). Each module imports only `engine.contracts`, the
context and `modules.common`; never the fact layer, series, snapshots, caches, the adapter or another module.
"""
