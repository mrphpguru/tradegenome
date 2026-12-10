"""Setup grade A / B / C (owner 9 Dec 2026): each strategy × market lists only the facts that held on its own record
(config/setup_grades.json); A = all its facts present (or at least the recipe's a_min), B = some, C = none. No recipe → no grade ("not set yet"); nothing
is borrowed from another strategy or market. The facts come from one catalog (CATALOG), each measured once; a strategy
that needs its own fact adds one entry here. Never a filter and never a size: shown on the card, stored with the setup
(setup_biases.grade) so each cell's own record keeps checking its recipe.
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


@lru_cache(maxsize=1)
def _suggest(mtime: float) -> dict:
    return json.loads(CONFIG.read_text(encoding="utf-8")).get("suggest") or {}


def suggested_size(engine: str | None, market: str | None, grade: str | None) -> str:
    """full | half: which ▶ button carries the ⭐ (config/setup_grades.json `suggest`, a recipe's own `suggest` first)."""
    try:
        own = (recipe(engine, market) or {}).get("suggest") or {} if engine and market else {}
        default = _suggest(CONFIG.stat().st_mtime)
    except (OSError, ValueError):
        own, default = {}, {}
    k = grade or "none"
    return own.get(k) or default.get(k) or "full"


def recipe(engine: str, market: str) -> dict | None:
    try:
        return _recipes(CONFIG.stat().st_mtime).get(f"{engine}|{market}")
    except (OSError, ValueError):
        return None


# ---- the catalog: fact(f, s) → (present: bool | None, words) — None = cannot be read now (counts as not present) ----

def _trend(f, s):
    tfs = f.get("tfs") or ["1D", "4H"]
    lab = (s["snap"] or {}).get("labels") or {}
    if not s["snap"] or s["side"] not in TREND:
        return None, "trend not known"
    ok = all(lab.get(tf) in TREND[s["side"]] for tf in tfs)
    return ok, " ".join(f"{tf} {ARROW.get(lab.get(tf) or '', '·')}" for tf in tfs)


def _bias(f, s):
    sn = s["snap"]
    if not sn or s["side"] not in TREND:
        return None, "bias not known"
    ok = sn.get("bias") == s["side"]
    return ok, "bias " + ("with" if ok else "WAIT" if sn.get("bias") == "WAIT" else "against")


def _trend_or_bias(f, s):
    t, tw = _trend(f, s)
    b, bw = _bias(f, s)
    return (None if t is None and b is None else bool(t or b)), f"{bw} · {tw}"


def _window(f, s):
    a, b = f["hours"]
    h = (datetime.fromtimestamp(s["at_ms"] / 1000, UTC) + IST).hour
    ok = a <= h < b
    return ok, f"in {a}–{b} IST" if ok else "outside its hours"


def _stop_min(f, s):
    if s["stop_pts"] is None:
        return None, "stop not known"
    ok = s["stop_pts"] >= float(f["pts"])
    return ok, "busy" if ok else "quiet"


def _vol(f, s):
    v = ((s["snap"] or {}).get("vol") or {}).get(f.get("tf", "1H"))
    if v is None:
        return None, "volatility not known"
    return v in f["in"], f"{f.get('tf', '1H')} {v}"


def _liq_flow(f, s):
    v = ((s.get("liq") or {}).get("trade") or {}).get("flow")
    return (None, "liquidity flow not known") if v is None else (v == "with", f"liquidity flow {v}")


def _liq_tp(f, s):
    v = ((s.get("liq") or {}).get("trade") or {}).get("tp")
    return (None, "liquidity to TP not known") if v is None else (v != "before", "liquidity in the way" if v == "before" else "path to TP clear")


def _ema200(f, s):
    tag, side = s.get("ema200"), s["side"]
    if not tag or side not in TREND:
        return None, "15M EMA200 not known"
    ok = (tag["side"] == "below") == (side == "short")
    return ok, f"{tag['side']} 15M EMA200"


CATALOG = {"window": _window, "bias": _bias, "trend": _trend, "trend_or_bias": _trend_or_bias, "stop_min": _stop_min, "vol": _vol,
           "liq_flow": _liq_flow, "liq_tp": _liq_tp, "ema200": _ema200}


def grade(engine: str, market: str, side: str | None, at_ms: int, stop_pts: float | None, snap: dict | None,
          liq: dict | None = None, ema200: dict | None = None) -> dict | None:
    r = recipe(engine, market)
    if not r or not r.get("facts"):
        return None
    s = {"side": side, "at_ms": at_ms, "stop_pts": stop_pts, "snap": snap, "liq": liq, "ema200": ema200}
    got = [CATALOG[f["fact"]](f, s) for f in r["facts"] if f.get("fact") in CATALOG]
    n = sum(1 for ok, _ in got if ok)
    a_min = int(r.get("a_min") or len(got))  # owner 10 Dec 2026: a cell may set where A starts (gold: 3 of 4)
    g = "A" if got and n >= a_min else "B" if n else "C"
    return {"grade": g, "why": " · ".join(w for _, w in got), "facts": f"{n}/{len(got)}"}
