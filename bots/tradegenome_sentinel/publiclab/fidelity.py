"""Fidelity (SB-4 P4, owner 19 Dec 2026 "go P4"): does our reading of a video trade the way the creator showed?

The video's example trades are read by the same single Gemini call as the rule (draft.examples: video time, symbol,
chart timeframe, date / time when readable, side, the prices she points at). Each example is PLACED on our data — its
symbol mapped to one of our markets by config/market_packs.json `aliases`, its day from the date read on the chart — and
every reading is replayed on that day (ir_eval, the one engine). The closest trade of the reading is scored 0–100:

  side 40 · time 20 (within 30 min; 10 when the example has no time) · entry 20 (error vs the example's risk, after
  a fixed price offset for futures basis, at most 1.5 %) · risk size 10 · result 10

An example that cannot be placed says why (a market we have no data for, a day before our data, no date on the chart)
and never counts; a reading's fidelity is the mean of its placed examples, None when none could be placed. No AI
judges a match: the comparison is ours, cheap and repeatable.
"""
from __future__ import annotations

import json
from datetime import datetime, timedelta
from statistics import median
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel.publiclab import publish

DAY_MS = 86_400_000
MAX_OFFSET = 0.015
PASS = 60  # a reading at or above this many points is faithful enough to be the factory's best


def market_of_symbol(symbol: str, exchange: str | None = None) -> str | None:
    """Our market for a symbol a video shows, from config/market_packs.json `aliases` (one list for the whole project, owner
    28 Dec 2026): the pack the video names (MCX / NSE) first, else the dollar markets (Crypto pack), then NSE, then MCX."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    s = "".join(str(symbol or "").upper().split())
    packs = json.loads((publish.REPO / "config" / "market_packs.json").read_text(encoding="utf-8"))["packs"]
    order = sorted(packs, key=lambda p: (p["id"] != str(exchange or "").lower(), ["crypto", "nse", "mcx"].index(p["id"]) if p["id"] in ("crypto", "nse", "mcx") else 9))
    for p in order:
        for a in p["assets"]:
            if a.get("market") and (s in {"".join(x.upper().split()) for x in a.get("aliases") or []} or s == str(a["market"]).upper()):
                return ir_eval.MARKET.get(a["market"], a["market"])
    return None


def _instant(ex: dict, tz: str) -> tuple[int, int | None] | None:
    """(start of the example's day, its entry instant or None) in ms."""
    if not ex.get("date"):
        return None
    z = ZoneInfo(ex.get("tz") or tz)
    d = datetime.fromisoformat(ex["date"]).replace(tzinfo=z)
    t = None
    if ex.get("time"):
        h, m = (int(x) for x in ex["time"].split(":"))
        t = int(d.replace(hour=h, minute=m).timestamp() * 1000)
    return int(d.timestamp() * 1000), t


def score(ex: dict, tr: dict, t_ex: int | None) -> tuple[int, dict]:
    """0–100 for one of our trades against one example, with the parts."""
    side = 40 if tr["side"] == ex["side"] else 0
    if not side:
        return 0, {"side": 0}
    parts = {"side": side}
    if t_ex is not None and tr.get("entry_ms"):
        parts["time"] = round(20 * max(0.0, 1 - abs(tr["entry_ms"] - t_ex) / 1_800_000))
    else:
        parts["time"] = 10
    pairs = [(ex[k], float(tr[k])) for k in ("entry", "stop", "target") if ex.get(k) and tr.get(k)]
    off = median(a - b for a, b in pairs) if pairs else 0.0
    px = float(tr["entry"])
    if abs(off) > MAX_OFFSET * px:
        off = 0.0
    ex_risk = abs(ex["entry"] - ex["stop"]) if ex.get("entry") and ex.get("stop") else None
    our_risk = abs(float(tr["entry"]) - float(tr["stop"])) if tr.get("stop") else None
    if ex.get("entry") and ex_risk:
        parts["entry"] = round(20 * max(0.0, 1 - abs(ex["entry"] - off - px) / ex_risk))
    else:
        parts["entry"] = 10
    if ex_risk and our_risk:
        parts["risk"] = round(10 * max(0.0, 1 - abs(our_risk - ex_risk) / ex_risk))
    else:
        parts["risk"] = 5
    parts["result"] = 10 if ex.get("result") and ex["result"] == tr.get("status") else (5 if not ex.get("result") else 0)
    parts["offset"] = round(off, 4)
    return sum(v for k, v in parts.items() if k != "offset"), parts


def check(readings: list[dict], examples: list[dict], minutes_of=None) -> dict:
    """{reading key: {fidelity, placed, examples: [...]}} and the examples' placement notes."""
    from bots.tradegenome_sentinel.strategies import bench, ir_eval
    minutes_of = minutes_of or bench.load_minutes
    out = {r["key"]: {"fidelity": None, "placed": 0, "examples": []} for r in readings}
    cache: dict = {}
    for ex in examples:
        mk = market_of_symbol(ex.get("symbol"))
        for r in readings:
            row = {"at": ex.get("at"), "symbol": ex.get("symbol"), "side": ex.get("side"), "date": ex.get("date")}
            rmk = ir_eval.market_of(r["ir"])
            when = _instant(ex, r["ir"]["tz"])
            if mk is None:
                row.update(status="skipped", why=f"{ex.get('symbol') or 'its market'} is not a market we have data for")
            elif mk != rmk:
                row.update(status="skipped", why=f"shown on {ex.get('symbol')}, this reading trades {rmk}")
            elif when is None:
                row.update(status="skipped", why="no date readable on the chart")
            else:
                day0, t_ex = when
                k = (mk, day0)
                if k not in cache:
                    cache[k] = minutes_of(mk, day0 - 7 * DAY_MS, day0 + 2 * DAY_MS) or {}
                mins = cache[k]
                if not any(day0 - DAY_MS <= t <= day0 + 2 * DAY_MS for t in mins):
                    row.update(status="skipped", why=f"no {mk} candles on {ex['date']} (before our data or a closed day)")
                else:
                    rows = ir_eval.past_ir(r["ir"], mins, since_ms=day0 - DAY_MS)["setups"]
                    lo, hi = (t_ex - 12 * 3_600_000, t_ex + 12 * 3_600_000) if t_ex else (day0 - 6 * 3_600_000, day0 + 30 * 3_600_000)
                    near = [t for t in rows if t.get("entry_ms") and lo <= t["entry_ms"] <= hi]
                    best = max(((score(ex, t, t_ex), t) for t in near), key=lambda x: x[0][0], default=None)
                    if best is None:
                        row.update(status="placed", score=0, why="our reading took no trade that day")
                    else:
                        (pts, parts), t = best
                        row.update(status="placed", score=pts, parts=parts,
                                   our={k2: t.get(k2) for k2 in ("side", "entry_ms", "entry", "stop", "target", "status")})
            out[r["key"]]["examples"].append(row)
    for v in out.values():
        placed = [e["score"] for e in v["examples"] if e["status"] == "placed"]
        v["placed"] = len(placed)
        v["fidelity"] = round(sum(placed) / len(placed)) if placed else None
    return out


def question(examples: list[dict], fid: dict) -> str | None:
    """The one plain question to the owner when the best reading is not faithful (score < PASS on a placed example)."""
    worst = min((e for e in fid["examples"] if e["status"] == "placed"), key=lambda e: e["score"], default=None)
    if worst is None or worst["score"] >= PASS:
        return None
    ex = next((x for x in examples if x.get("at") == worst["at"]), {})
    px = f" at {ex['entry']:g}" if ex.get("entry") else ""
    did = "took no trade there" if not worst.get("our") else f"traded {worst['our']['side']} at {worst['our']['entry']}"
    return f"At {worst['at']} the video {'buys' if ex.get('side') == 'long' else 'sells'}{px} on {ex.get('date')}; our reading {did}. What is different?"
