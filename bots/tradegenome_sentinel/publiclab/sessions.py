"""Session watch for the public lab (doc 111 §3.1, owner 13 Dec 2026: "Finish 13 14").

For each session strategy on a CoinDCX market (never NSE / MCX), the last 7 sessions that ended at least the venue's
lag ago (1 day): the 1-minute candles of the session and its lead-in, the strategy's box drawn from those candles, and
the trades it took in that session (with their replay when published). The page plays it like a replay, with the
countdown to the next session. Writes sessions/<id>__<market>__<yyyy-mm-dd IST>.json (the coordinator's contract: kind session, v 1,
bars, story {frame, steps, levels, lines}, outcome {traded, words, entry_ms}, next_session_ms, session_name, tag); the strategy file lists them
(`sessions`, newest first). Nightly, low priority:
    nice -n 19 python -m bots.tradegenome_sentinel.publiclab sessions
"""
from __future__ import annotations

import json
import time
from datetime import datetime, timedelta
from pathlib import Path
from zoneinfo import ZoneInfo

from datetime import timezone

from bots.tradegenome_sentinel.publiclab import guard, publish

KEEP = 7
IST = timezone(timedelta(hours=5, minutes=30))
# the session strategies: lead-in before the session start, and the box the rule draws (same clock as the session)
WATCH = {
    "asia-box-breakout": {"lead_h": 6, "box": ("00:00", "06:00"), "box_label": "Asia box", "name": "London session"},
    "asia-sweep-fvg": {"lead_h": 7, "box": ("13:00", "17:00"), "box_label": "Box", "name": "Asia session"},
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
    """The rule's box from the session's own candles, in the story's line shape (lab-story.js draws it)."""
    tz = ZoneInfo(session["tz"])
    d = datetime.fromisoformat(date).date()
    lo_ms, hi_ms = (int(_at(d, t, tz).timestamp() * 1000) for t in spec["box"])
    inside = [b for b in bars if lo_ms <= int(b[0]) < hi_ms]
    if not inside:
        return []
    hi, lo = max(float(b[2]) for b in inside), min(float(b[3]) for b in inside)
    return [{"kind": "box", "points": [[lo_ms, hi], [hi_ms, hi]], "label": f"{spec['box_label']} high {hi:g}",
             "tip": f"{spec['box_label']} high: the highest 1M high in the box window"},
            {"kind": "box", "points": [[lo_ms, lo], [hi_ms, lo]], "label": f"{spec['box_label']} low {lo:g}",
             "tip": f"{spec['box_label']} low: the lowest 1M low in the box window"}]


def story_of(out: Path, key: str, trade: dict | None, lines: list[dict], start: int, end: int, box_end: int, frame_from: int) -> dict:
    """Steps and levels: the session opening, the box, and (when it traded) the trade's own story steps + levels."""
    steps = [{"ms": box_end, "phase": "setup", "step": "Box complete", "text": "the box for this session is set"},
             {"ms": start, "phase": "forming", "step": "Session opens", "text": "the rule watches for its setup"}]
    levels, rlines = [], []
    if trade and trade.get("replay"):
        try:
            rp = json.loads((out / trade["replay"]).read_text(encoding="utf-8"))
            st = rp.get("story") or {}
            steps += [x for x in st.get("steps") or [] if x.get("phase") in ("pending", "entered", "ended")]
            levels, rlines = st.get("levels") or [], [ln for ln in st.get("lines") or [] if ln.get("kind") != "box"]
        except (OSError, ValueError):
            pass
    else:
        steps.append({"ms": end, "phase": "ended", "step": "Session over", "text": "no trade in this session"})
    steps.sort(key=lambda x: int(x["ms"]))
    for n, x in enumerate(steps, start=1):
        x["n"] = n
    base = {"strategy": key.split("__", 1)[0], "name": "", "side": None, "tf": None, "tf_ms": None, "key": None, "head": "",
            "touches": [], "candles": [], "series": [], "path": [], "checks": [], "facts": [], "now": None,
            "phase": steps[-1]["phase"] if steps else None, "now_text": ""}  # every key the story player reads
    if trade and trade.get("replay"):
        try:
            base.update({k: v for k, v in (json.loads((out / trade["replay"]).read_text(encoding="utf-8")).get("story") or {}).items()
                         if k not in ("frame", "steps", "levels", "lines")})
        except (OSError, ValueError):
            pass
    return {**base, "frame": {"from_ms": frame_from, "to_ms": end}, "steps": steps, "levels": levels, "lines": lines + rlines,
            "phases": ["forming", "setup", "pending", "entered", "ended"], "numbered": True}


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
        tf = doc.get("timeframe") or "1M"
        tf_ms = 900_000 if "15M" in tf else 300_000 if "5M" in tf else 60_000
        for sdate, a, b in past_sessions(doc["session"], cut):
            date = datetime.fromtimestamp(a / 1000, IST).date().isoformat()  # the file's date is the IST date
            if date >= datetime.fromtimestamp(now_ms / 1000, IST).date().isoformat():
                continue
            name = f"sessions/{key}__{date}.json"
            if (out / name).is_file():
                continue  # a past session never changes
            lead = a - spec["lead_h"] * 3600_000
            bars_ = gb(lead, b)
            if not bars_:
                continue
            took = [x for x in trades if lead <= int(x["entry_ms"]) < b]
            trade = took[0] if took else None
            tz = ZoneInfo(doc["session"]["tz"])
            box_end = int(_at(datetime.fromisoformat(sdate).date(), spec["box"][1], tz).timestamp() * 1000)
            lines = box_lines(bars_, doc["session"], sdate, spec)
            words = ("A trade was taken in this session; see its replay." if trade else
                     "No trade in this session: the rule's conditions were not all met.")
            body = {"kind": "session", "v": 1, "id": s["id"], "market": s["market"], "tf": tf, "tf_ms": tf_ms, "date": date,
                    "session_name": spec.get("name", "Session"), "bars": bars_,
                    "story": story_of(out, key, trade, lines, a, b, box_end, lead),
                    "outcome": {"traded": bool(trade), "words": words, "entry_ms": trade["entry_ms"] if trade else None},
                    "next_session_ms": doc.get("next_session_ms"), "tag": doc.get("tag"),
                    "start_ms": a, "end_ms": b, "name": doc["name"], "market_name": doc["market"]["name"]}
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
        rows.append({"date": d["date"], "file": f"sessions/{f.name}", "traded": (d.get("outcome") or {}).get("traded", False),
                     "start_ms": d["start_ms"], "end_ms": d["end_ms"]})
    return rows
