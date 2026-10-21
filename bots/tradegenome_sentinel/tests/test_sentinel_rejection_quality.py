"""ez-0.2 valid rejection candle (facts/rejection_quality.py; 32_TRADER_DECISION_VIEW.md §4).

Hand-built candle paths around one bullish and one bearish zone: left and came back, first return only, one graded
candle per return, wick depth, rejection shapes (wick / reclaim), dojis, crossing the zone; plus the grading of the
ez-0.1 layer on the shared noisy fixture (every ez-0.1 rejection gets exactly one verdict, VALID ones are first-return
rejections). Deterministic, no network.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime, timedelta
from decimal import Decimal as D

from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import Entry, SessionSeries
from bots.tradegenome_sentinel.facts import rejection_quality as rq
from bots.tradegenome_sentinel.facts import zones01 as z

T0 = datetime(2026, 4, 15, 10, 0, tzinfo=UTC)
TF = Timeframe.M3


@dataclass(frozen=True)
class Rej:
    opened_at: datetime


def zone(side="bull", top="100", bottom="99"):
    return z.Zone(key=f"k-{side}", kind="fvg", tf="3M", side=side, top=D(top), bottom=D(bottom),
                  formed_at=T0 - timedelta(minutes=6), confirmed_at=T0)


def series(ohlc):
    es = [Entry(TF, T0 + TF.delta * i, None if c is None else Bar(TF, T0 + TF.delta * i, *map(D, c), D(1)))
          for i, c in enumerate(ohlc)]
    return SessionSeries(TF, es)


def run(q, ohlc, at):
    s = series(ohlc)
    return rq.grade(q, s, [None] * len(s.entries), [Rej(T0 + TF.delta * i) for i in at])


AWAY = [("100.5", "101.5", "100.4", "101.2"), ("101.2", "102.2", "101.0", "102.0")]  # 2 closes fully above, 2.2 away
HAMMER = ("100.2", "100.6", "99.6", "100.5")  # wick into the zone 0.4 deep, body 0.3, close in the top 17%


def test_first_return_after_a_departure_with_a_rejection_wick_is_valid():
    v = run(zone(), AWAY + [HAMMER], [2])
    assert v[0].code == rq.VALID and v[0].ret == 1 and v[0].shape == "wick" and v[0].depth == D("0.4")


def test_candles_before_price_left_the_zone_are_no_departure():
    # the creating move: touches right after confirmation, then only one candle away (not enough), then back
    v = run(zone(), [HAMMER, ("100.5", "101.6", "100.4", "101.5"), HAMMER], [0, 2])
    assert [x.code for x in v] == ["NO_DEPARTURE", "NO_DEPARTURE"]


def test_departure_needs_the_distance_too():
    near = [("100.1", "100.3", "100.05", "100.2"), ("100.2", "100.35", "100.1", "100.3")]  # 2 candles out, 0.35 away < height 1
    assert run(zone(), near + [HAMMER], [2])[0].code == "NO_DEPARTURE"
    atr = [None, D("4"), D("4")]  # ATR 4: the 2.2-point excursion reaches 0.5 x 4 = 2
    s = series(AWAY + [HAMMER])
    assert rq.grade(zone(), s, atr, [Rej(T0 + TF.delta * 2)])[0].code == rq.VALID
    s = series(AWAY + [HAMMER])
    assert rq.grade(zone(), s, [None, D("6"), D("6")], [Rej(T0 + TF.delta * 2)])[0].code == "NO_DEPARTURE"  # needs 3


def test_only_the_first_return_and_its_first_rejection_count():
    path = AWAY + [HAMMER, HAMMER] + AWAY + [HAMMER]
    v = run(zone(), path, [2, 3, 6])
    assert [x.code for x in v] == [rq.VALID, "REPEAT", "LATER_RETURN"] and [x.ret for x in v] == [1, 1, 2]


def test_a_failed_first_return_is_not_retried_later_in_that_return():
    doji = ("100.1", "100.6", "99.6", "100.11")  # tiny body, close mid-range
    v = run(zone(), AWAY + [doji, HAMMER], [2, 3])
    assert [x.code for x in v] == ["SHAPE", "REPEAT"]


def test_shallow_wick_and_shapes():
    shallow = ("100.2", "100.6", "99.9", "100.5")  # 0.1 deep = 10% of the zone
    assert run(zone(), AWAY + [shallow], [2])[0].code == "SHALLOW"
    red_hammer = ("100.55", "100.6", "99.6", "100.5")  # closes against the trade direction
    assert run(zone(), AWAY + [red_hammer], [2])[0].code == "SHAPE"
    reclaim = ("99.8", "100.9", "99.7", "100.85")  # opens inside, body 1.05 of 1.2 range, close in the top 4%
    v = run(zone(), AWAY + [reclaim], [2])[0]
    assert v.code == rq.VALID and v.shape == "reclaim"


def test_crossing_to_the_far_side_resets_the_departure():
    below = ("98.5", "98.8", "98.0", "98.2")  # fully below a bull zone without touching it
    v = run(zone(), [AWAY[0], below, AWAY[1], HAMMER], [3])
    assert v[0].code == "NO_DEPARTURE"


def test_bear_mirror():
    q = zone("bear", top="101", bottom="100")
    away = [("99.5", "99.6", "98.6", "98.8"), ("98.8", "99.0", "97.8", "98.0")]
    shooting = ("99.8", "100.4", "99.4", "99.5")  # wick 0.6 above the close-side body, 0.4 deep, close in the bottom 20%
    v = run(q, away + [shooting], [2])[0]
    assert v.code == rq.VALID and v.shape == "wick" and v.depth == D("0.4")


def test_an_invalid_candle_breaks_the_departure_count():
    v = run(zone(), [AWAY[0], None, AWAY[1], HAMMER], [3])
    assert v[0].code == "NO_DEPARTURE"


def test_wilder_atr_series():
    s = series([("1", "2", "0", "1")] * 15)
    a = rq.atr_series(s)
    assert a[12] is None and a[13] == D(2) and a[14] == D(2)


def test_every_ez01_rejection_gets_one_verdict_on_the_shared_fixture():
    from bots.tradegenome_sentinel.tests.test_sentinel_entry_zones import DAY, WSTART, DATA, window
    from bots.tradegenome_sentinel.facts import entry_zones as ez
    T = DAY + timedelta(days=1)
    res = ez.evaluate(window(DATA, WSTART, T), T, WSTART)
    assert res.entries and set(res.quality) == set(res.entries)
    codes = [v.code for key in res.entries for v in res.quality[key]]
    assert all(len(res.quality[k]) == len(res.entries[k]) for k in res.entries) and set(codes) <= set(rq.CODES)
    assert all(v.ret == 1 for k in res.entries for v in res.quality[k] if v.code == rq.VALID)
    assert codes.count(rq.VALID) < len(codes)  # a strict subset of ez-0.1
