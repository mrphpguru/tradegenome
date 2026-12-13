"""Session watch for the public lab (doc 111 §3.1, owner 13 Dec 2026: "Finish 13 14").

For each session strategy on a CoinDCX market (never NSE / MCX), the last 7 sessions that ended at least the venue's
lag ago (1 day): the 1-minute candles of the session and its lead-in, the strategy's box drawn from those candles, and
the trades it took in that session (with their replay when published). The page plays it like a replay, with the
countdown to the next session. Writes sessions/<id>__<market>__<yyyy-mm-dd>.json; the strategy file lists them
(`sessions`, newest first). Nightly, low priority:
    nice -n 19 python -m bots.tradegenome_sentinel.publiclab sessions
"""
from __future__ import annotations

import json
import time
from datetime import datetime, timedelta
from pathlib import Path
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel.publiclab import guard, publish

KEEP = 7
# the session strategies: lead-in before the session start, and the box the rule draws (same clock as the session)
WATCH = {
    "asia-box-breakout": {"lead_h": 6, "box": ("00:00", "06:00"), "box_label": "Asia box"},
    "asia-sweep-fvg": {"lead_h": 7, "box": ("13:00", "17:00"), "box_label": "Box (13:00–17:00 New York)"},
}


def _at(day, hhmm: str, tz: ZoneInfo) -> datetime:
    if hhmm == "24:00":
        return datetime(day.year, day.month, day.day, tzinfo=tz) + timedelta(days=1)
    h, m = (int(x) for x in hhmm.split(":"))
    return datetime(day.year, day.month, day.day, h, m, tzinfo=tz)


def past_sessions(session: dict, cut_ms: int, n: int = KEEP) -> list[tuple[str, int, int]]:
    """The last n sessions (date in the session's clock, start ms, end ms) that ended before the cut."""
    tz = ZoneInfo(session["tz"])
    day = datetime.fromtimestamp(cut_ms / 1000, tz).date()
    out = []
    for _ in range(40):
        if day.weekday() in session.get("days", range(7)):
            a, b = _at(day, session["start"], tz), _at(day, session["end"], tz)
            if b.timestamp() * 1000 <= cut_ms:
                out.append((day.isoformat(), int(a.timestamp() * 1000), int(b.timestamp() * 1000)))
                if len(out) == n:
                    break
        day -= timedelta(days=1)
    return out


def box_lines(bars: list[list], session: dict, date: str, spec: dict) -> list[dict]:
    tz = ZoneInfo(session["tz"])
    d = datetime.fromisoformat(date).date()
    lo_ms, hi_ms = (int(_at(d, t, tz).timestamp() * 1000) for t in spec["box"])
    inside = [b for b in bars if lo_ms <= int(b[0]) < hi_ms]
    if not inside:
        return []
    hi, lo = max(float(b[2]) for b in inside), min(float(b[3]) for b in inside)
    return [{"kind": "box", "label": f"{spec['box_label']} high", "price": hi, "from_ms": lo_ms, "to_ms": hi_ms},
            {"kind": "box", "label": f"{spec['box_label']} low", "price": lo, "from_ms": lo_ms, "to_ms": hi_ms}]


def run(out: Path = publish.OUT, cfg: dict | None = None, now_ms: int | None = None, conn=None, get_bars=None) -> dict:
    cfg = cfg or publish.config()
    now_ms = now_ms or int(time.time() * 1000)
    from bots.tradegenome_sentinel import markets
    if conn is None and get_bars is None:
        from bots.tradegenome_sentinel.store import db
        conn = db.connect()
    idx = json.loads((out / "index.json").read_text(encoding="utf-8"))
    written = []
    for s in idx.get("strategies") or []:
        spec = WATCH.get(s["id"])
        key = f"{s['id']}__{s['market']}"
        doc = json.loads((out / "strategy" / f"{key}.json").read_text(encoding="utf-8")) if spec else None
        if not doc or not doc.get("session") or (doc.get("market") or {}).get("venue") != "coindcx":
            continue
        m = markets.get(s["market"])
        cut = publish.cut_ms("coindcx", now_ms, cfg)
        gb = get_bars or (lambda lo, hi, p=m.pair: publish.bars(conn, p, lo, hi))
        trades = (doc.get("paper") or {}).get("trades") or []
        for date, a, b in past_sessions(doc["session"], cut):
            name = f"sessions/{key}__{date}.json"
            if (out / name).is_file():
                continue  # a past session never changes
            lead = a - spec["lead_h"] * 3600_000
            bars_ = gb(lead, b)
            if not bars_:
                continue
            took = [{"entry_ms": t["entry_ms"], "exit_ms": t["exit_ms"], "side": t["side"], "result": t["result"], "r": t.get("r"),
                     "replay": t.get("replay")} for t in trades if lead <= int(t["entry_ms"]) < b]
            body = {"id": s["id"], "market": s["market"], "market_name": doc["market"]["name"], "name": doc["name"], "date": date,
                    "tz": doc["session"]["tz"], "from_ms": lead, "start_ms": a, "end_ms": b, "bars": bars_,
                    "lines": box_lines(bars_, doc["session"], date, spec), "trades": took,
                    "words": (f"{len(took)} paper {'trade' if len(took) == 1 else 'trades'} in this session."
                              if took else "No trade in this session: the rule's conditions were not all met."),
                    "tag": doc.get("tag"), "note": "Past session, shown a day late. Education only, not advice."}
            if guard.check({k: v for k, v in body.items() if k != "bars"}, cfg):
                continue
            publish._write(out, name, body)
            written.append(name)
        # keep only the newest KEEP per strategy
        files = sorted((out / "sessions").glob(f"{key}__????-??-??.json")) if (out / "sessions").is_dir() else []
        for old in files[:-KEEP]:
            old.unlink()
    return {"written": written}


def listing(out: Path, key: str) -> list[dict]:
    """strategy.sessions: the session files kept for this strategy, newest first."""
    folder = out / "sessions"
    rows = []
    for f in sorted(folder.glob(f"{key}__????-??-??.json"), reverse=True) if folder.is_dir() else []:
        try:
            d = json.loads(f.read_text(encoding="utf-8"))
        except (OSError, ValueError):
            continue
        rows.append({"date": d["date"], "file": f"sessions/{f.name}", "trades": len(d.get("trades") or []),
                     "start_ms": d["start_ms"], "end_ms": d["end_ms"]})
    return rows
