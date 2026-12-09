"""Strategy bookkeeping (owner 9 Dec 2026: "very detailed book keeping to understand how a strategy is evolving").

Two parts, both records only:
  snapshots  every strategy × market's tracker answer (the Strategies page's own numbers), compacted and stored once a
             week (Lens, with the Monday review) and on demand: storage/bot-sentinel/strategy_journal/<id>/<market>/<day>.json
  timeline   the dated story from what already exists — the registry's versions, the library entry's decisions, its
             LEARNINGS.md lines and the dated reviews (research_pages) — newest first.
The Strategies page shows both ("📈 How it has evolved", /api/strategies/journal). Nothing here decides anything.

  python -m bots.tradegenome_sentinel.strategies.journal snapshot     # every live strategy × market, now
"""
from __future__ import annotations

import json
import re
import sys
from datetime import UTC, datetime, timedelta
from pathlib import Path

from bots.tradegenome_sentinel.data import native

ROOT = native.STORAGE / "strategy_journal"
IST = timedelta(hours=5, minutes=30)
LIBRARY = Path(__file__).resolve().parents[3] / "docs" / "AiBot" / "TradeGenomeSentinel" / "strategy_library" / "entries"
DATED = re.compile(r"^- (\d{4}-\d{2}-\d{2}) · (.*)")
REVIEW = re.compile(r"(\d{4}-\d{2}-\d{2})")


def _pick(d: dict | None, keys) -> dict | None:
    return None if d is None else {k: d.get(k) for k in keys if k in d}


STAT = ("trades", "wins", "win_pct", "net_usd", "net_pts", "pf", "avg_pts", "worst_dd_usd", "worst_streak", "avg_risk_pts", "per_week")


def compact(full: dict) -> dict:
    """The tracker's answer (/api/strategies/detail) → what is kept each week: results, conditions, sessions,
    execution, health, version and settings."""
    p = full.get("paper") or {}
    b = full.get("baseline") or {}
    conds = {k: {part: v.get(part) for part in ("paper", "backtest", "real") if v.get(part)}
             for k, v in (full.get("by_condition") or {}).items() if not v.get("error")}
    real = full.get("real") or {}
    return {"version": (full.get("strategy") or {}).get("version"), "settings_ok": (full.get("settings") or {}).get("ok"),
            "paper": _pick(p.get("stats"), STAT), "since_live": _pick(p.get("since_live"), STAT), "by_month": p.get("by_month"),
            "backtest": _pick(b.get("stats"), STAT), "conditions": conds,
            "sessions": [{"session": r.get("label"), "paper": r.get("paper"), "live": r.get("live"), "real": r.get("real"), "flag": r.get("flag")}
                         for r in (full.get("sessions") or {}).get("rows") or []],
            "execution": {"gap": real.get("gap"), "by_how": real.get("by_how"), "trades": real.get("trades"), "linked": real.get("linked")},
            "missed": (full.get("missed") or {}).get("by_reason"),
            "health": {"level": (full.get("health") or {}).get("level"), "checks": [c.get("text") for c in (full.get("health") or {}).get("checks") or []]}}


def day_ist(now: datetime | None = None) -> str:
    return ((now or datetime.now(UTC)) + IST).strftime("%Y-%m-%d")


def save(sid: str, market: str, snap: dict, day: str, root: Path = ROOT) -> Path:
    p = root / sid / market / f"{day}.json"
    p.parent.mkdir(parents=True, exist_ok=True)
    p.write_text(json.dumps({"format": "tg-strategy-journal/1", "strategy": sid, "market": market, "day": day, **snap}, indent=1), encoding="utf-8")
    return p


def snapshots(sid: str, market: str, root: Path = ROOT) -> list[dict]:
    d = root / sid / market
    out = []
    for p in sorted(d.glob("*.json")) if d.exists() else []:
        try:
            out.append(json.loads(p.read_text(encoding="utf-8")))
        except (OSError, ValueError):
            continue
    return out


def week_row(s: dict) -> dict:
    """One line of the week-by-week table: the numbers to compare at a glance."""
    def cond(name, a, b):
        c = ((s.get("conditions") or {}).get(name) or {}).get("paper") or {}
        x, y = c.get(a) or {}, c.get(b) or {}
        return {a: [x.get("trades"), x.get("net_usd")], b: [y.get("trades"), y.get("net_usd")]}
    p, ex = s.get("paper") or {}, (s.get("execution") or {}).get("gap") or {}
    return {"day": s["day"], "version": s.get("version"), "paper": [p.get("trades"), p.get("win_pct"), p.get("net_usd"), p.get("pf")],
            "since_live": [(s.get("since_live") or {}).get("trades"), (s.get("since_live") or {}).get("net_usd")],
            "bias": cond("bias", "with", "against"), "bias_4h": cond("bias_4h", "with", "against"), "liq_flow": cond("liq_flow", "with", "against"),
            "taken": [ex.get("taken"), ex.get("signals"), ex.get("avg_result_gap_pts")], "health": (s.get("health") or {}).get("level")}


def timeline(st: dict, market: str) -> list[dict]:
    """Every dated event of a strategy, newest first: versions (registry), decisions (library entry), lessons
    (LEARNINGS.md), reviews (research_pages)."""
    out = [{"day": h.get("date"), "kind": "version", "text": f"{h.get('version')}: {h.get('change')}"} for h in st.get("history") or []]
    entry = LIBRARY / st["id"]
    try:
        for dec in json.loads((entry / "entry.json").read_text(encoding="utf-8")).get("decisions") or []:
            if isinstance(dec, dict):  # {date, by, decision}
                out.append({"day": dec.get("date"), "kind": "decision", "text": f"{dec.get('by') or ''}: {dec.get('decision') or ''}".strip(": ")})
                continue
            m = REVIEW.match(str(dec))
            out.append({"day": m.group(1) if m else None, "kind": "decision", "text": str(dec)[11:].strip() if m else str(dec)})
    except (OSError, ValueError):
        pass
    try:
        lines, cur = (entry / "LEARNINGS.md").read_text(encoding="utf-8").splitlines(), None
        for ln in lines:
            m = DATED.match(ln)
            if m:
                cur = {"day": m.group(1), "kind": "lesson", "text": m.group(2)}
                out.append(cur)
            elif cur and ln.startswith("  "):
                cur["text"] += " " + ln.strip()
            else:
                cur = None
    except OSError:
        pass
    ms = (st.get("markets") or {}).get(market) or {}
    for x in ms.get("research_pages") or []:
        m = REVIEW.search(x.get("path", ""))
        if m:
            out.append({"day": m.group(1), "kind": "review", "text": x.get("title"), "path": x.get("path"), "research": ms.get("research")})
    return sorted([x for x in out if x.get("day")], key=lambda x: x["day"], reverse=True) + [x for x in out if not x.get("day")]


def view(st: dict, market: str, root: Path = ROOT) -> dict:
    snaps = snapshots(st["id"], market, root)
    return {"timeline": timeline(st, market), "weeks": [week_row(s) for s in snaps][::-1], "snapshots": len(snaps)}


def snapshot_all(src, now: datetime | None = None, root: Path = ROOT) -> list[str]:
    """Every live strategy × market's page answer, stored for today (src: lens/facts.py Src: strategies(), strategy_detail())."""
    import time
    for wait in (0, 20, 40):  # the overview computes every strategy: a cold viewer can time out once or twice
        time.sleep(wait)
        data, why = src.strategies()
        if data:
            break
    if not data:
        raise RuntimeError(f"tracker not answering ({why})")
    day, done = day_ist(now), []
    for c in data.get("cards") or []:
        if c.get("status") != "live":
            continue
        full, _ = src.strategy_detail(c["id"], c["market"]["key"])
        if full:
            save(c["id"], c["market"]["key"], compact(full), day, root)
            done.append(f"{c['id']}|{c['market']['key']}")
    return done


def main(argv: list[str]) -> int:
    if argv[:1] == ["snapshot"]:
        from bots.tradegenome_sentinel.lens.facts import Sources
        done = snapshot_all(Sources())
        print(f"stored {len(done)}: {', '.join(done)}")
        return 0
    print(__doc__)
    return 2


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
