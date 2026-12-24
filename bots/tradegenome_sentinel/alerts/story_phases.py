"""Doc 102 (chart story rule, owner 1 Dec 2026): turn a strategy's story (doc 89 shape) into the five-phase story —
FORMING → SETUP → PENDING → ENTERED → ENDED — with every step numbered on its candle, one plain NOW sentence, and the
phone ringing only for an action or the result. Shared by the market-entry engines (EMA5, EMA5 near misses, EMA buy 15M,
EMA200 trendline F1); FVG after CHoCH builds its own phases (alerts/ngfvg.py _phases). Display only: it reads the
engine's own steps, touches and levels and never decides anything about the market.
"""
from __future__ import annotations

import re

PHASES = ["forming", "setup", "pending", "entered", "ended"]
_NUM = re.compile(r"(-?\d+(?:\.\d+)?)")



def _dot(text: str) -> str:
    """The step's text as one sentence: a full stop unless it ends with one already (no "money).." on the NOW line)."""
    return text if text.rstrip().endswith((".", "!", "?")) else f"{text}."

def _hm(ms: int) -> str:
    m = (ms // 60_000 + 330) % 1440
    return f"{m // 60:02d}:{m % 60:02d}"


def _first_price(text: str, after: str | None = None) -> float | None:
    """The first number in `text` (after `after` when given): the close or price a step names."""
    if after and after in text:
        text = text.split(after, 1)[1]
    m = _NUM.search(text or "")
    return float(m.group(1)) if m else None


def _fmt(v) -> str:
    return f"{float(v):.2f}" if v is not None else "—"


def apply(st: dict) -> dict:
    """The story with doc 102's fields: each step gets n, phase, now, ring, price, pos; the story gets phases, phase,
    now_text and numbered. Forming steps come from the touches (EMA gap candles; F1's swings on the line)."""
    if not st or st.get("numbered"):
        return st
    sell = st.get("side") == "short"
    side = "SELL" if sell else "BUY"
    pos_on, pos_off = ("above", "below") if sell else ("below", "above")  # setup marks on the trade's side of the candle
    lv = {l["kind"]: l for l in st.get("levels") or []}
    near = bool(st.get("not_a_setup")) or any(str(x.get("step", "")).startswith("Would be") for x in st.get("steps") or [])
    ema = (st.get("series") or [{}])[0].get("name") or ("EMA5" if st.get("strategy", "").startswith("ema5") else "the EMA")
    steps = [x for x in st.get("steps") or [] if x.get("step") != "Now"]
    now_step = [x for x in st.get("steps") or [] if x.get("step") == "Now"]
    extra = []

    touches = st.get("touches") or []
    if st.get("strategy") == "trend200":
        line = next((l for l in st.get("lines") or [] if l.get("kind") == "trend"), None)
        lp = _fmt(line["points"][-1][1]) if line and line.get("points") else _fmt(touches[-1]["price"]) if touches else "—"
        for t in [t for t in touches if str(t.get("label", "")).startswith("●")]:
            first = t["label"] == "●1"
            extra.append({"ms": t["ms"], "at": t["ms"], "tf": st.get("tf"), "phase": "forming" if first else "setup", "price": t["price"], "pos": pos_off,
                          "step": f"Swing {t['label'][1:]} on the line {_fmt(t['price'])}",
                          "text": t.get("tip") or "a swing on the flat line",
                          "now": ("Watching. A swing touches a flat line near the EMA200 (point 1). Nothing to do." if first else
                                  f"Setup. A second swing on the line: the flat line {lp} is drawn. Waiting for a 15M close through it."),
                          "next": "a second swing on the line" if first else f"a 15M close through {lp}"})
    else:
        gaps = [t for t in touches if re.match(r"^[Gg] ", str(t.get("label", "")))]
        if gaps:
            g0 = gaps[0]
            extra.append({"ms": g0["ms"], "at": g0["ms"], "tf": st.get("tf"), "phase": "forming", "price": g0["price"], "pos": pos_off,
                          "step": f"Gap starts · {g0['label']}", "text": g0.get("tip") or f"a candle closed away from {ema}",
                          "now": f"Watching. Price is pulling away from {ema} (a gap candle). Nothing to do.",
                          "next": f"more candles away from {ema}, then one coming back to it"})
            if len(gaps) > 1:
                g1 = gaps[-1]
                extra.append({"ms": g1["ms"], "at": g1["ms"], "tf": st.get("tf"), "phase": "forming", "price": g1["price"], "pos": pos_off,
                              "step": f"{len(gaps)} gap candles · last {g1['label']}", "text": g1.get("tip") or f"the last candle away from {ema}",
                              "now": f"Watching. {len(gaps)} candles closed away from {ema}. Waiting for one to come back to it. Nothing to do.",
                              "next": f"a candle back to {ema} (the return candle)"})

    for x in steps:
        name, text = str(x.get("step", "")), str(x.get("text", ""))
        t = x.get("at") or x.get("ms")
        if name == "Return candle":
            x.update(phase="setup", price=_first_price(text, "closed"), pos=pos_on,
                     now=f"Setup. A candle came back to {ema}: {text}. Nothing to do yet.")
        elif name in ("Setup ready", "Would be ready (near miss)"):
            e, sl, tg = lv.get("entry"), lv.get("sl"), lv.get("target")
            when = _hm(e["from_ms"]) if e and e.get("from_ms") else _hm(t)
            plan = f"{side} at the {when} open · SL {_fmt(sl and sl.get('price'))}" + (f" · target {_fmt(tg.get('price'))}" if tg else " · no fixed target")
            x.update(phase="pending", ring=not near, price=_first_price(text, "close"), pos=pos_on,
                     now=(f"Not a setup (near miss): the rule would {plan.lower()}. Recorded only." if near else f"ACTION: {plan}."))
        elif name in ("In the trade", "Would be in the trade"):
            e, sl = lv.get("entry"), lv.get("sl")
            x.update(phase="entered", ring=False, price=e and e.get("price"), pos=pos_on,
                     now=(f"Recorded only: {_dot(text)}" if near else f"In the trade at {_fmt(e and e.get('price'))}. SL {_fmt(sl and sl.get('price'))}: {_dot(text)}"))
        elif re.search(r"R reached|Trail|SL to|locked|Book", name):
            x.update(phase="entered", ring=not near, price=_first_price(text), pos=pos_on, now=f"{name}: {_dot(text)}")
        elif re.match(r"Not confirmed|Ended|No trade", name):  # ended with no order: nothing to do, so silent
            x.update(phase="ended", ring=False, pos=pos_on, now=f"Story over, no trade: {name.lower()} · {_dot(text)}")
        elif re.search(r"reached|Result|Closed|Exit|exit|Cancel|cancel", name):
            ex = lv.get("exit")
            x.update(phase="ended", ring=not near, price=x.get("price") or (ex and ex.get("price")) or _first_price(text), pos=pos_on,
                     now=f"Story over: {name.lower()} · {_dot(text)}")
        else:
            x.setdefault("phase", "entered")
            x.setdefault("now", f"{name}: {text}")
    allsteps = sorted(steps + extra, key=lambda s: (s.get("at") or s["ms"], s["ms"]))
    for i, s in enumerate(allsteps, 1):
        s["n"] = i
        s.setdefault("ring", False)
        s.setdefault("pos", pos_on)
    st["steps"] = allsteps + now_step
    st["phases"] = PHASES
    st["phase"] = allsteps[-1]["phase"] if allsteps else "forming"
    st["now_text"] = allsteps[-1]["now"] if allsteps else ""
    st["numbered"] = True
    return st



# ---- tap a candle → its stories (owner 1 Dec 2026): each numbered step on its own candle

TF_MS = {"1M": 60_000, "3M": 180_000, "5M": 300_000, "15M": 900_000, "1H": 3_600_000, "4H": 14_400_000}
NAMES = {"ema5": "EMA5", "ema5_near": "EMA5", "emabuy": "EMA buy 15M", "trend200": "EMA200 trendline F1", "ngfvg": "FVG after CHoCH", "asiabo": "Asia box breakout", "newsbr": "News bracket", "asiafvg": "Asia sweep FVG 5M"}


def candle_steps(sid: str, st: dict | None) -> dict | None:
    """A story as its numbered step candles: {id, name, side, near, count, steps: [{n, phase, step, from_ms, to_ms, at_ms}]}.
    from/to = the step's candle (its open `at`, else `ms`, plus its timeframe); at_ms = what the Story view focuses on."""
    if not st:
        return None
    kind = sid.split("|", 1)[0]
    near = kind == "ema5_near" or bool(st.get("not_a_setup")) or any(str(x.get("step", "")).startswith("Would be") for x in st.get("steps") or [])
    steps = []
    for x in st.get("steps") or []:
        if not x.get("n"):
            continue
        t = x.get("at") or x.get("ms")
        if t is None:
            continue
        steps.append({"n": x["n"], "phase": x.get("phase"), "step": x.get("step"), "from_ms": int(t),
                      "to_ms": int(t) + TF_MS.get(x.get("tf") or st.get("tf"), 60_000), "at_ms": int(x.get("at") or x.get("ms"))})
    if not steps:
        return None
    return {"id": sid, "name": st.get("name") or NAMES.get(kind, kind), "side": "sell" if st.get("side") == "short" else "buy",
            "near": near, "count": len(steps), "steps": steps}


def on_candle(stories: list[dict], t0_ms: int, t1_ms: int) -> list[dict]:
    """The stories with a step on the candle [t0, t1): one line per story (its first step there), newest story first.
    The same rule as app.js candleStories()."""
    out = []
    for s in stories:
        hit = next((x for x in s["steps"] if x["from_ms"] < t1_ms and x["to_ms"] > t0_ms), None)
        if hit:
            out.append({**{k: s[k] for k in ("id", "name", "side", "near", "count")}, "step": hit})
    return sorted(out, key=lambda r: -r["step"]["from_ms"])
