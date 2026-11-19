"""Today (doc 83, the app's start page): the coach's answer in one sentence, the Decision Spine as five beats, and each
market's genome (the same five beats as five bases). Pure: built from every market's coach answer (/api/coach), the
home page's live prices and the alerts history; nothing here reads, writes or orders. Words describe the trader's own
rules and the strategies' state, never an instruction (the coach's vocabulary guard applies).

    compose(answers, live, history, live_engines) -> {"verdict", "spine", "markets", "feed"}
"""
from __future__ import annotations

BEATS = ("Day", "Focus", "Trust", "Trigger", "Self")
RANK = {"": 0, "go": 1, "hold": 2, "stop": 3}
TONE = {"ok": "go", "amber": "hold", "wait": "hold", "stop": "stop"}
STAGE_RANK = {"open": 0, "ready": 1, "forming": 2}


def worst(*tones: str) -> str:
    return max(tones or ("",), key=lambda t: RANK[t])


def _tones(checks: list[dict], beat: str | None = None) -> str:
    return worst(*[TONE.get(c.get("status"), "") for c in checks if beat is None or c.get("beat") == beat])


def _top(a: dict) -> dict | None:
    cards = a.get("cards") or []
    return min(cards, key=lambda c: STAGE_RANK.get(c["setup"]["stage"], 9)) if cards else None


def genome(a: dict) -> list[str]:
    """Day · Focus · Trust · Trigger · Self of one market: its own Day checks, its top setup's beats ("" = no setup),
    and the trader's Self checks. A setup that is only forming waits at Trigger."""
    if not a or a.get("error"):
        return ["", "", "", "", ""]
    c = _top(a)
    beats = (c or {}).get("beats") or []
    trig = _tones(beats, "TRIGGER") if c else ""
    if c and c["setup"]["stage"] == "forming":
        trig = worst(trig, "hold")
    return [_tones(a.get("day") or []), _tones(beats, "FOCUS") if c else "", _tones(beats, "TRUST") if c else "", trig,
            _tones(a.get("self") or [])]


def _line(a: dict, live: bool) -> tuple[str, str]:
    """(state word, one line) of a market for the list."""
    c = _top(a or {})
    if not c:
        return ("watching" if live else "", "watching · no setup forming" if live else "no live strategy")
    s, v = c["setup"], c["verdict"]
    side = "▲" if s["side"] == "long" else "▼"
    if s["stage"] == "open":
        return "open", f"{s['name']} {side} · the strategy's trade is open"
    if s["stage"] == "ready":
        why = " · your rules say stand aside" if v["state"] == "STAND_ASIDE" else ""
        return "ready", f"{s['name']} {side} · ready{why}"
    return "forming", f"{s['name']} {side} · forming"


def _r(text: str) -> str:
    return text.replace("brake: ", "").replace(": stand aside, review first", "")


def _plain_line(text: str | None) -> str:
    """The message's first line without the coloured dot Telegram starts it with (the page shows its own colour)."""
    line = (text or "").split("\n")[0].strip()
    return line[1:].lstrip() if line[:1] in ("🔴", "🟢", "⚪", "🟡", "🔵") else line


def compose(answers: dict, live: list[dict], history: list[dict], live_engines: dict) -> dict:
    """answers: market → /api/coach answer; live: the home page's markets (key, label, dp, price, change_pct, spark);
    history: alerts/board.py history rows (newest first); live_engines: coach.rules.live_engines()."""
    ok = {k: a for k, a in answers.items() if a and not a.get("error")}
    first = next(iter(ok.values()), {})
    selfc = first.get("self") or []
    self_tone = _tones(selfc)
    cards = [(k, c) for k, a in ok.items() for c in (a.get("cards") or [])]
    by = {st: [(k, c) for k, c in cards if c["setup"]["stage"] == st] for st in ("open", "ready", "forming")}
    label = {m["key"]: m["label"] for m in live}

    # the sentence
    stops = [c["text"] for c in selfc if c.get("status") == "stop"]
    ambers = [c["text"] for c in selfc if c.get("status") == "amber"]
    if stops:
        v = {"tone": "stop", "lead": "Today is a day to", "emph": "stand aside.",
             "sub": "Your rules: " + "; ".join(_r(t) for t in stops) + "."}
    elif by["open"]:
        k, c = by["open"][0]
        v = {"tone": "go", "lead": "A strategy trade is open on", "emph": f"{label.get(k, k)}.", "sub": f"{c['setup']['name']}: {c['plan']['name'] if c.get('plan') else ''}".rstrip(": ")}
    elif by["ready"]:
        k, c = by["ready"][0]
        v = {"tone": "go" if c["verdict"]["state"] == "READY" else "hold", "lead": "A setup is ready on", "emph": f"{label.get(k, k)}.",
             "sub": c["verdict"]["reason"]}
    elif by["forming"]:
        k, c = by["forming"][0]
        v = {"tone": "hold", "lead": "A setup is forming on", "emph": f"{label.get(k, k)}.", "sub": c["setup"].get("ready_if") and f"Ready if {c['setup']['ready_if']}." or ""}
    else:
        v = {"tone": "", "lead": "No setup yet.", "emph": "Your strategies are watching.", "sub": ""}
    if ambers and v["tone"] != "stop":
        v["sub"] = (v["sub"] + " " if v["sub"] else "") + "Also: " + "; ".join(_r(t) for t in ambers) + "."

    # the spine
    day_t = worst(*[_tones(a.get("day") or []) for k, a in ok.items() if k in live_engines])
    session = next((c["text"] for c in first.get("day") or [] if "session" in (c.get("source") or "")), "")
    day_issue = next((f"{label.get(k, k)}: {c['text']}" for k, a in ok.items() if k in live_engines for c in a.get("day") or [] if c.get("status") in ("amber", "stop")), None)
    setups = by["open"] + by["ready"] + by["forming"]
    words = {"open": "open", "ready": "ready", "forming": "forming"}
    focus_w = " · ".join(f"{label.get(k, k)} {words[c['setup']['stage']]}" for k, c in setups[:3])
    trust_t = worst(*[_tones(c.get("beats") or [], "TRUST") for _, c in setups]) if setups else ""
    trig_t = worst(*[g for g in (genome({**ok[k], "cards": [c]})[3] for k, c in setups)]) if setups else ""
    n_ready = len(by["ready"])
    today = next((c["text"] for c in selfc if c["text"].startswith("today ") and "R" in c["text"]), "")
    spine = [
        {"q": "Day", "a": "News near" if day_issue and "news" in day_issue.lower() else ("Normal" if day_t == "go" else "Unusual" if day_t else "—"),
         "w": day_issue or session or "", "tone": day_t},
        {"q": "Focus", "a": f"{len(setups)} setup{'s' if len(setups) != 1 else ''}" if setups else "No setup", "w": focus_w or "your strategies are watching",
         "tone": "go" if by["open"] or by["ready"] else "hold" if by["forming"] else ""},
        {"q": "Trust", "a": "Tested" if setups else "—", "w": ", ".join(sorted({c["setup"]["name"] for _, c in setups})) or "", "tone": trust_t},
        {"q": "Trigger", "a": f"{n_ready} ready" if n_ready else ("Trade open" if by["open"] else "Forming" if by["forming"] else "—"),
         "w": " · ".join(f"{label.get(k, k)} at {c['setup']['entry']}" for k, c in by["ready"][:2] if c["setup"].get("entry")), "tone": trig_t},
        {"q": "Self", "a": "Stand aside" if self_tone == "stop" else "Half risk" if self_tone == "hold" else "Clear" if self_tone else "—",
         "w": " · ".join(x for x in (today, next((_r(t) for t in stops), "")) if x), "tone": self_tone},
    ]

    # the markets, what needs you first
    rows = []
    for m in live:
        k = m["key"]
        a = answers.get(k) or {}
        word, line = _line(a, k in live_engines)
        rows.append({"key": k, "label": m["label"], "dp": m.get("dp", 2), "price": m.get("price"), "change_pct": m.get("change_pct"),
                     "spark": [p[1] for p in (m.get("spark") or [])][-120:], "genome": genome(a), "state": word, "line": line,
                     "port": m.get("port"), "error": a.get("error")})
    order = {"open": 0, "ready": 1, "forming": 2, "watching": 3, "": 4}
    rows.sort(key=lambda r: order.get(r["state"], 5))

    feed = [{"at_ms": h["at_ms"], "label": h["label"], "title": (h.get("title") or "").replace("TradeGenome · ", ""), "text": _plain_line(h.get("text")),
             "outcome": h.get("outcome"), "result": h.get("result"), "decision": h.get("decision"), "url": h.get("url"), "category": h["category"]}
            for h in history if h["category"] in ("setups", "price", "trades") and h.get("event") not in ("heads_up", "near_forming")][:6]
    return {"verdict": v, "spine": spine, "markets": rows, "feed": feed}
