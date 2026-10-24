"""Execution-refinement preparation (24_EXECUTION_REFINEMENT_DESIGN.md): the market-structure contract for 1M / 3M / 5M.
No production code is changed by this file.

Proved today against the EXISTING detector (state/swings.py k = 2, state/structure.py; 01_DEFINITIONS.md §1.1 / §1.3)
on 1M and 3M series:
  · swing confirmation at the close of pivot + k, never earlier (no look-ahead), tie rules;
  · a wick beyond, or a close exactly at, a reference is not a break; a strictly-beyond close is, stamped at that close;
  · a broken reference is consumed (no duplicate break) until a newer swing confirms;
  · an invalid entry resets state and references; a 3M bucket missing one 1M minute is invalid;
  · 3M bars are built only from complete, epoch-aligned 1M minutes; buckets wholly in a closed window are omitted;
  · duplicate / conflicting / misaligned / unfinished 1M rows are excluded at load;
  · the worked example's break sequence and states (BOS, CHoCH, transition confirmed, failed CHoCH);
  · production equals an independent re-implementation of §1.1 / §1.3 on irregular 1M and 3M data;
  · point-in-time: events on truncated data equal the full-history events up to the cut (historical / live parity).
Pending (skipped with a PENDING reason until built — never a pass): the proposed event classifier with MSS, wick
attempts and failed breaks, provisional swings, and the entry / exit timeframe selector."""
from __future__ import annotations

import importlib.util
from datetime import datetime, timedelta
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.aggregate import aggregate
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.data.loader import (CONFLICTING, DUPLICATE, MISALIGNED, UNFINISHED, parse_rows)
from bots.tradegenome_sentinel.data.session_series import Entry, SessionSeries
from bots.tradegenome_sentinel.state.indicators import segments
from bots.tradegenome_sentinel.state.structure import (ALL, AMBIGUOUS, BEARISH, BULLISH, DOWN, DOWN_BREAK, RESET,
                                                       TRANSITION_DOWN, TRANSITION_UP, UP, UP_BREAK, structure)
from bots.tradegenome_sentinel.state.swings import HIGH, LOW, swings
from bots.tradegenome_sentinel.tests.test_sentinel_facts import M, noisy, series_from, utc

D = Decimal
T0 = utc(2026, 4, 14, 8, 0)  # Tuesday, open market


def m1_series(rows, start=T0, invalid_at=()):
    """1M entries from (open, high, low, close); indexes in `invalid_at` become INVALID entries."""
    out = []
    for i, r in enumerate(rows):
        t = start + M * i
        bar = None if i in invalid_at else Bar(Timeframe.M1, t, *(D(str(x)) for x in r), D(1))
        out.append(Entry(Timeframe.M1, t, bar))
    return SessionSeries(Timeframe.M1, out)


def zig(pivots, per=3, start=T0):
    """Bars walking linearly between pivot closes; open = previous close, wick 0.1 beyond the body."""
    closes = [D(pivots[0])]
    for a, b in zip(pivots, pivots[1:]):
        closes += [D(a) + (D(b) - D(a)) * k / per for k in range(1, per + 1)]
    rows, prev = [], closes[0]
    for c in closes:
        rows.append((prev, max(prev, c) + D("0.1"), min(prev, c) - D("0.1"), c))
        prev = c
    return m1_series(rows, start)


def hm(t: datetime) -> str:
    return t.strftime("%H:%M")


# A swing high at b2 (105), confirmed at b4's close; b5 wicks beyond, b6 closes AT 105, b7 closes beyond; b8 above again.
WICK_PATH = [(100, 101, 99, 100), (100, 102, "99.5", 101), (101, 105, 100, 104), (104, "104.5", 102, 103),
             (103, 104, 101, 102), (102, 106, "101.5", "104.9"), ("104.9", "105.5", 104, 105),
             (105, 106, "104.8", "105.01"), ("105.01", 107, 105, "106.5")]

# Worked example (24_… §C): HH/HL up-leg, then a lower low, a lower-low continuation, a counter break and its failure.
WORKED_PIVOTS = [100, 110, 105, 115, 108, 118, 104, 112, 100, 109, 103, 113, 99]
WORKED_EVENTS = [  # (break bar close, kind, states after, broken reference pivot) — verified on the production detector
    ("08:09", UP, {BULLISH, TRANSITION_UP}, "08:04"),
    ("08:16", UP, {BULLISH}, "08:10"),
    ("08:19", DOWN, {TRANSITION_DOWN}, "08:13"),
    ("08:25", DOWN, {BEARISH}, "08:19"),
    ("08:33", UP, {TRANSITION_UP}, "08:28"),
    ("08:37", DOWN, {BEARISH}, "08:31"),
]
# The proposed labels for the same breaks (§C table; MSS = the transition-confirming BOS, owner decision D-2).
WORKED_LABELS = [("08:09", "BOS", "up", "initial"), ("08:16", "BOS", "up", None), ("08:19", "CHoCH", "down", None),
                 ("08:25", "MSS", "down", "transition_confirmed"), ("08:33", "CHoCH", "up", None),
                 ("08:37", "BOS", "down", "failed_choch")]


# ---- swings -----------------------------------------------------------------------------------------------------

def test_a_swing_is_confirmed_at_the_close_of_pivot_plus_k_and_never_earlier():
    s = m1_series(WICK_PATH)
    highs = [w for w in swings(s) if w.kind == HIGH]
    assert [(hm(w.opened_at), w.price, hm(w.confirmed_at)) for w in highs][0] == ("08:02", D(105), "08:05")
    early = m1_series(WICK_PATH[:4])  # data up to b3: the b2 pivot cannot be known yet
    assert not [w for w in swings(early) if w.opened_at == T0 + M * 2]


def test_swing_tie_rules_equal_left_counts_equal_right_does_not():
    left_tie = m1_series([(1, 5, 1, 1), (1, 5, 1, 1), (1, 5, 1, 1), (1, 4, 1, 1), (1, 3, 1, 1)])
    assert [w.opened_at for w in swings(left_tie) if w.kind == HIGH] == [T0 + M * 2]
    right_tie = m1_series([(1, 3, 1, 1), (1, 4, 1, 1), (1, 5, 1, 1), (1, 5, 1, 1), (1, 3, 1, 1)])
    assert T0 + M * 2 not in [w.opened_at for w in swings(right_tie) if w.kind == HIGH]


# ---- breaks -----------------------------------------------------------------------------------------------------

def test_wick_beyond_or_close_at_the_level_is_not_a_break_close_beyond_is():
    ev = [e for e in structure(m1_series(WICK_PATH)).events if e.kind in (UP, DOWN)]
    assert [(e.kind, hm(e.at), hm(e.ref)) for e in ev] == [(UP, "08:08", "08:02")]  # b7 closes 105.01 > 105


def test_a_broken_reference_is_consumed_no_duplicate_break():
    ev = structure(m1_series(WICK_PATH)).events
    assert sum(1 for e in ev if e.kind == UP) == 1  # b8 closes above 105 again: no second break


def test_false_breakout_back_inside_records_nothing_today():
    rows = WICK_PATH[:8] + [("105.01", "105.2", 103, "103.5"), ("103.5", 104, 102, "102.5")]  # back below 105
    ev = [e for e in structure(m1_series(rows)).events if e.kind in (UP, DOWN)]
    assert [(e.kind, hm(e.at)) for e in ev] == [(UP, "08:08")]  # no failed-break event exists (proposed, pending)


def test_an_invalid_entry_resets_state_and_references():
    rows = WICK_PATH[:5] + [(102, 103, 101, 102)] + [(102, 106, 102, "105.5")]
    tl = structure(m1_series(rows, invalid_at=(5,)))
    assert [e.kind for e in tl.events] == [RESET]  # b6 closes above the old 105 reference: not a break
    assert tl.events[0].states == ALL


def test_worked_example_break_sequence_and_states():
    tl = structure(zig(WORKED_PIVOTS))
    got = [(hm(e.at), e.kind, set(e.states), hm(e.ref)) for e in tl.events if e.kind in (UP, DOWN)]
    assert got == [(a, k, s, r) for a, k, s, r in WORKED_EVENTS]


# ---- 3M from 1M, sessions, load hygiene --------------------------------------------------------------------------

def test_3m_bars_are_built_only_from_complete_aligned_1m_minutes():
    m1 = {T0 + M * i: Bar(Timeframe.M1, T0 + M * i, D(10 + i), D(20 + i), D(i), D(11 + i), D(1)) for i in range(6)}
    a = aggregate(m1, Timeframe.M3)
    b = a.bars[T0]
    assert (b.open, b.high, b.low, b.close, b.volume) == (D(10), D(22), D(0), D(13), D(3))
    assert sorted(a.bars) == [T0, T0 + M * 3]
    holed = {t: v for t, v in m1.items() if t != T0 + M * 4}
    a2 = aggregate(holed, Timeframe.M3)
    assert sorted(a2.bars) == [T0] and [i.opened_at for i in a2.incomplete] == [T0 + M * 3]


def test_a_3m_bucket_missing_one_minute_is_an_invalid_entry_that_resets_structure():
    start, end = utc(2026, 4, 14, 6, 0), utc(2026, 4, 14, 12, 0)
    data = noisy(start, end)
    hole = utc(2026, 4, 14, 9, 4)
    with definition.active(definition.LQ05):
        s = series_from({t: b for t, b in data.items() if t != hole}, start, end)[Timeframe.M3]
    bad = [e for e in s.entries if not e.valid]
    assert [e.opened_at for e in bad] == [utc(2026, 4, 14, 9, 3)]
    assert any(e.kind == RESET and e.at == bad[0].closes_at for e in structure(s).events)


def test_3m_buckets_wholly_in_the_daily_break_are_omitted():
    start, end = utc(2026, 4, 14, 19, 0), utc(2026, 4, 14, 23, 0)  # 17:00–18:00 New York (EDT) = 21:00–22:00 UTC
    with definition.active(definition.LQ05):
        s = series_from(noisy(start, end), start, end)[Timeframe.M3]
    opens = [e.opened_at for e in s.entries]
    assert not [t for t in opens if utc(2026, 4, 14, 21, 0) <= t < utc(2026, 4, 14, 22, 0)]
    assert utc(2026, 4, 14, 20, 57) in opens and utc(2026, 4, 14, 22, 0) in opens


def test_bad_1m_rows_are_excluded_at_load():
    ms = lambda t: int(t.timestamp() * 1000)
    row = lambda t, c="100": {"time": ms(t), "open": "100", "high": "101", "low": "99", "close": c, "volume": "1"}
    rows = [row(T0), row(T0), row(T0 + M), row(T0 + M, "100.5"), {**row(T0 + M * 2), "time": ms(T0 + M * 2) + 500},
            row(T0 + M * 3)]
    s = parse_rows(rows, Timeframe.M1, as_of=T0 + M * 3 + timedelta(seconds=30))
    kinds = sorted(i.kind for i in s.issues)
    assert kinds == sorted([DUPLICATE, CONFLICTING, MISALIGNED, UNFINISHED])
    assert sorted(s.bars) == [T0]  # conflicting, misaligned and unfinished minutes never reach a reader


# ---- conformance with an independent reading of §1.1 / §1.3 -----------------------------------------------------

def spec_swings(series, k=2):
    out = []
    for run in segments(series):
        for i in range(k, len(run) - k):
            b, left, right = run[i].bar, run[i - k:i], run[i + 1:i + k + 1]
            if all(b.high >= x.bar.high for x in left) and all(b.high > x.bar.high for x in right):
                out.append((HIGH, run[i].opened_at, b.high, run[i + k].closes_at))
            if all(b.low <= x.bar.low for x in left) and all(b.low < x.bar.low for x in right):
                out.append((LOW, run[i].opened_at, b.low, run[i + k].closes_at))
    return sorted(out, key=lambda s: (s[3], s[1], s[0]))


def spec_breaks(series):
    """§1.3 read literally: references = the most recent confirmed swing of each side inside the current run,
    confirmed before the tested bar closes, consumed when broken; strict close beyond; invalid entry = reset."""
    sw = spec_swings(series)
    out, states, run_start = [], ALL, None
    ref = {HIGH: None, LOW: None}
    consumed = set()
    for e in series.entries:
        if not e.valid:
            states, ref, run_start, consumed = ALL, {HIGH: None, LOW: None}, None, set()
            out.append((e.closes_at, RESET, states))
            continue
        run_start = run_start or e.opened_at
        for kind in (HIGH, LOW):
            known = [s for s in sw if s[0] == kind and s[3] < e.closes_at and s[1] >= run_start]
            ref[kind] = known[-1] if known else None
        h = ref[HIGH] if ref[HIGH] and ref[HIGH] not in consumed else None
        lo = ref[LOW] if ref[LOW] and ref[LOW] not in consumed else None
        up, down = h is not None and e.bar.close > h[2], lo is not None and e.bar.close < lo[2]
        if up and down:
            states = ALL
            consumed |= {h, lo}
            out.append((e.closes_at, AMBIGUOUS, states))
        elif up:
            states = frozenset(UP_BREAK[s] for s in states)
            consumed.add(h)
            out.append((e.closes_at, UP, states))
        elif down:
            states = frozenset(DOWN_BREAK[s] for s in states)
            consumed.add(lo)
            out.append((e.closes_at, DOWN, states))
    return out


@pytest.mark.parametrize("tf", [Timeframe.M1, Timeframe.M3])
def test_production_matches_an_independent_reading_of_the_definitions(tf):
    start, end = utc(2026, 4, 13, 0, 0), utc(2026, 4, 15, 0, 0)
    with definition.active(definition.LQ05):
        s = series_from(noisy(start, end), start, end)[tf]
    prod_sw = [(w.kind, w.opened_at, w.price, w.confirmed_at) for w in swings(s)]
    assert prod_sw == spec_swings(s) and len(prod_sw) > 100
    prod = [(e.at, e.kind, e.states) for e in structure(s).events]
    assert prod == spec_breaks(s) and sum(1 for x in prod if x[1] in (UP, DOWN)) > 50


@pytest.mark.parametrize("tf", [Timeframe.M1, Timeframe.M3])
def test_point_in_time_events_equal_full_history_up_to_the_cut(tf):
    start, end = utc(2026, 4, 13, 0, 0), utc(2026, 4, 15, 0, 0)
    data = noisy(start, end)
    with definition.active(definition.LQ05):
        full = structure(series_from(data, start, end)[tf]).events
        for cut in (utc(2026, 4, 13, 9, 7), utc(2026, 4, 14, 3, 0), utc(2026, 4, 14, 16, 41)):
            short = structure(series_from({t: b for t, b in data.items() if t + M <= cut}, start, cut)[tf]).events
            assert [e for e in full if e.at <= cut] == short, (tf, cut)


# ---- implemented components (skip only if the module is absent, e.g. an older checkout) -------------------------

def _pending(module: str, ref: str):
    if importlib.util.find_spec(module) is None:
        pytest.skip(f"PENDING: {module} not implemented ({ref})")
    return importlib.import_module(module)


def test_event_classifier_labels_the_worked_example():
    ev = _pending("bots.tradegenome_sentinel.state.structure_events", "24_EXECUTION_REFINEMENT_DESIGN.md §C, D-2")
    got = [(hm(x.confirmed_at), x.label, x.direction, x.qualifier) for x in ev.classify(zig(WORKED_PIVOTS))
           if x.label in ("BOS", "CHoCH", "MSS")]
    assert got == WORKED_LABELS


def test_wick_attempts_exact_level_closes_and_failed_breaks():
    ev = _pending("bots.tradegenome_sentinel.state.structure_events", "24_EXECUTION_REFINEMENT_DESIGN.md §C.4–C.5")
    rows = WICK_PATH[:8] + [("105.01", "105.2", 103, "103.5")]
    got = [(hm(x.confirmed_at), x.label) for x in ev.classify(m1_series(rows))
           if x.label in ("attempt", "close_at_level", "break_failed")]
    # D-4: wick attempts and exact-level closes are recorded separately; neither is a break
    assert got == [("08:06", "attempt"), ("08:07", "close_at_level"), ("08:09", "break_failed")]


def test_provisional_swings_are_never_confirmed_events():
    ev = _pending("bots.tradegenome_sentinel.state.structure_events", "24_EXECUTION_REFINEMENT_DESIGN.md §C.1")
    prov = ev.provisional_swings(m1_series(WICK_PATH[:4]))
    assert prov and all(p.status == "provisional" for p in prov)
    assert not [x for x in ev.classify(m1_series(WICK_PATH[:4])) if x.status == "confirmed"]


def test_execution_timeframe_selector():
    sel = _pending("bots.tradegenome_sentinel.execution_selector", "24_EXECUTION_REFINEMENT_DESIGN.md §E, D-3")
    assert sel.ENTRY_TFS == ("1M", "3M", "5M", "15M") and sel.EXIT_TFS == ("1M", "3M", "5M", "15M")  # D-3a: 15M entry
    with pytest.raises(ValueError):
        sel.Selection(entry="30M", exit="5M", style="intraday")
    assert sel.Selection(entry="15M", exit="15M", style="swing").warnings == ()
    assert sel.Selection(entry="15M", exit="5M", style="swing").warnings == ("exit timeframe finer than entry timeframe",)
    assert sel.PRIMARY_ALIGNMENT == ("4H", "1H", "15M")
