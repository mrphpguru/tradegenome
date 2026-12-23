"""The builder's Indicator start (owner 23 Dec 2026, crypto view): an EMA cross that is the rule's first step AND its
direction (direction_from = that step, side both) fires on its own cross, up = buy, down = sell, as the RSI start does.
Live run 19 found 0 trades in a year because the step waited for a direction nobody had set."""
import json
import math
from datetime import date, datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel.strategies import ir_eval

MIN = 60_000
Z = ZoneInfo("Europe/London")
REPO = Path(__file__).resolve().parents[3]


def _minutes(days=range(7, 12)) -> dict:
    """Gold-like minutes, 24 hours a day, a slow wave that crosses its 15M EMA(20) several times a day."""
    f, k = {}, 0
    for n in days:
        t = int(datetime(2026, 12, n, tzinfo=Z).timestamp() * 1000)
        for _ in range(1440):
            c = 4300 + 15 * math.sin(k / 180)
            f[t] = (c, c + 0.5, c - 0.5, c)
            t, k = t + MIN, k + 1
    return f


def _rule(cond: str, direction_from="s", side="both") -> dict:
    return {"ir_version": 1, "key": "gold-ema", "name": "Gold EMA", "market": "xau", "tf": "15m", "tz": "Europe/London",
            "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 1, "side": side, "direction_from": direction_from,
            "setup": [{"id": "s", "block": "ema", "window": {"from": "00:00", "to": "23:59"},
                       "params": {"tf": "15m", "period": 20, "condition": cond}}],
            "entry": {"block": "order", "params": {"type": "stop", "at": "signal_candle", "offset_pts": 0, "valid_bars": 2}},
            "stop": {"block": "stop", "params": {"at": "signal_candle", "offset_pts": 0}},
            "target": {"block": "target", "params": {"kind": "r", "r": 2}}, "manage": [], "exit": []}


def _sides(ir: dict, f: dict) -> list[str]:
    out = []
    for n in range(8, 12):
        out += [t["side"] for t in ir_eval.run_day(f, date(2026, 12, n), ir)]
    return out


def test_the_indicator_start_fires_on_its_own_cross_both_ways():
    f = _minutes()
    sides = _sides(_rule("cross_with_direction"), f)
    assert sides and {"long", "short"} <= set(sides)
    assert _sides(_rule("cross"), f)  # a plain cross as the direction step too


def test_buy_only_keeps_only_up_crosses():
    f = _minutes()
    assert set(_sides(_rule("cross_with_direction", side="long"), f)) == {"long"}


def test_a_with_direction_step_that_is_not_the_direction_still_waits_for_one():
    f = _minutes()
    assert _sides(_rule("cross_with_direction", direction_from=None), f) == []
