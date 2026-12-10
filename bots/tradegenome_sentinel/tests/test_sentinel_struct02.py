"""struct-0.2 (state/structure_events_v2.py; 39_STRUCT_0_2_CHOCH_SPEC.md §5 R1–R18): Option A transition boundaries and
ATR-qualified internal breaks, served beside struct-0.1 and never replacing it.

Proves: struct-0.1 output is untouched; the CH that opens a transition, minor internal breaks, genuine boundary breaks
(MSS / failed CHoCH) and fixed boundaries after a wick-only sweep; bullish / bearish symmetry; the threshold changes only
the display significance; ATR warm-up and gaps; wick vs close; delayed confirmation and no look-ahead; batch / resumable
(live) parity at every step and after revisions; deduplication; marker placement and labels in the viewer (Node);
downstream isolation (regime, MSS, Stage A, zones never read struct-0.2); and the owner's 2026-10-26 XAU-USDT 3M case,
replayed chronologically, from the recorded live candles (skipped where they are not present)."""
from __future__ import annotations

import inspect
import json
import re
import shutil
import subprocess
from datetime import datetime, timedelta, timezone
from decimal import Decimal
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import definition, execution_selector as xs, observer_mtf as om
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import Entry, SessionSeries
from bots.tradegenome_sentinel.facts.regime import REGIME_03, regime
from bots.tradegenome_sentinel.state import structure_events as se
from bots.tradegenome_sentinel.state import structure_events_v2 as se2
from bots.tradegenome_sentinel.state.indicators import atr_as_of
from bots.tradegenome_sentinel.state.resumable import ResumableTf
from bots.tradegenome_sentinel.state.structure import (ALL, BEARISH, BULLISH, TRANSITION_DOWN, TRANSITION_UP, UNKNOWN,
                                                       structure)
from bots.tradegenome_sentinel.state.swings import swings
from bots.tradegenome_sentinel.tests.test_sentinel_resumable import build, irregular, prefix
from bots.tradegenome_sentinel.tests.test_sentinel_structure_spec import (WORKED_LABELS, WORKED_PIVOTS, hm, m1_series,
                                                                          zig)
from bots.tradegenome_sentinel.tests.test_sentinel_facts import M, utc

D = Decimal
PKG = Path(__file__).resolve().parents[1]
STATIC = PKG / "viewer/static"
BREAKS = ("BOS", "CHoCH", "MSS")
# 39_… §3 examples (synthetic `zig`, 3 bars per leg, wicks 0.1)
A = [100, 112, 106, 124, 118, 140, 132, 150, 128, 138, 131, 139, 129, 137, 132, 135, 126, 130]
B = [200, 188, 194, 176, 182, 160, 168, 150, 172, 162, 169, 161, 171, 163, 168, 174, 170]
C = [100, 112, 106, 124, 118, 140, 132, 150, 128, 138, 131, 153, 147]


def v2(s, **kw):
    return se2.classify_v2(s, **kw)


def rows(s, **kw):
    return [e.to_json() for e in v2(s, **kw)]


def brk(events):
    return [(hm(e.confirmed_at), e.label, e.direction, e.qualifier, str(e.ref_price)) for e in events
            if e.label in BREAKS + (se2.INTERNAL,)]


def rows_of(s: SessionSeries) -> list:
    return [(e.bar.open, e.bar.high, e.bar.low, e.bar.close) for e in s.entries]


def structural(rs):
    return [{k: v for k, v in r.items() if k not in ("significance", "atr_m")} for r in rs]


# ---- struct-0.1 untouched ------------------------------------------------------------------------------------------

def test_struct01_rows_and_files_are_unchanged_by_struct02():
    s = zig(WORKED_PIVOTS)
    v1 = [e.to_json() for e in se.classify(s)]
    assert all("version" not in r and "significance" not in r and "transition" not in r for r in v1)
    assert [(hm(e.confirmed_at), e.label, e.direction, e.qualifier) for e in se.classify(s) if e.label in BREAKS] == WORKED_LABELS
    assert se.VERSION == "struct-0.1" and xs.DEFAULT_STRUCT == "struct-0.1"  # the default is not promoted
    src = (PKG / "state/structure_events.py").read_text(encoding="utf-8")
    assert "structure_events_v2" not in src and "INTERNAL" not in src  # struct-0.2 lives in its own module


# ---- R1–R4: CH, internal breaks, boundary breaks --------------------------------------------------------------------

def test_r1_the_ch_after_a_trend_impulse_is_the_same_in_both_versions():
    for p, at in ((A, "08:25"), (WORKED_PIVOTS, "08:19"), (B, "08:25")):
        s = zig(p)
        one = [(hm(e.confirmed_at), e.label, e.direction, str(e.ref_price)) for e in se.classify(s) if e.label == "CHoCH"][0]
        two = [(hm(e.confirmed_at), e.label, e.direction, str(e.ref_price)) for e in v2(s) if e.label == "CHoCH"][0]
        assert one == two and one[0] == at
    # the worked example keeps labels, directions and qualifiers; only the failed CHoCH's reference becomes the origin
    got = [(hm(e.confirmed_at), e.label, e.direction, e.qualifier) for e in v2(zig(WORKED_PIVOTS)) if e.label in BREAKS]
    assert got == WORKED_LABELS
    fc = next(e for e in v2(zig(WORKED_PIVOTS)) if e.qualifier == se.FAILED_CHOCH)
    assert str(fc.ref_price) == "99.9"


def test_r2_r3_minor_breaks_inside_the_range_are_internal_and_never_change_the_state():
    ev = v2(zig(A))
    assert brk(ev) == [("08:09", "BOS", "up", "initial", "112.1"), ("08:14", "BOS", "up", None, "124.1"),
                       ("08:21", "BOS", "up", None, "140.1"), ("08:25", "CHoCH", "down", None, "131.9"),
                       ("08:34", "internal", "up", None, "138.1"), ("08:37", "internal", "down", None, "130.9"),
                       ("08:48", "internal", "down", None, "131.9"), ("08:49", "MSS", "down", "transition_confirmed", "127.9")]
    for e in ev:
        if e.label == se2.INTERNAL:
            assert e.state_before == e.state_after == frozenset({TRANSITION_DOWN})
            assert e.transition[0].price == D("150.1") and e.transition[1].price == D("127.9")
    # struct-0.1 on the same series: the range cycle (BOS failed_choch then CHoCH again) that struct-0.2 removes
    one = [(hm(e.confirmed_at), e.label, e.qualifier) for e in se.classify(zig(A)) if e.label in BREAKS]
    assert ("08:34", "BOS", "failed_choch") in one and ("08:37", "CHoCH", None) in one


def test_r4_genuine_boundary_breaks():
    a = {(hm(e.confirmed_at), e.label): e for e in v2(zig(A))}
    mss = a[("08:49", "MSS")]
    assert (mss.direction, mss.qualifier, mss.ref_price, mss.state_after) == ("down", "transition_confirmed", D("127.9"),
                                                                              frozenset({BEARISH}))
    b = [x for x in brk(v2(zig(B))) if x[1] in BREAKS]
    assert b[-2:] == [("08:25", "CHoCH", "up", None, "168.1"), ("08:46", "MSS", "up", "transition_confirmed", "172.1")]
    c = [e for e in v2(zig(C)) if e.label in BREAKS]
    fc = c[-1]
    assert (hm(fc.confirmed_at), fc.label, fc.direction, fc.qualifier, fc.ref_price) == \
        ("08:34", "BOS", "up", "failed_choch", D("150.1"))
    hi = max(x.bar.high for x in zig(C).entries[:25])
    top = [x for x in zig(C).entries[:25] if x.bar.high == hi]
    assert len(top) == 2  # 08:21 and 08:22 both reach 150.1: ties go to the later bar (§2.2)
    assert fc.ref_opened_at == top[-1].opened_at and fc.state_after == frozenset({BULLISH})


def _after_choch(extra):
    """Example C up to the range (CHoCH↓ 08:25, origin C = 150.1, floor 127.9) followed by hand-made 1M bars."""
    base = rows_of(zig([100, 112, 106, 124, 118, 140, 132, 150, 128, 138, 131]))
    return m1_series(base + [tuple(D(str(x)) for x in r) for r in extra])


def test_o2_boundaries_stay_fixed_after_a_wick_only_sweep_and_wick_vs_close():
    s = _after_choch([(131, 140, "130.5", 139), (139, 152, 138, 149), (149, "149.5", 146, 147), (147, 148, 144, 145),
                      (145, "150.1", 144, "150.1"), ("150.1", "151.5", "149.8", 151), (151, 153, "150.5", "152.5")])
    ev = v2(s)
    n = len(s.entries)
    at = lambda k: s.entries[n - 7 + k].closes_at
    on = lambda k, label: [e for e in ev if e.confirmed_at == at(k) and e.label == label]
    sweep = on(1, "attempt")  # wick to 152 over the origin, close 149 back inside: an attempt, no state change
    assert [(e.ref_price, e.state_after) for e in sweep] == [(D("150.1"), frozenset({TRANSITION_DOWN}))]
    sw152 = [x for x in swings(s) if x.price == D("152")]
    assert sw152 and sw152[0].confirmed_at == at(3)  # a confirmed swing high ABOVE the origin, by a wick only
    assert [e.ref_price for e in on(4, "close_at_level")] == [D("150.1")]  # close exactly at the origin: no break
    fc = on(5, "BOS")
    assert [(e.qualifier, e.ref_price) for e in fc] == [("failed_choch", D("150.1"))]  # the FIXED origin, not 152
    nxt = on(6, "BOS")  # the uncrossed swing high 152 survives the boundary break and is broken on its own close
    assert [(e.qualifier, e.ref_price, e.state_before) for e in nxt] == [(None, D("152"), frozenset({BULLISH}))]
    assert not any(e.label == "CHoCH" for e in ev if e.confirmed_at > at(0))


# ---- R5: symmetry -----------------------------------------------------------------------------------------------------

def mirror(s: SessionSeries, k: Decimal = D(10000)) -> SessionSeries:
    return SessionSeries(s.tf, [Entry(e.tf, e.opened_at, None if e.bar is None else
                                      Bar(e.tf, e.opened_at, k - e.bar.open, k - e.bar.low, k - e.bar.high, k - e.bar.close,
                                          e.bar.volume)) for e in s.entries])


FLIP = {"up": "down", "down": "up", None: None}
FLIP_STATE = {BULLISH: BEARISH, BEARISH: BULLISH, TRANSITION_UP: TRANSITION_DOWN, TRANSITION_DOWN: TRANSITION_UP,
              UNKNOWN: UNKNOWN}


@pytest.mark.parametrize("make", [lambda: zig(A), lambda: zig(B), lambda: zig(C), lambda: zig(WORKED_PIVOTS),
                                  lambda: build(irregular(utc(2026, 4, 14), utc(2026, 4, 15), 11, gap_every=397),
                                                utc(2026, 4, 14), utc(2026, 4, 15))[Timeframe.M3]])
def test_r5_bullish_and_bearish_are_exact_mirrors(make):
    s, k = make(), D(10000)
    a, b = v2(s), v2(mirror(s, k))
    assert len(a) == len(b) and any(e.label == "CHoCH" for e in a)
    for x, y in zip(a, b):
        assert (y.label, y.direction, y.qualifier, y.ref_opened_at, y.confirmed_at) == \
            (x.label, FLIP[x.direction], x.qualifier, x.ref_opened_at, x.confirmed_at)
        assert y.ref_price == (None if x.ref_price is None else k - x.ref_price)
        assert y.state_after == frozenset(FLIP_STATE[q] for q in x.state_after)
        assert y.significance == x.significance
        for p, q in ((x.leg, y.leg), (x.atr, y.atr)):  # zig's thirds round at Decimal's 28th digit once mirrored
            assert (p is None) == (q is None) and (p is None or abs(p - q) < D("1e-18"))
        if x.transition:
            assert y.transition[0].price == k - x.transition[0].price


# ---- R6–R8: significance --------------------------------------------------------------------------------------------

def test_r6_significance_threshold_is_inclusive_and_exact_decimal():
    m = se2.INTERNAL_ATR_M
    assert m == D("2.75")
    assert se2.significance(D("5.5"), D("2"), m) == se2.SIGNIFICANT  # leg exactly 2.75 × ATR
    assert se2.significance(D("5.4999999999"), D("2"), m) == se2.MINOR
    assert se2.significance(D("100"), None, m) == se2.UNEVALUABLE
    s = build(irregular(utc(2026, 4, 14), utc(2026, 4, 16), 5), utc(2026, 4, 14), utc(2026, 4, 16))[Timeframe.M1]
    atr, ents = atr_as_of(s), {e.opened_at: e for e in s.entries}
    internal = [e for e in v2(s) if e.label == se2.INTERNAL and e.direction]
    assert len(internal) > 20 and {e.significance for e in internal} >= {se2.SIGNIFICANT, se2.MINOR}
    for e in internal:  # recomputed independently from the bars: ATR as of the break bar's open, leg pivot → close
        assert e.atr == atr[e.formed_at] and e.significance == se2.significance(e.leg, e.atr, m)
        span = [x for x in s.entries if e.ref_opened_at <= x.opened_at <= e.formed_at]
        assert all(x.valid for x in span)
        lo, hi = min(x.bar.low for x in span), max(x.bar.high for x in span)
        assert e.leg == (ents[e.formed_at].bar.close - lo if e.direction == "up" else hi - ents[e.formed_at].bar.close)


@pytest.mark.parametrize("tf,days", [(Timeframe.M1, 2), (Timeframe.M3, 4), (Timeframe.M15, 12)])
def test_r7_the_threshold_changes_only_display_significance(tf, days):
    start, end = utc(2026, 4, 13), utc(2026, 4, 13) + timedelta(days=days)
    s = build(irregular(start, end, 3, gap_every=911), start, end)[tf]
    outs = {m: rows(s, m=D(m)) for m in ("0", "2.5", "2.75", "3.0", "1000000000")}
    base = structural(outs["2.75"])
    assert all(structural(r) == base for r in outs.values())  # states, boundaries, references, every other event
    sig = lambda r: [x.get("significance") for x in r if x["label"] == se2.INTERNAL and x["direction"]]
    assert set(sig(outs["0"])) <= {se2.SIGNIFICANT, se2.UNEVALUABLE}
    assert set(sig(outs["1000000000"])) <= {se2.MINOR, se2.UNEVALUABLE}
    r = ResumableTf(tf.label, False, False, events_v2=True, atr_m=D("3.0"))
    r.update(s)
    assert r.event_rows_v2 == outs["3.0"]


# Two up breaks (state known), a CHoCH on an outside bar that is itself the origin top (108), then a close over the
# older lower swing high 106.6: an internal break at bar 13, before ATR(14) exists (needs bars 1..14).
WARM = [(100, "100.5", "99.5", 100), (100, 101, "99.8", "100.8"), ("100.8", 103, "100.6", "102.5"),
        ("102.5", "102.8", "101.5", 102), (102, "102.4", "101.8", "102.2"), ("102.2", "104.3", "102.1", "104.2"),
        ("104.2", 106, "104.1", "105.8"), ("105.8", "105.9", "104.6", "104.8"), ("104.8", "105.2", 104, 105),
        (105, "106.6", "104.8", "106.4"), ("106.4", "106.5", "105.5", 106), (106, "106.3", "104.5", 105),
        (105, 108, "103.5", "103.8"), ("103.8", "107.2", "103.6", 107), (107, "107.1", 106, "106.5")]


def test_r8_atr_warm_up_and_gaps():
    s = m1_series([tuple(D(str(x)) for x in r) for r in WARM])
    ev = v2(s)
    idx = {e.opened_at: i for i, e in enumerate(s.entries)}
    got = [(idx[e.formed_at], e.label, e.direction, e.ref_price) for e in ev if e.label in BREAKS + (se2.INTERNAL,)]
    assert got == [(5, "BOS", "up", D("103")), (9, "BOS", "up", D("106")), (12, "CHoCH", "down", D("104")),
                   (13, "internal", "up", D("106.6"))]
    it = next(e for e in ev if e.label == se2.INTERNAL)
    assert (it.leg, it.atr, it.significance, it.transition[0].price) == (D("3.5"), None, se2.UNEVALUABLE, D("108"))
    assert atr_as_of(s)[s.entries[15 - 1].opened_at] is None  # warm-up: bar 14 is the last without an ATR
    zero = next(r for r in rows(s, m=D("0")) if r["label"] == se2.INTERNAL)
    assert zero["significance"] == se2.UNEVALUABLE  # unevaluable at any m, even 0: never shown (no marker: R16)
    # gaps: no leg, ATR or reference crosses an invalid entry; every internal row is evaluated inside its own run
    start, end = utc(2026, 4, 14), utc(2026, 4, 16)
    g = build(irregular(start, end, 7, gap_every=173), start, end)[Timeframe.M1]
    invalid = [e.opened_at for e in g.entries if not e.valid]
    assert len(invalid) > 10
    for e in v2(g):
        if e.label == se2.INTERNAL and e.direction:
            assert not any(e.ref_opened_at <= t <= e.formed_at for t in invalid)


# ---- R9–R11: wick vs close, confirmation, look-ahead -----------------------------------------------------------------

def test_r9_wick_vs_close_on_internal_references():
    s = _after_choch([(131, "138.5", "130.5", "137.9"), ("137.9", 139, 137, "138.1"), ("138.1", "139.5", 138, "138.2")])
    ev = v2(s)
    n = len(s.entries)
    t = [s.entries[n - 3 + k].closes_at for k in range(3)]
    get = lambda k: [(e.label, str(e.ref_price)) for e in ev if e.confirmed_at == t[k] and e.label != "break_failed"]
    assert ("attempt", "138.1") in get(0)  # wick 138.5 over the internal high, close 137.9 inside
    assert ("close_at_level", "138.1") in get(1)  # close exactly at it
    assert ("internal", "138.1") in get(2)  # close strictly beyond
    assert all(e.state_after == frozenset({TRANSITION_DOWN}) for e in ev if e.confirmed_at in t)


def test_r10_boundaries_and_references_are_used_only_after_confirmation():
    start, end = utc(2026, 4, 14), utc(2026, 4, 17)
    for tf in (Timeframe.M1, Timeframe.M3):
        s = build(irregular(start, end, 0, gap_every=601), start, end)[tf]
        conf = {(x.opened_at, x.price): x.confirmed_at for x in swings(s)}
        ev = v2(s)
        chochs = {e.confirmed_at for e in ev if e.label == "CHoCH"}
        counted = 0
        for e in ev:
            if e.label in BREAKS + (se2.INTERNAL,) and e.ref_opened_at is not None:
                if e.qualifier == se.FAILED_CHOCH:  # origin: a bar at or before the CHoCH bar
                    assert e.ref_opened_at < e.formed_at
                else:  # a confirmed swing, confirmed at or before the previous bar's close
                    assert conf[(e.ref_opened_at, e.ref_price)] <= e.formed_at
                if e.qualifier == se.CONFIRMED_TRANSITION and conf[(e.ref_opened_at, e.ref_price)] in chochs:
                    counted += 1  # a confirming level whose swing was confirmed at the CHoCH close itself
        if tf == Timeframe.M1:
            assert counted >= 1


@pytest.mark.parametrize("tf,days", [(Timeframe.M1, 1), (Timeframe.M3, 3)])
def test_r11_no_look_ahead_every_prefix_equals_the_full_run_up_to_its_close(tf, days):
    start = utc(2026, 4, 14)
    s = build(irregular(start, start + timedelta(days=days), 13, gap_every=487), start, start + timedelta(days=days))[tf]
    full = rows(s)
    for n in range(1, len(s.entries) + 1, 7):
        cut = int(s.entries[n - 1].closes_at.timestamp() * 1000)
        assert rows(prefix(s, n)) == [r for r in full if r["at_ms"] <= cut], n


# ---- R12: resumable (live) parity --------------------------------------------------------------------------------------

@pytest.mark.parametrize("tf,days,gap", [(Timeframe.M1, 1, 0), (Timeframe.M1, 1, 211), (Timeframe.M3, 2, 389),
                                         (Timeframe.M5, 3, 0), (Timeframe.M15, 8, 997)])
def test_r12_resumable_equals_batch_at_every_step(tf, days, gap):
    start = utc(2026, 4, 13)
    s = build(irregular(start, start + timedelta(days=days), 17, gap_every=gap), start, start + timedelta(days=days))[tf]
    r = ResumableTf(tf.label, True, False, events_v2=True, checkpoint_every=40)
    for n in range(1, len(s.entries) + 1):
        p = prefix(s, n)
        r.update(p)
        assert r.event_rows_v2 == rows(p), (tf.label, n)
    assert r.event_rows == [e.to_json() for e in se.classify(s)]  # struct-0.1 rows of the same scanner, unchanged


def test_r12_resumable_recovers_from_a_late_fill_and_a_revised_bar():
    start, end = utc(2026, 4, 13), utc(2026, 4, 14)
    data = irregular(start, end, 9)
    holes = {start + M * k for k in range(300, 1400, 97)}
    s = build({t: b for t, b in data.items() if t not in holes}, start, end)
    r = ResumableTf("3M", False, False, events_v2=True, checkpoint_every=25)
    r.update(s[Timeframe.M3])
    s2 = build(data, start, end)  # the missing minutes arrive late: buckets turn valid
    r.update(s2[Timeframe.M3])
    assert r.event_rows_v2 == rows(s2[Timeframe.M3]) and r.stats["rollbacks"] >= 1
    t = start + M * 700
    b = data[t]
    s3 = build({**data, t: Bar(Timeframe.M1, t, b.open, b.high + 9, b.low, b.close, b.volume)}, start, end)
    r.update(s3[Timeframe.M3])
    assert r.event_rows_v2 == rows(s3[Timeframe.M3])


def test_r12_live_store_verifies_struct02_separately_and_a_mismatch_serves_full(monkeypatch):
    from types import SimpleNamespace
    from bots.tradegenome_sentinel.live import source
    from bots.tradegenome_sentinel.live.source import LiveSource
    monkeypatch.setattr(source, "MTF_VERIFY_EVERY", 1)  # every rebuild checks a part (live: every 3rd)
    start, end = utc(2026, 4, 13), utc(2026, 4, 14)
    s = build(irregular(start, end, 4), start, end)
    with definition.active(definition.LQ05):
        full = om.compute(s)
        fake = SimpleNamespace(mtf_store=om.ResumableStore(), mtf_cache=om.TfCache(), _mtf_full_verified=False,
                               mtf_verify=None)
        first = LiveSource._mtf(fake, s)
        assert first["events_v2"] == full["events_v2"] and first["struct_v2_version"] == "struct-0.2"
        assert fake.mtf_verify["checked_v2"] == "all parts"
        st = first["verification"]
        assert set(st["parts"]) == {f"regime:{t}" for t in ("5M", "15M", "30M", "1H", "4H")} | \
            {f"struct:{t}" for t in ("1M", "3M", "5M", "15M")}  # the struct-0.1 parts exactly as before
        assert {p["state"] for p in st["parts_v2"].values()} == {"verified_now"} and len(st["parts_v2"]) == 4
        second = LiveSource._mtf(fake, s)
        assert fake.mtf_verify["checked"] == "regime:5M" and fake.mtf_verify["checked_v2"] == "struct2:1M"
        rows3 = fake.mtf_store.tfs[Timeframe.M3].event_rows_v2
        rows3[2] = {**rows3[2], "label": "CHoCH" if rows3[2]["label"] != "CHoCH" else "BOS"}
        fake.mtf_store._next_v2 = 1  # the next struct-0.2 slot is struct2:3M, the corrupted part
        third = LiveSource._mtf(fake, s)
    assert second["mode"] == "resumable"
    assert third["mode"] == "full (resumable disabled: mismatch struct2:3M)"
    assert third["events_v2"] == full["events_v2"] and third["events"] == full["events"]


# ---- R13–R14: deduplication, reset ---------------------------------------------------------------------------------------

def test_r13_one_event_per_break_and_per_reference_per_bar():
    start, end = utc(2026, 4, 13), utc(2026, 4, 16)
    for tf in (Timeframe.M1, Timeframe.M3):
        s = build(irregular(start, end, 8, gap_every=331), start, end)[tf]
        ev = rows(s)
        ids = [(r["tf"], r["label"], r["ref_opened_at_ms"], r["ref_price"], r["at_ms"]) for r in ev if r["label"] != "reset"]
        assert len(ids) == len(set(ids))
        by_bar: dict = {}
        for r in ev:
            by_bar.setdefault(r["at_ms"], set()).add(r["label"])
        boundary = {r["at_ms"] for r in ev if r["qualifier"] in (se.FAILED_CHOCH, se.CONFIRMED_TRANSITION)}
        assert not any("internal" in by_bar[t] for t in boundary)  # a boundary close emits only the boundary event
        assert len(boundary) > 5
    assert rows(s) == rows(s)  # deterministic


def test_r14_a_reset_inside_a_transition_clears_the_boundaries():
    base = rows_of(zig(A))
    choch_i = next(i for i, e in enumerate(zig(A).entries) if hm(e.closes_at) == "08:25")
    s = m1_series(base, invalid_at={choch_i + 2})
    ev = v2(s)
    reset = next(e for e in ev if e.label == "reset")
    after = [e for e in ev if e.confirmed_at > reset.confirmed_at]
    assert reset.transition is None and reset.state_after == ALL
    assert all(e.transition is None for e in after)  # no boundary survives the reset
    first = next(e for e in after if e.label in BREAKS)
    assert (first.label, first.qualifier) == ("BOS", "initial")


# ---- R15–R16: viewer (Node) -------------------------------------------------------------------------------------------

needs_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")


def node(body: str, data: dict | None = None):
    script = ('const load = (f, n) => new Function(require("fs").readFileSync(f, "utf8") + "; return " + n + ";")();\n'
              'const ExecSel = load(process.argv[1], "ExecSel");\n'
              f"ExecSel.init({json.dumps(xs.meta())});\n"
              f"const D = {json.dumps(data or {})};\n" + body)
    out = subprocess.run(["node", "-e", script, str(STATIC / "execsel.js")], capture_output=True, text=True,
                         encoding="utf-8", check=True).stdout
    return json.loads(out)


def _markers(day_mtf: dict, sel: dict, tf: str, bars: list, as_of: int):
    """Runs app.js's own execMarkers (extracted verbatim) with app.js's barAt rule."""
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    fn = re.search(r"^function execMarkers\(barAt\) \{.*?^\}$", app, re.S | re.M).group(0)
    body = (f"const EX = true, IST = 0;\nconst S = {{ exec: D.sel, tf: {json.dumps(tf)}, asOf: {as_of}, day: {{ mtf: D.mtf }} }};\n"
            f"{fn}\nconst barAt = (at) => D.bars.find((b) => b.t <= at - 1 && at - 1 < b.ct);  // app.js render() rule\n"
            "process.stdout.write(JSON.stringify(execMarkers(barAt)));")
    return node(body, {"mtf": day_mtf, "sel": sel, "bars": bars})


def _dark_token(name: str) -> str:
    """A colour token's dark-theme value (design/tokens.json): the chart draws through palette.js (F27)."""
    tok = json.loads((Path(__file__).resolve().parents[3] / "design/tokens.json").read_text(encoding="utf-8"))
    return tok["color"]["dark"][name]


@needs_node
def test_r15_markers_sit_on_the_break_candle_and_only_significant_internal_breaks_are_drawn():
    s = zig(A)
    ev2, ev1 = rows(s, m=D("1")), [e.to_json() for e in se.classify(s)]
    mtf = {"status": "ready", "events": {"1M": ev1}, "events_v2": {"1M": ev2}, "verification": {"mode": "full", "parts": {}}}
    bars = [{"t": int(e.opened_at.timestamp()), "ct": int(e.closes_at.timestamp())} for e in s.entries]
    sel = {"style": "scalping", "entry": "1M", "exit": "1M", "confirmations": list(BREAKS), "context": False, "zones": []}
    out2 = _markers(mtf, {**sel, "struct": "struct-0.2"}, "1M", bars, 10**10)
    out1 = _markers(mtf, sel, "1M", bars, 10**10)
    want2 = sorted((int(datetime.fromisoformat(r["formed_at"]).timestamp()), "CH" if r["label"] == "CHoCH" else
                    "i" if r["label"] == se2.INTERNAL else r["label"]) for r in ev2
                   if r["label"] in BREAKS or (r["label"] == se2.INTERNAL and r.get("significance") == se2.SIGNIFICANT))
    assert sorted((m["time"], m["text"]) for m in out2) == want2  # the break candle: its OPEN time = formed_at
    assert [m for m in out2 if m["text"] == "i"] and all(m["shape"] == "square" and m["color"] == _dark_token("chart-violet")
                                                          for m in out2 if m["text"] == "i")
    minor = [r for r in ev2 if r["label"] == se2.INTERNAL and r["significance"] != se2.SIGNIFICANT]
    assert not any(m["time"] == int(datetime.fromisoformat(r["formed_at"]).timestamp()) and m["text"] == "i"
                   for r in minor for m in out2)
    assert {m["text"] for m in out1} <= {"BOS", "CH", "MSS"} and len(out1) == sum(r["label"] in BREAKS for r in ev1)
    cut = int(datetime.fromisoformat(ev2[len(ev2) // 2]["confirmed_at"]).timestamp())  # replay instant: causal
    assert all(m["time"] + 60 <= cut for m in _markers(mtf, {**sel, "struct": "struct-0.2"}, "1M", bars, cut))


@needs_node
def test_r16_labels_selector_and_verification_keep_the_versions_apart():
    ev2 = rows(zig(A), m=D("1"))
    sig = next(r for r in ev2 if r["label"] == se2.INTERNAL and r["significance"] == se2.SIGNIFICANT)
    out = node('const sel1 = ExecSel.defaults(), sel2 = ExecSel.validate({ ...ExecSel.defaults(), struct: "struct-0.2" });\n'
               'const m = { status: "ready", events: { "1M": [] }, events_v2: { "1M": D.ev },'
               ' verification: { mode: "resumable", parts: {}, parts_v2: { "struct2:1M": { state: "verified_now", verified_asof_ms: 1e15 } } } };\n'
               'process.stdout.write(JSON.stringify({ def: sel1.struct, bad: ExecSel.validate({ struct: "struct-9" }).struct, v2: sel2.struct,'
               ' i: ExecSel.markerText(D.sig, true), iu: ExecSel.markerText(D.sig, false),'
               ' minor: ExecSel.markerText({ ...D.sig, significance: "minor" }, true), unev: ExecSel.markerText({ ...D.sig, significance: "unevaluable" }, true),'
               ' breaks: ExecSel.BREAKS, legend: ExecSel.MARKER_LEGEND.map((x) => x[0]), legend2: ExecSel.MARKER_LEGEND_V2.map((x) => x[0]),'
               ' lb1: ExecSel.latestBreak(m, "1M", 1e12), lb2: ExecSel.latestBreak(m, "1M", 1e12, sel2).label,'
               ' list1: ExecSel.events(m, "1M", 1e12, sel1).length, list2: ExecSel.events(m, "1M", 1e12, sel2).map((e) => e.label),'
               ' ver: ExecSel.verified(m, "struct:1M", D.sig), part: ExecSel.structPart("3M", sel2),'
               ' lab: [ExecSel.versionLabel(sel1), ExecSel.versionLabel(sel2)] }));', {"ev": ev2, "sig": sig})
    assert (out["def"], out["bad"], out["v2"]) == ("struct-0.1", "struct-0.1", "struct-0.2")  # default stays struct-0.1
    assert (out["i"], out["iu"], out["minor"], out["unev"]) == ("i", "i?", None, None)
    assert "internal" not in out["breaks"] and out["legend"] == ["BOS", "CH", "MSS", "✕", "?"] and out["legend2"] == ["i"]
    assert out["lb1"] is None and out["lb2"] in BREAKS  # internal never counts as the latest break
    assert out["list1"] == 0 and "internal" in out["list2"]  # struct-0.1 selection never shows struct-0.2 rows
    assert out["ver"] is True and out["part"] == "struct2:3M"
    assert out["lab"] == ["struct-0.1", "struct-0.2 (proposed, not accepted)"]
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    assert 'id="ex-struct"' in app and "regverText();" in app and "regime and structure-state rows stay on" in app
    assert xs.meta()["struct_versions"] == ["struct-0.1", "struct-0.2"] and xs.meta()["default_struct"] == "struct-0.1"


# ---- R17: downstream isolation -----------------------------------------------------------------------------------------

ALLOWED_V2 = {"state/structure_events_v2.py", "state/resumable.py", "observer_mtf.py", "research/struct02_thresholds.py"}


def test_r17_no_engine_module_reads_struct02_or_its_significance():
    for p in PKG.rglob("*.py"):
        rel = p.relative_to(PKG).as_posix()
        if rel.startswith("tests/") or "__pycache__" in rel or rel in ALLOWED_V2:
            continue
        text = p.read_text(encoding="utf-8")
        assert "structure_events_v2" not in text and "events_v2" not in text, rel
        assert '"significance"' not in text and "'significance'" not in text, rel
    for js in STATIC.glob("*.js"):
        if js.name not in ("app.js", "execsel.js"):
            assert "events_v2" not in js.read_text(encoding="utf-8") and \
                "significance" not in js.read_text(encoding="utf-8"), js.name


def test_r17_struct01_regime_events_hash_and_artifact_are_independent_of_struct02():
    start, end = utc(2026, 4, 13), utc(2026, 4, 15)
    s = build(irregular(start, end, 2, gap_every=713), start, end)
    with definition.active(definition.LQ05):
        out = om.compute(s)
        assert out["events"] == {tf.label: [e.to_json() for e in se.classify(s[tf])] for tf in se.TFS}
        assert out["regime"] == {tf.label: [om.regime_row(r) for r in regime(s[tf], REGIME_03)] for tf in om.REGIME_03_TFS}
        assert out["events_v2"] == {tf.label: rows(s[tf]) for tf in se.TFS}
        assert sorted(out["cache_hits"]) == [] and out["cache_hits_v2"] == []
    assert om.rows_sha256(out) == om.rows_sha256({"regime": out["regime"], "events": out["events"]})
    art = inspect.getsource(om.artifact)
    assert "events_v2" not in art and "se2" not in art  # the D-6 artifact stays regime-0.3 + struct-0.1 only
    view = om.view(out, 0, 2**62, {})
    assert view["events_v2"] == out["events_v2"] and view["events"] == out["events"]
    # the structure state machine every engine consumer reads is the struct-0.1 one, whatever struct-0.2 says
    for tf in se.TFS:
        t1 = structure(s[tf])
        assert [e.kind for e in t1.events].count("reset") == sum(r["label"] == "reset" for r in out["events_v2"][tf.label])


# ---- R18: the owner's 2026-10-26 XAU-USDT 3M case, replayed chronologically ------------------------------------------------

IST = timezone(timedelta(hours=5, minutes=30))
CASE_START = datetime(2026, 10, 13, tzinfo=timezone.utc)  # the first recorded live minute (a reset precedes it)
CASE_CUT = datetime(2026, 10, 26, 16, 45, tzinfo=timezone.utc)  # 22:15 IST, after the last questioned marker
CASE_FROM = datetime(2026, 10, 26, 12, 57, tzinfo=timezone.utc)  # 18:27 IST
# 39_… §3 D2 and the owner's acceptance list (2026-10-27): (bar IST, label, direction, ref, leg / ATR to 2 dp, marker)
CASE = [("18:27-18:30", "CHoCH", "down", "4026.07", None, "CH"),
        ("19:48-19:51", "internal", "up", "4018.75", "5.85", "i"),
        ("20:06-20:09", "internal", "up", "4024.47", "2.69", None),
        ("20:27-20:30", "internal", "up", "4031.88", "1.89", None),
        ("20:54-20:57", "internal", "down", "4029.31", "1.11", None),
        ("21:30-21:33", "internal", "up", "4027.69", "1.54", None),
        ("22:03-22:06", "internal", "down", "4026.63", "1.29", None)]


def _case_series():
    from bots.tradegenome_sentinel.live.feed import LIVE_DIR, LiveCache
    from bots.tradegenome_sentinel.live.source import candle_bar
    need = [LIVE_DIR / f"2026-10-{d:02d}.jsonl" for d in range(13, 27)]
    if not all(p.exists() for p in need):
        pytest.skip("recorded XAU-USDT live 1M candles 2026-10-13 .. 2026-10-26 not present on this machine")
    candles, _ = LiveCache().load()
    m1 = {b.opened_at: b for b in (candle_bar(c) for c in candles.values()) if CASE_START <= b.opened_at < CASE_CUT}
    with definition.active(definition.LQ05):
        return om.all_series(m1, CASE_CUT, CASE_START)[Timeframe.M3]


def _case_view(evs):
    f = lambda t: datetime.fromisoformat(t).astimezone(IST).strftime("%H:%M")
    out = []
    for r in evs:
        if r["label"] in BREAKS + (se2.INTERNAL,) and r["at_ms"] >= CASE_FROM.timestamp() * 1000 + 180_000:
            ratio = None if r["label"] != se2.INTERNAL else str((D(r["leg"]) / D(r["atr"])).quantize(D("0.01")))
            mark = "CH" if r["label"] == "CHoCH" else "i" if r.get("significance") == se2.SIGNIFICANT else None
            out.append((f"{f(r['formed_at'])}-{f(r['confirmed_at'])}", r["label"], r["direction"], r["ref_price"], ratio, mark))
    return out


def test_r18_owner_case_2026_10_26_xau_3m():
    s = _case_series()
    ev = rows(s)
    assert _case_view(ev) == CASE
    choch = next(r for r in ev if r["label"] == "CHoCH" and r["at_ms"] >= CASE_FROM.timestamp() * 1000)
    assert choch["transition"] == {"origin": "4034.01", "origin_opened_at": "2026-10-26T12:33:00+00:00",  # 18:03 IST
                                   "confirm": None, "confirm_opened_at": None}
    internal = [r for r in ev if r["label"] == se2.INTERNAL and r["at_ms"] > choch["at_ms"]]
    assert {(r["transition"]["origin"], r["transition"]["confirm"]) for r in internal} == {("4034.01", "3997.5")}
    # wick-only sweeps of the origin: 20:27 (high 4036, close 4032.27) and 20:33 (high 4034.6, close 4032.38) IST
    wick = [r for r in ev if r["label"] == "attempt" and r["ref_price"] == "4034.01"]
    assert [(r["formed_at"], r["state_after"]) for r in wick] == [("2026-10-26T14:57:00+00:00", [TRANSITION_DOWN]),
                                                                  ("2026-10-26T15:03:00+00:00", [TRANSITION_DOWN])]
    bar = {e.opened_at: (e.bar.high, e.bar.close) for e in s.entries}
    assert bar[datetime(2026, 10, 26, 14, 57, tzinfo=timezone.utc)] == (D("4036"), D("4032.27"))
    assert bar[datetime(2026, 10, 26, 15, 3, tzinfo=timezone.utc)] == (D("4034.6"), D("4032.38"))
    floor = [r for r in ev if r["label"] in ("attempt", "internal") and r["ref_price"] in ("4024.51", "4023.82")]
    assert [(r["label"], r["ref_price"]) for r in floor] == [("attempt", "4024.51")]  # wick-tested, never closed below
    assert not any(r["label"] in BREAKS for r in ev if r["at_ms"] > choch["at_ms"])  # no CH / BOS after the CH
    # struct-0.1 on the same input: the two questioned CH markers and the flips between them
    one = [(r["confirmed_at"][11:16], r["label"], r["qualifier"]) for r in (e.to_json() for e in se.classify(s))
           if r["label"] in BREAKS and r["at_ms"] > choch["at_ms"]]
    assert ("15:27", "CHoCH", None) in one and ("16:36", "CHoCH", None) in one  # 20:57 and 22:06 IST


def test_r18_thresholds_on_the_owner_case():
    s = _case_series()
    by_m = {m: [x[5] for x in _case_view(rows(s, m=D(m)))] for m in ("2.5", "2.75", "3.0")}
    assert by_m["2.75"] == ["CH", "i", None, None, None, None, None]
    assert by_m["2.5"] == ["CH", "i", "i", None, None, None, None]  # 20:06–20:09 (2.69) shows only at m = 2.5
    assert by_m["3.0"] == by_m["2.75"]
    assert structural(rows(s, m=D("2.5"))) == structural(rows(s, m=D("3.0")))


def test_r18_chronological_replay_of_the_owner_case_equals_batch_at_every_bar():
    s = _case_series()
    start = next(i for i, e in enumerate(s.entries) if e.opened_at >= CASE_FROM - timedelta(hours=1))
    r = ResumableTf("3M", False, False, events_v2=True, checkpoint_every=100)
    r.update(prefix(s, start))
    for n in range(start + 1, len(s.entries) + 1):  # bar by bar, as the live source receives them
        p = prefix(s, n)
        r.update(p)
        assert r.event_rows_v2 == rows(p), n
    assert _case_view(r.event_rows_v2) == CASE
