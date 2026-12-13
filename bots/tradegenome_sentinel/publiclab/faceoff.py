"""Face-offs for the public lab (doc 111 §3.1, owner 13 Dec 2026: "Finish 13 14").

Per period, at most one pair per CoinDCX market: two strategies already on paper there meet; visitors pick a winner on
the page (picks close when the period starts); the period's paper result in R after fees decides. Equal R (to 0.01)
goes to the one with fewer losing trades; still equal = tie. Only paper trades already public count (the 1-day lag),
so the result trails by a day and the period is final one day after it ends.

Periods: the first is 15–31 Dec 2026 (id 2026-12-15); from January, calendar months (id yyyy-mm-01), each written on the
25th of the month before. The pairs are chosen once, when a period's file is first written, and never changed: per
market, the two strategies on paper since before the period with the most paper trades closed in the previous month.
Writes faceoff/<id>.json (plain, no envelope) and faceoff/index.json; recomputed by the nightly lab job:
    python -m bots.tradegenome_sentinel.publiclab faceoff
"""
from __future__ import annotations

import json
import time
from datetime import datetime, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.publiclab import guard, publish

IST = timezone(timedelta(hours=5, minutes=30))
FIRST = "2026-12-15"
MARKET_NAMES = {}  # filled from the strategy files
RULE = "The period's paper result in R after fees decides. Equal R goes to the one with fewer losing trades."


def _ms(d: datetime) -> int:
    return int(d.timestamp() * 1000)


def period(pid: str) -> dict:
    y, m, d = (int(x) for x in pid.split("-"))
    start = datetime(y, m, d, tzinfo=IST)
    nxt = datetime(y + (m == 12), m % 12 + 1, 1, tzinfo=IST)
    title = (f"{d} to {(nxt - timedelta(days=1)).day} {start.strftime('%B')}" if d != 1 else start.strftime("%B %Y"))
    return {"id": pid, "title": title, "from_ms": _ms(start), "to_ms": _ms(nxt) - 1000, "picks_close_ms": _ms(start)}


def due_periods(now_ms: int) -> list[str]:
    """Every period that has started, plus next month's once it is the 25th or later (IST)."""
    now = datetime.fromtimestamp(now_ms / 1000, IST)
    ids, cur = [FIRST], datetime(2027, 1, 1, tzinfo=IST)
    while cur <= now or (cur - now <= timedelta(days=7) and now.day >= 25):
        ids.append(cur.strftime("%Y-%m-%d"))
        cur = datetime(cur.year + (cur.month == 12), cur.month % 12 + 1, 1, tzinfo=IST)
    first = period(FIRST)
    return [i for i in ids if i != FIRST or now_ms >= first["from_ms"] - 3 * publish.DAY_MS]


def _docs(out: Path) -> dict[str, dict]:
    idx = json.loads((out / "index.json").read_text(encoding="utf-8"))
    docs = {}
    for s in idx.get("strategies") or []:
        key = f"{s['id']}__{s['market']}"
        try:
            d = json.loads((out / "strategy" / f"{key}.json").read_text(encoding="utf-8"))
        except (OSError, ValueError):
            continue
        if (d.get("market") or {}).get("venue") == "coindcx":
            docs[key] = d
    return docs


def _closed(doc: dict, lo: int, hi: int) -> list[dict]:
    return [t for t in (doc.get("paper") or {}).get("trades") or [] if lo <= int(t["exit_ms"]) <= hi and t.get("r") is not None]


def choose_pairs(docs: dict[str, dict], p: dict) -> list[list[str]]:
    """Per market, the two strategies on paper since before the period with the most trades in the month before."""
    lo = p["from_ms"] - 31 * publish.DAY_MS
    by_market: dict[str, list[tuple[int, str]]] = {}
    for key, d in docs.items():
        since = (d.get("paper") or {}).get("since_ms")
        if since is None or since > p["from_ms"]:
            continue
        by_market.setdefault(key.split("__", 1)[1], []).append((len(_closed(d, lo, p["from_ms"])), key))
    pairs = []
    for mk in sorted(by_market):
        rows = sorted(by_market[mk], key=lambda r: (-r[0], r[1]))
        if len(rows) >= 2:
            pairs.append([rows[0][1], rows[1][1]])
    return pairs


def side(doc: dict, key: str, lo: int, hi: int) -> dict:
    ts = _closed(doc, lo, hi)
    wins = sum(1 for t in ts if t["result"] == "win")
    return {"key": key, "id": doc["id"], "name": doc["name"], "market": key.split("__", 1)[1],
            "trades": len(ts), "net_r": round(float(sum(t["r"] for t in ts)), 2), "losses": sum(1 for t in ts if t["result"] == "loss"),
            "win_pct": round(100 * wins / len(ts), 1) if ts else None}


def decide(a: dict, b: dict) -> str:
    if abs(a["net_r"] - b["net_r"]) >= 0.01:
        return "a" if a["net_r"] > b["net_r"] else "b"
    if a["losses"] != b["losses"]:
        return "a" if a["losses"] < b["losses"] else "b"
    return "tie"


def build(pid: str, docs: dict[str, dict], out: Path, cfg: dict, now_ms: int) -> dict | None:
    p = period(pid)
    path = out / "faceoff" / f"{pid}.json"
    old = json.loads(path.read_text(encoding="utf-8")) if path.is_file() else None
    keys = [[pr["a"]["key"], pr["b"]["key"]] for pr in old["pairs"]] if old else \
        ((cfg.get("faceoff") or {}).get("pairs") or {}).get(pid) or choose_pairs(docs, p)
    final = now_ms >= p["to_ms"] + publish.DAY_MS
    pairs = []
    for ka, kb in keys:
        if ka not in docs or kb not in docs:
            continue
        a, b = side(docs[ka], ka, p["from_ms"], p["to_ms"]), side(docs[kb], kb, p["from_ms"], p["to_ms"])
        mk = ka.split("__", 1)[1]
        pairs.append({"id": f"{docs[ka]['market']['name'].lower().replace(' ', '-')}-1", "market": mk,
                      "market_name": docs[ka]["market"]["name"], "a": a, "b": b,
                      "result": {"a_r": a["net_r"], "a_n": a["trades"], "b_r": b["net_r"], "b_n": b["trades"],
                                 "winner": decide(a, b) if final else None, "as_of_ms": now_ms - publish.DAY_MS}})
    if not pairs:
        return None
    return {**p, "final": final, "pairs": pairs, "rule": RULE,
            "note": "Paper trades only, shown a day late. Past results, not a forecast."}


def run(out: Path = publish.OUT, cfg: dict | None = None, now_ms: int | None = None) -> dict:
    cfg = cfg or publish.config()
    now_ms = now_ms or int(time.time() * 1000)
    docs = _docs(out)
    done, refused = [], []
    for pid in due_periods(now_ms):
        doc = build(pid, docs, out, cfg, now_ms)
        if doc is None:
            continue
        if guard.check(doc, cfg):
            refused.append({"id": pid, "why": guard.check(doc, cfg)[:3]})
            continue
        publish._write(out, f"faceoff/{pid}.json", doc)
        done.append(pid)
    ids = sorted(p.stem for p in (out / "faceoff").glob("????-??-??.json")) if (out / "faceoff").is_dir() else []
    current = next((i for i in reversed(ids) if period(i)["from_ms"] <= now_ms), ids[0] if ids else None)
    publish._write(out, "faceoff/index.json", {"current": current, "periods": ids})
    return {"done": done, "refused": refused, "current": current}
