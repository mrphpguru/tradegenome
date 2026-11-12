"""Regime v0 — `regime-0.1` (05_OBSERVER_FACTS_V0.md) and `regime-0.2` (01_DEFINITIONS_LQ_0_5.md §3; descriptive). One label per closed
session bar of 15M / 1H / 4H, known at that bar's close. Not a forecast and not a trade input yet.

  structure   the lq-0.2 structure state if known (state/structure.py), else unknown
  ranging     no structure break in the last RANGE_BARS session bars AND the close inside the latest confirmed swing
              high / low of the current run
  label       unknown (state not known) | ranging | trending_up (BULLISH) | trending_down (BEARISH)
              | transition_up | transition_down
  regime-0.2  ranging also when the last RANGE_BARS bars of the run hold at least one up AND one down structure break
              and the net move (|close − open of the first window bar|) is at most TWO_WAY_ATR × ATR through this
              bar (O-3: sideways markets alternate transition_up / transition_down)
  volatility  ATR(14) through this bar vs the previous VOL_LOOKBACK ATR values of the same run:
              compression (below the 20th percentile) | expansion (above the 80th) | normal | unknown (too few)
  regime-0.3  regime-0.2's rules unchanged, over REGIME_03_TFS (5M / 15M / 30M / 1H / 4H) for the viewer's
              multi-timeframe context (24_EXECUTION_REFINEMENT_DESIGN.md). Its 4H / 1H / 15M rows equal regime-0.2's
              exactly. The engine and every evidence path keep REGIME_TFS / regime-0.2.
  regime-0.4  regime-0.2's rules unchanged, over REGIME_04_TFS (1M / 3M) plus 1D, the CME trading day of data/daily.py
              (72_MTF_BIAS_DAILY_AND_TRADER_VIEW.md, owner decision 2026-11-12): display rows served BESIDE regime-0.3
              (observer_mtf `regime_x`), never inside it — regime-0.3's rows, artifact, loader and checks are unchanged.
"""
from __future__ import annotations

import bisect
from dataclasses import dataclass
from datetime import datetime
from decimal import Decimal

from bots.tradegenome_sentinel.data.bars import Timeframe
from bots.tradegenome_sentinel.data.session_series import SessionSeries
from bots.tradegenome_sentinel.state.indicators import atr_through, segments
from bots.tradegenome_sentinel.state.structure import (
    DOWN,
    UP,
    BEARISH,
    BULLISH,
    RESET,
    TRANSITION_DOWN,
    TRANSITION_UP,
    structure,
)
from bots.tradegenome_sentinel.state.swings import HIGH, swings

REGIME_01, REGIME_02, REGIME_03, REGIME_04 = "regime-0.1", "regime-0.2", "regime-0.3", "regime-0.4"
VERSION = REGIME_01
TWO_WAY_ATR = Decimal("1.5")
REGIME_TFS = (Timeframe.M15, Timeframe.H1, Timeframe.H4)
REGIME_03_TFS = (Timeframe.M5, Timeframe.M15, Timeframe.M30, Timeframe.H1, Timeframe.H4)  # 1D deferred (B-1)
REGIME_04_TFS = (Timeframe.M1, Timeframe.M3)  # + "1D" (data/daily.py), which is not a Timeframe
RANGE_BARS, VOL_LOOKBACK, LOW_PCT, HIGH_PCT = 20, 100, Decimal("0.20"), Decimal("0.80")
LABEL = {BULLISH: "trending_up", BEARISH: "trending_down", TRANSITION_UP: "transition_up",
         TRANSITION_DOWN: "transition_down"}


@dataclass(frozen=True)
class RegimeRow:
    tf: str
    opened_at: datetime
    at: datetime  # bar close = when the label became knowable
    label: str
    structure: str
    volatility: str
    atr: Decimal | None


def regime(series: SessionSeries, version: str = REGIME_01) -> list[RegimeRow]:
    if version not in (REGIME_01, REGIME_02, REGIME_03, REGIME_04):
        raise ValueError(f"unknown regime version {version!r}")
    rules = REGIME_02 if version in (REGIME_03, REGIME_04) else version
    timeline = structure(series)
    breaks = [e.at for e in timeline.events if e.kind != RESET]
    ups = [e.at for e in timeline.events if e.kind == UP]
    downs = [e.at for e in timeline.events if e.kind == DOWN]
    sw = swings(series)
    atr = atr_through(series)
    run_of = {}
    for n, run in enumerate(segments(series)):
        for e in run:
            run_of[e.opened_at] = n
    history: dict[int, list[Decimal]] = {}
    out = []
    j, last_high, last_low = 0, {}, {}  # latest confirmed swing high / low per run, advanced in time order
    for i, e in enumerate(series.entries):
        if not e.valid:
            continue
        t = e.closes_at
        while j < len(sw) and sw[j].confirmed_at <= t:
            r = run_of.get(sw[j].opened_at)
            (last_high if sw[j].kind == HIGH else last_low)[r] = sw[j].price
            j += 1
        known = timeline.known_at(t)
        a = atr.get(t)
        prior = history.setdefault(run_of[e.opened_at], [])
        if a is None or len(prior) < VOL_LOOKBACK:
            vol = "unknown"
        else:
            window = sorted(prior[-VOL_LOOKBACK:])
            rank = Decimal(bisect.bisect_left(window, a)) / VOL_LOOKBACK
            vol = "compression" if rank < LOW_PCT else "expansion" if rank > HIGH_PCT else "normal"
        if a is not None:
            prior.append(a)
        if known is None:
            label = "unknown"
        else:
            lookback_start = series.entries[max(0, i - RANGE_BARS + 1)].opened_at
            recent_break = bisect.bisect_right(breaks, t) > bisect.bisect_right(breaks, lookback_start)
            run = run_of[e.opened_at]
            hi, lo = last_high.get(run), last_low.get(run)
            inside = hi is not None and lo is not None and lo <= e.bar.close <= hi
            ranging = not recent_break and inside
            if not ranging and rules == REGIME_02 and a is not None and i >= RANGE_BARS - 1:
                first = series.entries[i - RANGE_BARS + 1]
                if first.valid and run_of.get(first.opened_at) == run:
                    n_up = bisect.bisect_right(ups, t) - bisect.bisect_right(ups, first.opened_at)
                    n_down = bisect.bisect_right(downs, t) - bisect.bisect_right(downs, first.opened_at)
                    ranging = n_up > 0 and n_down > 0 and abs(e.bar.close - first.bar.open) <= TWO_WAY_ATR * a
            label = "ranging" if ranging else LABEL.get(known, "unknown")
        out.append(RegimeRow(series.tf.label, e.opened_at, t, label, known or "unknown", vol, a))
    return out
