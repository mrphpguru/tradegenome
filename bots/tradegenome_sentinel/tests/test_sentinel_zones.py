"""Mark Library zones (TODO ZN-1, owner 24 Dec 2026): support / resistance zones, equal highs / lows and channels, what price does at
them, and that later candles never change an answer."""
from __future__ import annotations

import math
import random
from pathlib import Path
from datetime import UTC, datetime, timedelta
from decimal import Decimal
from types import SimpleNamespace

import pytest

from bots.tradegenome_sentinel import marks
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import Entry, SessionSeries
from bots.tradegenome_sentinel.facts import zones as chart
from bots.tradegenome_sentinel.marks import indicators, structure, zones

T0 = datetime(2026, 11, 2, tzinfo=UTC)
REPO = Path(__file__).resolve().parents[3]


def path(*closes, start=None):
    """Candles through these closes: each opens where the last one closed, wicks 0.2."""
    rows, o = [], closes[0] if start is None else start
    for n, c in enumerate(closes):
        rows.append((n, o, max(o, c) + 0.2, min(o, c) - 0.2, c))
        o = c
    return rows


def legs(*turns, step=1.0):
    out = [turns[0]]
    for a, b in zip(turns, turns[1:]):
        n = round(abs(b - a) / step)
        out += [a + (b - a) * k / n for k in range(1, n + 1)]
    return out


def flip(rows):
    return [(t, -o, -lo, -h, -c) for t, o, h, lo, c in rows]


def walk(seed, n=900):
    rnd, p, out = random.Random(seed), 100.0, []
    for k in range(n):
        o = p
        p += rnd.gauss(0, 1) + math.sin(k / 25) * 0.3
        out.append((k, o, max(o, p) + abs(rnd.gauss(0, 0.4)), min(o, p) - abs(rnd.gauss(0, 0.4)), p))
    return out


def strong_walk(seed, n=1200):
    """Whole ticks with bursts, so gaps and strong moves happen."""
    rnd, p, out = random.Random(seed), 40000, []
    for k in range(n):
        o, push = p, rnd.choice((-40, 40)) if rnd.random() < 0.06 else 0
        p += rnd.randint(-10, 10) + push
        out.append((k, o / 10, (max(o, p) + rnd.randint(0, 4)) / 10, (min(o, p) - rnd.randint(0, 4)) / 10, p / 10))
    return out


def lib(kind):
    st = marks.entry(kind)["settings"]
    return {k: st[k] for k in ("swing", "touches", "height_atr", "near_atr", "max_age", "retest_bars", "min_span", "min_width_atr", "move_atr", "part") if k in st}


def seen(rows, kind, **kw):
    return zones.zone_events(rows, kind, **{"swing": 3, "touches": 2, "near_atr": 0.1, **kw})


TOPS = legs(100, 110, 102, 110, 102)  # two highs at 110.2: equal highs, a resistance


@pytest.mark.parametrize("end,what,side", [
    (legs(102, 110, 104), "bounce", -1), (legs(102, 109) + [111, 109.5, 107], "break", 1), (legs(102, 114, 111) + [110.4, 111.5, 113], "retest", 1)])
@pytest.mark.parametrize("kind", ["equal_hl", "sr_zone"])
def test_each_event_on_a_hand_made_path_and_its_mirror(kind, end, what, side):
    rows = path(*TOPS, *end[1:])
    for r, sg in ((rows, 1), (flip(rows), -1)):
        got = seen(r, kind)
        assert got["zones"][0]["edges"][0]["side"] == (structure.RESISTANCE if sg == 1 else structure.SUPPORT)
        hit = [e for e in got["events"] if e["kind"] == what and e["zone"] == 0]
        assert hit and hit[0]["side"] == side * sg
        low, high = zones.edge_at(got["zones"][0]["edges"][0], hit[0]["i"])
        assert hit[0]["price"] == (low if hit[0]["side"] == 1 else high) and hit[0]["i"] > got["zones"][0]["known"]


def test_a_wick_past_the_zone_that_closes_back_is_a_sweep_not_a_break():
    rows = path(*TOPS, *legs(102, 109)[1:], 108, 107)
    n = len(TOPS) + 7
    t, o, _, lo, c = rows[n]
    rows[n] = (t, o, 112.0, lo, c)
    got = [e for e in seen(rows, "equal_hl")["events"] if e["zone"] == 0]
    assert [(e["kind"], e["side"], e["swing"]) for e in got] == [("sweep", -1, 112.0)]


def test_a_channel_has_two_parallel_lines_and_trades_inwards():
    rows = path(*[100 + 0.2 * k + 6 * (2 / math.pi) * math.asin(math.sin(k * math.pi / 10)) for k in range(120)])
    got = seen(rows, "channel", min_span=12, near_atr=0.25)
    z = got["zones"][0]
    assert [e["side"] for e in z["edges"]] == sorted((structure.SUPPORT, structure.RESISTANCE)) and z["edges"][0]["slope"] == z["edges"][1]["slope"] == pytest.approx(0.2, abs=0.02)
    turns = {(e["kind"], e["side"]) for e in got["events"]}
    assert turns & {("bounce", 1), ("sweep", 1)} and turns & {("bounce", -1), ("sweep", -1)}


@pytest.mark.parametrize("kind", zones.KINDS)
def test_with_the_library_s_settings_nothing_is_redrawn_and_the_mirror_market_gives_the_mirror(kind):
    kw, some = lib(kind), set()
    for seed in range(8):
        rows = (strong_walk if kind in zones.MOVE_KINDS else walk)(seed)
        full = zones.zone_events(rows, kind, **kw)
        some |= {e["kind"] for e in full["events"]}
        for k in (300, 555, 780):
            cut = zones.zone_events(rows[:k], kind, **kw)
            assert cut["events"] == [e for e in full["events"] if e["i"] < k] and cut["at"] == full["at"][:k]
            assert [(z["edges"], z["known"]) for z in cut["zones"]] == [(z["edges"], z["known"]) for z in full["zones"] if z["known"] < k]
        back = zones.zone_events(flip(rows), kind, **kw)
        assert back["at"] == [-a for a in full["at"]]
        assert sorted((e["kind"], -e["side"], e["i"], round(-e["price"], 6)) for e in back["events"]) == sorted((e["kind"], e["side"], e["i"], round(e["price"], 6)) for e in full["events"])
        for z in full["zones"]:
            if kind in zones.MOVE_KINDS:  # made by its candles, used up by price's first comeback
                assert not z["touches"] and z["from"] <= z["to"] and (z["to"] < z["known"] or kind == "fvg" and z["to"] == z["known"])  # a gap is known as its third candle closes
                assert sum(e["kind"] in ("bounce", "sweep") for e in full["events"] if e["zone"] == z["id"]) <= 1
                continue
            assert len([t for t in z["touches"] if t[0] <= z["known"] - kw["swing"]]) >= kw["touches"]
            assert sum(e["kind"] == "break" for e in full["events"] if e["zone"] == z["id"]) <= 1
    assert some == set(zones.EVENTS)


@pytest.mark.parametrize("swing", [2, 5])
def test_the_order_blocks_are_the_charts_order_blocks(swing, monkeypatch):
    """facts/zones.py (the charts, lq-0.5) and the library name the same candles, breaks and prices, given one swing size."""
    entries_of = lambda rows: [Entry(Timeframe.M15, (t := T0 + timedelta(minutes=15 * r[0])), Bar(Timeframe.M15, t, *(Decimal(str(x)) for x in r[1:]), Decimal(1))) for r in rows]  # noqa: E731
    some = 0
    for seed in range(4):
        rows = strong_walk(seed)
        series = SessionSeries(Timeframe.M15, entries_of(rows))
        breaks = [e for e in structure.structure_events(rows, swing)["events"] if not e["kind"].endswith("_back")]
        at = lambda k: series.entries[k].opened_at  # noqa: E731
        monkeypatch.setattr(chart, "structure", lambda s: SimpleNamespace(events=[
            SimpleNamespace(kind=chart.UP if e["side"] == 1 else chart.DOWN, ref=at(e["ref"]), at=series.entries[e["i"]].closes_at) for e in breaks]))
        theirs = {(f.formed_at, 1 if f.side == chart.BULL else -1, f.confirmed_at, float(f.attributes["bottom"]), float(f.attributes["top"])) for f in chart._order_blocks(series, chart._fvgs(series))}
        hi, lo, cl = ([r[k] for r in rows] for k in (2, 3, 4))
        got = zones._order_blocks(rows, [r[1] for r in rows], hi, lo, cl, indicators.atr(hi, lo, cl, 14), swing)
        ours = {(at(z["from"]), 1 if (e := z["edges"][0])["side"] == structure.SUPPORT else -1, series.entries[i].closes_at, e["low"], e["high"]) for i, zs in got.items() for z in zs}
        assert ours == theirs
        some += len(ours)
    assert some > 20


def test_a_demand_zone_is_the_pause_before_the_strong_move_and_trades_once():
    rows = path(*[110 - k * 0.8 + (0.9 if k % 2 else 0) for k in range(20)], 95, 95.2, 95, 95.2, 97.5, 100, 103, 106, 104, 102, 100, 98, 96, 95.3, 97, 99, 101, 99, 97, 95.4, 97, 99)
    got = seen(rows, "supply_demand", height_atr=1, near_atr=0)
    z = got["zones"][0]
    assert z["edges"][0]["side"] == structure.SUPPORT and rows[z["to"]][4] in (95, 95.2) and z["known"] > z["to"]
    assert [e["kind"] for e in got["events"] if e["zone"] == 0] in (["bounce"], ["sweep"])


@pytest.mark.parametrize("part,back,hit", [("38_50", 112, True), ("50_62", 112, False), ("50_62", 109.5, True), ("62_79", 109.5, False), ("62_79", 107, True)])
def test_a_pullback_is_the_chosen_part_of_the_last_move(part, back, hit):
    rows = path(*legs(90, 100, 95, 110, 100, 120, back, 118, step=1.5))
    for r, sg in ((rows, 1), (flip(rows), -1)):
        got = seen(r, "fib", near_atr=0, move_atr=3, part=part)
        z = got["zones"][0]
        a, b = z["move"]
        shallow, deep = zones.PULLBACKS[part]
        assert (a, b) == (pytest.approx(sg * 99.8), pytest.approx(sg * 120.2))
        assert sorted((b - shallow * (b - a), b - deep * (b - a))) == pytest.approx([z["edges"][0]["low"], z["edges"][0]["high"]])
        assert [(e["kind"], e["side"]) for e in got["events"] if e["zone"] == 0] == ([("bounce", sg)] if hit else [])


@pytest.mark.parametrize("fall,hit", [([117, 113, 109.6, 109.5, 112], True), ([117, 109.5, 112, 113, 109.5, 112], False), ([115, 106, 105, 109, 112], False)])
def test_a_comeback_before_the_move_is_known_counts_only_while_it_goes_on(fall, hit):
    rows = path(*legs(90, 100, 95, 110, 100, 120, step=1.5), *fall)
    for r, sg in ((rows, 1), (flip(rows), -1)):
        assert [(e["kind"], e["side"]) for e in seen(r, "fib", near_atr=0, move_atr=3)["events"]] == ([("bounce", sg)] if hit else [])


def test_the_pullback_uses_the_percentages_of_the_charts_drawing_tool():
    js = (REPO / "bots" / "tradegenome_sentinel" / "viewer" / "static" / "drawings.js").read_text(encoding="utf-8")
    drawn = {float(x) for x in js.split("FIB: [")[1].split("]")[0].split(",")}
    assert {x for p in zones.PULLBACKS.values() for x in p} <= drawn


def test_an_unknown_kind_is_refused():
    with pytest.raises(ValueError):
        zones.zone_events(walk(1, 40), "cloud")
