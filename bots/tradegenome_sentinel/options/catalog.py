"""THE option libraries' catalog reader (SC-1 R19 library first, owner 20 Dec 2026): underlyings
(config/option_underlyings.json), strike / expiry / roll rules and fills (config/option_rules.json) and position
templates (config/positions.json). Answers which rules exist, whether a rule-format position is valid, and its plain
words. Laravel's OptionCatalog.php gives the same answers (cross-language test); neither calculates a price here.
"""
from __future__ import annotations

import json
import re
from functools import lru_cache
from pathlib import Path

CONFIG = Path(__file__).resolve().parents[3] / "config"
KINDS = ("CE", "PE", "FUT", "signal", "signal_opposite", "signal_future")
FUTURES = ("FUT", "signal_future")  # signal_future: a future bought on an up signal, sold on a down one (MCX futures, owner 22 Dec 2026)
SIDES = ("buy", "sell")
MAX_LEGS = 8
MONEY_EXITS = ("loss_inr", "profit_inr", "loss_pct_of_premium", "profit_pct_of_premium", "lock_inr", "lock_pct_of_premium")
HALF_EXITS = ("half_inr", "half_pct_of_premium")
EXITS = MONEY_EXITS + HALF_EXITS + ("before_expiry_days",)  # Step 4 "When to exit" (owner 21 Dec 2026)
MAX_EXITS = 8
LEG_RULE_KEYS = {"stop", "target", "trail", "at", "then", "again"}
CLOCK = re.compile(r"^([01][0-9]|2[0-3]):[0-5][0-9]$")


@lru_cache(maxsize=1)
def underlyings() -> dict:
    return json.loads((CONFIG / "option_underlyings.json").read_text(encoding="utf-8"))


@lru_cache(maxsize=1)
def rules() -> dict:
    return json.loads((CONFIG / "option_rules.json").read_text(encoding="utf-8"))


@lru_cache(maxsize=1)
def positions() -> dict:
    return json.loads((CONFIG / "positions.json").read_text(encoding="utf-8"))


def underlying(uid: str) -> dict | None:
    return next((u for u in underlyings()["underlyings"] if u["id"] == uid), None)


def underlying_of_market(market: str) -> dict | None:
    return next((u for u in underlyings()["underlyings"] if u.get("market") == market and u["status"] == "built"), None)


def size(und: dict, sid: str | None) -> dict:
    """A contract size of the underlying (owner 22 Dec 2026, MCX: "price is same for mini and main, only lot size
    differs"): {id, name, lot_words, per_point}; none named = the main contract. per_point = rupees per 1.00 price move
    of one lot."""
    sizes = und.get("sizes") or [{"id": und["id"], "name": und["name"], "lot_words": "", "per_point": und["lot_default"]}]
    return next((z for z in sizes if z["id"] == sid), sizes[0]) if sid else sizes[0]


def per_point(und: dict, sid: str | None = None) -> float:
    """Rupees per 1.00 move of the main contract's price, for one lot of the position's size (the qty a lot stands for)."""
    v = float(size(und, sid)["per_point"])
    return int(v) if v.is_integer() else v


def step(und: dict, chain: dict, near: float) -> int:
    """The strike step: the library's, else the most common gap between listed strikes near `near` (strike_step null:
    MCX steps follow the price level, so the stored chain says it)."""
    if und.get("strike_step"):
        return int(und["strike_step"])
    ks = sorted(k for k, q in chain.items() if q)
    if len(ks) < 2:
        return 1
    ks = sorted(ks, key=lambda k: abs(k - near))[:12]
    ks.sort()
    gaps = [round(b - a, 6) for a, b in zip(ks, ks[1:]) if b > a]
    if not gaps:
        return 1
    best = max(set(gaps), key=lambda g: (gaps.count(g), -g))
    return int(best) if float(best).is_integer() else best


def _rule(group: str, rid: str) -> dict | None:
    return next((r for r in rules()[group] if r["id"] == rid), None)


def template(tid: str) -> dict | None:
    return next((t for t in positions()["templates"] if t["id"] == tid), None)


def _num_ok(spec: dict, v) -> bool:
    if isinstance(v, bool) or not isinstance(v, (int, float)):
        return False
    if spec["type"] == "int" and int(v) != v:
        return False
    return spec["min"] <= v <= spec["max"]


def errors(position: dict | None, market: str | None = None) -> list[str]:
    """What is wrong with a rule's `position` (empty list = valid). None / instrument 'chart' = trades the chart
    itself, as every rule before 20 Dec 2026 (rule format v1)."""
    if not position or position.get("instrument", "chart") == "chart":
        return []
    out = []
    if position.get("instrument") != "options":
        return [f"instrument {position.get('instrument')!r} is not chart or options"]
    u = underlying(position.get("underlying", ""))
    if u is None or u["status"] != "built":
        out.append(f"underlying {position.get('underlying')!r} is not a built underlying")
    elif market is not None and u["market"] != market:
        out.append(f"underlying {u['id']} does not belong to market {market}")
    sid = position.get("size")
    if sid is not None and u is not None and sid not in [z["id"] for z in (u.get("sizes") or [])]:
        out.append(f"size {sid!r} is not a contract size of {u['name']}")
    elif sid is not None and u is not None and not size(u, sid).get("options", True) and \
            any(lg.get("kind") not in FUTURES for lg in position.get("legs") or []):
        out.append(f"{size(u, sid)['name']} has no options on the exchange: futures legs only")
    legs = position.get("legs") or []
    if not 1 <= len(legs) <= MAX_LEGS:
        out.append(f"a position needs 1 to {MAX_LEGS} legs")
    for i, lg in enumerate(legs, 1):
        if lg.get("side") not in SIDES:
            out.append(f"leg {i}: side must be buy or sell")
        if lg.get("kind") not in KINDS:
            out.append(f"leg {i}: kind must be one of {', '.join(KINDS)}")
        lots = lg.get("lots")
        if not isinstance(lots, int) or isinstance(lots, bool) or not 1 <= lots <= 100:
            out.append(f"leg {i}: lots must be 1 to 100")
        ex = lg.get("expiry") or {}
        er = _rule("expiries", ex.get("rule", ""))
        if er is None or er["status"] != "built":
            out.append(f"leg {i}: expiry rule {ex.get('rule')!r} is not in the library")
        elif not _num_ok(er["param"], ex.get(er["param"]["key"], er["param"]["default"])):
            out.append(f"leg {i}: expiry {er['param']['key']} out of range")
        elif u is not None and er["id"] not in u["expiry_kinds"]:
            out.append(f"leg {i}: {u['name']} has no {er['name'].lower()}")
        if lg.get("kind") in FUTURES:
            continue
        st = lg.get("strike") or {}
        sr = _rule("strikes", st.get("rule", ""))
        if sr is None or sr["status"] != "built":
            out.append(f"leg {i}: strike rule {st.get('rule')!r} is not in the library")
            continue
        for spec in (sr["param"], sr.get("extra")):
            if spec and not _num_ok(spec, st.get(spec["key"], spec["default"])):
                out.append(f"leg {i}: strike {spec['key']} out of range")
        if sr["id"] == "from_leg":
            ref = st.get("leg", 1)
            if not isinstance(ref, int) or not 1 <= ref < i or (legs[ref - 1].get("kind") in FUTURES):
                out.append(f"leg {i}: 'points from leg' must name an earlier option leg")
    ex_ = position.get("exits") or []
    for j, x in enumerate(ex_, 1):
        v, k = x.get("value"), x.get("kind")
        if k not in EXITS or isinstance(v, bool) or not isinstance(v, (int, float)) or v <= 0:
            out.append(f"exit {j}: kind must be one of {', '.join(EXITS)} with a value above 0")
            continue
        if str(k).startswith("lock_"):
            keep = x.get("keep")
            if isinstance(keep, bool) or not isinstance(keep, (int, float)) or not 0 <= keep < v:
                out.append(f"exit {j}: lock in profit needs a 'never below' from 0 to under {_num(v)}")
        if k == "before_expiry_days" and (not isinstance(v, int) or v > 30):
            out.append(f"exit {j}: days before expiry must be a whole number 1 to 30")
        if k in HALF_EXITS and any(isinstance(lg.get("lots"), int) and lg["lots"] < 2 for lg in legs):
            out.append(f"exit {j}: take half off needs 2 or more lots on every leg")
    kinds_ = [x.get("kind") for x in ex_]
    if len(kinds_) != len(set(kinds_)):
        out.append("each position exit kind at most once")
    if len(ex_) > MAX_EXITS:
        out.append(f"at most {MAX_EXITS} position exits")
    ls = position.get("leg_stop")
    if ls is not None:
        p_ = ls.get("pct") if isinstance(ls, dict) else None
        if isinstance(p_, bool) or not isinstance(p_, (int, float)) or not 0 < p_ <= 500 or \
                not isinstance(ls.get("others_to_cost", False), bool) or set(ls) - {"pct", "others_to_cost"}:
            out.append("leg_stop: pct must be above 0 and at most 500 (others_to_cost true or false)")
        elif all(lg.get("kind") in FUTURES for lg in legs):
            out.append("leg_stop: a stop on each leg needs an option leg")
    out += _leg_rules_errors(position, legs)
    if position.get("prices", "intraday") not in [p["id"] for p in rules()["prices"]]:
        out.append(f"prices {position.get('prices')!r} is not intraday or daily_close")
    rl = position.get("roll") or {"rule": "none"}
    r = _rule("rolls", rl.get("rule", ""))
    if r is None or r["status"] != "built":
        out.append(f"roll rule {rl.get('rule')!r} is not built yet")
    return out


def leg_rule(position: dict, lg: dict) -> dict | None:
    """The rule a leg closes by on its own (config/option_rules.json › leg_exits): its own `exit`, else the one of its
    group; futures legs only follow their own. leg_stop (21 Dec 2026) reads as the same rule for every option leg."""
    if lg.get("exit"):
        return lg["exit"]
    if lg.get("kind") in FUTURES:
        return None
    lr = position.get("leg_rules") or {}
    if lr:
        return lr.get("all") or lr.get("bought" if lg.get("side") == "buy" else "sold")
    ls = position.get("leg_stop") or {}
    return {"stop": {"unit": "pct", "value": ls["pct"]}, "then": "to_cost" if ls.get("others_to_cost") else "stay"} if ls.get("pct") else None


def _is_num(v) -> bool:
    return isinstance(v, (int, float)) and not isinstance(v, bool)


def _leg_rule_errors(name: str, r, sold: bool, bought: bool) -> list[str]:
    lib, out = rules()["leg_exits"], []
    if not isinstance(r, dict) or set(r) - LEG_RULE_KEYS or r.get("then") not in [t["id"] for t in lib["then"]]:
        return [f"{name}: a leg's own rule needs what the others do when it stops, and only known settings"]
    units = {u["id"]: u["max"] for u in lib["units"]}
    for k in ("stop", "target", "trail"):
        if k not in r:
            continue
        x = r[k] if isinstance(r[k], dict) else {}
        v = x.get("value")
        if x.get("unit") not in units or not _is_num(v) or not 0 < v <= units[x["unit"]]:
            out.append(f"{name}: {k} must be above 0 in %, points or ₹")
        elif x["unit"] == "pct" and v >= 100 and (sold if k == "target" else bought and k == "stop"):
            out.append(f"{name}: {k} must be under 100%, a price cannot fall further than that")
    if "at" in r and not (isinstance(r["at"], str) and CLOCK.match(r["at"])):
        out.append(f"{name}: the closing time must be a clock time")
    if "again" in r:
        a = r["again"] if isinstance(r["again"], dict) else {}
        def ok(key, spec):
            v = a.get(key)
            return isinstance(v, int) and not isinstance(v, bool) and spec["min"] <= v <= spec["max"]
        if a.get("how") not in [x["id"] for x in lib["again"]] or not ok("times", lib["times"]) or not isinstance(a.get("until"), str) \
                or not CLOCK.match(a["until"]) or (a.get("how") == "new_strike" and not ok("minutes", lib["minutes"])):
            out.append(f"{name}: entering again needs how, how many times a day and a last time")
        elif "stop" not in r and "trail" not in r:
            out.append(f"{name}: entering again needs a stop or a trailing stop")
        elif r["then"] == "close":
            out.append(f"{name}: it cannot enter again when its stop closes the others too")
    return out


def _leg_rules_errors(position: dict, legs: list[dict]) -> list[str]:
    out, lr = [], position.get("leg_rules")
    opts = [lg for lg in legs if lg.get("kind") not in FUTURES]
    sold, bought = any(lg.get("side") == "sell" for lg in opts), any(lg.get("side") == "buy" for lg in opts)
    if lr is not None:
        if not isinstance(lr, dict) or not lr or not (set(lr) == {"all"} or set(lr) <= {"sold", "bought"}):
            out.append("leg_rules: one rule for all, or one for the sold and one for the bought legs")
        elif "leg_stop" in position:
            out.append("leg_rules: leg_stop is the older form of the same setting, use one of them")
        else:
            for k in ("all", "sold", "bought"):
                if k in lr:
                    out += _leg_rule_errors({"all": "every leg", "sold": "sold legs", "bought": "bought legs"}[k], lr[k],
                                            sold and k != "bought", k == "bought")
    for i, lg in enumerate(legs, 1):
        if "exit" in lg:
            out += _leg_rule_errors(f"leg {i}", lg["exit"], lg.get("side") == "sell", lg.get("side") == "buy")
    return out


def _amount(x: dict) -> str:
    return next((u["words"] for u in rules()["leg_exits"]["units"] if u["id"] == x.get("unit")), "{v}").replace("{v}", _num(x.get("value", 0)))


def leg_rule_words(r: dict) -> str:
    """'stop at 50% against it, then the others stay open; enter again when its price is back at the first entry, at
    most 1 time a day, not after 14:00 IST'."""
    lib, out = rules()["leg_exits"], []
    if r.get("stop"):
        out.append(f"stop at {_amount(r['stop'])} against it")
    if r.get("trail"):
        out.append(f"stop trails {_amount(r['trail'])} behind its best price once in profit")
    if out:
        out[-1] += ", then " + next((t["words"] for t in lib["then"] if t["id"] == r.get("then", "stay")), "?")
    if r.get("target"):
        out.append(f"target at {_amount(r['target'])} your way")
    if r.get("at"):
        out.append(f"out at {r['at']} IST")
    if not out:
        return "no stop, it stays until the whole trade closes"
    a = r.get("again")
    if a:
        how = next((x["words"] for x in lib["again"] if x["id"] == a.get("how")), "?").replace("{m}", str(a.get("minutes", "")))
        out.append(f"{how}, at most {a['times']} time{'s' if a['times'] != 1 else ''} a day, not after {a['until']} IST")
    return "; ".join(out)


def _num(v) -> str:
    return str(int(v)) if float(v) == int(v) else f"{v:g}"


def strike_words(st: dict, kind: str) -> str:
    sr = _rule("strikes", st.get("rule", ""))
    if sr is None:
        return "an unknown strike"
    rid = sr["id"]
    if rid == "atm":
        n = int(st.get("n", 0))
        if n == 0:
            return "the at-the-money strike"
        side = "out of the money" if kind in ("signal", "signal_opposite") and n > 0 else ("above" if n > 0 else "below")
        side = "in the money" if kind in ("signal", "signal_opposite") and n < 0 else side
        return f"{abs(n)} strike{'s' if abs(n) != 1 else ''} {side} the at-the-money strike"
    if rid == "pct":
        p = float(st.get("pct", 2))
        return f"the strike {_num(abs(p))}% {'above' if p >= 0 else 'below'} the price"
    if rid == "premium":
        return f"the strike whose premium is closest to ₹{_num(st.get('inr', 50))}"
    if rid == "delta":
        m = int(st.get("multiple", 0))
        return (f"the out-of-the-money strike nearest delta {_num(st.get('delta', 0.3))} (estimated)"
                + (f", a multiple of {m}" if m else ""))
    if rid == "from_leg":
        pts = float(st.get("points", 500))
        return f"{_num(abs(pts))} points {'further out of the money than' if pts >= 0 else 'nearer the money than'} leg {st.get('leg', 1)}'s strike"
    return rid


def expiry_words(ex: dict) -> str:
    er = _rule("expiries", ex.get("rule", ""))
    if er is None:
        return "an unknown expiry"
    n = int(ex.get("n", 0))
    return er["words"][min(n, len(er["words"]) - 1)]


def kind_words(kind: str) -> str:
    return {"CE": "call", "PE": "put", "FUT": "future", "signal": "call on an up signal, put on a down signal",
            "signal_opposite": "put on an up signal, call on a down signal",
            "signal_future": "future, bought on an up signal and sold on a down signal"}.get(kind, kind)


def leg_words(lg: dict) -> str:
    """'sell 1 lot of this week's call at 4 strikes above the at-the-money strike'."""
    lots = int(lg.get("lots", 1))
    n = f"{'buy' if lg['side'] == 'buy' else 'sell'} {lots} lot{'s' if lots != 1 else ''} of"
    when = expiry_words(lg.get("expiry") or {}).replace(" expiry", "")
    if lg["kind"] == "FUT":
        return f"{n} {when} future"
    if lg["kind"] == "signal_future":
        return f"{lots} lot{'s' if lots != 1 else ''} of {when} future, bought on an up signal and sold on a down signal"
    if lg["kind"] in ("signal", "signal_opposite"):
        return f"{n} {when} option ({kind_words(lg['kind'])}) at {strike_words(lg.get('strike') or {}, lg['kind'])}"
    return f"{n} {when} {kind_words(lg['kind'])} at {strike_words(lg.get('strike') or {}, lg['kind'])}"


def words(position: dict | None) -> str:
    """'Trade NIFTY 50 options: sell 1 lot …; buy 1 lot …' — or '' for a rule that trades its own chart."""
    if not position or position.get("instrument", "chart") == "chart":
        return ""
    u = underlying(position.get("underlying", ""))
    legs = "; ".join(f"leg {i}: {leg_words(lg)}" for i, lg in enumerate(position.get("legs") or [], 1))
    px = next((p["words"] for p in rules()["prices"] if p["id"] == position.get("prices")), "")
    z = size(u, position.get("size")) if u and u.get("sizes") else None
    what = (z["name"] + (f" ({z['lot_words']} a lot)" if z.get("lot_words") else "")) if z else (u['name'] if u else (position.get('underlying') or ''))
    return f"Trade {what} options ({legs})." + (f" {px}" if px else "")


def exit_words(position: dict | None) -> list[str]:
    if not position or position.get("instrument", "chart") == "chart":
        return []
    w = {"loss_inr": "Out when the whole position loses ₹{v}", "profit_inr": "Out when the whole position makes ₹{v}",
         "loss_pct_of_premium": "Out when the loss reaches {v}% of the premium",
         "profit_pct_of_premium": "Out when the profit reaches {v}% of the premium",
         "lock_inr": "Once the profit reaches ₹{v}, out if it falls back to ₹{k}",
         "lock_pct_of_premium": "Once the profit reaches {v}% of the premium, out if it falls back to {k}%",
         "half_inr": "Take half the lots of every leg off at ₹{v} profit",
         "half_pct_of_premium": "Take half the lots of every leg off at {v}% of the premium",
         "before_expiry_days": "Out {v} trading day(s) before the nearest expiry (first price that day)"}
    out = [w[x["kind"]].format(v=_num(x["value"]), k=_num(x.get("keep", 0))) if x.get("kind") in w else str(x.get("kind", ""))
           for x in position.get("exits") or []]
    ls = position.get("leg_stop") or {}
    if ls.get("pct"):
        out.append(f"Each option leg out when its price moves {_num(ls['pct'])}% against it"
                   + ("; then the legs still open are out back at their own price" if ls.get("others_to_cost") else ""))
    lr = position.get("leg_rules") or {}
    out += [f"{w}: {leg_rule_words(lr[k])}" for k, w in (("all", "Each option leg"), ("sold", "Sold option legs"), ("bought", "Bought option legs")) if lr.get(k)]
    return out + [f"Leg {i} on its own: {leg_rule_words(lg['exit'])}" for i, lg in enumerate(position.get("legs") or [], 1) if lg.get("exit")]


def fixed_legs(position: dict | None) -> bool:
    """Option legs that keep their own type (CE / PE / FUT): the rule needs no direction from its steps (a straddle at a
    time); its chart trade is a nominal long that only times the position. OptionCatalog::fixedLegs is the same."""
    pos = position or {}
    legs = pos.get("legs") or []
    return pos.get("instrument") == "options" and bool(legs) and all(lg.get("kind") in ("CE", "PE", "FUT") for lg in legs)
