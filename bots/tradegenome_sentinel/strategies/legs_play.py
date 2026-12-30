"""The playable part of an option trade's story (mockup 131, owner 27 Dec 2026: "how legs are moving, how profit and loss
happening, how legs are getting closed and how re-entry … play candle by candle"): every leg with its stored prices, its
stop as it moved, its closes and the price it waits for, the whole trade's limits, and the rule's steps in plain words.

It only rearranges what options/position.run(path=True) decided; it works nothing out about the market and changes no
result. The builder's Story page draws it (resources/js/story-player.js)."""
from __future__ import annotations

from datetime import datetime

from bots.tradegenome_sentinel.options import catalog, expiries, position
from bots.tradegenome_sentinel.options.history import IST

KINDS = {"CE": "call", "PE": "put", "FUT": "future"}
STOPS = ("leg_stop", "leg_trail", "at_cost")
MIN = 60_000


def rs(v: float) -> str:
    return ("−" if round(v) < 0 else "+" if round(v) > 0 else "") + f"₹{abs(v):,.0f}"


def px(v: float) -> str:
    return f"₹{v:,.2f}"


def strike(v: float) -> str:
    return f"{v:,.2f}".rstrip("0").rstrip(".")


def away(lg: dict, price: float) -> str:
    """How far the price has to go to reach the strike, or how far it is past it."""
    d = (lg["strike"] - price) * (1 if lg["kind"] == "CE" else -1)
    return "at the price" if abs(d) < 0.005 else f"{strike(abs(d))} {'away' if d > 0 else 'past it'}"


def _join(xs: list[str]) -> str:
    return xs[0] if len(xs) == 1 else ", ".join(xs[:-1]) + " and " + xs[-1]


def _name(lg: dict) -> str:
    return KINDS[lg["kind"]] if lg["kind"] == "FUT" else f"{strike(lg['strike'])} {KINDS[lg['kind']]}"


def _names(legs: list[dict]) -> dict[int, str]:
    """n → "24,300 call" (owner 28 Dec 2026: "Call sold 380 … put sold 280"), "sold 24,300 call" where two legs would read the same."""
    first = {lg["n"]: lg for lg in legs if not lg.get("again")}
    out = {}
    for n, lg in first.items():
        k = _name(lg)
        same = [o for m, o in first.items() if m != n and _name(o) == k]
        if not same:
            out[n] = k
        else:
            out[n] = f"{'sold' if lg['side'] == 'sell' else 'bought'} {k}" if all(o["side"] != lg["side"] for o in same) else f"{k}, leg {n}"
    return out


def limits(pos: dict, prem: float) -> dict:
    """The whole trade's limits in rupees (before charges, as the rule checks them)."""
    out = {}
    for e in pos.get("exits") or []:
        head, _, unit = e["kind"].partition("_")
        if head not in ("profit", "loss", "lock"):
            continue

        def inr(v, unit=unit):
            return round(float(v) if unit == "inr" else abs(prem) * float(v) / 100, 2)
        out[head] = {"at": inr(e["value"]), "keep": inr(e.get("keep", 0))} if head == "lock" else inr(e["value"])
    return out


def _legs(pos: dict, p: dict, t_in: int) -> list[dict]:
    path, specs, names = p.get("path") or [], pos["legs"], _names(p["legs"])
    end = p.get("exit_ms") or max([t_in, *(r["ms"] for r in path)])
    running = p.get("exit_ms") is None  # an open trade: position.run prices what is still open at the last look as an "exit"
    out = []
    for lg in p["legs"]:
        a = lg["entry_ms"] if lg.get("again") else t_in  # a leg opens at the trade's start, on a price stored just before it
        done = [x for x in lg.get("parts") or [] if not (running and x["why"] == "exit")]
        z = lg.get("exit_ms") if not running else done[-1]["ms"] if done and sum(x["qty"] for x in done) >= lg["qty"] else None
        rule = catalog.leg_rule(pos, specs[lg["n"] - 1]) or {}
        rows = [r for r in path if a < r["ms"] and (z is None or r["ms"] < z or not lg.get("stopped") and r["ms"] == z)]
        mine = [(r["ms"], r["px"].get(lg["n"]), (r.get("stop") or {}).get(lg["n"])) for r in rows]
        prices = [[a, lg["entry"]]] + [[m, v] for m, v, _ in mine if v is not None and m != z]
        if z is not None:
            prices.append([z, done[-1]["px"] if done else lg["exit"]])
        stop: list = []
        at_start = position._stop_now({"rule": rule, "side": lg["side"], "entry": lg["entry"], "qty": lg["qty"]})
        for m, s in [(a, at_start), *((m, s) for m, v, s in mine if v is not None)]:
            if not stop or stop[-1][1] != s:
                stop.append([m, s])
        parts = [[x["ms"], x["px"], x["qty"], x["why"]] for x in done]
        if z is not None and not parts:
            parts = [[z, lg["exit"], lg["qty"], "exit"]]
        again = rule.get("again") or {}
        waits = bool(again) and any(x[3] in ("leg_stop", "leg_trail") for x in parts)
        nxt = next((o["entry_ms"] for o in p["legs"] if o["n"] == lg["n"] and o["entry_ms"] > (z or end) - 1 and o is not lg and o.get("again")), None)
        idle = [[r["ms"], r["idle"][lg["n"]]] for r in path if waits and z <= r["ms"] <= (nxt or end) and lg["n"] in (r.get("idle") or {})]
        name = names[lg["n"]]
        if name[0].isdigit():  # entered again at a new strike: it carries its own
            name = _name(lg)
        out.append({"n": lg["n"], "again": lg.get("again", 0), "name": name, "side": lg["side"], "strike": lg["strike"] if lg["kind"] != "FUT" else None,
                    "qty": lg["qty"], "lots": lg.get("lots"), "expiry": lg.get("expiry"), "entry": lg["entry"], "from_ms": a,
                    "base": ([[a, lg["atm_ref"]]] if lg.get("atm_ref") else []) + [[r["ms"], r["base"][lg["n"]]] for r in rows if (r.get("base") or {}).get(lg["n"])],
                    "to_ms": z, "exit": lg.get("exit") if z is not None else None, "parts": parts, "px": prices, "stop": stop, "idle": idle,
                    "wait": {"to_ms": nxt or min(end, _clock(z, again["until"])), "how": again["how"], "until": again["until"],
                             "price": next(o["entry"] for o in p["legs"] if o["n"] == lg["n"]) if again["how"] == "first_price" else None}
                    if waits and (nxt or lg.get("again", 0) < again["times"] and z < _clock(z, again["until"]) and z < end) else None})
    return out


def _back(lg: dict) -> str:
    """After a stop: what brings the leg back, in words."""
    w = lg.get("wait")
    if not w:
        return ""
    verb = "sold" if lg["side"] == "sell" else "bought"
    if w.get("price") is not None:
        return f" It is {verb} again if its price comes back to {px(w['price'])}, until {w['until']}."
    return f" The rule {verb.replace('sold', 'sells').replace('bought', 'buys')} it again at a new strike, until {w['until']}."


def _now(legs: list[dict], ms: int) -> str:
    """An open trade at its last stored price: which legs are open, which closed, which wait to come back, and the total."""
    def pl(lg, price, qty):
        return (lg["entry"] - price) * qty * (1 if lg["side"] == "sell" else -1)

    def last_px(lg):
        return next((v for m, v in reversed(lg["px"]) if m <= ms), lg["entry"])
    newest = {}
    for lg in legs:
        if lg["from_ms"] <= ms and (lg["n"] not in newest or lg["again"] > newest[lg["n"]]["again"]):
            newest[lg["n"]] = lg
    said, total = [], 0.0
    for lg in legs:
        if lg["from_ms"] > ms:
            continue
        booked = sum(pl(lg, v, q) for m, v, q, _ in lg["parts"] if m <= ms)
        left = lg["qty"] - sum(q for m, _, q, _ in lg["parts"] if m <= ms)
        now = last_px(lg)
        total += booked + (pl(lg, now, left) if left > 0 else 0)
    for lg in sorted(newest.values(), key=lambda x: x["n"]):
        if lg["to_ms"] is None or lg["to_ms"] > ms:
            st = next((v for m, v in reversed(lg["stop"]) if m <= ms), None)
            left = lg["qty"] - sum(q for m, _, q, _ in lg["parts"] if m <= ms)
            said.append(f"Open: the {lg['name']}, {'sold' if lg['side'] == 'sell' else 'bought'} at {px(lg['entry'])}, now {px(last_px(lg))}"
                        + (f", stop {px(st)}" if st is not None else "") + f": {rs(pl(lg, last_px(lg), left))}.")
        else:
            w = lg.get("wait")
            money = sum(pl(lg, v, q) for _, v, q, _ in lg["parts"])
            gone = f"Closed: the {lg['name']} at {px(lg['parts'][-1][1])}, {rs(money)}" if lg["parts"] else f"Closed: the {lg['name']}"
            if w and w.get("to_ms") and ms < w["to_ms"]:
                gone += f", waiting to be {'sold' if lg['side'] == 'sell' else 'bought'} again" + (f" if its price comes back to {px(w['price'])}" if w.get("price") is not None else "") + f" until {w['until']}"
            said.append(gone + ".")
    return " ".join(said) + f" All legs together: {rs(total)} before charges."


def _clock(ms: int, hhmm: str) -> int:
    h, m = map(int, hhmm.split(":"))
    return int(datetime.fromtimestamp(ms / 1000, IST).replace(hour=h, minute=m, second=0, microsecond=0).timestamp() * 1000)


def _amount(rule: dict) -> str:
    return catalog._amount(rule["stop"])


def _steps(ir: dict, pos: dict, p: dict, legs: list[dict], starts: list[dict], lim: dict, t_in: int) -> list[dict]:
    say: dict[int, list[tuple[str, str, int]]] = {}

    def add(ms: int, title: str, text: str, n: int = 0) -> None:
        say.setdefault(ms, []).append((title, text, n))

    def pl(lg: dict, price: float, qty: float) -> float:
        return (lg["entry"] - price) * qty * (1 if lg["side"] == "sell" else -1)

    def verb(lg: dict) -> str:
        return "sell" if lg["side"] == "sell" else "buy"

    several = len({datetime.fromtimestamp(x / 1000, IST).date() for x in (t_in, p.get("exit_ms") or t_in)}) > 1

    for s in starts:  # what the rule waited for before it opened the trade (a clock time says itself in the first step)
        if s["ms"] < t_in - MIN and s.get("text"):
            add(int(s["ms"]), str(s["step"]), s["text"] if s["text"].endswith(".") else s["text"] + ".")
    first = [lg for lg in legs if not lg["again"]]
    sold, bought = ([lg for lg in first if lg["side"] == s] for s in ("sell", "buy"))
    title = f"You open {len(first)} legs" if len(first) > 3 else "You " + " and ".join(f"{v} {_join(['the ' + lg['name'] for lg in xs])}" for v, xs in (("sell", sold), ("buy", bought)) if xs)
    text = _join([f"The {lg['name']} at {px(lg['entry'])}" if i == 0 else f"the {lg['name']} at {px(lg['entry'])}" for i, lg in enumerate(first)]) + ". "
    text += ("You earn when these prices fall, and lose when they rise." if not bought else "You earn when these prices rise, and lose when they fall." if not sold
             else "A sold leg earns when its price falls, a bought leg when it rises.") if len(first) > 1 else (
        f"You earn when this price {'falls' if sold else 'rises'}, and lose when it {'rises' if sold else 'falls'}.")
    rules = [catalog.leg_rule(pos, pos["legs"][lg["n"] - 1]) or {} for lg in first]
    if all(r.get("stop") for r in rules) and len({str(r["stop"]) for r in rules}) == 1:
        text += f" {'Each leg closes on its own' if len(first) > 1 else 'It closes'} if its price goes {_amount(rules[0])} against you."
    add(t_in, title, text)

    end = p.get("exit_ms")
    closing: list[tuple[dict, list]] = []
    for lg in legs:
        nm, rule = lg["name"], catalog.leg_rule(pos, pos["legs"][lg["n"] - 1]) or {}
        if lg["again"]:
            old = next(o for o in legs if o["n"] == lg["n"] and o["again"] == lg["again"] - 1)
            f0 = next(o for o in legs if o["n"] == lg["n"] and not o["again"])
            s0 = lg["stop"][0][1] if lg["stop"] else None
            stop = f", with a new stop at {px(s0)}" if s0 is not None else ""
            moved = lg["strike"] != old["strike"]
            why = (f"Its price came back to {px(f0['entry'])}, where you first {'sold' if lg['side'] == 'sell' else 'bought'} it. " if (rule.get("again") or {}).get("how") == "first_price"
                   else f"{round((lg['from_ms'] - old['to_ms']) / MIN)} minutes after it closed, the rule opens it again" + (f" at strike {strike(lg['strike'])}. " if moved else ". "))
            add(lg["from_ms"], f"You {verb(lg)} the {nm} {'in its place' if moved else 'again'}", f"{why}This time you {verb(lg)} at {px(lg['entry'])}{stop}.", lg["n"])
        for ms, price, qty, why in lg["parts"]:
            money = rs(pl(lg, price, qty))
            deal = f"{'Sold' if lg['side'] == 'sell' else 'Bought'} at {px(lg['entry'])}, closed at {px(price)}: {money}."
            who = lambda xs: f"The {xs[0]['name']} stays" if len(xs) == 1 else f"The other {len(xs)} legs stay"  # noqa: E731
            others = [o for o in legs if o["n"] != lg["n"] and o["from_ms"] < ms and (o["to_ms"] is None or o["to_ms"] > ms)]
            if why in ("leg_stop", "leg_trail"):
                level = next((s for m, s in reversed(lg["stop"]) if m < ms), None)
                past = level is not None and abs(price - level) > 0.02 * level and why == "leg_stop"
                stay = ""
                if others and rule.get("then") == "to_cost":
                    stay = f" {who(others)}, with {'its' if len(others) == 1 else 'their'} stop moved to your own price" + (
                        f", {px(others[0]['entry'])}." if len(others) == 1 else ".")
                elif others and rule.get("then") == "stay":
                    stay = f" {who(others)} open."
                add(ms, f"The {nm} hits its {'trailing ' if why == 'leg_trail' else ''}stop and closes", deal + (f" The price jumped past the stop, {px(level)}." if past else "") + stay + _back(lg), lg["n"])
            elif why == "at_cost":
                add(ms, f"The {nm} is back at your price and closes", f"What it had earned is gone. {deal}", lg["n"])
            elif why == "leg_target":
                add(ms, f"The {nm} reaches its target and closes", deal, lg["n"])
            elif why == "leg_time":
                add(ms, f"The {nm} closes at its own time", deal, lg["n"])
            elif why == "leg_close":
                add(ms, f"The {nm} closes with it", f"The rule closes the other legs when one is stopped. {deal}", lg["n"])
            elif why == "half":
                add(ms, f"Half of the {nm} closes", deal, lg["n"])
            else:
                closing.append((lg, [ms, price, qty]))
    if closing and end:
        gross = p["gross_inr"]
        head, _, _u = (p.get("exit_kind") or "").partition("_")
        both = f"All legs together stood at {rs(gross)}. " if len(legs) > 1 else ""
        t, pre = {"loss": (f"The {rs(lim.get('loss', 0)).lstrip('+')} loss limit closes the trade", both), "profit": (f"The {rs(lim.get('profit', 0)).lstrip('+')} profit limit closes the trade", both),
                  "lock": ("The profit lock closes the trade", f"The trade had been above {rs((lim.get('lock') or {}).get('at', 0))}, so the rule keeps {rs((lim.get('lock') or {}).get('keep', 0))}. It fell to {rs(gross)}. ")}.get(
            head if head in lim else "", {"time": ("Closing time, what is open closes", ""), "expiry": ("Expiry day, what is open closes", ""),
                                          "before_expiry_days": ("The rule closes before expiry", ""), "stop": ("The chart's stop closes the trade", ""), "target": ("The chart's target closes the trade", "")}
            .get(p.get("exit_kind") or "", ("The rule closes the trade", "")))
        add(end, t, pre + " ".join(f"The {lg['name']} closes at {px(v)}: {rs(pl(lg, v, q))}." for lg, (_, v, q) in closing))
    for lg in legs:  # a leg that waited to come back and did not
        w = lg.get("wait")
        if w and w.get("to_ms") and not any(o["n"] == lg["n"] and o["again"] > lg["again"] for o in legs) and w["to_ms"] <= (end or p["path"][-1]["ms"]):
            add(int(w["to_ms"]), f"The {lg['name']} is not {'sold' if lg['side'] == 'sell' else 'bought'} again",
                (f"Its price did not come back to {px(w['price'])}" if w.get("price") is not None else "The rule found no new entry") + f" by {w['until']}. It stays closed.", lg["n"])
    if end is None and p.get("path"):
        last = p["path"][-1]["ms"]
        add(last, "Now: the trade is still open", _now(legs, last), 0)
    out = []
    for n, ms in enumerate(sorted(say), 1):
        xs = say[ms]
        d = datetime.fromtimestamp(ms / 1000, IST)
        out.append({"n": n, "ms": ms, "when": f"{d:%-d %b} {d:%H:%M}" if several else f"{d:%H:%M}",
                    "title": ", then ".join(t if i == 0 else t[0].lower() + t[1:] for i, (t, _, _) in enumerate(xs)),
                    "text": " ".join(x for _, x, _ in xs), "legs": sorted({k for _, _, k in xs if k} | ({lg["n"] for lg in first} if ms == t_in else {lg["n"] for lg, _ in closing} if ms == end else set()))})
    return out


def adopt(p: dict, rec: dict | None) -> dict:
    """A closed paper trade is told with the record's own fills (owner 30 Dec 2026: the Story said +₹1,918, the record
    +₹1,908, the call's close read a few seconds apart): each leg's closes and the result come from the record Sentinel
    keeps; the prices between stay the stored ones. A record of another trade, or an open one, changes nothing."""
    if not rec or rec.get("net_inr") is None or not p.get("opened") or rec.get("conf_ms") != p.get("conf_ms", rec.get("conf_ms")):
        return p
    by = {(lg["n"], lg.get("again") or 0): lg for lg in rec.get("legs") or []}
    legs = []
    for lg in p["legs"]:
        r = by.get((lg["n"], lg.get("again") or 0))
        if r is None or r.get("exit_ms") is None or r.get("entry") != lg.get("entry"):
            return p  # not the same trade leg for leg: keep the calculation whole
        x = {**lg, "exit": r["exit"], "exit_ms": r["exit_ms"]}
        if r.get("parts"):
            x["parts"], x["stopped"] = [{k: q[k] for k in ("ms", "px", "qty", "why")} for q in r["parts"]], r.get("stopped")
        else:
            x.pop("parts", None)
        legs.append(x)
    charges = float(rec.get("charges_inr") or 0.0)
    return {**p, "legs": legs, "net_inr": rec["net_inr"], "charges_inr": charges, "gross_inr": round(rec["net_inr"] + charges, 2),
            "exit_ms": rec.get("exit_ms") or p.get("exit_ms"), "exit_kind": rec.get("position_exit") or p.get("exit_kind")}


def build(ir: dict, p: dict, t_in: int, starts: list[dict], index: str) -> dict | None:
    """The story's `play` block, or None when the position never opened or no stored price was kept for it."""
    path = p.get("path") or []
    if not p.get("opened") or not path:
        return None
    pos = ir.get("position") or {}
    legs = _legs(pos, p, t_in)
    prem = sum(lg["entry"] * lg["qty"] * (1 if lg["side"] == "sell" else -1) for lg in p["legs"] if not lg.get("again") and lg["kind"] != "FUT")
    lim = limits(pos, prem)
    gaps = sorted(round((b["ms"] - a["ms"]) / MIN) for a, b in zip(path, path[1:]) if b["ms"] - a["ms"] < 90 * MIN)
    done = p.get("exit_ms") is not None and p.get("net_inr") is not None
    last = None if done else expiries.last_day(ir.get("market"), pos.get("exits") or [], p["legs"])
    return {"index": index, "last_day": f"{last[0]:%a} {last[0].day} {last[0]:%b %Y}, {last[1]} trading day{'s' if last[1] != 1 else ''} before the expiry" if last else None, "from_ms": t_in, "to_ms": p.get("exit_ms") if done else None, "last_ms": path[-1]["ms"], "legs": legs, "limits": lim,
            "steps": _steps(ir, pos, p, legs, starts, lim, t_in), "gap_min": gaps[len(gaps) // 2] if gaps else None, "thin": bool(p.get("path_step_min")),
            "gross": p["gross_inr"] if done else None, "charges": p["charges_inr"] if done else None, "net": p["net_inr"] if done else None}
