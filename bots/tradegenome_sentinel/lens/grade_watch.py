"""Grade watch (owner 10 Dec 2026: "if it starts deviating from its benchmark, it must alert, and we need to fix and act").

Once a day from SEND_AT IST, every live strategy × market with a grade recipe (config/setup_grades.json): the tracker's overview
grade checks (strategies/tracker.py grade_checks: each grade's paper record against the backtest's same grade, and C
beating A). A check that newly turns watch or alert is pushed once by Lens with its numbers and what to do; one that
comes back to ok is forgotten, so a later slip alerts again. Nothing is changed by it: a recipe change is the owner's.
"""
from __future__ import annotations

from datetime import datetime, timedelta

IST = timedelta(hours=5, minutes=30)
SEND_AT = (8, 0)
BAD = ("watch", "alert")


def due(st: dict, now: datetime) -> bool:
    t = now + IST
    day = t.date().isoformat()
    if st.get("grade_day") == day or (t.hour, t.minute) < SEND_AT:
        return False
    st["grade_day"] = day
    return True


def find(src) -> list[dict]:
    """[{cell, name, market, check}] for every grade check now watch / alert."""
    data, why = src.strategies()
    if not data:
        raise RuntimeError(f"tracker not answering ({why})")
    out = []
    for c in data.get("cards") or []:
        if c.get("status") != "live":
            continue
        for ch in (c.get("health") or {}).get("checks") or []:  # grade checks exist only where a recipe does
            if ch.get("key", "").startswith("grade_") and ch.get("level") in BAD:
                out.append({"cell": f"{c['id']}|{c['market']['key']}|{ch['key']}|{ch['level']}", "name": c.get("name") or c["id"],
                            "market": c["market"].get("label") or c["market"]["key"], "check": ch})
    return out


def text(found: list[dict]) -> str:
    lines = ["🚨 GRADE OFF ITS BENCHMARK", ""]
    for f in found:
        icon = "🔴" if f["check"]["level"] == "alert" else "🟡"
        lines += [f"{icon} {f['name']} · {f['market']}", f["check"]["text"], ""]
    lines += ["What to do: open the strategy page → Grade A / B / C and tap the trades behind the number.",
              "I will bring a recipe fix with its evidence; nothing changes without your OK."]
    return "\n".join(lines)


def run(say, src, st: dict, now: datetime) -> list[str]:
    """Push the newly bad checks; returns their keys. st['grade_sent'] keeps what is bad now."""
    if not due(st, now):
        return []
    found = find(src)
    sent = set(st.get("grade_sent") or [])
    new = [f for f in found if f["cell"] not in sent]
    if new:
        say(text(new))
    st["grade_sent"] = sorted(f["cell"] for f in found)
    return [f["cell"] for f in new]
