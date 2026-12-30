"""Candle shapes in the Mark Library (TODO CD-1, 24 Dec 2026): the rule engine reads them; the four events of the Candle start."""
import random

import pytest

from bots.tradegenome_sentinel.marks import candles
from bots.tradegenome_sentinel.strategies import ir_eval

KINDS = (*candles.EVENTS, "inside_break")


def rows(seed: int, n: int = 600) -> list[tuple]:
    rnd, out, p = random.Random(seed), [], 100.0
    for i in range(n):
        o, c = p, p + rnd.gauss(0, 1)
        out.append((i * 900_000, o, max(o, c) + abs(rnd.gauss(0, 0.6)), min(o, c) - abs(rnd.gauss(0, 0.6)), c))
        p = c
    return out


def test_the_rule_engine_reads_the_library_shapes():
    r = [x[1:] for x in rows(1)]
    for kind in candles.SHAPES:
        for side in (1, -1):
            assert any(got := [ir_eval._pattern(kind, r[i], r[i - 1], side) for i in range(1, len(r))])
            assert got == [candles.shape(kind, r[i], r[i - 1], side) for i in range(1, len(r))]
    with pytest.raises(ir_eval.NeedsPerson):
        ir_eval._pattern("three soldiers", r[1], r[0], 1)


@pytest.mark.parametrize("kind", KINDS)
def test_events_are_causal_and_the_same_upside_down(kind):
    r = rows(2)
    whole = candles.candle_events(r, kind)
    assert {e["side"] for e in whole} == {1, -1}
    for k in (100, 333, 599):
        assert candles.candle_events(r[:k], kind) == [e for e in whole if e["i"] < k]
    down = candles.candle_events([(t, -o, -lo, -h, -c) for t, o, h, lo, c in r], kind)
    key = lambda e: (e["i"], e["side"])  # noqa: E731
    assert sorted((e["i"], -e["side"], e["first"], -e["low"], -e["high"]) for e in down) == [
        (e["i"], e["side"], e["first"], e["high"], e["low"]) for e in sorted(whole, key=key)]


def test_inside_break_waits_inside_the_big_candle_and_a_wick_out_ends_it():
    big, inner = (0, 10, 12, 4, 5), (1, 6, 8, 5, 7)
    assert candles.candle_events([big, inner, (2, 7, 13, 6, 12.5)], "inside_break") == [{"i": 2, "side": 1, "first": 0, "high": 13.0, "low": 4.0}]
    assert candles.candle_events([big, inner, (2, 7, 8, 3, 3.5)], "inside_break")[0]["side"] == -1
    assert candles.candle_events([big, (1, 5, 13, 5, 12.5)], "inside_break") == []  # nothing inside first
    assert candles.candle_events([big, inner, (2, 7, 12.5, 6, 11), (3, 11, 13, 10, 12.4)], "inside_break") == []  # wick out, closed back


def test_a_bald_candle_closes_at_its_far_end():
    """Owner's video 2 (30 Dec 2026): "the first 15 minute candle must be bald: green, high = close; red, low = close, 1-2 points"."""
    from bots.tradegenome_sentinel.marks import candles
    assert candles.shape("bald", (100, 140, 95, 139), None, 1)  # 1 point of wick on a 45-point candle
    assert not candles.shape("bald", (100, 140, 95, 135), None, 1)  # 5 points: a wick
    assert not candles.shape("bald", (100, 140, 95, 139), None, -1)  # green: never a bald sell
    assert candles.shape("bald", (140, 141, 100, 100.5), None, -1) and not candles.shape("bald", (100, 100, 100, 100), None, 1)
