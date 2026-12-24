"""NSE index option charges per order — the one owner (SC-1). Rates live in config/option_charges.json (dated versions;
the newest applies; source = the owner's Kotak Neo order screen, 6 Dec 2026). Every NIFTY option calculation reads them:
paper fills and cards (alerts/rsi5232.py), the backtest baseline and trade stories (strategies/tracker.py, rsi5232.story).
Slippage is not a charge: a strategy's own backtest assumption.
"""
from __future__ import annotations

import json
from functools import lru_cache
from pathlib import Path

CONFIG = Path(__file__).resolve().parents[3] / "config" / "option_charges.json"
# New dated standard versions found by the monthly charges check (options/charges_watch.py), added beside the config's
# own: data, so a rate change needs no commit. Its versions sit after the config's in each segment's list.
AUTO = Path(__file__).resolve().parents[3] / "storage" / "bot-sentinel" / "charges" / "auto_versions.json"


@lru_cache(maxsize=1)
def versions() -> tuple[dict, ...]:
    return tuple(json.loads(CONFIG.read_text(encoding="utf-8"))["versions"])


def current() -> dict:
    """The newest version (today's rates, applied to every trade: 'what it costs to trade it now')."""
    return max(versions(), key=lambda v: v["from"])


def order_inr(price: float, qty: int, sell: bool, v: dict | None = None) -> dict:
    """One order's charges in rupees, item by item, and their total."""
    v = v or current()
    turnover = price * qty
    out = {"brokerage": v["brokerage_per_order"],
           "exchange": v["exchange_txn_pct"] / 100 * turnover,
           "stt": (v["stt_sell_pct"] if sell else v["stt_buy_pct"]) / 100 * turnover,
           "sebi": v["sebi_pct"] / 100 * turnover,
           "stamp": (v["stamp_sell_pct"] if sell else v["stamp_buy_pct"]) / 100 * turnover}
    out["gst"] = v["gst_pct"] / 100 * sum(out[k] for k in v["gst_on"])
    out["total"] = sum(out.values())
    out["version"] = v["id"]
    return out


def order_pts(price: float, qty: int, sell: bool, v: dict | None = None) -> float:
    """One order's charges in index points per unit (₹ total ÷ quantity)."""
    return order_inr(price, qty, sell, v)["total"] / qty


# ---- every India segment and broker (owner 15 Dec 2026: "add NSE BSE charges and MCX charges, brokerage 20 / 10") --------

_CFG: dict = {}


def _stamp(p) -> tuple:
    try:
        st = p.stat()
        return (str(p), st.st_mtime_ns, st.st_size)
    except OSError:
        return (str(p), None, None)


def _cfg() -> dict:
    """The charges catalog (+ the monthly auto-check's versions), read again only when a file changes: a trade story
    prices each stored minute's close, so this is called thousands of times (T40 24 Dec 2026: 10k JSON parses a story).
    Read only: callers never change it."""
    key = (_stamp(CONFIG), _stamp(AUTO))
    if _CFG.get("key") != key:
        _CFG.update(key=key, cfg=_read_cfg())
    return _CFG["cfg"]


def _read_cfg() -> dict:
    cfg = json.loads(CONFIG.read_text(encoding="utf-8"))
    try:
        auto = json.loads(AUTO.read_text(encoding="utf-8")).get("segments") or {}
    except (OSError, ValueError):
        auto = {}
    for name, vs in auto.items():
        if name in cfg["segments"]:
            have = {v["id"] for v in cfg["segments"][name]}
            cfg["segments"][name] += [v for v in vs if v.get("id") not in have and not v.get("broker")]
    return cfg


def segment(name: str, day: str | None = None, broker: str | None = None) -> dict:
    """The standard (Zerodha) version of a segment's charges in force on `day` (YYYY-MM-DD; None = the newest): owner
    15 Dec 2026 "rest always Zerodha as default charges, only the brokerage differs by broker". broker "record:<id>"
    returns one stored order-screen version (versions marked "broker" are records, never applied by default)."""
    allv = _cfg()["segments"][name]
    if broker and broker.startswith("record:"):  # a stored order-screen record, by version id (tests reproduce the screens)
        return next(v for v in allv if v["id"] == broker[7:])
    vs = sorted([v for v in allv if not v.get("broker")] or allv, key=lambda v: v["from"])
    if day is None:
        return vs[-1]
    ok = [v for v in vs if v["from"] <= day]
    return ok[-1] if ok else vs[0]


def brokerage(broker: str, seg: str, turnover: float) -> float:
    b = _cfg()["brokers"].get(broker) or _cfg()["brokers"]["default"]
    fee = float(b["per_order"])
    if seg.endswith("delivery") and b.get("delivery_per_order") is not None:
        fee = float(b["delivery_per_order"])
    capped = b.get("pct_cap_on") or (["future"] if b.get("futures_pct_cap") else [])
    if b.get("futures_pct_cap") and any(seg.endswith(k) for k in capped):  # "Rs 20 or 0.03 %, whichever is lower"
        fee = min(fee, float(b["futures_pct_cap"]) / 100 * turnover)
    return fee


def segment_order_inr(seg: str, price: float, qty: int, sell: bool, broker: str | None = None, day: str | None = None,
                      record: str | None = None) -> dict:
    """One order's charges in rupees, item by item: brokerage (by broker), exchange, STT/CTT, SEBI, stamp, GST."""
    broker = broker or _cfg().get("default_broker", "default")
    v = segment(seg, day, f"record:{record}") if record else segment(seg, day)
    if record:  # a screen record keeps the brokerage that screen showed
        broker = v.get("broker") or broker
    turnover = price * qty
    out = {"brokerage": brokerage(broker, seg, turnover),
           "exchange": v["exchange_txn_pct"] / 100 * turnover,
           "stt": (v["stt_sell_pct"] if sell else v["stt_buy_pct"]) / 100 * turnover,
           "sebi": v["sebi_pct"] / 100 * turnover,
           "stamp": (v["stamp_sell_pct"] if sell else v["stamp_buy_pct"]) / 100 * turnover}
    # rounded as the broker's order screen shows them (owner's Kotak screens, 15 Dec 2026): stamp duty to the rupee,
    # STT/CTT up to the paisa, every other item to the paisa, GST on the rounded items
    import math
    raw = dict(out)
    out = {k: round(x, 2) for k, x in raw.items()}
    out["stamp"] = float(math.floor(raw["stamp"] + 0.5))
    out["stt"] = math.ceil(round(raw["stt"] * 100, 6)) / 100
    out["gst"] = round(v["gst_pct"] / 100 * sum(out[k] for k in v["gst_on"]), 2)
    out["total"] = round(sum(out.values()), 2)
    out["version"], out["broker"], out["estimate"] = v["id"], broker, bool(v.get("estimate"))
    return out


def round_trip_pts(seg: str, entry: float, exit_: float, side: int, qty: int, broker: str | None = None,
                   day: str | None = None) -> float:
    """A whole trade's charges in price points per unit: the opening and the closing order (the sell pays STT/CTT)."""
    buy_px, sell_px = (entry, exit_) if side == 1 else (exit_, entry)
    t = segment_order_inr(seg, buy_px, qty, False, broker, day)["total"] + segment_order_inr(seg, sell_px, qty, True, broker, day)["total"]
    return t / qty
