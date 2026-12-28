"""Today (doc 83, the app's start page): the coach's answer in one sentence, the Decision Spine as five beats, and each
market's genome (the same five beats as five bases). Pure: built from every market's coach answer (/api/coach), the
home page's live prices, the strategy trades (coach/trades.py: builder rules, RSI 52/32) and the alerts history; nothing here reads, writes or orders. Words describe the trader's own
rules and the strategies' state, never an instruction (the coach's vocabulary guard applies).

    compose(answers, live, history, live_engines, trades) -> {"verdict", "spine", "markets", "feed"}
"""
from __future__ import annotations

from bots.tradegenome_sentinel.coach.trades import exchange, when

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


def genome(a: dict, trade: bool = False) -> list[str]:
    """Day · Focus · Trust · Trigger · Self of one market: its own Day checks, its top setup's beats ("" = no setup),
    and the trader's Self checks. A setup that is only forming waits at Trigger. trade: a strategy trade outside the setups is open."""
    if not a or a.get("error"):
        return ["", *(["go"] * 3 if trade else [""] * 3), ""]
    c = _top(a)
    beats = (c or {}).get("beats") or []
    trig = _tones(beats, "TRIGGER") if c else ""
    if c and c["setup"]["stage"] == "forming":
        trig = worst(trig, "hold")
    if trade and not c:
        return [_tones(a.get("day") or []), "go", "go", "go", _tones(a.get("self") or [])]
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


FEED_MIN = 6
IST_MS = 19_800_000


def ist_day(ms: int) -> int:
    return (ms + IST_MS) // 86_400_000


def _news(h: dict) -> dict:
    """One row of What happened. An options trade (builder rule, RSI 52/32) also shows its earlier steps, newest first: each leg that
    closed or was entered again is news (owner 28 Dec 2026)."""
    options = h.get("kind") in ("irpaper", "rsi5232", "order")
    steps = [{"at_ms": s["at_ms"], "text": s["line"] if s["line"] and not str(s["id"]).startswith("order-") else f"{s['step']}: {s['line']}"} for s in reversed(h.get("steps") or []) if s["id"] != h["id"]] if options else \
            [{"at_ms": s["at_ms"], "text": f"{s['step']}: {s['line']}"} for s in h.get("steps") or [] if str(s["id"]).startswith("order-")]
    return {"at_ms": h["at_ms"], "label": h["label"], "title": f"{h['label']} · {h['name']}" if h.get("name") else (h.get("title") or "").replace("TradeGenome · ", ""),
            "text": _plain_line(h.get("line") or h.get("text")), "outcome": h.get("outcome"), "money": h.get("money"), "result": h.get("result"), "decision": h.get("decision"),
            "url": (h.get("story_url") if options else None) or h.get("url"), "category": h["category"], "steps": steps, "x": exchange(h["market"]) if h.get("market") else None}


def _many(xs: list[str], sep: str = " · ") -> str:
    xs = list(dict.fromkeys(xs))
    return sep.join(xs[:NAMED]) + (f"{sep}{len(xs) - NAMED} more" if len(xs) > NAMED else "")


def _called(t: dict) -> str:
    return t["name"] if t["name"].startswith(t["label"]) else f"{t['label']} {t['name']}"


def _lower(text: str) -> str:
    return text[:1].lower() + text[1:]


def _names(xs: list[str]) -> str:
    return xs[0] if len(xs) == 1 else ", ".join(xs[:-1]) + " and " + xs[-1]


NUMBER = ("No", "One", "Two", "Three", "Four", "Five", "Six", "Seven", "Eight", "Nine", "Ten", "Eleven", "Twelve")
NAMED = 3  # markets, strategies: the coach names this many, then only counts


def compose(answers: dict, live: list[dict], history: list[dict], live_engines: dict, trades: list[dict] | None = None, now_ms: int = 0) -> dict:
    """trades: coach/trades.py rows (open, over today, waiting); answers: market → /api/coach answer; live: the home page's markets (key, label, dp, price, change_pct, spark);
    history: alerts/board.py history rows (newest first); live_engines: coach.rules.live_engines()."""
    ok = {k: a for k, a in answers.items() if a and not a.get("error")}
    first = next(iter(ok.values()), {})
    selfc = first.get("self") or []
    self_tone = _tones(selfc)
    trades = [{**t, "starts": when(t["next"], now_ms) if t.get("next") and t["state"] != "open" else None} for t in trades or []]
    told = {(t["market"], t["id"].split("|")[0]) for t in trades if t["state"] == "open"}  # an older strategy's open trade is in the list: its coach card says the same
    cards = [(k, c) for k, a in ok.items() for c in (a.get("cards") or []) if c["setup"]["stage"] != "open" or (k, c["setup"]["engine"]) not in told]
    by = {st: [(k, c) for k, c in cards if c["setup"]["stage"] == st] for st in ("open", "ready", "forming")}
    looks = [t for t in trades if t.get("look") and t["state"] != "ready"]
    t_open = [t for t in trades if t["state"] == "open"]
    label = {t["market"]: t["label"] for t in trades} | {m["key"]: m["label"] for m in live}
    n_open = len(by["open"]) + len(t_open)
    where = list(dict.fromkeys([label.get(k, k) for k, _ in by["open"]] + [t["label"] for t in t_open]))

    # the sentence
    need = f"{NUMBER[len(looks)] if len(looks) < len(NUMBER) else len(looks)} need{'s' if len(looks) == 1 else ''} a look."
    why = " ".join(f"{_called(t)}: {_lower(t['look'])}." for t in looks[:2])
    stops = [c["text"] for c in selfc if c.get("status") == "stop"]
    ambers = [c["text"] for c in selfc if c.get("status") == "amber"]
    if stops:
        v = {"tone": "stop", "lead": "Today is a day to", "emph": "stand aside.",
             "sub": "Your rules: " + "; ".join(_r(t) for t in stops) + "."}
        if t_open:
            v["sub"] += f" Open now, each by its own rule: {_names(where) if len(where) <= NAMED else f'{n_open} trades'}."
        if looks:
            v["sub"] += f" {need} {why}"
    elif n_open and t_open:
        count = NUMBER[n_open] if n_open < len(NUMBER) else str(n_open)
        v = {"tone": "go", "lead": f"{count} strategy trade{' is' if n_open == 1 else 's are'} open{' on' if len(where) == 1 else ':'}", "emph": f"{_names(where)}.",
             "sub": "Each one follows its own rule." if n_open > 1 else f"{t_open[0]['name']} follows its own rule."}
        if looks or len(where) > NAMED:
            v |= {"lead": f"{count} strategy trade{' is' if n_open == 1 else 's are'} open.", "emph": need if looks else "Nothing needs a look.", "tone": "hold" if looks else "go"}
        if by["ready"]:
            v["sub"] += f" A setup is ready on {_names(list(dict.fromkeys(label.get(k, k) for k, _ in by['ready'])))}."
        elif not looks:
            v["sub"] += " Nothing waits for you right now."
        if looks:
            v["sub"] = f"{why} {v['sub']}"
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
        t = min((x for x in trades if x.get("next")), key=lambda x: x["next"], default=None)
        if t:
            v["sub"] = f"Next possible start: {t['label']}, {t['name']}, {when(t['next'], now_ms)}."
    if looks and not t_open and v["tone"] != "stop":
        v["sub"] = f"{need} {why} {v['sub']}".strip()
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

    if t_open:  # the same three beats for the trades that run outside the setups (owner 28 Dec 2026)
        said = [f"{label.get(k, k)} {c['setup']['name']}" for k, c in by["open"]] + [_called(t) for t in t_open]
        spine[1] |= {"a": f"{n_open} trade{'s' if n_open != 1 else ''} open", "w": _many(said), "tone": "go"}
        spine[2] |= {"a": "Tested", "w": _many([c["setup"]["name"] for _, c in setups] + [t["name"] + (f" ({t['tag'].split(',')[0]})" if t["tag"] else "") for t in t_open]), "tone": trust_t or "go"}
        if not by["ready"]:
            t = min((x for x in t_open if x.get("next")), key=lambda x: x["next"], default=None) or next((x for x in t_open if x["ends"]), t_open[0])
            spine[3] |= {"a": f"Next check {when(t['next'], now_ms)}" if t.get("next") else f"Trade{'s' if n_open != 1 else ''} open", "w": f"{t['label']}: {t['ends']}" if t["ends"] else "", "tone": trig_t or "go"}
        near = [t for t in t_open if t.get("look")]
        if near:
            spine[3] |= {"a": f"{'One needs' if len(near) == 1 else f'{len(near)} need'} a look", "w": f"{_called(near[0])}: {_lower(near[0]['look'])}", "tone": "hold"}

    # the markets, what needs you first
    rows = []
    for m in live:
        k = m["key"]
        a = answers.get(k) or {}
        word, line = _line(a, k in live_engines)
        mine = [t for t in trades if t["market"] == k]
        has = any(t["state"] == "open" for t in mine)
        if mine and word in ("", "watching"):
            word, line = ("open" if has else "watching"), ""
        rows.append({"key": k, "x": exchange(k), "label": m["label"], "trades": mine, "dp": m.get("dp", 2), "price": m.get("price") or a.get("price"), "change_pct": m.get("change_pct"),
                     "spark": [p[1] for p in (m.get("spark") or [])][-120:], "genome": genome(a, has), "state": word, "line": line,
                     "port": m.get("port"), "error": a.get("error")})
    for k in dict.fromkeys(t["market"] for t in trades if t["market"] not in {m["key"] for m in live}):  # MCX: no chart viewer, no coach answer
        mine = [t for t in trades if t["market"] == k]
        has = any(t["state"] == "open" for t in mine)
        rows.append({"key": k, "x": exchange(k), "label": mine[0]["label"], "trades": mine, "dp": 2, "price": None, "change_pct": None, "spark": [], "genome": genome({}, has),
                     "state": "open" if has else "watching", "line": "", "port": None, "error": None})
    order = {"open": 0, "ready": 1, "forming": 2, "watching": 3, "": 4}
    rows.sort(key=lambda r: (not any(t.get("look") for t in r["trades"]), order.get(r["state"], 5)))

    news = [_news(h) for h in history if h["category"] in ("setups", "price", "trades") and h.get("event") not in ("heads_up", "near_forming")]
    feed = news[:max(FEED_MIN, sum(ist_day(x["at_ms"]) == ist_day(now_ms) for x in news))]  # everything of today; on a quiet day the newest few
    return {"verdict": v, "spine": spine, "markets": rows, "feed": feed}
