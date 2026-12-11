"""Each strategy's typical stop on each market: the median stop distance of the rule's OWN past trades, from the rule's
own replay with its live settings (the same code as the live signals and the strategy pages). Read-only on every
strategy: nothing here can change a rule, a setting or a paper record. Written to storage/bot-sentinel/news/rule_stops.json.

    python -m bots.tradegenome_sentinel.news rule-stops
"""
from __future__ import annotations

import json
import statistics
import time
from datetime import UTC, datetime
from decimal import Decimal

from bots.tradegenome_sentinel.alerts import asiabo, asiafvg, ema5, emabuy, ngfvg, store, trend200
from bots.tradegenome_sentinel.news import candles, impact

SINCE = datetime(2026, 1, 9, tzinfo=UTC)  # the start of the gold archive used for the news history
PLAN = {"xau": ("ema5", "emabuy", "trend200", "asiabo", "asiafvg"), "xag": ("ema5",), "natgas": ("ngfvg",), "cl": ("ngfvg",)}


def _minutes(market: str, now_ms: int) -> dict:
    m = candles.minutes(market, int(SINCE.timestamp() * 1000), now_ms)
    return {t: tuple(Decimal(str(x)) for x in v[:4]) for t, v in m.items()}


def _settings(market: str) -> dict:
    try:
        return json.loads((store.ROOT / market / "alerts.json").read_text(encoding="utf-8")).get("settings") or {}
    except (OSError, ValueError):
        return {}


def _distances(rows: list[dict]) -> list[float]:
    out = []
    for x in rows:
        if x.get("skipped") or x.get("entry") in (None, "") or x.get("stop") in (None, ""):
            continue
        if x.get("status") not in ("win", "loss", "open"):
            continue
        out.append(abs(float(x["entry"]) - float(x["stop"])))
    return out


def compute(now_ms: int | None = None) -> dict:
    now_ms = now_ms or int(time.time() * 1000)
    out: dict = {}
    for market, engines in PLAN.items():
        m = _minutes(market, now_ms)
        if not m:
            continue
        saved = _settings(market)
        days = (now_ms - int(SINCE.timestamp() * 1000)) // 86_400_000 + 1
        for name in engines:
            if name == "ema5":
                rows = ema5.past(m, ema5.settings_of(saved.get("ema5"), market), days, market)["setups"]
            elif name == "emabuy":
                rows = emabuy.past(m, emabuy.settings_of(saved.get("emabuy")), days)["setups"]
            elif name == "trend200":
                rows = trend200.past(m)["setups"]
            elif name == "asiabo":
                rows = asiabo.past(m)["setups"]
            elif name == "asiafvg":
                rows = asiafvg.past(m)["setups"]
            else:
                rows = ngfvg.for_market(market).past(m)["setups"]
            d = _distances(rows)
            if d:
                out.setdefault(market, {})[name] = {"median": round(statistics.median(d), 6), "n": len(d),
                                                    "since": SINCE.date().isoformat(), "computed_ms": now_ms,
                                                    "label": impact.RULE_NAMES[name]}
    return out


def save(data: dict) -> None:
    store._write(impact.RULE_STOPS, data)
