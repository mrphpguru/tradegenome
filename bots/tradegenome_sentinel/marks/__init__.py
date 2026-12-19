"""THE Mark Library (SB-4 §7d, THUMB RULE SC-1 R18, owner 19 Dec 2026): every line a strategy marks — indicator,
structure level, zone, measured level — is listed in config/marks.json and computed by ONE function here, from closed
candles only. Consumers (ir_eval for the builder / paper / factory, charts, alerts) call these; no private copies.
Sessions (session_catalog) and earlier levels (strategies/levels.py) keep their own readers; this module dispatches to
them so a rule names every mark the same way: session:<id>, lvl:<kind>[:<session>], open:<period>, round:<step>.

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
    if mid == "open":
        return arg in entry("open")["param"]["values"]
    if mid == "round":
        return _num(arg) is not None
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
    if mid == "open":
        return entry("open")["param"]["words"][arg]
    if mid == "round":
        return f"round numbers (every {arg})"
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
