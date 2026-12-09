"""Setup grade A / B / C (owner 9 Dec 2026): one rule for every strategy and market, each cell's recipe from its own
record in config/setup_grades.json. No recipe → no grade ("not set yet"); nothing is borrowed from another market.

  window   the entry falls in the recipe's IST hours (when the recipe has one)
  trend    1D and 4H both in the trade's direction (bias record, doc 106)
  bias     bias-0.1 with the trade
  busy     the stop is at least the recipe's busy_pts (when the recipe has one)

  A = window (if set) + (bias or trend) + busy (if set) · B = any one of window, bias, trend · C = none.
Never a filter and never a size: shown on the card and stored with the setup so its own record can be checked.
"""
from __future__ import annotations

import json
from datetime import UTC, datetime, timedelta
from functools import lru_cache
from pathlib import Path

IST = timedelta(hours=5, minutes=30)
CONFIG = Path(__file__).resolve().parents[3] / "config" / "setup_grades.json"
TREND = {"long": ("trending_up", "transition_up"), "short": ("trending_down", "transition_down")}
ARROW = {"trending_up": "↑", "transition_up": "↗", "trending_down": "↓", "transition_down": "↘", "ranging": "↔"}


@lru_cache(maxsize=1)
def _recipes(mtime: float) -> dict:
    return json.loads(CONFIG.read_text(encoding="utf-8")).get("recipes") or {}


def recipe(engine: str, market: str) -> dict | None:
    try:
        return _recipes(CONFIG.stat().st_mtime).get(f"{engine}|{market}")
    except (OSError, ValueError):
        return None


def grade(engine: str, market: str, side: str | None, at_ms: int, stop_pts: float | None, snap: dict | None) -> dict | None:
    r = recipe(engine, market)
    if r is None:
        return None
    h = (datetime.fromtimestamp(at_ms / 1000, UTC) + IST).hour
    win = r.get("window")
    in_win = bool(win) and win[0] <= h < win[1]
    labels = (snap or {}).get("labels") or {}
    trend = side in TREND and all(labels.get(tf) in TREND[side] for tf in ("1D", "4H"))
    bias = bool(snap) and side in ("long", "short") and snap.get("bias") == side
    busy_at = r.get("busy_pts")
    busy = busy_at is not None and stop_pts is not None and stop_pts >= busy_at
    if (in_win or not win) and (bias or trend) and (busy or busy_at is None):
        g = "A"
    elif in_win or bias or trend:
        g = "B"
    else:
        g = "C"
    parts = []
    if win:
        parts.append(f"in {win[0]}–{win[1]} IST" if in_win else "outside its hours")
    if snap:
        parts.append("bias " + ("with" if bias else "WAIT" if snap.get("bias") == "WAIT" else "against"))
        parts.append(f"1D {ARROW.get(labels.get('1D') or '', '·')} 4H {ARROW.get(labels.get('4H') or '', '·')}")
    else:
        parts.append("bias not known")
    if busy_at is not None and stop_pts is not None:
        parts.append("busy" if busy else "quiet")
    return {"grade": g, "why": " · ".join(parts)}
