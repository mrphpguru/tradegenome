"""Levels (owner 24 Dec 2026): what price does at a level, one calculator (marks/structure.level_events)."""
from __future__ import annotations

import inspect
import json
import random

from bots.tradegenome_sentinel.marks import indicators, lines_job, structure

HIGH, LOW = structure.RESISTANCE, structure.SUPPORT


def rows(path: list[tuple], warm: int = 20, at: float = 95.0) -> list[tuple]:
    """20 quiet candles (ATR 2), then (open, high, low, close) as given."""
    return [(i, at, at + 1, at - 1, at) for i in range(warm)] + [(warm + i, *c) for i, c in enumerate(path)]


def got(path, side=HIGH, price=100.0, **kw):
    r = rows(path) if side == HIGH else [(t, 200 - o, 200 - lo, 200 - h, 200 - c) for t, o, h, lo, c in rows(path)]  # the mirror image
    return [(e["kind"], e["side"], e["i"] - 20) for e in structure.level_events(r, [{"price": price, "side": side, "from": 0}], **kw)]


UP = [(95, 99, 95, 98), (98, 102, 98, 101), (101, 105, 101, 104)]


def both(path, want, **kw):
    """The same story at a low, upside down, gives the same events for the other side."""
    assert got(path, **kw) == want
    assert got(path, LOW, **kw) == [(k, -s, i) for k, s, i in want]


def test_break_is_the_first_or_the_second_close_past_it():
    both(UP, [("break", 1, 1)])
    both(UP, [("break", 1, 2)], confirm=2)
    both([UP[0], UP[1], (101, 101, 97, 98), (98, 102, 98, 101)], [("sweep", -1, 2)], confirm=2)  # never two in a row: the close back makes it a false break


def test_a_false_break_goes_past_and_closes_back():
    both([(95, 99, 95, 98), (98, 101, 97, 97.5)], [("sweep", -1, 1)])


def test_a_bounce_touches_without_going_past_and_closes_away():
    both([(95, 99.8, 95, 99), (99, 99.4, 96, 97)], [("bounce", -1, 1)])  # the touch, then the candle that turns
    both([(95, 98, 95, 97), (97, 97.5, 94, 95)], [])  # never came near


def test_a_retest_comes_back_and_holds_and_a_close_back_ends_it():
    both(UP + [(104, 104, 100.2, 101), (101, 103, 101, 103)], [("break", 1, 1), ("retest", 1, 4)])
    both(UP + [(104, 104, 98, 99), (99, 99.2, 98.6, 99.1), (99.1, 103, 99, 102)], [("break", 1, 1), ("break", 1, 5)])
    both(UP + [(104, 104, 100.2, 101), (101, 103, 101, 103)], [("break", 1, 1)], retest_bars=2)


def test_a_level_already_passed_when_it_starts_waits_for_price_to_come_back_inside():
    r = rows([(104, 105, 103, 104), (104, 106, 103, 105), (105, 105, 98, 99), (99, 102, 99, 101)])
    ev = structure.level_events(r, [{"price": 100, "side": HIGH, "from": 20}])
    assert [(e["kind"], e["i"]) for e in ev] == [("break", 23)] and ev[0]["swing"] == 99
    assert structure.level_events(r[:21], [{"price": 100, "side": HIGH, "from": 20}]) == []


def walk(n: int = 1500) -> list[tuple]:
    rnd, px, out = random.Random(11), 100.0, []
    for i in range(n):
        o, px = px, px + rnd.gauss(0, 1)
        out.append((i, o, max(o, px) + 0.4, min(o, px) - 0.4, px))
    return out


def test_only_closed_candles_count_and_every_way_happens():
    r = walk()
    levels = [{"price": p, "side": s, "from": f} for f, p in ((0, 100), (200, 104), (400, 96)) for s in (HIGH, LOW)]
    whole = structure.level_events(r, levels)
    assert {e["kind"] for e in whole} == {"break", "retest", "sweep", "bounce"}
    for k in range(100, 1500, 175):
        assert structure.level_events(r[:k], levels) == [e for e in whole if e["i"] < k]
    for e in whole:
        c, lv = r[e["i"]][4], levels[e["level"]]
        assert (c - lv["price"]) * e["side"] > 0 and e["since"] <= e["i"] and e["i"] >= lv["from"]
        assert e["side"] == (lv["side"] if e["kind"] in ("break", "retest") else -lv["side"])


def test_the_starting_values_are_the_catalogs():
    st = indicators.settings("level_events")
    code = {k: p.default for k, p in inspect.signature(structure.level_events).parameters.items() if p.default not in (inspect.Parameter.empty, None)}  # atr: a series, not a setting
    assert code == {k: st[k] for k in code}
    assert json.loads((lines_job.REPO / "config/marks.json").read_text(encoding="utf-8"))
