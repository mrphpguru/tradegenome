"""Pure candle parsing, validation and content identity for ingestion. No I/O.

A row becomes a candle only if every check passes; otherwise it is a Rejection with a reason (never silently dropped):
  malformed            missing/non-numeric time or OHLC, or a non-numeric volume
  misaligned           open time not on the resolution grid (or not a whole second)
  unfinished_at_fetch  the bar closed after the response was fetched (still forming)
  inconsistent_ohlc    low > min(open, close) or high < max(open, close)
  negative_volume
  precision            a value that DECIMAL(18,6) / DECIMAL(24,6) cannot hold exactly (more than 6 decimals, or too
                       many integer digits) — rejected rather than rounded
A missing/null volume is accepted (stored NULL) and reported as a warning.
"""
from __future__ import annotations

import hashlib
from dataclasses import dataclass
from decimal import Decimal, InvalidOperation

PRICE_INT_DIGITS, VOLUME_INT_DIGITS, SCALE = 12, 18, 6


@dataclass(frozen=True, slots=True)  # one per recorded minute in every viewer
class Candle:
    pair: str
    resolution: str
    open_ms: int
    open: Decimal
    high: Decimal
    low: Decimal
    close: Decimal
    volume: Decimal | None

    @property
    def key(self) -> tuple:
        return self.pair, self.resolution, self.open_ms

    @property
    def content_sha256(self) -> str:
        return content_sha256(self.pair, self.resolution, self.open_ms, self.open, self.high, self.low, self.close,
                              self.volume)


@dataclass(frozen=True)
class Rejection:
    reason: str
    row_index: int
    open_ms: int | None
    detail: str


def _canon(v: Decimal | None) -> str:
    return "NULL" if v is None else format(v.quantize(Decimal(1).scaleb(-SCALE)), "f")


def content_sha256(pair, resolution, open_ms, o, h, lo, c, v) -> str:
    """Identity of a candle's content, independent of how the source spelled the numbers (4469.4 == 4469.400000)."""
    text = "|".join([pair, resolution, str(open_ms), _canon(o), _canon(h), _canon(lo), _canon(c), _canon(v)])
    return hashlib.sha256(text.encode()).hexdigest()


def _fits(v: Decimal, int_digits: int) -> bool:
    t = v.as_tuple()
    if not isinstance(t.exponent, int):
        return False
    decimals = max(0, -t.exponent)
    integer = len(t.digits) + t.exponent if t.exponent < 0 else len(t.digits) + t.exponent
    return decimals <= SCALE and max(integer, 0) <= int_digits


def _dec(v) -> Decimal:
    if isinstance(v, bool) or v is None:
        raise InvalidOperation
    d = v if isinstance(v, Decimal) else Decimal(str(v))
    if not d.is_finite():
        raise InvalidOperation
    return d


def parse(rows: list, pair: str, resolution: str, fetched_at_ms: int) -> tuple[list[Candle], list[Rejection],
                                                                                   list[Rejection]]:
    """Returns (candles, rejections, warnings). Input is the raw `data` list from the response body, parsed with
    Decimal floats. Order is preserved."""
    step = int(resolution) * 60_000
    candles, rejected, warnings = [], [], []
    for i, r in enumerate(rows):
        try:
            t = r["time"]
            if isinstance(t, bool) or not isinstance(t, (int, Decimal)) or int(t) != t:
                raise InvalidOperation
            open_ms = int(t)
            o, h, lo, c = (_dec(r[k]) for k in ("open", "high", "low", "close"))
        except (KeyError, TypeError, ValueError, InvalidOperation):
            rejected.append(Rejection("malformed", i, None, str(r)[:200]))
            continue
        if "volume" not in r or r["volume"] is None:
            v = None
            warnings.append(Rejection("missing_volume", i, open_ms, "volume absent; stored NULL"))
        else:
            try:
                v = _dec(r["volume"])
            except (TypeError, ValueError, InvalidOperation):
                rejected.append(Rejection("malformed", i, open_ms, f"volume={r['volume']!r}"))
                continue
        if open_ms % step:
            rejected.append(Rejection("misaligned", i, open_ms, f"not on the {resolution}-minute grid"))
        elif open_ms + step > fetched_at_ms:
            rejected.append(Rejection("unfinished_at_fetch", i, open_ms, "bar had not closed when fetched"))
        elif not (lo <= min(o, c) and h >= max(o, c)):
            rejected.append(Rejection("inconsistent_ohlc", i, open_ms, f"o={o} h={h} l={lo} c={c}"))
        elif v is not None and v < 0:
            rejected.append(Rejection("negative_volume", i, open_ms, str(v)))
        elif not all(_fits(x, PRICE_INT_DIGITS) for x in (o, h, lo, c)) or (v is not None and not _fits(v, VOLUME_INT_DIGITS)):
            rejected.append(Rejection("precision", i, open_ms, "value not exactly representable at scale 6"))
        else:
            candles.append(Candle(pair, resolution, open_ms, o, h, lo, c, v))
    return candles, rejected, warnings
