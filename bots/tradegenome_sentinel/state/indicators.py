"""ATR (Wilder 14) and EMA5 over a session series. Each restarts after an invalid entry (no bridging); closed-window
buckets are not in the series, so a scheduled closure is continuous by construction.

Values are keyed by the entry's open time:
  atr_as_of[o]  ATR known when bar `o` opens = Wilder ATR through the previous entry; needs 15 contiguous valid
                entries before `o` (§0 of lq-0.1, unchanged)
  ema_at[o]     EMA5 at the close of bar `o`; available once the contiguous run holds 50 bars (EMA_WARMUP)
"""
from __future__ import annotations

from decimal import Decimal

from bots.tradegenome_sentinel.data.session_series import SessionSeries

ATR_LENGTH, EMA_LENGTH, EMA_MIN_BARS = 14, 5, 50


def segments(series: SessionSeries) -> list[list]:
    """Contiguous runs of valid entries, split at every invalid entry."""
    out, run = [], []
    for e in series.entries:
        if e.valid:
            run.append(e)
        else:
            if run:
                out.append(run)
            run = []
    if run:
        out.append(run)
    return out


def atr_as_of(series: SessionSeries) -> dict:
    out = {}
    for run in segments(series):
        atr = None
        trs: list[Decimal] = []
        for i, e in enumerate(run):
            out[e.opened_at] = atr  # through the previous entry only
            if i == 0:
                continue
            b, prev = e.bar, run[i - 1].bar
            tr = max(b.high - b.low, abs(b.high - prev.close), abs(b.low - prev.close))
            if atr is None:
                trs.append(tr)
                if len(trs) == ATR_LENGTH:
                    atr = sum(trs, Decimal(0)) / ATR_LENGTH
            else:
                atr = (atr * (ATR_LENGTH - 1) + tr) / ATR_LENGTH
    return out


def atr_through(series: SessionSeries) -> dict:
    """Wilder ATR including entry `o` (known at its close), keyed by the entry's close time; None during warm-up."""
    out = {}
    for run in segments(series):
        atr = None
        trs: list[Decimal] = []
        for i, e in enumerate(run):
            if i > 0:
                b, prev = e.bar, run[i - 1].bar
                tr = max(b.high - b.low, abs(b.high - prev.close), abs(b.low - prev.close))
                if atr is None:
                    trs.append(tr)
                    if len(trs) == ATR_LENGTH:
                        atr = sum(trs, Decimal(0)) / ATR_LENGTH
                else:
                    atr = (atr * (ATR_LENGTH - 1) + tr) / ATR_LENGTH
            out[e.closes_at] = atr
    return out


def ema_at(series: SessionSeries, length: int = EMA_LENGTH, min_bars: int = EMA_MIN_BARS) -> dict:
    alpha = Decimal(2) / Decimal(length + 1)
    out = {}
    for run in segments(series):
        value = None
        for i, e in enumerate(run):
            c = e.bar.close
            if i == length - 1:
                value = sum((x.bar.close for x in run[:length]), Decimal(0)) / length
            elif i >= length:
                value = alpha * c + (1 - alpha) * value
            out[e.opened_at] = value if i + 1 >= min_bars else None
    return out
