"""config/live_orders.json, read once per change (SC-1 R6: no number about an order lives in code), and over it the owner's
choices from the Auto trade page (doc 98; owner 27 Dec 2026: that page controls everything)."""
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


def limit(cfg: dict, name: str, real: bool, venue: str) -> float | None:
    """The owner's number for this exchange; the dry run may use the proposed one, a real order never."""
    x = cfg["limits"][name]
    mine = (x.get("set") or {}).get(venue)
    return mine if mine is not None else (None if real else x["proposed"])


def owned(cfg: dict, doc: dict | None) -> dict:
    """cfg with the page's switches, broker, limits and One-click rules. doc None (page not readable, too old, hash wrong)
    = everything off and no limit set: nothing new starts, an open trade is still followed."""
    acc = (doc or {}).get("account") or {}
    return {**cfg, "master": acc.get("master", "off"), "real_orders": {v: acc.get(f"fo_{v}") == "on" for v in cfg["venues"]},
            "broker": {**cfg["broker"], "use": acc.get("fo_broker")}, "builder_rules": (doc or {}).get("builder_rules") or {},
            "limits": {n: {**x, "set": {v: float(acc.get(f"fo_{v}_{n}") or 0) or None for v in cfg["venues"]}} for n, x in cfg["limits"].items()}}


def one_click(cfg: dict, version_id: int, market: str) -> bool:
    modes = ((cfg.get("builder_rules") or {}).get(f"rule-{version_id}") or {}).get("modes") or {}
    return (modes.get(market) or {}).get("INR") == "one_click"


def day_of(ms: int) -> str:
    from bots.tradegenome_sentinel.options import history
    return history.ist_day(ms).isoformat()
