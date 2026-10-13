"""Native-vs-aggregate parity. Read-only: compares two series and reports every difference; changes neither.

OHLC and volume are compared separately. A mismatch is *material* when any OHLC field differs by more than
MATERIAL_POINTS (01_DEFINITIONS.md §7, DQ-3).
"""
from __future__ import annotations

from collections.abc import Mapping
from dataclasses import dataclass, field
from datetime import datetime
from decimal import Decimal

from bots.tradegenome_sentinel.data.bars import Bar, Timeframe

MATERIAL_POINTS = Decimal("0.10")
OHLC = ("open", "high", "low", "close")


@dataclass(frozen=True)
class Mismatch:
    opened_at: datetime
    native: Bar
    aggregate: Bar
    diffs: dict[str, Decimal]  # field -> aggregate − native, only fields that differ

    @property
    def material(self) -> bool:
        return any(abs(self.diffs[f]) > MATERIAL_POINTS for f in OHLC if f in self.diffs)

    @property
    def ohlc_fields(self) -> tuple[str, ...]:
        return tuple(f for f in OHLC if f in self.diffs)


@dataclass
class ParityReport:
    tf: Timeframe
    compared: int = 0
    ohlc_equal: int = 0
    ohlc_mismatches: list[Mismatch] = field(default_factory=list)
    volume_compared: int = 0
    volume_equal: int = 0
    volume_mismatches: list[Mismatch] = field(default_factory=list)  # OHLC equal, volume differs
    native_only: list[datetime] = field(default_factory=list)  # native bar, but no complete aggregate
    aggregate_only: list[datetime] = field(default_factory=list)  # aggregate, but no valid native bar

    @property
    def material(self) -> list[Mismatch]:
        return [m for m in self.ohlc_mismatches if m.material]


def diff(native: Bar, agg: Bar) -> dict[str, Decimal]:
    out = {f: getattr(agg, f) - getattr(native, f) for f in OHLC if getattr(agg, f) != getattr(native, f)}
    if native.volume is not None and agg.volume is not None and native.volume != agg.volume:
        out["volume"] = agg.volume - native.volume
    return out


def compare(native: Mapping[datetime, Bar], aggregate: Mapping[datetime, Bar], tf: Timeframe,
            start: datetime | None = None, end: datetime | None = None) -> ParityReport:
    """Bars with start <= open < end (either bound optional)."""
    def inside(t: datetime) -> bool:
        return (start is None or t >= start) and (end is None or t < end)

    report = ParityReport(tf)
    for t in sorted(t for t in native if inside(t)):
        n = native[t]
        a = aggregate.get(t)
        if a is None:
            report.native_only.append(t)
            continue
        report.compared += 1
        d = diff(n, a)
        ohlc_diff = any(f in d for f in OHLC)
        if ohlc_diff:
            report.ohlc_mismatches.append(Mismatch(t, n, a, d))
        else:
            report.ohlc_equal += 1
        if n.volume is not None and a.volume is not None:
            report.volume_compared += 1
            if "volume" in d:
                if not ohlc_diff:
                    report.volume_mismatches.append(Mismatch(t, n, a, d))
            else:
                report.volume_equal += 1
    report.aggregate_only = [t for t in sorted(aggregate) if inside(t) and t not in native]
    return report
