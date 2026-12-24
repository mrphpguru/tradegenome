"""The shared feature store (SB-4 P2, owner 18 Dec 2026 "Go P2"): one market's minutes converted once, and the values
every rule asks for (candles, the day's EMA and true ranges, global levels) computed once and reused by every rule
evaluated on the same minutes. ir_eval.past_ir / past_irs take a Store; without one they make their own (same answers:
tests/test_sentinel_publiclab_bench.py parity). Read-only, in-process: it lives as long as one evaluation run.
"""
from __future__ import annotations


class Store:
    def __init__(self, minutes: dict):
        self.f = {int(t): tuple(float(x) for x in v) for t, v in minutes.items()}  # done once, not once per rule
        self.first = min(self.f) if self.f else None
        self.last = max(self.f) if self.f else None
        self.days: dict = {}  # rule-independent per-day values, keyed by the day's date (EMA rows, true ranges, levels)
        self.candles: dict = {}  # (start ms, minutes) -> candle or None
        self.kept: dict = {}  # (start ms, minutes, hours) -> is it a candle the chart draws in that candle mode
        self.short_ema: dict = {}  # (tf, period) -> set of days on which the library EMA had too little history (ir_eval)
        self.funnel: dict = {}  # how far the starts got (ir_eval.funnel): days, starts, passed, trades, lines
        self.first_day: str | None = None  # the first day a rule was tested from (ir_eval.past_ir)

    def day(self, d) -> dict:
        return self.days.setdefault(d, {})
