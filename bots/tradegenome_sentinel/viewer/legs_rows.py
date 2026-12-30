"""A builder trade's legs as the chart's leg rows (doc 116 items 116-1 and 116-2, drawing 137).

The chart reads the finished Story of a paper trade (made by sentinel@stories: alerts/stories.py, with the builder's own
calculation → strategies/legs_play.py build, the `play` block) and only reshapes it into the `position` that RSI 52/32 already
sends (alerts/rsi5232.py story): no market maths, no rule engine in a chart viewer (speed rule). Missing: it asks for it and
answers "Loading the legs…"; the page asks again.
"""
from __future__ import annotations

import json
import time

ASK_EVERY_S = 60
WAIT = "Loading the legs…"


def _cp(leg: dict) -> str:
    return "future" if leg.get("strike") is None else "put" if "put" in str(leg.get("name")).lower() else "call"


def _hedges(legs: list[dict]) -> set:
    """The bought options that protect something: a future's option, or a wing cheaper than what was sold."""
    first = [lg for lg in legs if not lg.get("again")]
    sold = [float(lg["entry"]) for lg in first if lg["side"] == "sell" and lg.get("strike") is not None]
    fut = any(lg.get("strike") is None for lg in first)
    return {lg["n"] for lg in first if lg["side"] == "buy" and lg.get("strike") is not None and (fut or sold and float(lg["entry"]) < max(sold))}


def position(play: dict | None, und: str) -> dict | None:
    """The play block → the chart's `position`: one line per entry of a leg, the trade's span, its limits (before charges)
    and its result after charges once it is over."""
    if not play or not play.get("legs"):
        return None
    hedge, legs = _hedges(play["legs"]), []
    for lg in sorted(play["legs"], key=lambda x: (x["n"], x.get("again") or 0)):
        parts = [[int(m), float(v), q, w] for m, v, q, w in lg.get("parts") or []]
        role = "sold" if lg["side"] == "sell" else "hedge" if lg["n"] in hedge else "bought"
        wait = lg.get("wait")
        legs.append({"n": lg["n"], "again": int(lg.get("again") or 0), "name": lg["name"], "role": role, "cp": _cp(lg), "strike": lg.get("strike"),
                     "tag": {"sold": "SOLD", "hedge": "INSURANCE", "bought": "BOUGHT"}[role], "qty": lg["qty"], "lots": lg.get("lots"),
                     "open_ms": int(lg["from_ms"]), "open_px": float(lg["entry"]),
                     "close_ms": int(lg["to_ms"]) if lg.get("to_ms") is not None else None, "close_px": parts[-1][1] if parts and lg.get("to_ms") is not None else None,
                     "parts": parts, "why": parts[-1][3] if parts else None, "wait": {"to_ms": wait.get("to_ms"), "price": wait.get("price")} if wait else None,
                     "prices": [[int(m), float(v)] for m, v in lg.get("px") or [] if v is not None],
                     "stop": [[int(m), float(v)] for m, v in lg.get("stop") or [] if v is not None]})
    lim = play.get("limits") or {}
    return {"und": und, "lot": 1, "start_ms": int(play["from_ms"]), "end_ms": int(play["to_ms"]) if play.get("to_ms") is not None else None,
            "last_ms": play.get("last_ms"), "last_day": play.get("last_day"), "net_inr": play.get("net"), "charges": play.get("charges"),
            "limits": {k: lim[k] for k in ("profit", "loss") if isinstance(lim.get(k), (int, float))},
            "legs": legs}


def _tf(st: dict, pos: dict) -> tuple[str, int]:
    """The candles it opens on: the rule's own, or smaller ones when the trade is only a few of those long, so that its
    rows have a width (35 minutes are three candles of 15M)."""
    own, ms = int(st.get("tf_ms") or 0), (pos["end_ms"] or pos["last_ms"] or pos["start_ms"]) - pos["start_ms"]
    for name, minutes in (("15M", 15), ("5M", 5), ("3M", 3), ("1M", 1)):
        if minutes * 60_000 < own and (ms >= 20 * minutes * 60_000 or minutes == 1) and ms < 20 * own:
            return name, minutes * 60_000
    return st.get("tf"), own


def story_of(body: dict, market: str) -> dict | None:
    """The builder's answer → the Story view's story with its legs; None when it has none or belongs to another market."""
    st = body.get("story") or {}
    pos = position(st.get("play"), (st.get("play") or {}).get("index") or "") if body.get("market") == market else None
    if not pos:
        return None
    tf, tf_ms = _tf(st, pos)
    steps = _steps(st["play"], body.get("bars") or [], tf) or [{**x, "tf": tf} for x in st.get("steps") or []]
    return {**{k: v for k, v in st.items() if k not in ("play", "charts", "legs")}, "tf": tf, "tf_ms": tf_ms,
            "steps": steps, "phases": ["entered", "ended"], "no_bells": True, "position": pos, "multi": True}


def _steps(play: dict, bars: list, tf: str) -> list[dict]:
    """The play block's own steps (which leg opened, closed, waits, is open now: legs_play) in the Story view's shape, each
    numbered on its candle at the market's price then. The rule engine's generic steps ("Leg stop") say less."""
    from bisect import bisect_right
    rows = sorted(bars)
    at = [int(b[0]) for b in rows]
    steps = play.get("steps") or []
    out = []
    for i, x in enumerate(steps):
        k = bisect_right(at, int(x["ms"])) - 1
        ended = play.get("to_ms") is not None and i == len(steps) - 1
        out.append({"n": x["n"], "ms": int(x["ms"]), "when": x["when"] if " " in str(x.get("when") or "") else None, "tf": tf, "step": x["title"], "text": x["text"],
                    "phase": "ended" if ended else "entered", "now": f"{x['title']}. {x['text']}", "ring": False, "pos": "below",
                    "price": float(rows[k][4]) if k >= 0 else None})
    return out


def read(version: int, conf_ms: int, market: str, conn=None, now: float | None = None):
    """(story, why not, status) from the Story sentinel@stories made (alerts/stories.py, doc 116 item 116-2). A missing one, or an
    open trade's, is asked for at most once a minute: that also tells the job that someone is looking."""
    from bots.tradegenome_sentinel.alerts import stories
    from bots.tradegenome_sentinel.publiclab import builder
    r, pfx = conn or builder.connect()
    key = pfx + stories.key(version, conf_ms, market)
    raw = r.get(key)
    body = json.loads(raw) if raw else None
    st = story_of(body, market) if body else None
    if body and st is None:
        return None, "no legs", 404
    if (st is None or st["position"]["end_ms"] is None) and r.set(f"{key}:asked", int(now or time.time()), nx=True, ex=ASK_EVERY_S if st else 5):
        r.rpush(pfx + stories.WANT, json.dumps({"version": version, "conf_ms": conf_ms, "market": market}))
    if st:
        return st, None, 200
    why = r.get(f"{key}:why")
    if why:
        return None, "no legs" if why == stories.NOT_PAPER else why, 404
    return None, WAIT, 202
