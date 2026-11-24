"""Fact sheet → a few calm sentences (doc 97 §4). Every number printed here was read from its owner by facts.py; this
file only rounds for speech, picks and orders. What is not built yet is said plainly, never filled in."""
from __future__ import annotations

from datetime import datetime
from decimal import ROUND_DOWN, Decimal, InvalidOperation

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.lens.facts import IST, Sources, in_range, period_dates, today_ist
from bots.tradegenome_sentinel.lens.understand import Ask

HELP = ("Ask me about your account, your trading, the market, a strategy, setups you left or your last trades, in your "
        "own words. For example: how are things going? · what is my account saying? · how was today? · how is EMA5 doing?\n"
        "Or tap a topic below.")
NOT_READY = {
    "time": "Results by session and hour of the day are not counted for your own trades yet. That comes in a later step.",
    "learning": ("\"What to work on\" needs each of your trades compared with your rule's (early exits, setups left), and "
                 "that comparison is the next step being built. Until then: ask \"what did I miss this month?\" for the "
                 "setups you left."),
}
STRATEGY_IDS = {"ema5": "ema5-snapback", "emabuy": "ema-buy-15m", "ngfvg": "ng-fvg-choch", "trend200": "ema200-trendline"}
LIVE_MARKETS = ["xau", "xag", "natgas", "cl"]
NEAR_STOP_R = Decimal("0.3")


def _d(v) -> Decimal | None:
    try:
        return None if v is None or v == "" else Decimal(str(v))
    except (InvalidOperation, ValueError):
        return None


def _group_in(n: int) -> str:
    s = str(n)
    if len(s) <= 3:
        return s
    head, tail = s[:-3], s[-3:]
    parts = []
    while len(head) > 2:
        parts.insert(0, head[-2:])
        head = head[:-2]
    return ",".join([head, *parts, tail]) if head else ",".join([*parts, tail])


def money(v, cur: str = "INR", sign: bool = False) -> str:
    """₹1,84,300 (Indian grouping, whole rupees, truncated) · $12.40 (USDT, cents, truncated); sign: +/− shown."""
    d = _d(v)
    if d is None:
        return "—"
    neg = d < 0
    a = abs(d)
    if cur == "INR":
        body = "₹" + _group_in(int(a.to_integral_value(ROUND_DOWN)))
    else:
        q = a.quantize(Decimal("0.01"), ROUND_DOWN)
        whole, _, cents = f"{q:f}".partition(".")
        body = "$" + f"{int(whole):,}" + "." + (cents or "00")
    if body in ("₹0", "$0.00"):
        return body
    if neg:
        return "−" + body
    return ("+" + body) if sign and d > 0 else body


def r_word(v) -> str:
    d = _d(v)
    if d is None:
        return "—"
    q = d.quantize(Decimal("0.1"), ROUND_DOWN)
    return ("+" if q > 0 else "−" if q < 0 else "") + f"{abs(q)}R"


def plural(n: int, word: str) -> str:
    return f"{n} {word}{'' if n == 1 else 's'}"


def _market_name(m: str) -> str:
    return store.MARKETS[m].label.title() if m in store.MARKETS else m


SYMBOL_MARKET = {"XAU": "xau", "XAG": "xag", "NATGAS": "natgas", "CL": "cl", "BTC": "btc", "ETH": "eth"}
SYMBOL_NAME = {"XAU": "Gold", "XAG": "Silver", "NATGAS": "Natural gas", "CL": "Crude", "BTC": "Bitcoin", "ETH": "Ether"}


def _base(sym: str | None) -> str:
    return (sym or "").upper().removeprefix("B-").replace("_", "").removesuffix("USDT")


def _symbol_name(sym: str | None) -> str:
    b = _base(sym)
    return SYMBOL_NAME.get(b, b or "?")


# ---- pieces -----------------------------------------------------------------------------------------------------------

def attention(acct: dict | None) -> list[str]:
    """Open positions with no stop, or close to it (within NEAR_STOP_R of the entry-to-stop distance): said first."""
    out = []
    for p in ((acct or {}).get("open") or {}).get("positions") or []:
        name = f"{_symbol_name(p.get('market') or p.get('pair'))} {p.get('side', '')}".strip()
        entry, last, sl = _d(p.get("entry")), _d(p.get("last")), _d(p.get("stop_loss"))
        if sl is None:
            out.append(f"Before anything else: your {name} has no stop.")
            continue
        if entry is None or last is None or entry == sl:
            continue
        left = (last - sl) / (entry - sl)
        if left <= NEAR_STOP_R:
            out.append(f"Before anything else: your {name} is {r_word(left)} from its stop.")
    return out


def _totals(rows: list[dict]) -> dict:
    n = sum(int(r.get("trades") or 0) for r in rows)
    wins = sum(int(r.get("wins") or 0) for r in rows)
    r_sum, r_n = Decimal(0), 0
    for r in rows:
        if r.get("avg_r") is not None and r.get("r_sample"):
            r_sum += Decimal(str(r["avg_r"])) * int(r["r_sample"])
            r_n += int(r["r_sample"])
    pnl = sum((Decimal(str(r.get("total_pnl") or 0)) for r in rows), Decimal(0))
    return {"n": n, "wins": wins, "r": r_sum if r_n else None, "r_n": r_n, "pnl": pnl}


def trading_line(out: dict, label: str) -> str:
    t = _totals(out.get("rows") or [])
    if not t["n"]:
        return f"No closed trades {label}."
    r = f", {r_word(t['r'])}" if t["r"] is not None else ""
    head = f"{label[0].upper()}{label[1:]}: {plural(t['n'], 'closed trade')}, {t['wins']} won{r}, {money(t['pnl'], 'USDT', True)}."
    if t["r"] is not None and t["r_n"] < t["n"]:
        head += f" ({t['n'] - t['r_n']} had no stop, so no R.)"
    return head


def market_sentence(m: str, v: dict) -> str:
    name = _market_name(m)
    if v.get("status") != "ready":
        return f"{name}: not available right now."
    rows = {r["tf"]: r for r in v.get("rows") or [] if r.get("status") == "closed"}
    daily = rows.get("1D", {}).get("dir")
    daily_word = {"up": "up", "down": "down"}.get(daily, "sideways") if daily else None
    intraday = (v.get("summary") or {}).get("intraday")
    loc = v.get("location") or {}
    price, open_ = _d(loc.get("price") or v.get("price")), _d(loc.get("todayOpen"))
    parts = []
    if price is not None and open_:
        pct = ((price - open_) / open_ * 100).quantize(Decimal("0.01"), ROUND_DOWN)
        parts.append(f"{'up' if pct > 0 else 'down' if pct < 0 else 'flat'} {abs(pct)}% since today's open")
    if daily_word:
        parts.append(f"the daily trend is {daily_word}")
    if intraday:
        parts.append(f"intraday {intraday}")
    closed = "" if v.get("session_open", True) else " (market closed now)"
    return f"{name}{closed}: " + ", ".join(parts) + "." if parts else f"{name}: no closed candles yet."


def _decisions_in(rows: list[dict], start: str, end: str) -> dict:
    from bots.tradegenome_sentinel.decisions import core  # noqa: PLC0415
    return core.summarise([r for r in rows if r.get("setup") and in_range(r.get("at"), start, end)])


def missed_lines(s: dict, label: str) -> list[str]:
    a, left, none = s["all"], s["left"], s["open_choice"]
    if not a["n"]:
        return [f"No setups asked you {label}."]
    out = [f"{label[0].upper()}{label[1:]} {plural(a['n'], 'setup')} asked you: you took {s['took']['n']}, left {left['n']}"
           + (f", and {none['n']} got no answer." if none["n"] else ".")]
    if left["r_n"]:
        net = Decimal(str(left["missed"])) - Decimal(str(left["avoided"]))
        out.append(f"On the ones you left, the rule made {r_word(left['missed'])} on {plural(left['missed_n'], 'winner')} "
                   f"and lost {r_word(left['avoided']).lstrip('+')} on {plural(left['avoided_n'], 'loser')}"
                   + (f", so leaving them cost about {r_word(net).lstrip('+')}." if net > 0 else
                      f", so leaving them saved about {r_word(-net).lstrip('+')}." if net < 0 else ", which evens out."))
    if a["closed"] < 30:
        out.append(f"Only {a['closed']} of them have closed, too few to read much into.")
    return out


def strategy_sentence(c: dict) -> str:
    p, b, h = c.get("paper") or {}, c.get("backtest") or {}, c.get("health") or {}
    name = f"{c['name']} on {c['market']['label']}"
    if not p.get("trades"):
        return f"{name}: no paper trades yet since {c.get('since') or 'it went live'}."
    s = (f"{name}: {plural(int(p['trades']), 'paper trade')} since {c.get('since')}, won {p.get('win_pct')}% "
         f"(backtest {b.get('win_pct')}%), {money(p.get('net_usd'), 'USDT', True)} on paper.")
    level = h.get("level")
    if level == "early":
        s += " Too early to compare with the backtest."
    elif level == "ok":
        s += " It matches its backtest so far."
    elif level in ("watch", "alert"):
        diff = next((x["text"] for x in h.get("checks") or [] if x.get("level") in ("watch", "alert")), None)
        s += f" One thing differs from the backtest: {diff}" if diff else " Something differs from the backtest."
    real = c.get("real") or {}
    if real.get("linked"):
        s += f" You took {real['linked']} of its trades for real."
    return s


# ---- answers ----------------------------------------------------------------------------------------------------------

def answer(ask: Ask, src: Sources, now: datetime) -> str:
    today = today_ist(now)
    acct, _ = (src.account() if ask.topic in ("overview", "account", "day", "pnl") else (None, None))
    first = attention(acct)
    body = TOPICS.get(ask.topic, _help)(ask, src, today, acct)
    return "\n\n".join([*first, body]) if first else body


def _help(ask, src, today, acct) -> str:
    return HELP


def _overview(ask, src, today, acct) -> str:
    out = []
    if acct:
        out.append(_account_short(acct))
    a, b, label = period_dates("week", today)
    s, why = src.setups(a, b)
    out.append(trading_line(s, label) if s else f"Your trades: the journal did not answer ({why}).")
    bias, _ = src.bias(["xau"])
    out.append(market_sentence("xau", bias["xau"]))
    return " ".join(out)


def _account_short(acct: dict) -> str:
    total, accts = acct.get("total_inr"), acct.get("accounts") or []
    positions = ((acct.get("open") or {}).get("positions") or [])
    week = [(x["currency"], _d(x.get("result_week"))) for x in accts if x.get("result_week") is not None and not x.get("manual")]
    parts = []
    if total is not None:
        parts.append(f"{money(total)} in your accounts")
    moved = [f"{money(v, c, True)}" for c, v in week if v]
    parts.append(f"trading this week {' and '.join(moved)}" if moved else "no trading result this week yet")
    s = ", ".join(parts) + "."
    s = s[0].upper() + s[1:]
    traded = [x for x in accts if not x.get("manual") and (x.get("month") or {}).get("fills")]
    if traded and all(_d((x.get("from_peak") or {}).get("amount")) == 0 for x in traded):
        s += " Your trading result is at its best so far."
    s += " Nothing is open." if not positions else f" {plural(len(positions), 'position')} open."
    return s


def _account(ask, src, today, acct) -> str:
    if acct is None:
        _, why = src.account()
        return f"The account did not answer ({why}). Try again in a minute."
    out = []
    if acct.get("total_inr") is not None:
        out.append(f"{money(acct['total_inr'])} in your accounts altogether.")
    for x in acct.get("accounts") or []:
        cur, m = x["currency"], x.get("month") or {}
        s = f"{x['name']}: {money(x['balance'], cur)}."
        if not x.get("manual") and m:
            fees = " ".join(f for f in (
                f"fees {money(m['fees'], cur)}" if money(m.get("fees"), cur).lstrip("−") not in ("₹0", "$0.00") else "",
                f"funding {money(m['funding'], cur, True)}" if money(m.get("funding"), cur).lstrip("−") not in ("₹0", "$0.00") else "") if f)
            s += f" Trading this month {money(m.get('result'), cur, True)}" + (f" ({fees} included)." if fees else ".")
            drop = _d(x.get("month_deepest_drop"))
            if drop is not None:
                s += (" It never fell below its best point this month." if drop == 0
                      else f" This month it was at most {money(-drop, cur)} below its best point.")
        out.append(s)
    positions = ((acct.get("open") or {}).get("positions") or [])
    out.append("Nothing is open." if not positions else
               "Open: " + ", ".join(f"{_symbol_name(p.get('market'))} {p.get('side')} ({money(p.get('pnl_inr'), 'INR', True)})"
                                    for p in positions) + ".")
    return " ".join(out)


def _pnl(ask, src, today, acct) -> str:
    a, b, label = period_dates(ask.period, today, "week")
    s, why = src.setups(a, b)
    if not s:
        return f"The journal did not answer ({why})."
    out = [trading_line(s, label)]
    rows = sorted((r for r in s.get("rows") or [] if r.get("trades")), key=lambda r: -int(r["trades"]))
    if len(rows) > 1:
        out.append("By setup: " + "; ".join(
            f"{r['label']} {r['trades']}" + (f" ({r_word(Decimal(str(r['avg_r'])) * int(r['r_sample']))})" if r.get("avg_r") is not None else "")
            for r in rows[:4]) + ".")
    if s.get("untagged"):
        out.append(f"{plural(int(s['untagged']), 'trade')} not tagged with a setup.")
    return " ".join(out)


def _day(ask, src, today, acct) -> str:
    period = ask.period if ask.period in ("today", "yesterday") else "today"
    a, b, label = period_dates(period, today)
    out = []
    recent, why = src.recent(50)
    trades = [t for t in (recent or {}).get("trades") or [] if in_range(t.get("closed_at") or t.get("opened_at"), a, b)]
    traded = list(dict.fromkeys(SYMBOL_MARKET[_base(t.get("symbol"))] for t in trades if _base(t.get("symbol")) in SYMBOL_MARKET))
    markets = ask.markets or traded or ["xau"]
    bias, _ = src.bias(markets[:3])
    if period == "today":
        out.extend(market_sentence(m, bias[m]) for m in markets[:3])
    if recent is None:
        out.append(f"Your trades: the journal did not answer ({why}).")
    elif not trades:
        out.append(f"No trades {label}.")
    else:
        closed = [t for t in trades if t.get("status") == "closed"]
        rs = [_d(t.get("realized_r")) for t in closed if _d(t.get("realized_r")) is not None]
        won = sum(1 for t in closed if (_d(t.get("realized_pnl")) or 0) > 0)
        s = f"{label[0].upper()}{label[1:]} you made {plural(len(trades), 'trade')}"
        if closed:
            s += f"; {len(closed)} closed, {won} won" + (f", {r_word(sum(rs))}" if rs else "")
            pnl = sum((_d(t.get("realized_pnl")) or Decimal(0) for t in closed), Decimal(0))
            s += f", {money(pnl, 'USDT', True)}"
        out.append(s + ".")
    rows, _ = src.decisions()
    if rows is not None:
        d = _decisions_in(rows, a, b)
        if d["all"]["n"]:
            out.append(" ".join(missed_lines(d, label)[:2]))
    return " ".join(out)


def _trades(ask, src, today, acct) -> str:
    recent, why = src.recent(5)
    if recent is None:
        return f"The journal did not answer ({why})."
    ts = recent.get("trades") or []
    if not ts:
        return "No trades yet."
    lines = ["Your last trades:"]
    for t in ts:
        at = t.get("closed_at") or t.get("opened_at")
        when = (datetime.fromisoformat(at.replace("Z", "+00:00")) + IST).strftime("%d %b %H:%M") if at else "?"
        res = ("open" if t.get("status") == "open" else
               f"{r_word(t.get('realized_r')) + ', ' if t.get('realized_r') is not None else ''}{money(t.get('realized_pnl'), 'USDT', True)}")
        setup = f", {t['setup']}" if t.get("setup") else ""
        lines.append(f"{_symbol_name(t.get('symbol'))} {t.get('direction')}, {when}: {res}{setup}.")
    return "\n".join(lines)


def _missed(ask, src, today, acct) -> str:
    a, b, label = period_dates(ask.period, today, "month")
    rows, why = src.decisions()
    if rows is None:
        return f"The decisions record did not answer ({why})."
    return " ".join(missed_lines(_decisions_in(rows, a, b), label))


def _behaviour(ask, src, today, acct) -> str:
    a, b, label = period_dates(ask.period, today, "month")
    s, why = src.setups(a, b)
    if not s:
        return f"The journal did not answer ({why})."
    t = _totals(s.get("rows") or [])
    if not t["n"]:
        return f"No closed trades {label}."
    own = sum(int(r.get("trades") or 0) for r in s.get("rows") or [] if r.get("key") in ("own", "untagged"))
    ruled = t["n"] - own
    out = [f"{label[0].upper()}{label[1:]} {ruled} of your {plural(t['n'], 'trade')} were tagged with a rule's setup; "
           f"{own} were your own or not tagged."]
    out.append("Early exits against the rule are not counted yet; that comes with the next step.")
    return " ".join(out)


def _strategies(ask, src, today, acct) -> str:
    data, why = src.strategies()
    if not data:
        return f"The strategy tracker did not answer ({why})."
    cards = [c for c in data.get("cards") or [] if c.get("status") == "live"]
    if ask.strategy:
        cards = [c for c in cards if c["id"] == STRATEGY_IDS.get(ask.strategy)]
    if ask.markets:
        cards = [c for c in cards if c["market"]["key"] in ask.markets] or cards
    if not cards:
        return "That strategy is not live on any market."
    return "\n".join(strategy_sentence(c) for c in cards[:4])


def _instruments(ask, src, today, acct) -> str:
    a, b, label = period_dates(ask.period, today, "month")
    s, why = src.setups(a, b, "symbol")
    if not s:
        return f"The journal did not answer ({why})."
    rows = [r for r in s.get("rows") or [] if r.get("trades")]
    if not rows:
        return f"No closed trades {label}."
    parts = []
    for r in sorted(rows, key=lambda r: -int(r["trades"])):
        rr = f", {r_word(Decimal(str(r['avg_r'])) * int(r['r_sample']))}" if r.get("avg_r") is not None else ""
        parts.append(f"{_symbol_name(r.get('key') or r.get('label'))} {plural(int(r['trades']), 'trade')}{rr}, {money(r.get('total_pnl'), 'USDT', True)}")
    small = "" if all(r.get("enough_data") for r in rows) else " Some markets have very few trades."
    return f"{label[0].upper()}{label[1:]} by market: " + "; ".join(parts) + "." + small


def _market(ask, src, today, acct) -> str:
    markets = ask.markets or LIVE_MARKETS
    bias, _ = src.bias(markets)
    return " ".join(market_sentence(m, bias[m]) for m in markets)


def _not_ready(ask, src, today, acct) -> str:
    return NOT_READY[ask.topic]


TOPICS = {"help": _help, "overview": _overview, "account": _account, "pnl": _pnl, "day": _day, "trades": _trades,
          "missed": _missed, "behaviour": _behaviour, "strategies": _strategies, "instruments": _instruments,
          "market": _market, "time": _not_ready, "learning": _not_ready}
