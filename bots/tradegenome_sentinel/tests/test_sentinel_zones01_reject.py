"""rej-0.1 — closed-candle rejection confirmation of zone-0.1 zones (facts/zones01_reject.py; doc 30 Stage 3).

R1–R7 of the module docstring, each as its own check; completeness against a brute-force scan of every closed 3M bar;
the R5-X1 Option A prefix property (a rejection is published once, at its known_at, and never changes) on final data,
with a late minute, a missing minute and a withheld formation; the resolver's equality with zones01_stream; and the
page (zones01.js) showing a rejection only from its known_at."""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime, timedelta
from decimal import Decimal as D

import pytest

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.aggregate import aggregate
from bots.tradegenome_sentinel.data.bars import Timeframe
from bots.tradegenome_sentinel.data.session_series import build
from bots.tradegenome_sentinel.facts import zones01 as z, zones01_reject as zr, zones01_stream as zs
from bots.tradegenome_sentinel.tests.test_sentinel_zones01_stream import (
    DATA, END, FAST, SECOND, START, at_deadline, delayed)
from bots.tradegenome_sentinel.tests.test_sentinel_viewer_zones01 import need_node, node, sec
from bots.tradegenome_sentinel.viewer import zones01_overlay as zo


@dataclass
class B:
    open: D
    high: D
    low: D
    close: D


def zone(side: str, bottom="100", top="110") -> z.Zone:
    return z.Zone("k", "fvg", "5M", side, D(top), D(bottom), START, START)


# ---- R2–R4 on one bar -------------------------------------------------------------------------------------------------

@pytest.mark.parametrize("bar,ok,why", [
    (B(D(108), D(113), D(105), D(112)), True, "into the zone, up close, beyond the top"),
    (B(D(112), D(115), D(111), D(114)), False, "R2: never traded into the zone (low 111 > top 110)"),
    (B(D(108), D(113), D(105), D(110)), False, "R4: closes at the top, not beyond it"),
    (B(D(113), D(114), D(105), D(111)), False, "R3: down close"),
    (B(D("110.2"), D(111), D(110), D("110.9")), True, "a low exactly at the top edge counts as trading into the zone"),
    (B(D(105), D(112), D(99), D(111)), True, "wick through the far edge still confirms (closes beyond the near edge)"),
])
def test_bull_rejection_conditions(bar, ok, why):
    assert zr.is_rejection(zone("bull"), bar) is ok, why


@pytest.mark.parametrize("bar,ok", [
    (B(D(102), D(105), D(97), D(98)), True),
    (B(D(98), D(99), D(95), D(96)), False),     # R2: high 99 < bottom 100
    (B(D(102), D(105), D(97), D(100)), False),  # R4: closes at the bottom
    (B(D(97), D(105), D(96), D(99)), False),    # R3: up close
])
def test_bear_rejection_conditions(bar, ok):
    assert zr.is_rejection(zone("bear"), bar) is ok


# ---- completeness and R1, R5–R7 on final data -----------------------------------------------------------------------------

@pytest.fixture(scope="module")
def final():
    stream = zs.final(DATA)
    view = zs.evaluate(stream, END, START, FAST)
    return stream, view, zr.evaluate(stream, view, START)


def m3_series(data):
    with definition.active(z.CALENDAR):
        return build(Timeframe.M3, data, {Timeframe.M3: aggregate(data, Timeframe.M3)}, END, start=START)


def test_every_qualifying_closed_3m_bar_is_a_rejection_and_nothing_else_is(final):
    stream, view, rej = final
    m3 = m3_series(DATA)
    n = 0
    for rows in view.zones.values():
        for k in rows:
            q, evs = k.zone, tuple(e.event for e in k.events)
            end = next((e.at for e in evs if e.kind in z.TERMINAL), None)
            want = [e.closes_at for e in m3.entries
                    if e.opened_at >= q.confirmed_at and e.closes_at <= END and e.valid  # R1, R5
                    and (end is None or e.closes_at < end)  # R6: the zone has not ended by C
                    and zr.is_rejection(q, e.bar)]
            got = rej.get(q.key, ())
            assert [x.at for x in got] == want, q.key
            assert [x.n for x in got] == list(range(1, len(got) + 1))
            assert all(x.known_at == x.at for x in got)  # final data
            n += len(got)
    assert n > 50


def test_a_rejection_never_follows_the_zones_end(final):
    stream, view, rej = final
    for rows in view.zones.values():
        for k in rows:
            end = next((e.event.at for e in k.events if e.event.kind in z.TERMINAL), None)
            if end is not None:
                assert all(x.at < end for x in rej.get(k.zone.key, ()))


def test_the_resolver_gives_the_same_known_at_as_the_stream_evaluation(final):
    k = next(k for k in final[1].zones["5M"] if k.zone.confirmed_at > START + timedelta(hours=8))
    u = k.zone.confirmed_at - z.MINUTE
    m = k.zone.confirmed_at + timedelta(hours=2)
    stream = delayed(DATA, {u: at_deadline(u, -timedelta(minutes=10)), m: None})
    for T in (u + timedelta(minutes=30), z.deadline(u) - timedelta(minutes=10), END):
        view = zs.evaluate(stream, T, START, FAST)
        r = zr._Resolver(stream, T, START)
        for rows in view.zones.values():
            for q in rows:
                assert r.known(q.zone.confirmed_at, q.zone.confirmed_at) == q.known_at
                for e in q.events:
                    through = datetime.fromisoformat(dict(e.event.attributes)["minute"]) + z.MINUTE \
                        if e.event.kind == z.Z_GAP else e.event.at
                    assert max(q.known_at, r.known(e.event.at, through)) == e.known_at


# ---- R5-X1 Option A: published once, at known_at, never changed ----------------------------------------------------------

def assert_prefix(stream: zs.Stream, marks) -> dict:
    full_view = zs.evaluate(stream, END, START, FAST)
    full = zr.evaluate(stream, full_view, START)
    pts = set(marks) | {x.known_at for rs in full.values() for x in rs} | {x.at for rs in full.values() for x in rs}
    lo, hi = min(marks) - timedelta(hours=3), max(marks) + timedelta(hours=3)
    ts = sorted({p + d for p in pts if lo <= p <= hi for d in (-SECOND, timedelta(0), SECOND) if START < p + d <= END})
    assert len(ts) > 10
    for t in ts:
        assert zr.evaluate(stream, zs.evaluate(stream, t, START, FAST), START) == zr.visible(full, t), t
    return full


def test_final_data_rejections_are_a_prefix_property(final):
    stream, view, rej = final
    some = sorted(x.at for rs in rej.values() for x in rs)
    assert_prefix(stream, [some[len(some) // 3], some[2 * len(some) // 3]])


def test_a_late_minute_delays_the_rejections_after_it_to_its_arrival(final):
    stream0, view0, rej0 = final
    x = sorted((x for rs in rej0.values() for x in rs), key=lambda x: x.at)[len(rej0) // 2]
    m = x.at - 2 * z.MINUTE  # a minute inside the confirming 3M bar
    avail = z.deadline(m) - timedelta(minutes=5)
    full = assert_prefix(delayed(DATA, {m: at_deadline(m, -timedelta(minutes=5))}), [m, avail])
    same = [y for y in full.get(x.zone_key, ()) if y.at == x.at]
    assert same and same[0].known_at == avail  # the same rejection, known only once the minute arrived


def test_a_minute_missing_at_its_deadline_ends_the_zones_rejections_before_it(final):
    stream0, view0, rej0 = final
    key, rs = next((k, rs) for k, rs in rej0.items() if len(rs) >= 2)
    m = rs[1].at - 2 * z.MINUTE
    full = assert_prefix(delayed(DATA, {m: None}), [m, z.deadline(m)])
    got = full.get(key, ())
    assert [y.at for y in got] == [y.at for y in rs if y.at <= m]  # R7: nothing at or after the hole


# ---- the page ----------------------------------------------------------------------------------------------------------

@need_node
def test_the_page_shows_a_rejection_only_from_its_known_at(final):
    stream0, view0, rej0 = final
    x = sorted((x for rs in rej0.values() for x in rs), key=lambda x: x.at)[len(rej0) // 2]
    m = x.at - 2 * z.MINUTE
    avail = z.deadline(m) - timedelta(minutes=5)
    ov = zo.evaluate(delayed(DATA, {m: at_deadline(m, -timedelta(minutes=5))}), END, "t", START, FAST)
    p = ov.day(START, END)
    row = next(r for rs in p["zones"].values() for r in rs if r["key"] == x.zone_key)
    assert [zo.ms(x.at), zo.ms(avail)] in [r[:2] for r in row["rejections"]]
    ts = [sec(x.at), sec(avail - SECOND), sec(avail)]
    out = node("process.stdout.write(JSON.stringify(P.ts.map((t) => Z01.rejections(P.z, t).map((r) => r[0]))))",
               {"z": row, "ts": ts})
    assert [zo.ms(x.at) in o for o in out] == [False, False, True]
    full = zr.visible(ov.rejections, avail)
    assert [zo.ms(y.at) for y in full.get(x.zone_key, ())] == out[2]
