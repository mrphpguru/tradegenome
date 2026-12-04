"""doc 103 step 3: the live speed-ups (doc 96) stay exact under the NSE calendar. On two weeks of NSE-shaped minutes —
a holiday, stored pre-open minutes, a special Saturday with a break, a revised minute — every step of a live chain with
reuse equals the full calculation: zone series reuse + rejections (B1a / B1c), the live series reuse + finished
liquidity lifecycles (B3c) and the regime-0.2 resumable scanners (B3b)."""
from __future__ import annotations

from dataclasses import replace
from datetime import date, datetime, time, timedelta, timezone
from decimal import Decimal as D
from types import SimpleNamespace

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data import calendars
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.data.nse_calendar import IST, Day, NseCalendar
from bots.tradegenome_sentinel.facts import zones01_reject as zr, zones01_stream as zs
from bots.tradegenome_sentinel.facts.liquidity import LifecycleMemo, liquidity_facts
from bots.tradegenome_sentinel.facts.regime import REGIME_TFS, regime
from bots.tradegenome_sentinel.live.source import LIVE_DEFINITION, LiveSource, fact_dict, regime_dict
from bots.tradegenome_sentinel.state.resumable import ResumableTf

UTC = timezone.utc
N = (time(9, 15), time(15, 30))
DAYS = [date(2026, 4, 13) + timedelta(days=k) for k in range(12)]
HOLIDAY, SATURDAY = date(2026, 4, 14), date(2026, 4, 18)
ROWS = {d: Day(d.weekday() < 5 and d != HOLIDAY, *N) for d in DAYS}
ROWS[SATURDAY] = Day(True, time(9, 15), time(12, 30), True)
CATALOG = {"open": "09:15", "close": "15:30",
           "special_sessions": {"2026-04-18": {"name": "test DR Saturday", "open": "09:15", "close": "12:30",
                                               "breaks": [["10:00", "11:30"]]}}}
CAL = NseCalendar(ROWS, CATALOG)
START = datetime(2026, 4, 13, 9, 15, tzinfo=IST).astimezone(UTC)


def _m1() -> dict:
    """Session minutes of every trading day (a wandering price), plus stored pre-open minutes 09:00-09:08."""
    out, n, price = {}, 0, D(22000)
    for d in DAYS:
        t = datetime.combine(d, time(9, 0), IST).astimezone(UTC)
        stop = datetime.combine(d, time(15, 30), IST).astimezone(UTC)
        while t < stop:
            if CAL.closed(t) is None or (ROWS[d].trading and t.astimezone(IST).time() < time(9, 8)):
                n += 1
                step = D((n * 37) % 23 - 11) / 2
                price += step
                out[t] = Bar(Timeframe.M1, t, price, price + D(abs(step)) + 1, price - 1, price + step / 2, D(1))
            t += timedelta(minutes=1)
    return out


M1 = _m1()
TIMES = sorted(M1)


def _upto(m1: dict, k: int) -> dict:
    return {t: b for t, b in m1.items() if t <= TIMES[k]}


def test_zone_reuse_and_rejections_equal_the_full_evaluation_under_the_nse_calendar():
    with calendars.active(CAL):
        stream_all = zs.final(M1)
        reuse, steps = zs.SeriesReuse(), 0
        for k in range(len(TIMES) // 2, len(TIMES), 97):
            sub = zs.final(_upto(M1, k))
            T = TIMES[k] + timedelta(minutes=1)
            got, want = zs.evaluate(sub, T, START, reuse=reuse), zs.evaluate(sub, T, START)
            assert got == want, T
            assert zr.evaluate(sub, got, START, reuse) == zr.evaluate(sub, want, START), T
            steps += 1
        assert steps > 10 and reuse.reused > 5 and stream_all.arrivals


def test_live_series_reuse_lifecycle_memo_and_regime_scanners_equal_the_full_calculation_under_nse():
    stub = SimpleNamespace(_series_cache=None, history_start=START, _series_cut=None)
    memo = LifecycleMemo()
    scanners = {tf: ResumableTf(tf.label, False, True, to_regime=regime_dict) for tf in REGIME_TFS}
    revised_at = TIMES[len(TIMES) // 2 + 40]
    with calendars.active(CAL), definition.active(LIVE_DEFINITION):
        steps = 0
        for k in list(range(len(TIMES) // 2, len(TIMES), 89)) + [len(TIMES) - 1]:
            m1 = _upto(M1, k)
            if k > len(TIMES) // 2 + 300:  # a revised past minute, as a feed correction would bring
                b = m1[revised_at]
                m1 = {**m1, revised_at: replace(b, high=b.high + 3)}
            end = TIMES[k] + timedelta(minutes=1)
            series = LiveSource._series(stub, m1, end)
            full = LiveSource._series(SimpleNamespace(_series_cache=None, history_start=START, _series_cut=None), m1, end)
            for tf in series:
                assert series[tf].entries == full[tf].entries, (k, tf)
            memo.advance(stub._series_cut)
            assert [fact_dict(f) for f in liquidity_facts(series, memo=memo)] == \
                   [fact_dict(f) for f in liquidity_facts(full)], k
            for tf, rt in scanners.items():
                rt.update(series[tf])
                assert list(rt.regime_rows) == [regime_dict(r) for r in regime(full[tf], definition.regime_version())], (k, tf)
            steps += 1
    assert steps > 10 and memo.hits > 0
    h1 = full[Timeframe.H1].entries
    assert {e.opened_at.astimezone(IST).strftime("%H:%M") for e in h1} <= {"09:15", "10:15", "11:15", "12:15", "13:15",
                                                                             "14:15", "15:15"}
    assert not any(e.opened_at.astimezone(IST).date() == HOLIDAY for e in h1)
