"""config/live_orders.json, read once per change (SC-1 R6: no number about an order lives in code)."""
from __future__ import annotations

import json

from bots.tradegenome_sentinel.options import catalog

PATH = catalog.CONFIG / "live_orders.json"
_kept: tuple[int, dict] | None = None


def load() -> dict:
    global _kept
    at = PATH.stat().st_mtime_ns
    if _kept is None or _kept[0] != at:
        _kept = (at, json.loads(PATH.read_text(encoding="utf-8")))
    return _kept[1]


def limit(cfg: dict, name: str, real: bool) -> float | None:
    """The owner's number; the dry run may use the proposed one, a real order never."""
    x = cfg["limits"][name]
    return x["set"] if x["set"] is not None else (None if real else x["proposed"])


def day_of(ms: int) -> str:
    from bots.tradegenome_sentinel.options import history
    return history.ist_day(ms).isoformat()
