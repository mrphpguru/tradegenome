"""E-2 (29_PHASE1_CLOSURE_RECONCILIATION.md §5; doc 23 T-10): regime-0.3 5M and 30M are prefix / truncation invariant.

The rows of a build over 1M history truncated at any instant `cut` equal, field for field, the rows of the full build
confirmed at or before `cut`; and replacing every candle after `cut` with different prices changes no row confirmed
at or before `cut`. Uses the approved implementation unchanged (facts/regime.regime with REGIME_03, the session series
builder, observer_mtf.series_m30); nothing here alters a definition or a snapshot.
"""
from __future__ import annotations

from datetime import datetime, timedelta
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel import definition, observer_mtf
from bots.tradegenome_sentinel.data.aggregate import aggregate
from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import build
from bots.tradegenome_sentinel.facts.regime import REGIME_03, REGIME_03_TFS, regime
from bots.tradegenome_sentinel.tests.test_sentinel_facts import noisy, utc

M = timedelta(minutes=1)
TFS = (Timeframe.M5, Timeframe.M30)
START, END = utc(2026, 4, 6, 0, 0), utc(2026, 4, 17, 0, 0)  # Mon → Fri: daily breaks and the 04-10/12 weekend
CUTS = (
    utc(2026, 4, 9, 13, 17),   # inside a 5M and a 30M bucket
    utc(2026, 4, 9, 14, 0),    # exactly on a 30M boundary
    utc(2026, 4, 9, 21, 30),   # inside the daily break (21:00–22:00 UTC, EDT)
    utc(2026, 4, 11, 12, 0),   # weekend
    utc(2026, 4, 12, 22, 7),   # minutes after the Sunday reopen
    utc(2026, 4, 15, 10, 44),
)


def ms(t: datetime) -> int:
    return int(t.timestamp() * 1000)


def rows(m1: dict, end: datetime, start: datetime = START) -> dict[str, list[dict]]:
    """regime-0.3 rows of 5M and 30M from 1M minutes opening before `end` (the approved builders, unchanged)."""
    m1 = {t: b for t, b in m1.items() if t < end}
    with definition.active(definition.LQ05):
        series = {Timeframe.M5: build(Timeframe.M5, m1, {Timeframe.M5: aggregate(m1, Timeframe.M5)}, end, start=start),
                  Timeframe.M30: observer_mtf.series_m30(m1, end, start)}
        return {tf.label: [observer_mtf.regime_row(r) for r in regime(series[tf], REGIME_03)] for tf in TFS}


def upto(out: dict[str, list[dict]], cut: datetime) -> dict[str, list[dict]]:
    return {tf: [r for r in rs if r["at_ms"] <= ms(cut)] for tf, rs in out.items()}


def altered_future(m1: dict, cut: datetime) -> dict:
    """Every minute opening at/after `cut` replaced by a different, strongly trending path (same calendar)."""
    out, k = {}, 0
    for t, b in sorted(m1.items()):
        if t < cut:
            out[t] = b
            continue
        k += 1
        o = b.open + Decimal(k) * Decimal("0.7")
        c = o + Decimal("0.9")
        out[t] = Bar(Timeframe.M1, t, o, c + Decimal("0.4"), o - Decimal("0.4"), c, b.volume)
    return out


@pytest.fixture(scope="module")
def data():
    return noisy(START, END)


@pytest.fixture(scope="module")
def full(data):
    return rows(data, END)


def test_both_timeframes_are_in_the_approved_regime_03_coverage_and_the_fixture_is_not_trivial(full):
    assert set(TFS) <= set(REGIME_03_TFS)
    for tf, rs in full.items():
        assert len(rs) > 100, tf
        assert len({r["label"] for r in rs}) >= 2, tf  # a constant label could not show a dependence on the future
        assert any(r["atr"] is not None for r in rs), tf


@pytest.mark.parametrize("cut", CUTS, ids=[c.strftime("%m%d_%H%M") for c in CUTS])
def test_a_build_truncated_at_any_instant_equals_the_full_build_up_to_it(data, full, cut):
    prefix = rows(data, cut)
    assert prefix == upto(full, cut)  # every row and field, exact ATR, nothing extra (no unfinished bucket)
    assert all(r["at_ms"] <= ms(cut) for rs in prefix.values() for r in rs)


@pytest.mark.parametrize("cut", CUTS, ids=[c.strftime("%m%d_%H%M") for c in CUTS])
def test_future_candles_cannot_alter_labels_confirmed_before_them(data, full, cut):
    changed = rows(altered_future(data, cut), END)
    assert upto(changed, cut) == upto(full, cut)
    # sensitivity: the substituted future does change the rows after the cut, so equality above is not vacuous
    after = lambda out: {tf: [r for r in rs if r["at_ms"] > ms(cut)] for tf, rs in out.items()}  # noqa: E731
    assert after(changed) != after(full)


def test_every_instant_of_one_day_is_prefix_invariant_for_30m(data, full):
    """Minute-by-minute over one UTC day (1,440 cut points, the daily break included) for 30M, the slower timeframe."""
    day = utc(2026, 4, 14, 0, 0)
    m1 = {t: b for t, b in data.items() if t < day + timedelta(days=1)}
    with definition.active(definition.LQ05):
        ref = [observer_mtf.regime_row(r) for r in regime(observer_mtf.series_m30(m1, day + timedelta(days=1), START), REGIME_03)]
        t = day
        while t < day + timedelta(days=1):
            t += M
            got = [observer_mtf.regime_row(r) for r in regime(observer_mtf.series_m30(m1, t, START), REGIME_03)]
            assert got == [r for r in ref if r["at_ms"] <= ms(t)], t


# ---- real data: development period only (validation / holdout stay sealed) ------------------------------------------

DEV_FROM = datetime.fromisoformat("2026-02-19T00:00:00+05:30").astimezone(UTC)
DEV_TO = datetime.fromisoformat("2026-06-24T00:00:00+05:30").astimezone(UTC)
REAL_CUTS = (utc(2026, 3, 10, 13, 37), utc(2026, 4, 30, 21, 0), utc(2026, 5, 15, 20, 59), utc(2026, 6, 19, 8, 13))


@pytest.fixture(scope="module")
def real():
    from bots.tradegenome_sentinel.data import gate
    from bots.tradegenome_sentinel.data.loader import load_cache
    if not gate.CACHE_1M.exists():
        pytest.skip("the gated cache is not on this machine")
    raw = load_cache(gate.CACHE_1M, Timeframe.M1)
    from bots.tradegenome_sentinel.data.session_series import HISTORY_START
    m1 = {t: b for t, b in raw.bars.items() if t < DEV_TO}
    return m1, HISTORY_START, rows(m1, DEV_TO, HISTORY_START)


@pytest.mark.parametrize("cut", REAL_CUTS, ids=[c.strftime("%m%d_%H%M") for c in REAL_CUTS])
def test_real_development_data_is_prefix_invariant(real, cut):
    assert DEV_FROM < cut < DEV_TO
    m1, start, full_real = real
    assert rows(m1, cut, start) == upto(full_real, cut)
