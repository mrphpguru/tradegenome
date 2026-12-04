"""Timeframe-aware bars. Every timestamp is a timezone-aware UTC datetime; buckets are aligned to the Unix epoch."""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime, timedelta, timezone
from decimal import Decimal
from enum import Enum

UTC = timezone.utc
IST = timezone(timedelta(hours=5, minutes=30))  # display only (the CoinDCX chart zone)


class Timeframe(Enum):
    M1 = 1
    M3 = 3
    M5 = 5
    M15 = 15
    M30 = 30  # regime-0.3 display context only; deliberately not in AGGREGATED (gate, resolution, facts unchanged)
    H1 = 60
    H4 = 240

    @property
    def minutes(self) -> int:
        return self.value

    @property
    def delta(self) -> timedelta:
        return _DELTAS[self._value_]

    @property
    def label(self) -> str:
        return f"{self.value // 60}H" if self.value >= 60 else f"{self.value}M"

    @property
    def per_bucket(self) -> int:
        """1M bars in one bucket of this timeframe."""
        return self.value


AGGREGATED = (Timeframe.M3, Timeframe.M5, Timeframe.M15, Timeframe.H1, Timeframe.H4)


def require_utc(t: datetime) -> datetime:
    if t.tzinfo is None or t.utcoffset() != timedelta(0):
        raise ValueError(f"timestamp must be timezone-aware UTC: {t!r}")
    return t


_DELTAS = {tf.value: timedelta(minutes=tf.value) for tf in Timeframe}  # read millions of times per live rebuild


# A market calendar that anchors its bars to the session open (NSE, doc 103 N2) sets this to its bucket_open
# (data/calendars.use); None = epoch alignment (gold and the CoinDCX markets, the default).
_ANCHOR: list = [None]


def bucket_open(t: datetime, tf: Timeframe) -> datetime:
    """Open of the `tf` bucket containing instant `t` (UTC): epoch-aligned, or the active calendar's anchor."""
    if _ANCHOR[0] is not None:
        return _ANCHOR[0](t, tf)
    seconds = int(t.timestamp())
    step = tf.minutes * 60
    return datetime.fromtimestamp(seconds - seconds % step, UTC)


def is_aligned(t: datetime, tf: Timeframe) -> bool:
    if _ANCHOR[0] is not None:
        return _ANCHOR[0](t, tf) == t
    return t.timestamp() % (tf.minutes * 60) == 0


@dataclass(frozen=True, slots=True)  # held hundreds of thousands of times by every viewer (F48)
class Bar:
    """One completed candle. `valid` is False only for bars kept for reporting (they never reach a reader)."""

    tf: Timeframe
    opened_at: datetime
    open: Decimal
    high: Decimal
    low: Decimal
    close: Decimal
    volume: Decimal | None
    valid: bool = True

    def __post_init__(self) -> None:
        require_utc(self.opened_at)

    @property
    def closes_at(self) -> datetime:
        return self.opened_at + self.tf.delta

    @property
    def ohlc(self) -> tuple[Decimal, Decimal, Decimal, Decimal]:
        return self.open, self.high, self.low, self.close

    def ohlc_consistent(self) -> bool:
        return self.low <= min(self.open, self.close) and self.high >= max(self.open, self.close)


def fmt(t: datetime | None) -> str:
    """'2026-04-12 18:37 UTC (Sun 00:07 IST)'."""
    if t is None:
        return "n/a"
    ist = t.astimezone(IST)
    return f"{t:%Y-%m-%d %H:%M} UTC ({ist:%a %Y-%m-%d %H:%M} IST)"
