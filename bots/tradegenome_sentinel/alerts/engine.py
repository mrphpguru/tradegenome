"""Alert rules (34_ALERTS.md). Pure functions: the loop (alerts/__main__.py) feeds them candles and tracker records.

  price   fires when a candle reaches the level in the alert's direction (high >= level above / low <= level below)
  zone    fires when a candle trades inside [bottom, top] after price was outside it
  setup   fires for each new Stage A setup the forward tracker recorded on a switched-on timeframe, when it passes
          the page's chain rule (the exact setups the page shows: research/stagea_forward.mjs)

Firing may use the forming 1M candle (price alerts are about price); re-arming a repeating alert uses completed
candles only, and each completed candle is processed once (a per-alert cursor), so nothing fires twice for one move.
Messages state facts ("reached", "setup passed"), never instructions; nothing here places an order.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import UTC, datetime, timedelta
from decimal import Decimal

IST = timedelta(hours=5, minutes=30)
LATE_SETUP = timedelta(minutes=15)  # a setup first seen later than this after its close is recorded, not pushed


@dataclass(frozen=True)
class Candle:
    open_ms: int
    high: Decimal
    low: Decimal
    close: Decimal
    complete: bool


def ist(ms: int) -> str:
    return (datetime.fromtimestamp(ms / 1000, UTC) + IST).strftime("%H:%M")


def candles_from(payload: dict | None, now_ms: int) -> list[Candle]:
    out = []
    for r in (payload or {}).get("data") or []:
        try:
            t = int(r["time"])
            out.append(Candle(t, Decimal(str(r["high"])), Decimal(str(r["low"])), Decimal(str(r["close"])),
                              t + 60_000 <= now_ms))
        except (KeyError, TypeError, ValueError, ArithmeticError):
            continue
    return sorted({c.open_ms: c for c in out}.values(), key=lambda c: c.open_ms)


def _hit(a: dict, c: Candle) -> bool:
    if a["kind"] == "price":
        lv = Decimal(a["level"])
        return c.high >= lv if a["direction"] == "above" else c.low <= lv
    z = a["zone"]
    return c.low <= Decimal(z["top"]) and c.high >= Decimal(z["bottom"])


def _rearm(a: dict, c: Candle) -> bool:
    """A completed candle that leaves the condition: back below an 'above' level (close), fully outside a zone."""
    if a["kind"] == "price":
        lv = Decimal(a["level"])
        return c.close < lv if a["direction"] == "above" else c.close > lv
    z = a["zone"]
    return c.high < Decimal(z["bottom"]) or c.low > Decimal(z["top"])


def initial_armed(a: dict) -> bool:
    """Price alerts start armed (the direction comes from the price at creation). A zone alert created while price
    is inside the zone waits until price has left it."""
    if a["kind"] != "zone" or a.get("price_at_create") is None:
        return True
    p, z = Decimal(a["price_at_create"]), a["zone"]
    return not (Decimal(z["bottom"]) <= p <= Decimal(z["top"]))


def step(a: dict, st: dict | None, candles: list[Candle]) -> tuple[Candle | None, dict]:
    """One pass for one alert. `st` = {"armed": bool, "cursor_ms": last completed candle processed} (None: new).
    Returns (the candle it fired on or None, the new state). Only candles opening at or after the alert's creation
    minute count."""
    created = int(datetime.fromisoformat(a["created_utc"]).timestamp() * 1000) // 60_000 * 60_000
    st = dict(st or {"armed": initial_armed(a), "cursor_ms": created - 60_000})
    for c in candles:
        if c.open_ms < created or (c.complete and c.open_ms <= st["cursor_ms"]):
            continue
        if st["armed"] and _hit(a, c):
            st["armed"] = False
            if c.complete:
                st["cursor_ms"] = c.open_ms
            return c, st
        if c.complete:
            if not st["armed"] and _rearm(a, c):
                st["armed"] = True
            st["cursor_ms"] = c.open_ms
    return None, st


def page_pass(rec: dict) -> bool:
    """The tracker records setups that pass either chain rule; the alert is for the page's rule (its chain version).
    Records from before both rules were recorded were written only when they passed."""
    passes = rec.get("passes")
    return True if not passes else bool(passes.get((rec.get("versions") or {}).get("chain")))


def is_late(rec: dict) -> bool:
    try:
        seen = datetime.fromisoformat(rec["first_seen_utc"].replace("Z", "+00:00"))
        close = datetime.fromisoformat(rec["close_utc"].replace("Z", "+00:00"))
    except (KeyError, ValueError):
        return False
    return seen - close > LATE_SETUP


# ---- messages -----------------------------------------------------------------------------------------------------

def _p(v, dp: int) -> str:
    return f"{Decimal(str(v)):.{dp}f}"


def zone_name(z: dict, dp: int) -> str:
    return f"{z.get('tf', '')} {str(z.get('kind', 'zone')).upper()} {_p(z['bottom'], dp)}–{_p(z['top'], dp)}".strip()


def price_text(label: str, a: dict, c: Candle, dp: int) -> str:
    up = a["direction"] == "above"
    seen = c.high if up else c.low
    return f"{label} reached {_p(a['level'], dp)} {'↑' if up else '↓'} ({'high' if up else 'low'} {_p(seen, dp)}) · {ist(c.open_ms)} IST"


def zone_text(label: str, a: dict, c: Candle, dp: int) -> str:
    return f"{label} entered {zone_name(a['zone'], dp)} (price {_p(c.close, dp)}) · {ist(c.open_ms)} IST"


def setup_text(label: str, rec: dict, dp: int) -> str:
    z = rec.get("zone") or {}
    side = "▲ LONG" if rec.get("side") == "long" else "▼ SHORT"
    close_ms = int(datetime.fromisoformat(rec["close_utc"].replace("Z", "+00:00")).timestamp() * 1000)
    return (f"{label} {rec.get('tf')} · {side} setup · valid rejection at {str(z.get('kind', '')).upper()} "
            f"{_p(z['bottom'], dp)}–{_p(z['top'], dp)} · entry {_p(rec['entry'], dp)} · stop {_p(rec['stop'], dp)} · "
            f"{ist(close_ms)} IST")
