"""Past impact of each kind of release, per market, from our own CoinDCX candles (62_NEWS_RISK.md §10, §14).

Every measured reaction is also kept in storage/bot-sentinel/news/reactions.json (derived numbers only, no Forex
Factory text, synced to the office by git), so the impact shown in /news and in the warnings works without MySQL.
Descriptive: how big the release minute was, which way it closed, whether price came back. No prediction.
"""
from __future__ import annotations

import json
import statistics
from pathlib import Path

from bots.tradegenome_sentinel.alerts import store as alert_store
from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.news import catalog, reactions

PATH = native.STORAGE / "news" / "reactions.json"
KEEP = ("release_ms", "max_1m_range_pts", "range_x", "volume_x", "direction", "move_30m_pts", "back_inside_ms",
        "first_open", "first_close", "method_version")


def load(path: Path = PATH) -> dict:
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {}


def add(rows: list[dict], path: Path = PATH) -> None:
    """rows: reaction records with event_key and market. Same event + market + method replaces (re-measured)."""
    if not rows:
        return
    d = load(path)
    for r in rows:
        d[f"{r['event_key']}|{r['market']}|{r['method_version']}"] = {"event_key": r["event_key"], "market": r["market"],
                                                                     **{k: r.get(k) for k in KEEP}}
    alert_store._write(path, d)


def summary(type_key: str, market: str, data: dict | None = None, before_ms: int | None = None) -> dict:
    """n, median / max of the biggest 1-minute range, median × a normal minute, closes up / down, came back in 30 min."""
    data = load() if data is None else data
    rows = [r for r in data.values() if r["market"] == market and r["event_key"].split(":", 1)[0] == type_key
            and r.get("method_version") == reactions.METHOD_VERSION and (before_ms is None or r["release_ms"] < before_ms)]
    if not rows:
        return {"n": 0}
    rows.sort(key=lambda r: r["release_ms"])
    xs = [float(r["max_1m_range_pts"]) for r in rows]
    top = max(rows, key=lambda r: float(r["max_1m_range_pts"]))
    return {"n": len(rows), "median": statistics.median(xs), "max": max(xs), "max_ms": int(top["release_ms"]),
            "median_x": statistics.median(float(r["range_x"]) for r in rows),
            "up": sum(r["direction"] > 0 for r in rows), "down": sum(r["direction"] < 0 for r in rows),
            "back": sum(r.get("back_inside_ms") is not None for r in rows),
            "last": [(int(r["release_ms"]), float(r["max_1m_range_pts"]), int(r["direction"])) for r in rows[-3:]]}


def all_stats(data: dict | None = None) -> dict:
    data = load() if data is None else data
    keys = {(r["event_key"].split(":", 1)[0], r["market"]) for r in data.values()}
    return {k: summary(k[0], k[1], data) for k in keys}


def line(st: dict, market: str, short: bool = False) -> str:
    """One line for /news and the warnings. Plain facts with n always shown."""
    dp = 3 if market == "natgas" else 2
    f = lambda v: f"{v:.{dp}f}"  # noqa: E731
    lbl = {"xau": "gold", "xag": "silver", "natgas": "natgas", "cl": "crude"}[market]
    if not st or not st.get("n"):
        return f"{lbl}: no past release measured yet"
    s = (f"{lbl}: past {st['n']} · median 1-min move {f(st['median'])} ({st['median_x']:.0f}× normal) · "
         f"max {f(st['max'])} ({catalog.ist(st['max_ms'], '%d %b')})")
    if short:
        return s
    return s + f" · closed ↑{st['up']} ↓{st['down']} · back inside within 30 min {st['back']} of {st['n']}"


# ---- stop comparison (risk assessment only: the stop always comes from the strategy's own rule) ----------------------

EXC_PATH = native.STORAGE / "news" / "excursions.json"
RULE_STOPS = native.STORAGE / "news" / "rule_stops.json"
RULE_NAMES = {"ema5": "EMA5 rule stop", "emabuy": "EMA buy 15M rule stop", "ngfvg": "FVG after CHoCH rule stop",
              "trend200": "EMA200 trendline F1 rule stop", "asiabo": "Asia box breakout rule stop", "newsbr": "News bracket rule stop", "asiafvg": "Asia sweep FVG 5M rule stop"}


def load_exc(path: Path = EXC_PATH) -> dict:
    return load(path)


def add_exc(rows: list[dict], path: Path = EXC_PATH) -> None:
    if not rows:
        return
    d = load(path)
    for r in rows:
        d[f"{r['event_key']}|{r['market']}|{r['method_version']}"] = {"event_key": r["event_key"], "market": r["market"],
                                                                     **{k: r[k] for k in ("release_ms", "ref_close", "down_1m", "up_1m",
                                                                                          "down_5m", "up_5m", "path", "method_version")}}
    alert_store._write(path, d)


def excursions(type_key: str, market: str, data: dict | None = None, before_ms: int | None = None) -> list[dict]:
    data = load_exc() if data is None else data
    return sorted((r for r in data.values() if r["market"] == market and r["event_key"].split(":", 1)[0] == type_key
                   and r.get("method_version") == reactions.EXC_VERSION and (before_ms is None or r["release_ms"] < before_ms)),
                  key=lambda r: r["release_ms"])


def stop_risk(rows: list[dict], stop: float) -> dict:
    """For a stop `stop` points from the release price: per side, how many past releases reached it within 1 and 5
    minutes, and of those within 5, how many closed back past it within 30 minutes."""
    out = {"n": len(rows), "stop": stop}
    for side in ("long", "short"):
        hits = [reactions.stop_hit(r, side, stop, 5) for r in rows]
        h5 = [h for h in hits if h[0] is not None]
        out[side] = {"1m": sum(h[0] == 0 for h in h5), "5m": len(h5), "back": sum(h[1] is not None for h in h5)}
    return out


def stop_line(risk: dict, market: str, label: str, side: str | None = None) -> str:
    """Plain facts with n. `side` given (a trade or setup): only that side; else both."""
    dp = 3 if market == "natgas" else 2
    if not risk.get("n"):
        return f"vs {label} {risk.get('stop', 0):.{dp}f}: no past release measured yet"
    n = risk["n"]
    part = lambda s, w: (f"moved past it against a {w} in {risk[s]['5m']} of {n} within 5 min "  # noqa: E731
                         f"({risk[s]['1m']} in the first minute) · came back past it within 30 min {risk[s]['back']} of {risk[s]['5m']}")
    if side:
        return f"vs {label} {risk['stop']:.{dp}f} ({side.upper()}): " + part(side, side)
    return (f"vs {label} {risk['stop']:.{dp}f}: against a long {risk['long']['5m']} of {n}, against a short "
            f"{risk['short']['5m']} of {n} within 5 min · came back within 30 min {risk['long']['back']} of "
            f"{risk['long']['5m']} / {risk['short']['back']} of {risk['short']['5m']}")


def rule_stops(path: Path = RULE_STOPS) -> dict:
    """market → strategy → {median, n, computed_ms}: each rule's typical stop from its own past trades."""
    return load(path)


# ---- severity: how big this release has been on each market, from our own candles (descriptive, never a forecast) ----

SEVERITY = ((8.0, "🔴", "HIGH"), (4.0, "🟠", "MEDIUM"), (0.0, "🟢", "LOW"))
MIN_RATED = 5
SHORT = {"xau": "GOLD", "xag": "SILVER", "natgas": "NATGAS", "cl": "CRUDE", "btc": "BTC", "eth": "ETH"}


def severity(st: dict | None) -> tuple[str, str]:
    """(icon, word) from the median release minute × a normal minute. Fewer than MIN_RATED releases: not rated.
    Owner, 07-11-2026: "I want severity of news always to take decision"."""
    if not st or st.get("n", 0) < MIN_RATED:
        return "⚪", "NOT RATED"
    x = float(st["median_x"])
    return next((icon, word) for cut, icon, word in SEVERITY if x >= cut)


def severity_part(st: dict | None, market: str) -> str:
    icon, word = severity(st)
    if word == "NOT RATED":
        return f"{icon} {SHORT[market]} not rated (n {(st or {}).get('n', 0)})"
    dp = 3 if market == "natgas" else 2
    x = float(st["median_x"])
    xs = f"{x:.0f}×" if x >= 10 else f"{x:.1f}×"
    return f"{icon} {SHORT[market]} {word} ({float(st['median']):.{dp}f}, {xs})"


def severity_line(type_key: str, stats: dict, markets=("xau", "xag", "natgas", "cl"), indent: str = "") -> str:
    """All four markets, one per line, highest first, so the market it hits hardest leads."""
    rank = {"HIGH": 0, "MEDIUM": 1, "LOW": 2, "NOT RATED": 3}
    ms = sorted(markets, key=lambda m: (rank[severity(stats.get((type_key, m)))[1]],
                                         -float((stats.get((type_key, m)) or {}).get("median_x") or 0)))
    return f"{indent}Severity:" + "".join(f"\n{indent}   {severity_part(stats.get((type_key, m)), m)}" for m in ms)


SEVERITY_NOTE = "Severity = median size of the release minute vs a normal minute, past releases on CoinDCX (≥8× HIGH, ≥4× MEDIUM)."
