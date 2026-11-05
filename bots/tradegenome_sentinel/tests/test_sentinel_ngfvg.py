"""Natural gas FVG after CHoCH, live signals (alerts/ngfvg.py, doc 58): the book's stages and the alert pass's messages."""
from __future__ import annotations

import sys
from datetime import UTC, datetime
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.alerts import ngfvg  # noqa: E402

DAY0 = int(datetime(2026, 11, 9, tzinfo=UTC).timestamp() * 1000)  # a Monday, 05:30 IST
MIN = 60_000


def minutes_flat(count, price=3.0):
    return [(DAY0 + i * MIN, price, price + 0.001, price - 0.001, price) for i in range(count)]


def sig(fvg, s=1, level=2.95, at=None, end_i=None, count=None, cancel=None):
    at = at if at is not None else DAY0 + 40_000_000
    return {"s": s, "at": at, "t": at - 900_000, "price": 2.99, "level": level, "day": DAY0, "end_i": end_i if end_i is not None else count, "cancel_ms": cancel, "fvg": fvg}


def fvg(ready, low=2.99, high=3.01):
    return {"gap": round((high - low) / ngfvg.TICK), "low": low, "high": high, "candle": ready - 2 * ngfvg.M3, "ready": ready, "rule_b": True}


def test_no_fvg_waits_then_ends():
    rows = minutes_flat(10)
    times = [m[0] for m in rows]
    assert ngfvg.book(rows, times, [sig(None, count=10)])[0]["stage"] == "waiting"
    assert ngfvg.book(rows, times, [sig(None, end_i=5, count=10)])[0]["stage"] == "none"


def test_touch_before_18_00_is_no_trade():
    rows = minutes_flat(800, 3.0)
    times = [m[0] for m in rows]
    x = ngfvg.book(rows, times, [sig(fvg(DAY0 + 5 * MIN), at=DAY0 + MIN, count=800)])[0]
    assert x["stage"] == "dead" and x["touch_ms"] == DAY0 + 5 * MIN


def test_setup_waits_for_the_session():
    rows = minutes_flat(600, 3.2)
    times = [m[0] for m in rows]
    x = ngfvg.book(rows, times, [sig(fvg(DAY0 + 5 * MIN), at=DAY0 + MIN, count=600)])[0]
    assert x["stage"] == "setup" and x["entry"] == 3.0 and x["stop"] == 2.949 and x["target"] == 3.051 and x["ticks"] == 51


def test_fill_in_session_then_target():
    n = int(ngfvg.OPEN_AFTER / MIN)
    rows = minutes_flat(n, 3.2) + [(DAY0 + n * MIN, 3.0, 3.0, 2.998, 3.0), (DAY0 + (n + 1) * MIN, 3.0, 3.06, 3.0, 3.05)]
    times = [m[0] for m in rows]
    x = ngfvg.book(rows, times, [sig(fvg(DAY0 + 5 * MIN), at=DAY0 + MIN, count=len(rows))])[0]
    assert x["stage"] == "closed" and x["exit_kind"] == "target" and x["fill_ms"] == DAY0 + n * MIN
    assert 0.9 < x["r"] < 1


def test_stop_and_target_in_one_minute_is_the_stop():
    n = int(ngfvg.OPEN_AFTER / MIN)
    rows = minutes_flat(n, 3.2) + [(DAY0 + n * MIN, 3.0, 3.0, 2.998, 3.0), (DAY0 + (n + 1) * MIN, 3.0, 3.06, 2.94, 3.0)]
    times = [m[0] for m in rows]
    x = ngfvg.book(rows, times, [sig(fvg(DAY0 + 5 * MIN), at=DAY0 + MIN, count=len(rows))])[0]
    assert x["exit_kind"] == "stop" and x["r"] < -1


def test_one_trade_at_a_time():
    n = int(ngfvg.OPEN_AFTER / MIN)
    rows = minutes_flat(n, 3.2) + [(DAY0 + (n + i) * MIN, 3.0, 3.0, 2.998, 3.0) for i in range(4)]
    times = [m[0] for m in rows]
    one = sig(fvg(DAY0 + 5 * MIN), at=DAY0 + MIN, count=len(rows))
    two = sig(fvg(DAY0 + 6 * MIN), at=DAY0 + 2 * MIN, count=len(rows))
    got = ngfvg.book(rows, times, [one, two])
    assert [x["stage"] for x in got] == ["open", "skipped"]


def test_thursday_report_window():
    thursday = int(datetime(2026, 11, 12, 15, 20, tzinfo=UTC).timestamp() * 1000)  # 10:20 New York
    assert ngfvg.blackout(thursday)
    assert not ngfvg.blackout(thursday + 3_600_000)
    assert not ngfvg.blackout(thursday - 3 * 86_400_000)


def test_messages_name_the_levels():
    x = {"side": "buy", "at": DAY0, "broke": 2.99, "low": 2.99, "high": 3.01, "gap": 20, "entry": 3.0, "stop": 2.949, "target": 3.051, "ticks": 51, "open_ms": DAY0 + ngfvg.OPEN_AFTER, "rule_b": False}
    text = ngfvg.setup_text("NATGAS", x, DAY0)
    assert "WAIT" in text and "3.000" in text and "2.949" in text and "3.051" in text and "no orders" in text
    assert "PLACE NOW" in ngfvg.setup_text("NATGAS", x, DAY0 + ngfvg.OPEN_AFTER + MIN)
