"""A builder trade's legs as the chart's leg rows (doc 116 item 116-1, drawing 137).

The chart reads the builder's finished Story (made by sentinel@builder: publiclab/builder.py story → strategies/legs_play.py
build, the `play` block) and only reshapes it into the `position` that RSI 52/32 already sends (alerts/rsi5232.py story):
no market maths, no rule engine in a chart viewer (speed rule). Missing or old: it asks sentinel@builder for it once a
minute at most and answers "Loading the legs…"; the page asks again.
"""
from __future__ import annotations

import json
import time

FRESH_S = 120  # an open trade's Story older than this is made again; meanwhile the last one is shown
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
    return {**{k: v for k, v in st.items() if k not in ("play", "charts", "legs")}, "tf": tf, "tf_ms": tf_ms,
            "steps": [{**x, "tf": tf} for x in st.get("steps") or []], "position": pos, "multi": True}


def read(version: int, conf_ms: int, market: str, conn=None, now: float | None = None):
    """(story, why not, status) from sentinel@builder's own answers in Redis. The builder's page keeps its Story with the
    rule's plain start words; ours, asked for without them, is kept beside it (`:chart`) and never replaces it."""
    from bots.tradegenome_sentinel.publiclab import builder
    now = now or time.time()
    r, pfx = conn or builder.connect()
    key = pfx + builder.story_key(version, conf_ms, None)
    best, age = None, None
    for k in (key, key + builder.CHART):
        raw, ttl = r.get(k), r.ttl(k)
        if raw and (age is None or builder.STORY_KEEP_S - ttl < age):
            best, age = raw, builder.STORY_KEEP_S - ttl
    body = json.loads(best) if best else None
    st = story_of(body, market) if body else None
    if body and st is None and (body.get("market") != market or age <= FRESH_S):
        return None, "no legs", 404
    if (st is None or st["position"]["end_ms"] is None and age > FRESH_S) and r.set(f"{key}{builder.CHART}:asked", int(now), nx=True, ex=ASK_EVERY_S):
        r.delete(pfx + builder.RESULT + f"chart:{version}:{conf_ms}")
        r.rpush(pfx + builder.JOBS, json.dumps({"kind": "story", "id": f"chart:{version}:{conf_ms}", "user": 0, "version": version, "conf_ms": conf_ms, "market": None, "words": {}, "by": "chart"}))
    if st:
        return st, None, 200
    said = r.get(pfx + builder.RESULT + f"chart:{version}:{conf_ms}")
    if said and not json.loads(said).get("ok"):
        return None, json.loads(said).get("why") or "This trade's story could not be made.", 404
    return None, WAIT, 202
