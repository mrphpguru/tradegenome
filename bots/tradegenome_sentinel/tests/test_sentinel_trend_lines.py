"""Swings and trend lines of the Mark Library (marks/structure.py, TODO PA-1 / PA-2, owner 24 Dec 2026)."""
from __future__ import annotations

import random

import pytest

from bots.tradegenome_sentinel.marks import structure
from bots.tradegenome_sentinel.strategies import ir_eval

UP = structure.SUPPORT


def path(points: list[tuple[int, float]]) -> list[tuple]:
    """Candles along straight legs between (index, close) points, each opening at the close before, wicks 0.2."""
    closes = [points[0][1]]
    for (a, x), (b, y) in zip(points, points[1:]):
        closes += [x + (y - x) * (k - a) / (b - a) for k in range(a + 1, b + 1)]
    out, prev = [], closes[0]
    for i, c in enumerate(closes):
        out.append((i, prev, max(prev, c) + 0.2, min(prev, c) - 0.2, c))
        prev = c
    return out


def flip(rows):
    return [(t, 200 - o, 200 - l, 200 - h, 200 - c) for t, o, h, l, c in rows]


# lows on 100 + 0.1 a candle at 20 and 40 (then 60), after 20 candles for the ATR
RISING = [(0, 108), (20, 102), (30, 110), (40, 104), (50, 112)]


def kinds(out):
    return [(e["kind"], e["side"]) for e in out["events"]]


def test_the_builder_reads_the_same_swings():
    rnd = random.Random(4)
    bars = [(i, 100 + rnd.random(), 99 + rnd.random(), 100) for i in range(300)]
    for bars_wide, n in ((3, 1), (5, 2), (11, 5)):
        assert ir_eval.swing_points(bars, bars_wide) == structure.swing_points([b[1] for b in bars], [b[2] for b in bars], n)
    assert structure.swing_points([1, 2, 3, 3, 2, 1], [0] * 6, 2) == ([], [])  # a tie is not a swing


def test_a_rising_line_breaks_down_and_the_mirror_breaks_up():
    rows = path(RISING + [(70, 95)])
    out = structure.trend_lines(rows)
    ln = next(x for x in out["lines"] if x["side"] == UP and x["ended"] == "broken")
    assert (ln["p1"], ln["p2"], ln["known"]) == (20, 40, 42) and ln["slope"] == pytest.approx(0.1)
    b = next(e for e in out["events"] if e["kind"] == "break")
    assert b["side"] == -1 and rows[b["i"]][4] < structure.line_at(ln, b["i"]) and rows[b["i"] - 1][4] >= structure.line_at(ln, b["i"] - 1)
    assert out["direction"][45] == 1 and out["direction"][b["i"]] != 1
    other = structure.trend_lines(flip(rows))
    assert [(e["kind"], -e["side"], e["i"]) for e in other["events"]] == [(e["kind"], e["side"], e["i"]) for e in out["events"]]


def test_a_wick_through_the_line_is_not_a_break():
    rows = path(RISING)
    t, o, h, _, c = rows[45]
    rows[45] = (t, o, h, 100.0, c)
    assert ("break", -1) not in kinds(structure.trend_lines(rows))


def test_a_second_close_confirms_one_candle_later():
    rows = path(RISING + [(70, 95)])
    one, two = (next(e["i"] for e in structure.trend_lines(rows, confirm=c)["events"] if e["kind"] == "break") for c in (1, 2))
    assert two == one + 1


def test_a_bounce_buys_off_the_rising_line_and_three_touches_wait_for_the_third():
    rows = path(RISING + [(60, 106), (70, 114)])
    assert ("bounce", 1) in kinds(structure.trend_lines(rows))
    assert ("bounce", 1) not in kinds(structure.trend_lines(rows, touches=3))
    ln = next(x for x in structure.trend_lines(rows)["lines"] if x["p1"] == 20 and x["side"] == UP)
    assert ln["touches"] == [20, 40, 60]


def test_a_retest_sells_when_price_comes_back_under_the_broken_line():
    rows = path(RISING + [(62, 100), (68, 106.2), (80, 96)])
    out = structure.trend_lines(rows)
    seq = [e for e in out["events"] if e["kind"] in ("break", "retest")]
    assert [(e["kind"], e["side"]) for e in seq[:2]] == [("break", -1), ("retest", -1)] and seq[0]["line"] == seq[1]["line"]
    back = structure.trend_lines(path(RISING + [(62, 100), (68, 112), (80, 96)]))  # it closed back above first
    first = next(e["line"] for e in back["events"] if e["kind"] == "break")
    assert not any(e["kind"] == "retest" and e["line"] == first for e in back["events"])


def test_flat_and_sloping_choices():
    flat = path([(0, 108), (20, 102), (30, 110), (40, 102.05), (50, 112), (70, 95)])
    assert any(x["slope"] == 0 for x in structure.trend_lines(flat, slope="flat")["lines"])
    assert not any(x["slope"] == 0 for x in structure.trend_lines(flat, slope="sloping")["lines"])
    assert not any(x["p1"] == 20 and x["side"] == UP for x in structure.trend_lines(path(RISING), slope="flat")["lines"])


@pytest.mark.parametrize("settings", [{}, {"join": "body", "swing": 3}, {"touches": 3, "confirm": 2}])
def test_nothing_is_redrawn_when_later_candles_arrive(settings):
    rnd, p, rows = random.Random(11), 100.0, []
    for i in range(500):
        c = p + rnd.gauss(0, 1)
        rows.append((i, p, max(p, c) + rnd.random() / 2, min(p, c) - rnd.random() / 2, c))
        p = c
    full = structure.trend_lines(rows, **settings)
    assert len(full["events"]) > 3
    for k in range(60, 500, 37):
        part = structure.trend_lines(rows[:k], **settings)
        assert [(e["kind"], e["i"], e["price"]) for e in part["events"]] == [(e["kind"], e["i"], e["price"]) for e in full["events"] if e["i"] < k]
        assert part["direction"] == full["direction"][:k]
