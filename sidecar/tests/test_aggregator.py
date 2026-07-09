"""Unit tests for the OHLC aggregator (Step 4, Market Data v1 §5B).

Pins every frozen aggregation rule. Pure offline logic — no Neo, no WebSocket, no live session.
"""
from __future__ import annotations

from datetime import datetime, timedelta, timezone

from candle_aggregator import Candle, OhlcAggregator, Tick, floor_minute

UTC = timezone.utc


def _t(sec: float, ltp: float, cum=None, oi=None, inst="NIFTY", base=None) -> Tick:
    base = base or datetime(2026, 7, 6, 9, 15, 0, tzinfo=UTC)
    return Tick(instrument=inst, exchange_ts=base + timedelta(seconds=sec), ltp=ltp, cum_volume=cum, oi=oi)


def _drain(agg: OhlcAggregator) -> list[Candle]:
    return list(agg.flush_all())


def test_basic_ohlc_from_ordered_ticks():
    agg = OhlcAggregator()
    for s, p in [(0, 100), (10, 103), (20, 98), (59, 101)]:
        agg.add_tick(_t(s, p))
    (c,) = _drain(agg)
    assert (c.open, c.high, c.low, c.close) == (100, 103, 98, 101)
    assert c.ts == datetime(2026, 7, 6, 9, 15, tzinfo=UTC)
    assert c.granularity == "m1"


def test_out_of_order_ticks_use_exchange_ts_for_open_and_close():
    agg = OhlcAggregator()
    # arrive out of order; open must be the earliest-ts, close the latest-ts, not arrival order
    agg.add_tick(_t(30, 105))
    agg.add_tick(_t(5, 100))     # earliest ts -> open
    agg.add_tick(_t(58, 108))    # latest ts -> close
    agg.add_tick(_t(20, 90))     # lowest price
    (c,) = _drain(agg)
    assert c.open == 100
    assert c.close == 108
    assert c.high == 108
    assert c.low == 90


def test_volume_is_cumulative_delta_across_minutes():
    agg = OhlcAggregator()
    m0 = datetime(2026, 7, 6, 9, 15, tzinfo=UTC)
    agg.add_tick(Tick("CRUDE", m0 + timedelta(seconds=10), 100.0, cum_volume=500, oi=10))
    agg.add_tick(Tick("CRUDE", m0 + timedelta(seconds=50), 101.0, cum_volume=800, oi=12))
    agg.add_tick(Tick("CRUDE", m0 + timedelta(seconds=70), 102.0, cum_volume=1300, oi=15))  # minute 2
    candles = _drain(agg)
    assert candles[0].volume == 800    # first known minute -> baseline 0 -> cum at close
    assert candles[0].oi == 12         # oi of latest tick in the minute
    assert candles[1].volume == 500    # 1300 - 800
    assert candles[1].oi == 15


def test_index_spot_has_null_volume_and_oi():
    agg = OhlcAggregator()
    agg.add_tick(_t(0, 24000))         # no cum_volume / oi -> index
    agg.add_tick(_t(30, 24010))
    (c,) = _drain(agg)
    assert c.volume is None
    assert c.oi is None


def test_minute_closes_only_after_boundary_plus_grace():
    agg = OhlcAggregator(grace_seconds=2)
    base = datetime(2026, 7, 6, 9, 15, 0, tzinfo=UTC)
    agg.add_tick(_t(10, 100))
    # 09:16:01 -> minute end (09:16:00) reached but grace not elapsed -> nothing due
    assert list(agg.close_due(base + timedelta(seconds=61))) == []
    # 09:16:02 -> boundary + 2s grace -> minute finalizes
    due = list(agg.close_due(base + timedelta(seconds=62)))
    assert len(due) == 1 and due[0].close == 100


def test_late_tick_for_a_closed_minute_is_dropped_and_counted():
    agg = OhlcAggregator(grace_seconds=2)
    base = datetime(2026, 7, 6, 9, 15, 0, tzinfo=UTC)
    agg.add_tick(_t(10, 100))
    list(agg.close_due(base + timedelta(seconds=62)))   # finalize minute 09:15
    agg.add_tick(_t(20, 999))                            # belongs to the closed 09:15 minute
    assert agg.late_ticks == 1
    assert _drain(agg) == []                             # nothing new buffered


def test_multiple_instruments_are_isolated():
    agg = OhlcAggregator()
    agg.add_tick(_t(0, 100, inst="NIFTY"))
    agg.add_tick(_t(0, 200, inst="BANKNIFTY"))
    agg.add_tick(_t(30, 110, inst="NIFTY"))
    candles = {c.instrument: c for c in _drain(agg)}
    assert candles["NIFTY"].close == 110
    assert candles["BANKNIFTY"].close == 200


def test_seed_prev_cum_restores_volume_baseline_after_restart():
    agg = OhlcAggregator()
    # simulate restart mid-day: last closed minute's cum was 5000
    agg.seed_prev_cum("CRUDE", 5000)
    m = datetime(2026, 7, 6, 12, 0, tzinfo=UTC)
    agg.add_tick(Tick("CRUDE", m + timedelta(seconds=30), 100.0, cum_volume=5200, oi=9))
    (c,) = _drain(agg)
    assert c.volume == 200      # 5200 - 5000, not the full-day 5200


def test_floor_minute_truncates_seconds_and_micros():
    assert floor_minute(datetime(2026, 7, 6, 9, 15, 59, 999999, tzinfo=UTC)) == datetime(
        2026, 7, 6, 9, 15, tzinfo=UTC
    )
