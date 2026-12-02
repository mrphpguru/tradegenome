"""doc 96 B1a: the live zone evaluation keeps the previous series history (zones01_stream.SeriesReuse). It must be
exact: at every step of a live-like chain (new minutes, late arrivals, a missing minute, a revised bar, a removed
minute, T going back) the evaluation with reuse equals the full evaluation, row for row."""
from __future__ import annotations

from dataclasses import replace
from datetime import timedelta
from decimal import Decimal as D

from bots.tradegenome_sentinel.facts import zones01 as z, zones01_stream as zs
from bots.tradegenome_sentinel.tests.test_sentinel_facts import noisy, utc
from bots.tradegenome_sentinel.tests.test_sentinel_zones01_stream import at_deadline, delayed

START, END = utc(2026, 4, 13, 0, 0), utc(2026, 4, 16, 0, 0)  # Monday to Thursday 00:00 UTC
DATA = noisy(START, END)
MIN = timedelta(minutes=1)


def _same(stream: zs.Stream, T, reuse: zs.SeriesReuse) -> None:
    got = zs.evaluate(stream, T, START, reuse=reuse)
    want = zs.evaluate(stream, T, START)
    assert got == want, T


def _chain(stream: zs.Stream, first, last, step: timedelta, reuse: zs.SeriesReuse) -> None:
    T = first
    while T <= last:
        _same(stream, T, reuse)
        T += step


def test_every_step_of_a_live_chain_with_late_and_missing_minutes_equals_the_full_evaluation():
    late = utc(2026, 4, 14, 14, 7)      # arrives 10 min late (inside its deadline)
    lost = utc(2026, 4, 15, 9, 31)      # never arrives (a hole: z_gap at its deadline)
    late2 = utc(2026, 4, 15, 15, 2)     # arrives at its deadline
    stream = delayed(DATA, {late: timedelta(minutes=10), lost: None, late2: at_deadline(late2)})
    reuse = zs.SeriesReuse()
    _chain(stream, utc(2026, 4, 14, 12, 0), END, timedelta(minutes=11), reuse)
    _chain(stream, END - timedelta(minutes=40), END, MIN, zs.SeriesReuse())  # minute by minute at the end
    assert reuse.reused > 100 and reuse.full == 1


def test_a_revised_bar_rebuilds_from_its_4h_bucket_and_still_equals_the_full_evaluation():
    reuse = zs.SeriesReuse()
    T1 = utc(2026, 4, 15, 12, 0)
    _same(delayed(DATA, {}), T1, reuse)
    t = utc(2026, 4, 15, 10, 17)
    b = DATA[t]
    revised = {**DATA, t: replace(b, high=b.high + D("0.37"), close=b.close + D("0.11"))}
    _same(delayed(revised, {}), T1 + timedelta(minutes=5), reuse)
    assert reuse.reused == 1


def test_a_removed_minute_or_an_earlier_T_rebuilds_everything():
    reuse = zs.SeriesReuse()
    T1 = utc(2026, 4, 15, 12, 0)
    _same(delayed(DATA, {}), T1, reuse)
    gone = utc(2026, 4, 15, 8, 3)
    _same(delayed(DATA, {gone: None}), T1 + MIN, reuse)          # a minute that was there is gone
    _same(delayed(DATA, {gone: None}), T1 - timedelta(hours=3), reuse)  # T moved back
    assert reuse.full == 3 and reuse.reused == 0


def test_a_change_inside_the_first_4h_bucket_rebuilds_everything():
    reuse = zs.SeriesReuse()
    _same(delayed(DATA, {}), utc(2026, 4, 13, 12, 0), reuse)
    t = START + timedelta(minutes=30)
    revised = {**DATA, t: replace(DATA[t], low=DATA[t].low - D("0.5"))}
    _same(delayed(revised, {}), utc(2026, 4, 13, 12, 1), reuse)
    assert reuse.full == 2


def test_without_reuse_the_evaluation_is_unchanged():
    stream = delayed(DATA, {})
    T = utc(2026, 4, 15, 12, 0)
    assert zs.evaluate(stream, T, START) == zs.evaluate(stream, T, START, z.ZONE_TFS, None)
