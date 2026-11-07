"""The /news (or /events) Telegram answer: upcoming releases, read from the news job's calendar. Read-only.

    /news            rest of today and tomorrow (IST), tier 1
    /news week       the next 7 days
    /news gold       one market (gold, silver, natgas, crude); combine freely: /news week gold
    /news all        tier 2 as well
"""
from __future__ import annotations

import json
from datetime import datetime, time, timedelta
from pathlib import Path

from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.news import alerts, calendar, catalog, impact

STATE = native.STORAGE / "news" / "calendar.json"
MIN = 60_000
WORDS = {"gold": "xau", "xau": "xau", "silver": "xag", "xag": "xag", "natgas": "natgas", "gas": "natgas",
         "ng": "natgas", "crude": "cl", "oil": "cl", "cl": "cl"}
MARK = {"verified": "✓", "ff_only": "FF only", "official_only": "official", "manual": "by hand", "conflict": "⚠ CONFLICT"}
STALE_FF_MS = 6 * 60 * MIN


def parse(text: str) -> dict:
    words = text.lower().split()[1:]
    return {"days": 7 if "week" in words else 0, "markets": [WORDS[w] for w in words if w in WORDS],
            "tier2": "all" in words}


def _until(ms: int, now_ms: int) -> str:
    m = (ms - now_ms) // MIN
    if m < 0:
        return f"{-m} min ago"
    if m < 60:
        return f"in {m} min"
    return f"in {m // 60}h {m % 60:02d}m" if m < 48 * 60 else f"in {m // 1440}d {m % 1440 // 60:02d}h"


def text(now_ms: int, query: str = "/news", state: dict | None = None, stats: dict | None = None,
         exc: dict | None = None, rule: dict | None = None) -> str:
    if state is None:
        try:
            state = json.loads(Path(STATE).read_text(encoding="utf-8"))
        except (OSError, ValueError):
            return "📅 NEWS\nThe news calendar is not available yet (is the news job running?)."
    q = parse(query)
    markets = q["markets"] or list(catalog.MARKETS)
    every = frozenset(catalog.MARKETS) if q["tier2"] else frozenset()
    today = datetime.fromtimestamp(now_ms / 1000, catalog.IST).date()
    last_day = today + timedelta(days=q["days"] or 1)
    end = int(datetime.combine(last_day + timedelta(days=1), time(0, 0), catalog.IST).timestamp() * 1000)
    evs = []
    for k, e in calendar.upcoming(state, now_ms, end - now_ms, before_ms=30 * MIN):
        ms = [m for m in markets if catalog.tier(e["type"], m, every)]
        if ms:
            evs.append((e, ms))
    span = "next 7 days" if q["days"] else "today and tomorrow"
    which = ", ".join(alerts.LABEL[m] for m in markets) if q["markets"] else "all markets"
    lines = [f"📅 NEWS · {span} · {which}{' · tier 1 + 2' if q['tier2'] else ''}",
             f"Now {catalog.ist(now_ms, '%a %d %b %H:%M')} IST"]
    day = None
    stats = impact.all_stats() if stats is None else stats
    exc = impact.load_exc() if exc is None else exc
    rule = impact.rule_stops() if rule is None else rule
    for e, ms in evs:
        d = datetime.fromtimestamp(e["scheduled_ms"] / 1000, catalog.IST).date()
        if d != day:
            day = d
            label = "Today" if d == today else "Tomorrow" if d == today + timedelta(days=1) else f"{d:%a %d %b}"
            lines.append(f"\n{label}")
        tier = min(catalog.BY_KEY[e["type"]].tiers.get(m, 9) for m in ms)
        lines.append(f"{'🔴' if tier == 1 else '⚪'} {catalog.ist(e['scheduled_ms'])} · {e['name']} · "
                     f"{', '.join(alerts.LABEL[m] for m in ms)} · {_until(e['scheduled_ms'], now_ms)} · "
                     f"{MARK.get(e.get('verdict'), e.get('verdict', ''))}")
        lines.append(impact.severity_line(e["type"], stats, indent="   "))
        for m in ms:
            lines.append("   " + impact.line(stats.get((e["type"], m), {}), m, short=len(ms) > 1))
            past = impact.excursions(e["type"], m, exc)
            for v in (rule.get(m) or {}).values():
                lines.append("      " + impact.stop_line(impact.stop_risk(past, float(v["median"])), m,
                                                       f"{v['label']} (median of {v['n']})"))
    if not evs:
        lines.append("\nNothing scheduled" + (" at tier 1. /news all shows tier 2 too." if not q["tier2"] else "."))
    f = state.get("fetch") or {}
    ok = int(f.get("ff_ok_ms") or 0)
    foot = f"\nForex Factory read {(now_ms - ok) // MIN} min ago" if ok else "\nForex Factory not read yet"
    if ok and now_ms - ok > STALE_FF_MS:
        foot += " ⚠ (stale)"
    foot += ". FF has this week only; later weeks come from the Fed, EIA and BLS dates."
    lines.append(foot)
    lines.append(impact.SEVERITY_NOTE)
    lines.append("/news week · /news gold · /news all")
    return "\n".join(lines)
