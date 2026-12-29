"""THE Mark Library (SB-4 §7d, THUMB RULE SC-1 R18, owner 19 Dec 2026): every line a strategy marks — indicator,
structure level, zone, measured level — is listed in config/marks.json and computed by ONE function here, from closed
candles only. Consumers (ir_eval for the builder / paper / factory, charts, alerts) call these; no private copies.
Sessions (session_catalog) and earlier levels (strategies/levels.py) keep their own readers; this module dispatches to
them so a rule names every mark the same way: session:<id>, lvl:<kind>[:<session>], open:<period>, gap:<period>, round:<step>.

    value(item, f, market, tz, at)  -> {name, high, low, mid, range, start_ms, from_ms} | {name, grid} | None
    valid(item, market) / name(item)  — the same answers as Laravel's MarkCatalog.php (tests keep them equal)
"""
from __future__ import annotations

import json
from functools import lru_cache
from pathlib import Path

PATH = Path(__file__).resolve().parents[3] / "config" / "marks.json"


@lru_cache(maxsize=1)
def catalog() -> dict:
    return json.loads(PATH.read_text(encoding="utf-8"))


def entry(mid: str) -> dict | None:
    return next((m for m in catalog()["marks"] if m["id"] == mid), None)


def parse(item: str) -> tuple[str, str] | None:
    """'open:day' -> ('open', 'day'); a built mark with a ':' parameter, else None."""
    mid, sep, arg = str(item).partition(":")
    e = entry(mid)
    return (mid, arg) if sep and e and e.get("status") == "built" else None


def _num(s: str) -> float | None:
    try:
        v = float(s)
    except ValueError:
        return None
    return v if v > 0 else None


def valid(item: str, market: str | None = None) -> bool:
    from bots.tradegenome_sentinel import session_catalog
    from bots.tradegenome_sentinel.strategies import levels
    p = parse(item)
    if p is None:
        return False
    mid, arg = p
    if mid == "session":
        try:
            w = session_catalog.named_window(arg)
        except StopIteration:
            return False
        return session_catalog.set_of(market) in w["sets"]
    if mid == "lvl":
        return levels.parse(item) is not None
    if mid in ("open", "gap"):
        return arg in entry(mid)["param"]["values"]
    if mid == "liq":  # liq-1 (29 Dec 2026): Sentinel's liquidity levels, on markets with a Sentinel profile
        from bots.tradegenome_sentinel.instrument import profile
        return arg in entry(mid)["param"]["values"] and (market is None or {"ng": "natgas"}.get(market, market) in profile.PROFILES)
    if mid == "round":
        return _num(arg) is not None
    if mid == "range":
        from bots.tradegenome_sentinel.marks import clock
        return clock.range_window(arg, "UTC", 0) is not None
    return False


def name(item: str) -> str:
    from bots.tradegenome_sentinel import session_catalog
    from bots.tradegenome_sentinel.strategies import levels
    p = parse(item)
    if p is None:
        return str(item)
    mid, arg = p
    if mid == "session":
        return session_catalog.named_window(arg)["name"]
    if mid == "lvl":
        return levels.words(item).removeprefix("the ")
    if mid in ("open", "gap", "liq"):
        return entry(mid)["param"]["words"][arg]
    if mid == "round":
        return f"round numbers (every {arg})"
    if mid == "range":
        return f"the {arg.replace('-', '–')} range"
    return str(item)


def value(item: str, f: dict, market: str, tz: str, at: int) -> dict | None:
    """The mark as seen by a step that starts looking at `at` (ms). Sessions and earlier levels are handled by their
    own readers in ir_eval.b_marks; this answers the library's own marks."""
    from bots.tradegenome_sentinel.marks import clock
    p = parse(item)
    if p is None:
        return None
    mid, arg = p
    if mid == "open":
        return clock.open_price(arg, f, market, tz, at)
    if mid == "gap":
        return clock.opening_gap(arg, f, market, tz, at)
    if mid == "range":
        return clock.time_range(arg, f, tz, at)
    if mid == "round":
        return {"name": name(item), "grid": _num(arg), "from_ms": at, "start_ms": None}
    return None


def grid_marks(m: dict, price: float) -> list[tuple[int, dict]]:
    """A grid mark (round numbers) on a candle opening at `price`: [(1, the level at or above), (-1, at or below)],
    each with high / low = that level and the next one on the other side, so far / near read naturally."""
    from bots.tradegenome_sentinel.marks import structure
    step = m["grid"]
    hi, lo = structure.round_around(step, price)
    up = {**m, "name": f"round number {hi:g}", "high": hi, "low": hi - step}
    dn = {**m, "name": f"round number {lo:g}", "high": lo + step, "low": lo}
    return [(1, {**up, "mid": (up["high"] + up["low"]) / 2, "range": step}), (-1, {**dn, "mid": (dn["high"] + dn["low"]) / 2, "range": step})]


def range_of(item: str, f: dict, market: str, tz: str, at: int, session=None) -> dict | None:
    """{high, low, from_ms} of a range-like mark as known at `at` (range-size-1, owner 28 Dec 2026: "skip if the Asian range
    is too wide or too small"): a session (session=(start, end) when the caller resolved the instance, e.g. the rule's
    trading day), an earlier day / week / session (lvl:), an opening gap. None when it is not known by `at`."""
    from bots.tradegenome_sentinel import session_catalog
    from bots.tradegenome_sentinel.strategies import levels
    p = parse(item)
    if p is None:
        return None
    mid, arg = p
    if mid == "session":
        r = session
        if r is None:
            from datetime import datetime
            from zoneinfo import ZoneInfo
            r = session_catalog.resolve(arg, datetime.fromtimestamp(at / 1000, ZoneInfo(tz)).date(), tz)
        if r is None or r[1] > at:
            return None
        x = levels._extremes(f, *r)
        ok = x and x[2] >= levels.registry()["min_share"] * (r[1] - r[0]) / 60_000
        return {"high": x[0], "low": x[1], "from_ms": r[1]} if ok else None
    if mid == "lvl":
        v = levels.value(item, f, market, tz, at)
        return {"high": v["high"], "low": v["low"], "from_ms": at} if v else None
    if mid in ("gap", "range"):
        v = value(item, f, market, tz, at)
        return {"high": v["high"], "low": v["low"], "from_ms": v["from_ms"]} if v else None
    return None


LOOKBACK_DAYS = {"open:month": 33, "open:week": 9, "open:day": 2, "gap:week": 10, "gap:day": 5, "lvl:prev_week": 16, "lvl:prev_day": 5,
                 "lvl:prev": 5, "session": 2, "liq": 30}  # liq: Sentinel's levels at an instant are the same from 30 days as from 200


def lookback_days(ir) -> int:
    """Calendar days of candles a rule's Mark Library items need before the moment they are used (owner 28 Dec 2026: paper
    must see what the backtest sees; "a trade may last many days, even a month"): this month's open up to a month back, the
    previous week's high / low two weeks, an opening gap its last close before a weekend or holiday. One answer for every
    reader that loads a window of candles (paper's 3-day window, the builder chart, the factory's warm-up)."""
    import re
    text = json.dumps(ir)
    need = 0
    for item in set(re.findall(r'"((?:open|gap|lvl|session|liq):[a-z0-9_:]+)', text)):
        base = item.split(".")[0]
        key = base if base in LOOKBACK_DAYS else ("lvl:prev" if base.startswith("lvl:prev:") else base.split(":")[0])
        need = max(need, LOOKBACK_DAYS.get(key, 0))
    return need
