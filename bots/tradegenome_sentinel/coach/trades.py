"""The coach's list of strategy trades (owner 28 Dec 2026: "First link builder strategy to coach so that conch guide us in
home screen"): every strategy on paper or live that the coach's own setups (coach/setups.py) do not carry — builder rules
(alerts/irpaper.py), RSI 52/32 and the gold paper engines. Pure: the home page passes what the alert loop already wrote; nothing
here reads a price, sends or orders. Words describe the rule and the trade, never an instruction (the coach's vocabulary guard).

  {"id", "market", "label", "name", "tag", "state": "open" | "ready" | "waiting" | "over", "inr", "say", "ends", "next", "url", "since_ms",
   "look": why it needs a look, "today": {"n", "inr"} = the day's finished trades}
"""
from __future__ import annotations

from datetime import datetime, timedelta, timezone
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel import session_catalog

IST = timezone(timedelta(hours=5, minutes=30))
MIN, HOUR, DAY = 60_000, 3_600_000, 86_400_000
STALE_MS = 10 * MIN
NEAR = 0.8  # Today says "from its loss limit" / "close to its stop" once this much of the way is gone; words only, no alert
KIND = {"CE": "call", "PE": "put", "FUT": "future"}
PAPER_ENGINES = ("asiabo", "newsbr", "asiafvg")  # on paper beside the coach's setups, their trades in the alert loop's state
STAGE = {"paper": "paper", "one_click": "One-click", "auto": "Auto", "ending": "off paper, finishing its trade"}


def _at(ms: int) -> datetime:
    return datetime.fromtimestamp(ms / 1000, IST)


def clock(ms: int) -> str:
    return f"{_at(ms):%-I:%M %p}"


def when(ms: int, now_ms: int) -> str:
    """"3:15 PM", "tomorrow, 10:00 AM" or "Thu 31 Dec, 10:00 AM"."""
    n = (_at(ms).date() - _at(now_ms).date()).days
    return clock(ms) if n == 0 else f"tomorrow, {clock(ms)}" if n == 1 else f"{_at(ms):%a %-d %b}, {clock(ms)}"


def _num(v: float) -> str:
    return f"{v:,.2f}".rstrip("0").rstrip(".") if abs(v) < 1000 else f"{v:,.0f}"


def _rs(v: float, sign: bool = False) -> str:
    from bots.tradegenome_sentinel.alerts.irpaper import _inr
    return _inr(v, sign)


def _or(xs: list[str]) -> str:
    return xs[0] if len(xs) == 1 else ", ".join(xs[:-1]) + " or " + xs[-1]


def is_open(lg: dict) -> bool:
    """A leg of an open trade; `exit` is then only its price now (irpaper.open_row)."""
    return not lg.get("stopped")


def distance(label: str, price: float | None, legs: list[dict]) -> str:
    """How far the market is from the strikes that are open, sold legs first."""
    legs = [lg for lg in legs if lg.get("strike")]
    legs = [lg for lg in legs if lg["side"] == "sell"] or legs
    if price is None or not legs:
        return ""
    strikes = sorted({float(lg["strike"]) for lg in legs})
    names = {k: " and ".join(dict.fromkeys(f"{'sold' if lg['side'] == 'sell' else 'bought'} {_num(k)} {KIND[lg['kind']]}" for lg in legs if float(lg["strike"]) == k)) for k in strikes}
    far = lambda k: "at" if abs(price - k) < 0.005 else f"{_num(abs(price - k))} {'above' if price > k else 'below'}"  # noqa: E731
    return f"{label} is " + " and ".join(f"{far(k)} the {names[k]}" for k in strikes) + "."


def leg_rows(legs: list[dict]) -> list[dict]:
    """Each leg for the chart's coach card: what it is, in, now or out, and its own rupees before charges."""
    out = []
    for lg in legs:
        px, money = lg.get("exit"), None
        if px is not None and lg.get("entry") is not None and lg.get("qty"):
            money = round((float(px) - float(lg["entry"])) * float(lg["qty"]) * (-1 if lg["side"] == "sell" else 1), 2)
        what = f"{_num(float(lg['strike']))} {KIND[lg['kind']]}" if lg.get("strike") else KIND.get(lg["kind"], lg["kind"])
        out.append({"side": "sold" if lg["side"] == "sell" else "bought", "name": what + (" again" if lg.get("again") else ""), "in": lg.get("entry"), "px": px, "open": is_open(lg), "inr": money})
    return out


def _premium(legs: list[dict] | None) -> float:
    return sum(float(lg["entry"]) * float(lg["qty"]) * (1 if lg["side"] == "sell" else -1) for lg in legs or [] if lg.get("entry") and lg.get("qty") and not lg.get("again"))


def near_limit(ir: dict, legs: list[dict], inr: float | None) -> str | None:
    """"₹310 from its loss limit" once NEAR of the whole-trade limit is used up."""
    from bots.tradegenome_sentinel.strategies import legs_play
    prem = _premium(legs)
    known = [e for e in (ir.get("position") or {}).get("exits") or [] if prem or not str(e["kind"]).endswith("_of_premium")]
    loss = legs_play.limits({"exits": known}, prem).get("loss")
    if inr is None or not loss or -inr < NEAR * loss:
        return None
    return f"{_rs(loss + inr)} from its loss limit" if loss + inr > 0 else "At its loss limit"


def exchange(market: str) -> str:
    """NSE, MCX or Crypto: the filter of the Today page."""
    from bots.tradegenome_sentinel import markets
    if market.startswith("mcx_"):
        return "MCX"
    return "NSE" if market in markets.keys() and markets.get(market).venue == "nse" else "Crypto"


def trading_now(market: str, now_ms: int, trading=None) -> bool:
    """Whether the market's own session runs now; crypto always. trading(day) → bool: the exchange's calendar."""
    x, t = exchange(market), _at(now_ms)
    if x == "Crypto":
        return True
    if not (trading(t.date()) if trading else t.weekday() < 5):
        return False
    m = session_catalog.market(x.lower())
    return m["open"] <= f"{t:%H:%M}" < (session_catalog.mcx_close(t) if x == "MCX" else m["close"])


def _today(money: list[tuple[int, float]], now_ms: int) -> dict:
    """The day's finished trades of one strategy: how many and their net ₹."""
    mine = [v for t, v in money if _at(t).date() == _at(now_ms).date()]
    return {"n": len(mine), "inr": round(sum(mine), 2) if mine else None}


def ends(ir: dict, legs: list[dict] | None = None) -> str:
    """What can end the whole trade, from the rule itself."""
    from bots.tradegenome_sentinel.options import expiries
    from bots.tradegenome_sentinel.strategies import legs_play
    pos = ir.get("position") or {}
    prem = _premium(legs)
    out = []
    known = [e for e in pos.get("exits") or [] if prem or not str(e["kind"]).endswith("_of_premium")]  # a % of the premium needs the premium
    lim = legs_play.limits({"exits": known}, prem)
    out += [f"at {_rs(lim['loss'])} loss"] if "loss" in lim else []
    out += [f"at {_rs(lim['profit'])} profit"] if "profit" in lim else []
    out += [f"when the profit falls back to {_rs(lim['lock']['keep'])} after reaching {_rs(lim['lock']['at'])}"] if "lock" in lim else []
    for e in pos.get("exits") or []:
        if e["kind"] == "before_expiry_days":
            n = int(e["value"])
            last = expiries.last_day(ir.get("market"), pos["exits"], legs or [])
            out.append((f"on {last[0]:%a} {last[0].day} {last[0]:%b}, " if last else "") + f"{n} trading day{'s' if n != 1 else ''} before the expiry")
    for b in ir.get("exit") or []:
        if b.get("block") == "time_exit":
            h, m = map(int, b["params"]["at"].split(":"))
            t = datetime.now(ZoneInfo(ir["tz"])).replace(hour=h, minute=m, second=0, microsecond=0)
            out.append(f"at {clock(int(t.timestamp() * 1000))}")
    if any(lg.get("exit") for lg in pos.get("legs") or []) or pos.get("leg_rules") or (pos.get("leg_stop") or {}).get("pct"):
        out.append("when every leg has closed by its own rule")
    return f"Ends {_or(out)}." if out else ""


def next_start(ir: dict, now_ms: int, since_ms: int, started: list[int], trading=None) -> int | None:
    """The next clock time the rule can start at (rules that start at a time of day); None when the chart decides, or when a
    trade held toward its expiry has to wait for the next one. trading(day) → bool: the exchange's calendar."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    if not ir_eval.clock_only(ir) or ir_eval.held_position(ir) and started:
        return None
    s, tz = ir["setup"][-1], ZoneInfo(ir["tz"])
    today = datetime.fromtimestamp(now_ms / 1000, tz).date()
    for k in range(10):
        d = today + timedelta(days=k)
        if f"{d:%a}".lower() not in ir["days"] or trading is not None and not trading(d):
            continue
        w = s.get("window") or {}
        if w.get("session"):
            r = session_catalog.resolve(w["session"], d, ir["tz"], w.get("minutes"))
            if r is None or w.get("part") == "after":
                continue
            t = r[0]
        elif w.get("from"):
            h, m = map(int, w["from"].split(":"))
            t = int(datetime(d.year, d.month, d.day, h, m, tzinfo=tz).timestamp() * 1000)
        else:
            return None
        t += int((s.get("params") or {}).get("after_min", 0)) * MIN
        done = sum(datetime.fromtimestamp(x / 1000, tz).date() == d for x in started)
        if t > now_ms and t >= since_ms and done < int(ir.get("max_trades_per_day") or 1):
            return t
    return None


def _since(row: dict) -> int:
    from bots.tradegenome_sentinel.alerts.irpaper import since_ms
    return since_ms(row)


def _end(t: dict) -> int:
    return max((lg["exit_ms"] for lg in t.get("legs") or [] if lg.get("exit_ms")), default=t.get("exit_ms") or t["entry_ms"])


def _day_no(from_ms: int, now_ms: int) -> int:
    return (_at(now_ms).date() - _at(from_ms).date()).days + 1


def _score(nets: list[float]) -> dict:
    return {"trades": len(nets), "won": sum(v > 0 for v in nets), "net": round(sum(nets))}


def fall(nets: list[float]) -> float:
    """The deepest fall of the running total from its highest point."""
    eq = top = worst = 0.0
    for v in nets:
        eq += v
        top = max(top, eq)
        worst = max(worst, top - eq)
    return round(worst, 2)


def numbers(nets: list[float], tested: list[float] | None, since_ms: int | None) -> dict:
    """Paper beside the backtest, as strategies/tracker.headline() gives it for the older strategies."""
    n = len(tested or [])
    return {"since_ms": since_ms, "n": len(nets), "won": sum(v > 0 for v in nets), "net": round(sum(nets), 2), "fall": fall(nets), "last20": None,
            "test": {"n": n, "won": 100 * sum(v > 0 for v in tested) / n, "avg": sum(tested) / n, "fall": fall(tested)} if n else None}


def record_line(closed: list[tuple[int, float]], now_ms: int, tested: list[float] | None = None) -> str:
    """The month's total and how it stands beside the backtest: closed = (end ms, net ₹) of the finished trades, tested = the net ₹
    of the backtest's trades. Averages only, with the number of trades beside them: a few trades say little."""
    if not closed and not tested:
        return ""
    m = _at(now_ms)
    mine = [v for t, v in closed if (_at(t).year, _at(t).month) == (m.year, m.month)]
    n = lambda k: f"{k} finished trade{'s' if k != 1 else ''}" if k else "no finished trade yet"  # noqa: E731
    out = [f"{m:%B}: {n(len(mine))}" + (f", {_rs(sum(mine), True)}." if mine else ".")]
    if len(closed) > len(mine):
        out.append(f"Since the start: {n(len(closed))}, {_rs(sum(v for _, v in closed), True)}.")
    if tested:
        avg = f"{_rs(sum(tested) / len(tested), True)} a trade over {len(tested)} trade{'s' if len(tested) != 1 else ''}"
        out.append(f"Average here {_rs(sum(v for _, v in closed) / len(closed), True)}, its backtest {avg}." if closed else f"Its backtest averaged {avg}.")
    return " ".join(out)


def builder(rows: list[dict], exports, records, now_ms: int, labels: dict, trading=None, tests=None) -> list[dict]:
    """Builder rules. rows: strategy:stages (irpaper stages.json); exports(row) → the rule file; records(version_id, market) →
    its paper record. A rule shows its open trade, else today's finished one with its next start, else what it waits for."""
    from bots.tradegenome_sentinel import appmap
    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.alerts.cards import rule_story_url, story_url
    out = []
    for r in rows:
        e = exports(r)
        if not e or not r.get("version_id"):
            continue
        ir, vid, mk = e["ir"], int(r["version_id"]), r["market"]
        rec = records(vid, mk) or {}
        label = labels.get(mk, mk.upper())
        base = {"market": mk, "label": label, "name": ir["name"] + (f", version {r['version_number']}" if r.get("version_number") else ""),
                "tag": STAGE.get(r.get("stage"), str(r.get("stage")).replace("_", " ")), "stage": r.get("stage"), "since_ms": _since(r), "ends": "", "next": None, "url": None, "inr": None}
        money = [(_end(t), float(t["net_inr"])) for t in rec.get("trades") or [] if t.get("net_inr") is not None and t.get("entry_ms")]
        base["score"] = _score([v for _, v in money])
        base["today"] = _today(money, now_ms)
        was = tests(r["run_id"]) if tests and r.get("run_id") else None
        base["record"], base["nums"] = record_line(money, now_ms, was), numbers([v for _, v in sorted(money)], was, base["since_ms"])
        chart = appmap.local_url(appmap.port_of(mk), "/?mode=live") if mk in store.MARKETS else None
        link = lambda t: story_url(f"irpaper|v{vid}|{t['conf_ms']}", chart) or rule_story_url(f"irpaper|v{vid}|{t['conf_ms']}")  # noqa: E731, B023
        trades, live = rec.get("trades") or [], rec.get("open") or []
        for t in live:
            legs = t.get("legs") or []
            d = _day_no(t["entry_ms"], now_ms)
            x = {**base, "id": f"v{vid}|{mk}|{t['conf_ms']}", "state": "open", "url": link(t), "since_ms": t["entry_ms"],
                 "tag": base["tag"] + (f", day {d}" if d > 1 else "")}
            if legs:
                on = [lg for lg in legs if is_open(lg)]
                price = next((lg["atm_now"] for lg in on if lg.get("atm_now")), None)
                shut = len(legs) - len(on)
                say = f"{len(on)} leg{'s' if len(on) != 1 else ''} open" + (f", {shut} closed" if shut else "") + "."
                x |= {"inr": t.get("net_inr"), "say": " ".join(v for v in (say, distance(label, price, on)) if v), "ends": ends(ir, legs), "legs": leg_rows(legs), "look": near_limit(ir, legs, t.get("net_inr"))}
                if now_ms - (t.get("at_ms") or now_ms) > STALE_MS:
                    x["say"] += f" Prices of {when(t['at_ms'], now_ms)}."
                    if trading_now(mk, now_ms, trading):
                        x["look"] = f"No new price since {when(t['at_ms'], now_ms)}"
            else:
                x |= {"say": f"In the trade at {t.get('entry')}. Stop {t.get('stop_now') or t.get('stop')}" + (f", target {t['target']}." if t.get("target") else ".")}
            out.append(x)
        if live:
            continue
        off = r.get("stage") == "ending"
        nxt = next_start(ir, now_ms, base["since_ms"], [t["entry_ms"] for t in trades], trading)
        nxt = None if off else nxt
        wait = "Off paper: no new start." if off else f"Next possible start: {when(nxt, now_ms)}." if nxt else "Waits for its next start."
        today = [t for t in trades if t.get("entry_ms") and _at(_end(t)).date() == _at(now_ms).date()]
        if today:
            t = today[-1]
            many = f"{len(today)} trades today. " if len(today) > 1 else ""
            has = bool(t.get("legs"))
            out.append({**base, "id": f"v{vid}|{mk}|{t['conf_ms']}", "state": "over", "url": link(t), "next": nxt,
                        "inr": sum(x["net_inr"] for x in today) if has else None,
                        "legs": [{**x, "open": False} for x in leg_rows(t.get("legs") or [])],
                        "say": f"{many}{'Every leg closed' if has else 'Closed'} at {clock(_end(t))}. {wait}"})
        else:
            out.append({**base, "id": f"v{vid}|{mk}", "state": "waiting", "next": nxt, "say": wait})
    return out


def rsi5232(answer: dict | None, state: dict | None, price: float | None, now_ms: int, label: str = "NIFTY") -> list[dict]:
    """RSI 52/32, each version. answer: the NIFTY viewer's /api/rsi5232/now; state: the alert loop's NIFTY state, for an open
    trade when the viewer can't answer."""
    from bots.tradegenome_sentinel import appmap
    from bots.tradegenome_sentinel.alerts import rsi5232 as R
    got = {v["version"]: v for v in (answer or {}).get("versions") or []}
    bars = (answer or {}).get("rsi") or []
    out = []
    for V in R.VERSIONS:
        ver, pos = V["version"], ((state or {}).get(V["state"]) or {}).get("pos") or {}
        v = got.get(ver) or ({"status": "open", "side": pos.get("side"), "legs": pos["legs"], "since_ms": pos.get("since_ms")} if pos.get("legs") else {"status": "flat"})
        money = [(max(lg["close_ms"] for lg in t["legs"]), t["net_pts"] * R.LOT) for t in ((state or {}).get(V["state"]) or {}).get("trades") or [] if t.get("net_pts") is not None and all(lg.get("close_ms") for lg in t["legs"])]
        base = {"id": f"rsi5232|{ver}", "market": "nifty", "label": label, "name": f"RSI 52/32, version {ver}", "tag": "paper", "stage": "paper", "inr": None, "ends": "", "next": None,
                "url": None, "since_ms": v.get("since_ms"),
                "record": record_line(money, now_ms), "score": _score([x for _, x in money]), "today": _today(money, now_ms), "nums": numbers([x for _, x in sorted(money)], None, None)}
        if v["status"] != "open":
            done = next((t for t in reversed(((state or {}).get(V["state"]) or {}).get("trades") or []) if t.get("until_ms") and t.get("key") and _at(t["until_ms"]).date() == _at(now_ms).date()), None)
            if done:  # today's finished trade, as a builder rule shows its own
                legs = [{"side": "sell" if lg["role"] == "sold" else "buy", "kind": lg["typ"], "strike": lg["strike"], "entry": lg.get("open_px"), "exit": lg.get("close_px"), "qty": R.LOT, "exit_ms": lg.get("close_ms")} for lg in done["legs"]]
                out.append({**base, "state": "over", "inr": base["today"]["inr"], "legs": [{**x, "open": False} for x in leg_rows(legs)], "since_ms": done.get("since_ms"),
                            "say": f"Every leg closed at {clock(done['until_ms'])}. Waits for the next RSI signal.",
                            "url": appmap.local_url(appmap.port_of("nifty"), f"/?mode=live&story=rsi5232|{done['key']}")})
            elif ver in got or state is not None:
                out.append({**base, "state": "waiting", "say": "Waits for the next RSI signal."})
            continue
        legs = [{"side": "sell" if lg["role"] == "sold" else "buy", "kind": lg["typ"], "strike": lg["strike"], "entry": lg.get("open_px"), "exit": lg.get("price"), "qty": R.LOT, "exit_ms": None} for lg in v["legs"]]
        up = v.get("side") != "PE"
        nxt = None
        if bars:
            nse = session_catalog.market("nse")
            h, m = map(int, nse["close"].split(":"))
            shut = int(_at(now_ms).replace(hour=h, minute=m, second=0, microsecond=0).timestamp() * 1000)
            t = min(bars[-1][1] + HOUR, shut)
            nxt = t if now_ms < t and _at(bars[-1][0]).date() == _at(now_ms).date() else None
        out.append({**base, "legs": leg_rows(legs), "state": "open", "tag": f"paper, day {_day_no(v['since_ms'], now_ms)}" if v.get("since_ms") else "paper", "inr": v.get("net_inr"), "next": nxt,
                    "say": " ".join(x for x in (f"{len(legs)} legs open.", distance(label, price, legs), "" if v.get("net_inr") is not None else "Its option prices can't be read right now.") if x),
                    "ends": f"Ends when an hourly candle closes with RSI {f'above {R.UPPER:g}' if up else f'below {R.LOWER:g}'}." + (f" RSI is {bars[-1][2]:.1f}" + (f", next check {clock(nxt)}." if nxt else ".") if bars else ""),
                    "url": appmap.local_url(appmap.port_of("nifty"), f"/?mode=live&story={v['story']}") if v.get("story") else None})
    return out


def engines(states: dict, labels: dict, now_ms: int) -> list[dict]:
    """The hand-written paper engines without a coach setup: their open trades. states: market → alert-loop state."""
    from bots.tradegenome_sentinel.decisions.core import NAMES
    out = []
    for mk, st in states.items():
        for eng in PAPER_ENGINES:
            for t in ((st or {}).get(eng) or {}).get("trades") or []:
                if t.get("status") != "open":
                    continue
                out.append({"id": f"{eng}|{mk}|{t['key']}", "market": mk, "label": labels.get(mk, mk.upper()), "name": NAMES.get(eng, eng), "tag": "paper", "stage": "paper", "state": "open",
                            "inr": None, "next": t.get("exit_at"), "url": None, "since_ms": t.get("entry_ms"),
                            "say": f"In the trade at {t.get('entry')}. Stop {t.get('stop')}" + (f", target {t['target']}." if t.get("target") else "."),
                            "ends": f"Ends at its stop{', its target' if t.get('target') else ''}" + (f" or at {when(t['exit_at'], now_ms)}." if t.get("exit_at") else ".")})
    return out


def _rows_of(eng: str, st: dict) -> list[dict]:
    """The alert loop's tracked trades of one older engine in one shape; FVG after CHoCH keeps its book under "last"."""
    if eng != "ngfvg":
        return [t for t in st.get("trades") or [] if not t.get("overlap")]
    word = {"open": "open", "closed": "closed"}
    return [{"key": x["key"], "status": word[x["stage"]], "side": "long" if x.get("s") == 1 else "short", "entry": x.get("entry"), "stop": x.get("stop"), "target": x.get("target"),
             "entry_ms": x.get("fill_ms"), "exit_ms": x.get("exit_ms"), "net_usd": x.get("usdt")} for x in st.get("last") or [] if x.get("stage") in word]


def older(states: dict, live: dict, cards: dict, prices: dict, rate: float | None, labels: dict, now_ms: int) -> list[dict]:
    """Every hand-written strategy, one row on each market it is live on (RSI 52/32 has its own list): its open trade, what it did today,
    or what it waits for (owner 28 Dec 2026: Today holds any number of strategies). live: coach.rules.live_engines(); cards: market →
    the coach's setups (/api/coach); prices: market → price; rate: ₹ for 1 USDT, None = no rupees. The money is at the strategy's paper size, after fees."""
    from bots.tradegenome_sentinel import appmap
    from bots.tradegenome_sentinel.alerts.cards import story_url
    from bots.tradegenome_sentinel.decisions.core import NAMES
    from bots.tradegenome_sentinel.strategies import tracker
    out = []
    for mk, engs in live.items():
        for eng in engs:
            if eng not in tracker.ENGINES or eng == "rsi5232":
                continue
            mod = tracker.ENGINES[eng]
            mod = mod.for_market(mk) if hasattr(mod, "for_market") else mod
            st = (states.get(mk) or {}).get(eng) or {}
            ts = _rows_of(eng, st)
            chart = appmap.local_url(appmap.port_of(mk), "/?mode=live&view=trading")
            link = lambda t: story_url(f"{eng}|{t['key']}", chart)  # noqa: E731, B023
            closed = [t for t in ts if t.get("exit_ms") and t.get("net_usd") is not None]
            done = [t for t in closed if _at(t["exit_ms"]).date() == _at(now_ms).date()]
            base = {"market": mk, "label": labels.get(mk, mk.upper()), "name": NAMES.get(eng, eng), "tag": "", "stage": "paper", "inr": None, "ends": "", "next": None, "url": None,
                    "since_ms": None, "record": "", "look": None,
                    "today": {"n": len(done), "inr": round(sum(float(t["net_usd"]) for t in done) * rate, 2) if done and rate else None}}
            on = [t for t in ts if t.get("status") == "open" and t.get("entry")]
            for t in on:
                p, now, stop = float(t["entry"]), prices.get(mk), t.get("trail_stop") or t.get("stop")
                sg = 1 if t["side"] in ("long", "buy") else -1
                x = {**base, "id": f"{eng}|{mk}|{t['key']}", "state": "open", "url": link(t), "since_ms": t.get("entry_ms"), "side": "BUY" if sg > 0 else "SELL",
                     "say": f"{'BUY' if sg > 0 else 'SELL'} at {t['entry']}. Stop {stop}" + (f", target {t['target']}." if t.get("target") and eng != "emabuy" else "."),
                     "ends": f"Ends at {when(t['exit_at'], now_ms)} at the latest." if t.get("exit_at") else ""}
                if now is not None:
                    fee = float(getattr(mod, "FEE_RATE", None) or getattr(mod, "FEE", 0) or 0) * (p + now) + float(getattr(mod, "COST", 0) or 0)
                    if rate:
                        x["inr"] = round(((now - p) * sg - fee) * float(mod.LOTS) * rate, 2)
                    risk = (p - float(stop)) * sg if stop else 0
                    if risk > 0 and (p - now) * sg >= NEAR * risk:
                        x["look"] = "Close to its stop"
                out.append(x)
            if on:
                continue
            c = next((c["setup"] | {"state": c["verdict"]["state"]} for c in cards.get(mk) or [] if c["setup"]["engine"] == eng and c["setup"]["stage"] in ("ready", "forming")), None)
            wait = "Waits for its signal."
            nxt = (st.get("next") or {}).get("t0") if eng == "newsbr" else None
            if nxt and nxt > now_ms:
                wait = f"Waits for the news of {when(nxt, now_ms)}."
            else:
                nxt = None
            if c and c["stage"] == "ready":
                out.append({**base, "id": f"{eng}|{mk}", "state": "ready", "side": "BUY" if c["side"] == "long" else "SELL", "url": chart,
                            "look": "Setup ready" + (", your rules say stand aside" if c["state"] == "STAND_ASIDE" else ""), "say": f"{'BUY' if c['side'] == 'long' else 'SELL'} at {c['entry']}." if c.get("entry") else ""})
            elif c:
                out.append({**base, "id": f"{eng}|{mk}", "state": "waiting", "url": chart, "say": "A setup is forming" + (f": ready if {c['ready_if']}." if c.get("ready_if") else ".")})
            elif done:
                t = max(done, key=lambda t: t["exit_ms"])
                out.append({**base, "id": f"{eng}|{mk}|{t['key']}", "state": "over", "inr": base["today"]["inr"], "url": link(t), "next": nxt,
                            "say": (f"{len(done)} trades today. " if len(done) > 1 else "") + f"Closed at {clock(t['exit_ms'])}. {wait}"})
            else:
                out.append({**base, "id": f"{eng}|{mk}", "state": "waiting", "next": nxt, "say": wait})
    return out


def with_trouble(rows: list[dict], states: dict) -> list[dict]:
    """A strategy the alert loop can't work out (alerts/strategy_news.py told it) says so. Builder rules share one error a market."""
    out = []
    for t in rows:
        seen = ((states.get(t["market"]) or {}).get("trouble") or {}).get("irpaper" if t["id"].startswith("v") else t["id"].split("|")[0]) or {}
        out.append({**t, "look": f"Cannot run since {clock(seen['since_ms'])}", "cant": True, "say": "Its trades and alerts wait until it runs again."} if seen.get("said") else t)
    return out


ORDER = {"open": 0, "ready": 0, "over": 1, "waiting": 2}


def order(rows: list[dict]) -> list[dict]:
    return sorted(rows, key=lambda x: (not x.get("look"), ORDER[x["state"]], x.get("next") or 1 << 60, x["name"]))
