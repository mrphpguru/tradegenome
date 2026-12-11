"""Fact sheet → a few calm sentences (doc 97 §4). Every number printed here was read from its owner by facts.py; this
file only rounds for speech, picks and orders. What is not built yet is said plainly, never filled in."""
from __future__ import annotations

import re
from datetime import datetime
from decimal import ROUND_DOWN, Decimal, InvalidOperation

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.lens.facts import IST, Sources, in_range, period_dates, today_ist
from bots.tradegenome_sentinel.lens.understand import Ask

HELP = ("🔎 TRADEGENOME LENS\n"
        "Ask in your own words, or tap a topic below.\n\n"
        "• how are things going?\n• what is my account saying?\n• how was today?\n• how is EMA5 doing?\n"
        "• what did I miss this month?")
NOT_READY = {
    "time": "🕒 TIME & SESSIONS\n⚪ Not counted for your own trades yet (a later step).",
    "learning": ("📚 WHAT TO WORK ON\n⚪ Not ready yet: it needs each trade compared with your rule (next step).\n"
                 "Meanwhile: tap 03 Missed chances."),
}
STRATEGY_IDS = {"ema5": "ema5-snapback", "emabuy": "ema-buy-15m", "ngfvg": "ng-fvg-choch", "trend200": "ema200-trendline", "asiabo": "asia-box-breakout", "newsbr": "news-bracket", "asiafvg": "asia-sweep-fvg"}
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
# The look (owner 24 Nov 2026: "without reading word by word"; the trade bot's style): an icon header in capitals,
# one fact per line, the number first, ▲▼ and 🟢🔴 for direction, short sections, no paragraphs.

HEALTH_ICON = {"ok": "🟢", "watch": "🟡", "alert": "🔴", "early": "⚪"}
ARROW = {"up": "▲", "down": "▼"}


def dot(v) -> str:
    d = _d(v)
    return "⚪" if d is None or d == 0 else "🟢" if d > 0 else "🔴"


def head_line(icon: str, title: str, when: str | None = None) -> str:
    return f"{icon} {title.upper()}" + (f" · {when}" if when else "")


def attention(acct: dict | None) -> list[str]:
    """Open positions with no stop, or close to it (within NEAR_STOP_R of the entry-to-stop distance): said first."""
    out = []
    for p in ((acct or {}).get("open") or {}).get("positions") or []:
        name = f"{_symbol_name(p.get('market') or p.get('pair'))} {p.get('side', '')}".strip()
        entry, last, sl = _d(p.get("entry")), _d(p.get("last")), _d(p.get("stop_loss"))
        if sl is None:
            out.append(f"⚠️ {name}: no stop")
            continue
        if entry is None or last is None or entry == sl:
            continue
        left = (last - sl) / (entry - sl)
        if left <= NEAR_STOP_R:
            out.append(f"⚠️ {name}: {r_word(left).lstrip('+')} from its stop")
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


def trading_line(out: dict) -> str:
    t = _totals(out.get("rows") or [])
    if not t["n"]:
        return "⚪ No closed trades"
    r = f" · {r_word(t['r'])}" if t["r"] is not None else ""
    return f"{dot(t['r'] if t['r'] is not None else t['pnl'])} {plural(t['n'], 'trade')} · {t['wins']} won{r} · {money(t['pnl'], 'USDT', True)}"


def market_line(m: str, v: dict) -> str:
    name = _market_name(m)
    if v.get("status") != "ready":
        return f"⚪ {name}: not available now"
    rows = {r["tf"]: r for r in v.get("rows") or [] if r.get("status") == "closed"}
    daily = ARROW.get(rows.get("1D", {}).get("dir"), "↔") if rows.get("1D") else None
    intraday = (v.get("summary") or {}).get("intraday")
    loc = v.get("location") or {}
    price, open_ = _d(loc.get("price") or v.get("price")), _d(loc.get("todayOpen"))
    pct = ((price - open_) / open_ * 100).quantize(Decimal("0.01"), ROUND_DOWN) if price is not None and open_ else None
    parts = [f"{name}"]
    if pct is not None:
        parts[0] = f"{dot(pct)} {name} {'+' if pct > 0 else '−' if pct < 0 else ''}{abs(pct)}%"
    else:
        parts[0] = f"⚪ {name}"
    if daily:
        parts.append(f"trend {daily}")
    if intraday:
        parts.append(f"intraday {ARROW.get(intraday, intraday)}")
    if not v.get("session_open", True):
        parts.append("closed now")
    return " · ".join(parts)


def _decisions_in(rows: list[dict], start: str, end: str) -> dict:
    from bots.tradegenome_sentinel.decisions import core  # noqa: PLC0415
    return core.summarise([r for r in rows if r.get("setup") and in_range(r.get("at"), start, end)])


def missed_lines(s: dict) -> list[str]:
    a, left, none = s["all"], s["left"], s["open_choice"]
    if not a["n"]:
        return ["⚪ No setups asked"]
    out = [f"{a['n']} asked · took {s['took']['n']} · left {left['n']}" + (f" · no answer {none['n']}" if none["n"] else "")]
    if left["r_n"]:
        net = Decimal(str(left["missed"])) - Decimal(str(left["avoided"]))
        out.append(f"Left ones, rule: {r_word(left['missed'])} on {left['missed_n']} won · "
                   f"−{r_word(left['avoided']).lstrip('+')} on {left['avoided_n']} lost")
        out.append(f"🔴 Leaving cost {r_word(net).lstrip('+')}" if net > 0 else
                   f"🟢 Leaving saved {r_word(-net).lstrip('+')}" if net < 0 else "⚪ Leaving evened out")
    if a["closed"] < 30:
        out.append(f"⚪ {a['closed']} closed: too few to read much")
    return out


SHORT_NAME = {"ema5-snapback": "EMA5", "ema-buy-15m": "EMA buy", "ema200-trendline": "Trendline", "ng-fvg-choch": "FVG"}
SHORT_MARKET = {"Crude oil": "Crude", "Natural gas": "Natgas"}


def _name(c: dict) -> str:
    return f"{SHORT_NAME.get(c['id'], c['name'])} · {SHORT_MARKET.get(c['market']['label'], c['market']['label'])}"


def _dollars(v) -> str:
    d = _d(v)
    if d is None:
        return "—"
    whole = int(abs(d).to_integral_value(ROUND_DOWN))
    return f"{'+' if d > 0 and whole else '−' if d < 0 and whole else ''}${whole:,}"


def _short(check: dict) -> str:
    return str(check.get("short") or check.get("text") or "").replace("-", "−").rstrip(".")


def _level(c: dict) -> str:
    p = c.get("paper") or {}
    return (c.get("health") or {}).get("level", "early") if p.get("trades") else "early"


def strategy_lines(c: dict) -> list[str]:
    """At most three lines (owner 25 Nov 2026): the health icon and name; the rule's paper record; one line for what
    differs (your trades vs the rule first). Money has its sign, never a colour, so a loss never sits beside a green."""
    p, level = c.get("paper") or {}, _level(c)
    out = [f"{HEALTH_ICON.get(level, '⚪')} {_name(c)}"]
    if not p.get("trades"):
        return [*out, f"   📄 no paper trade yet · live since {_date(c.get('since'))}"]
    out.append(f"   📄 {p['trades']} · {_pct(p.get('win_pct'))} won · {_dollars(p.get('net_usd'))}" + (" · too early" if level == "early" else ""))
    checks = [x for x in (c.get("health") or {}).get("checks") or [] if x.get("level") in ("watch", "alert")]
    checks.sort(key=lambda x: x.get("key") != "result_gap")
    if checks:
        out.append(f"   {_short(checks[0])}")
    return out


AS_BACKTEST = {"win_pct": "win rate", "avg_pts": "per trade", "drawdown": "drawdown", "streak": "losing runs",
               "frequency": "trades a week", "stop_size": "stops", "last_20": "last 20"}
VALUE_NAME = {"above": "▲ ABOVE", "below": "▼ BELOW", "not known": "NOT KNOWN (too few candles then)", "LDN/NY overlap": "LDN/NY OVERLAP"}
COND_ICON = {"ema200_15m": "📐", "session": "🕒", "bias": "🧭", "bias_4h": "🧭", "bias_1d": "🧭", "vol_1h": "🌊", "liq_flow": "💧", "liq_tp": "💧", "liq_sl": "💧", "liq_last": "💧", "grade": "🅰️"}
FEW = 10


def _rec(g: dict | None) -> str:
    return f"{g['trades']} · {_pct(g.get('win_pct'))} won · {_dollars(g.get('net_usd'))}" if g and g.get("trades") else "none"


def condition_text(c: dict, key: str, cond: dict) -> str:
    """One condition of one strategy (doc 97 §13), the trade bot's style (owner 25 Nov 2026: no tables): a small
    section per value, paper / backtest / you one line each; ⚪ marks fewer than FEW paper trades."""
    head = f"{COND_ICON.get(key, '📐')} {_name(c).upper()} · BY {str(cond.get('label', key)).upper()}"
    if cond.get("error"):
        return f"{head}\n⚪ not available now"
    paper, bt, real = cond.get("paper") or {}, cond.get("backtest") or {}, cond.get("real") or {}
    keys = sorted(set(paper) | set(bt), key=lambda k: (k == "not known", -int((paper.get(k) or {}).get("trades") or 0)))
    out = [head]
    for k in keys:
        p = paper.get(k)
        few = " ⚪ few" if int((p or {}).get("trades") or 0) < FEW else ""
        out += ["", f"{VALUE_NAME.get(k, k.upper())}{few}", f"📄 Paper {_rec(p)}"]
        if bt:
            out.append(f"📊 Backtest {_rec(bt.get(k))}")
        if real.get(k):
            out.append(f"👤 You {real[k]['trades']} · {_dollars(real[k].get('net_usd'))}")
    if not bt:
        out += ["", "📊 Backtest: not split by this yet"]
    return "\n".join(out)


def strategy_detail(c: dict, full: dict | None = None) -> str:
    """One strategy on one market (the tap on its button): paper, backtest, you, what differs, what matches.
    Conditions are buttons under it, each opening its own message."""
    p, b, level = c.get("paper") or {}, c.get("backtest") or {}, _level(c)
    out = [f"{HEALTH_ICON.get(level, '⚪')} {_name(c).upper()} · {c.get('version', '')}".rstrip(" ·"),
           f"{c.get('timeframe') or ''} · live since {_date(c.get('since'))}".strip(" ·"), "",
           f"📄 Paper {_rec(p)}", f"📊 Backtest {_rec(b)}"]
    real = c.get("real") or {}
    if real.get("linked") is not None:
        out.append(f"👤 You took {real.get('linked')} of its trades")
    checks = (c.get("health") or {}).get("checks") or []
    differs = [x for x in checks if x.get("level") in ("watch", "alert")]
    same = [AS_BACKTEST[x["key"]] for x in checks if x.get("level") == "ok" and x.get("key") in AS_BACKTEST]
    other = [x for x in checks if x.get("level") in ("ok", "early") and x.get("key") not in AS_BACKTEST]
    if differs:
        out += ["", "🟡 DIFFERS", *(_short(x) for x in differs)]
    if same or other:
        out += ["", "🟢 AS BACKTEST"]
        if same:
            out.append(" · ".join(same).capitalize())
        out += [_short(x) for x in other]
    out += ["", "By condition or versions: tap below" if (full or {}).get("by_condition") else "Versions: tap below"]
    return "\n".join(out)


def _plain(text: str) -> str:
    """A history line without its references for the record ("(doc 78)", "(REPORT_FLIP §10–12)", "§15–17, ")."""
    t = re.sub(r"\s*\((?:[^()]*?(?:doc \d+|§|REPORT)[^()]*)\)", "", str(text))
    t = re.sub(r"\s*\(?(?:REPORT\S*\s*)?§[\d–\-]+\)?,?", "", t)
    return " ".join(t.split()).strip(" ·,")


def versions_text(sid: str, data: dict) -> str:
    """C5 (doc 97 §13): every version of a strategy, newest first: when, what changed (the registry's history, its
    own words, results included), and for the live version the paper record on each market. Older versions have no
    live record: their results are the ones written in the history."""
    st = next((x for x in data.get("strategies") or [] if x["id"] == sid), None)
    if not st:
        return "📜 VERSIONS\n⚪ Strategy not found."
    cards = [c for c in data.get("cards") or [] if c["id"] == sid and c.get("status") == "live"]
    short = SHORT_NAME.get(sid, st["name"])
    groups: dict[str, list[dict]] = {}
    for h in st.get("history") or []:
        groups.setdefault(str(h.get("version")), []).append(h)
    if st.get("version") and str(st["version"]) not in groups:
        groups[str(st["version"])] = []
    first = lambda v: min((h.get("date") or "") for h in groups[v]) if groups[v] else ""  # noqa: E731
    order = sorted(groups, key=lambda v: (v == str(st.get("version")), first(v)), reverse=True)
    out = [f"📜 {short.upper()} · VERSIONS"]
    for v in order:
        hs = sorted(groups[v], key=lambda h: h.get("date") or "")
        now = v == str(st.get("version"))
        out += ["", f"{'🟢' if now else '⚪'} {v}{' · LIVE NOW' if now else ''} · {_date(hs[0].get('date')) if hs else '?'}"]
        out += [f"• {_date(h.get('date')) + ': ' if i else ''}{_plain(h.get('change', ''))}" for i, h in enumerate(hs)]
        if now:
            for c in cards:
                out.append(f"📄 {SHORT_MARKET.get(c['market']['label'], c['market']['label'])} {_rec(c.get('paper') or {})}")
    return "\n".join(out)


def condition_keys(c: dict, full: dict | None) -> dict:
    conds = (full or {}).get("by_condition") or {}
    versions = [{"text": "📜 Versions", "callback_data": f"sv|{c['id']}"}]
    if not conds:
        return {"inline_keyboard": [versions]}
    label = lambda v, k: (lambda x: x if x[:2].isupper() or x[:1].isdigit() else x.lower())(str(v.get("label", k)))  # noqa: E731
    btn = [{"text": f"{COND_ICON.get(k, '📐')} By {label(v, k)}", "callback_data": f"sc|{c['id']}|{c['market']['key']}|{k}"}
           for k, v in conds.items()]
    return {"inline_keyboard": [*(btn[i:i + 2] for i in range(0, len(btn), 2)), versions]}


def strategy_keys(cards: list[dict]) -> dict:
    btn = [{"text": _name(c).replace(" · ", " "), "callback_data": f"st|{c['id']}|{c['market']['key']}"} for c in cards]
    return {"inline_keyboard": [btn[i:i + 2] for i in range(0, len(btn), 2)]}


def _pct(v) -> str:
    d = _d(v)
    return "—" if d is None else f"{int(d.to_integral_value(ROUND_DOWN))}%"


def _date(iso: str | None) -> str:
    try:
        return datetime.fromisoformat(iso).strftime("%d %b") if iso else "?"
    except ValueError:
        return iso or "?"


# ---- answers ----------------------------------------------------------------------------------------------------------

def answer(ask: Ask, src: Sources, now: datetime) -> str:
    today = today_ist(now)
    acct, _ = (src.account() if ask.topic in ("overview", "account", "day", "pnl") else (None, None))
    first = attention(acct)
    body = TOPICS.get(ask.topic, _help)(ask, src, today, acct)
    return "\n".join(first) + "\n\n" + body if first else body


def _help(ask, src, today, acct) -> str:
    return HELP


def _overview(ask, src, today, acct) -> str:
    out = [head_line("🔎", "How things are", today.strftime("%a %d %b"))]
    if acct:
        out.extend(_account_short(acct))
    a, b, _ = period_dates("week", today)
    s, why = src.setups(a, b)
    out.append("📊 This week: " + (trading_line(s).split(" ", 1)[1] if s else f"journal not answering ({why})"))
    bias, _ = src.bias(["xau"])
    out.append(market_line("xau", bias["xau"]))
    return "\n".join(out)


def _account_short(acct: dict) -> list[str]:
    total, accts = acct.get("total_inr"), acct.get("accounts") or []
    positions = ((acct.get("open") or {}).get("positions") or [])
    week = [(x["currency"], _d(x.get("result_week"))) for x in accts if x.get("result_week") is not None and not x.get("manual")]
    moved = [money(v, c, True) for c, v in week if v and money(v, c) not in ("₹0", "$0.00")]
    out = [f"💰 {money(total)}" + (f" · this week {' / '.join(moved)}" if moved else " · no result this week yet")
           if total is not None else "💰 Account total not available"]
    traded = [x for x in accts if not x.get("manual") and (x.get("month") or {}).get("fills")]
    if traded and all(_d((x.get("from_peak") or {}).get("amount")) == 0 for x in traded):
        out.append("🟢 Trading result at its best so far")
    out.append("📭 Nothing open" if not positions else
               "📌 Open: " + ", ".join(f"{_symbol_name(p.get('market'))} {p.get('side')}" for p in positions))
    return out


def _account(ask, src, today, acct) -> str:
    if acct is None:
        _, why = src.account()
        return f"💰 ACCOUNT\n⚪ Not answering ({why}). Try again in a minute."
    out = [head_line("💰", "Account", money(acct["total_inr"]) + " total" if acct.get("total_inr") is not None else None)]
    for x in acct.get("accounts") or []:
        cur, m = x["currency"], x.get("month") or {}
        out.append("")
        out.append(f"{x['name']}: {money(x['balance'], cur)}")
        if not x.get("manual") and m:
            out.append(f"{dot(m.get('result'))} This month {money(m.get('result'), cur, True)}")
            costs = [f for f in (
                f"fees {money(m['fees'], cur)}" if money(m.get("fees"), cur).lstrip("−") not in ("₹0", "$0.00") else "",
                f"funding {money(m['funding'], cur, True)}" if money(m.get("funding"), cur).lstrip("−") not in ("₹0", "$0.00") else "") if f]
            if costs:
                out.append("   incl. " + " · ".join(costs))
            drop = _d(x.get("month_deepest_drop"))
            if drop is not None:
                out.append("   never below its best this month" if drop == 0 else f"   deepest dip this month {money(drop, cur)}")
    positions = ((acct.get("open") or {}).get("positions") or [])
    out.append("")
    out.append("📭 Nothing open" if not positions else "📌 OPEN")
    for p in positions:
        out.append(f"{dot(p.get('pnl_inr'))} {_symbol_name(p.get('market'))} {p.get('side')} · {money(p.get('pnl_inr'), 'INR', True)}")
    return "\n".join(out)


def _pnl(ask, src, today, acct) -> str:
    a, b, label = period_dates(ask.period, today, "week")
    s, why = src.setups(a, b)
    if not s:
        return f"📊 TRADING\n⚪ Journal not answering ({why})."
    out = [head_line("📊", "Trading", label), trading_line(s)]
    rows = sorted((r for r in s.get("rows") or [] if r.get("trades")), key=lambda r: -int(r["trades"]))
    if len(rows) > 1:
        out.append("")
        for r in rows[:5]:
            rv = Decimal(str(r["avg_r"])) * int(r["r_sample"]) if r.get("avg_r") is not None else None
            rr = f" · {r_word(rv)}" if rv is not None else ""
            out.append(f"{dot(rv if rv is not None else r.get('total_pnl'))} {r['label']} · {r['trades']}{rr}")
    if s.get("untagged"):
        out.append(f"⚪ {plural(int(s['untagged']), 'trade')} not tagged")
    return "\n".join(out)


def _day(ask, src, today, acct) -> str:
    period = ask.period if ask.period in ("today", "yesterday") else "today"
    a, b, label = period_dates(period, today)
    day = datetime.fromisoformat(a).strftime("%a %d %b")
    out = [head_line("📅", label, day)]
    recent, why = src.recent(50)
    trades = [t for t in (recent or {}).get("trades") or [] if in_range(t.get("closed_at") or t.get("opened_at"), a, b)]
    traded = list(dict.fromkeys(SYMBOL_MARKET[_base(t.get("symbol"))] for t in trades if _base(t.get("symbol")) in SYMBOL_MARKET))
    if period == "today":
        markets = ask.markets or traded or ["xau"]
        bias, _ = src.bias(markets[:4])
        out += ["", "🌍 MARKET", *(market_line(m, bias[m]) for m in markets[:4])]
    out += ["", "💼 YOU"]
    if recent is None:
        out.append(f"⚪ Journal not answering ({why})")
    elif not trades:
        out.append("⚪ No trades")
    else:
        closed = [t for t in trades if t.get("status") == "closed"]
        rs = [_d(t.get("realized_r")) for t in closed if _d(t.get("realized_r")) is not None]
        won = sum(1 for t in closed if (_d(t.get("realized_pnl")) or 0) > 0)
        pnl = sum((_d(t.get("realized_pnl")) or Decimal(0) for t in closed), Decimal(0))
        line = f"{dot(sum(rs) if rs else pnl)} {plural(len(trades), 'trade')} · {won} won" + (f" · {r_word(sum(rs))}" if rs else "")
        out.append(line + f" · {money(pnl, 'USDT', True)}")
        if len(trades) > len(closed):
            out.append(f"📌 {len(trades) - len(closed)} still open")
    rows, _ = src.decisions()
    if rows is not None:
        d = _decisions_in(rows, a, b)
        if d["all"]["n"]:
            out += ["", "🎯 SETUPS", *[x for x in missed_lines(d) if not x.startswith("⚪ ") or "too few" not in x]]
    return "\n".join(out)


def _trades(ask, src, today, acct) -> str:
    recent, why = src.recent(5)
    if recent is None:
        return f"🧾 LAST TRADES\n⚪ Journal not answering ({why})."
    ts = recent.get("trades") or []
    if not ts:
        return "🧾 LAST TRADES\n⚪ No trades yet"
    lines = [head_line("🧾", "Last trades")]
    for t in ts:
        at = t.get("closed_at") or t.get("opened_at")
        when = (datetime.fromisoformat(at.replace("Z", "+00:00")) + IST).strftime("%d %b %H:%M") if at else "?"
        if t.get("status") == "open":
            lines.append(f"📌 {_symbol_name(t.get('symbol'))} {t.get('direction')} · open since {when}")
            continue
        r = f" · {r_word(t.get('realized_r'))}" if t.get("realized_r") is not None else ""
        setup = f" · {t['setup']}" if t.get("setup") else ""
        lines.append(f"{dot(t.get('realized_r') if t.get('realized_r') is not None else t.get('realized_pnl'))} {_symbol_name(t.get('symbol'))} {t.get('direction')} · {when}{r} · "
                     f"{money(t.get('realized_pnl'), 'USDT', True)}{setup}")
    return "\n".join(lines)


def _missed(ask, src, today, acct) -> str:
    a, b, label = period_dates(ask.period, today, "month")
    rows, why = src.decisions()
    if rows is None:
        return f"🎯 MISSED CHANCES\n⚪ Decisions record not answering ({why})."
    return "\n".join([head_line("🎯", "Missed chances", label), *missed_lines(_decisions_in(rows, a, b))])


def _behaviour(ask, src, today, acct) -> str:
    a, b, label = period_dates(ask.period, today, "month")
    s, why = src.setups(a, b)
    if not s:
        return f"🧭 BEHAVIOUR\n⚪ Journal not answering ({why})."
    t = _totals(s.get("rows") or [])
    out = [head_line("🧭", "Behaviour", label)]
    if not t["n"]:
        return "\n".join([*out, "⚪ No closed trades"])
    own = sum(int(r.get("trades") or 0) for r in s.get("rows") or [] if r.get("key") in ("own", "untagged"))
    out += [f"{t['n']} trades", f"📐 {t['n'] - own} with a rule's setup", f"✋ {own} own or not tagged",
            "⚪ Early exits vs the rule: not counted yet"]
    return "\n".join(out)


def _live_cards(ask, src) -> tuple[list[dict] | None, str | None]:
    data, why = src.strategies()
    if not data:
        return None, why
    cards = [c for c in data.get("cards") or [] if c.get("status") == "live"]
    if ask.strategy:
        cards = [c for c in cards if c["id"] == STRATEGY_IDS.get(ask.strategy)]
    if ask.markets:
        cards = [c for c in cards if c["market"]["key"] in ask.markets] or cards
    return cards, None


def _strategies(ask, src, today, acct) -> str:
    cards, why = _live_cards(ask, src)
    if cards is None:
        return f"🧪 STRATEGIES\n⚪ Tracker not answering ({why})."
    if not cards:
        return "🧪 STRATEGIES\n⚪ That strategy is not live on any market."
    blocks = ["\n".join(strategy_lines(c)) for c in cards[:6]]
    return "\n\n".join([head_line("🧪", "Strategies", "paper since live"), *blocks, "🟢 as backtest · 🟡 differs · ⚪ too early"])


def markup(ask: Ask, src: Sources) -> dict | None:
    """Inline buttons that belong to an answer (a strategy list: one button per strategy for its detail)."""
    if ask.topic != "strategies":
        return None
    cards, _ = _live_cards(ask, src)
    return strategy_keys(cards[:6]) if cards else None


def detail(data: str, src: Sources) -> tuple[str, dict | None] | None:
    """A tapped button's answer and its buttons: "st|<strategy>|<market>" (the strategy) or
    "sc|<strategy>|<market>|<condition>" (one condition)."""
    parts = data.split("|")
    if not ((len(parts) == 3 and parts[0] == "st") or (len(parts) == 4 and parts[0] == "sc") or (len(parts) == 2 and parts[0] == "sv")):
        return None
    got, why = src.strategies()
    if not got:
        return f"🧪 STRATEGY\n⚪ Tracker not answering ({why}).", None
    if parts[0] == "sv":
        return versions_text(parts[1], got), None
    c = next((x for x in got.get("cards") or [] if x["id"] == parts[1] and x["market"]["key"] == parts[2]), None)
    if not c:
        return "🧪 STRATEGY\n⚪ Not live on that market any more.", None
    full, _ = src.strategy_detail(parts[1], parts[2]) if hasattr(src, "strategy_detail") else (None, None)
    if parts[0] == "sc":
        cond = ((full or {}).get("by_condition") or {}).get(parts[3])
        return (condition_text(c, parts[3], cond) if cond else "📐 CONDITION\n⚪ Not available now."), None
    return strategy_detail(c, full), condition_keys(c, full)


def _instruments(ask, src, today, acct) -> str:
    a, b, label = period_dates(ask.period, today, "month")
    s, why = src.setups(a, b, "symbol")
    if not s:
        return f"🗺 BY MARKET\n⚪ Journal not answering ({why})."
    rows = [r for r in s.get("rows") or [] if r.get("trades")]
    out = [head_line("🗺", "By market", label)]
    if not rows:
        return "\n".join([*out, "⚪ No closed trades"])
    for r in sorted(rows, key=lambda r: -int(r["trades"])):
        rv = Decimal(str(r["avg_r"])) * int(r["r_sample"]) if r.get("avg_r") is not None else None
        rr = f" · {r_word(rv)}" if rv is not None else ""
        out.append(f"{dot(rv if rv is not None else r.get('total_pnl'))} {_symbol_name(r.get('key') or r.get('label'))} · {r['trades']}{rr} · "
                   f"{money(r.get('total_pnl'), 'USDT', True)}")
    if not all(r.get("enough_data") for r in rows):
        out.append("⚪ some markets have very few trades")
    return "\n".join(out)


def _market(ask, src, today, acct) -> str:
    markets = ask.markets or LIVE_MARKETS
    bias, _ = src.bias(markets)
    return "\n".join([head_line("🌍", "Market", "today vs open · daily trend · intraday"), *(market_line(m, bias[m]) for m in markets)])


def _not_ready(ask, src, today, acct) -> str:
    return NOT_READY[ask.topic]


def _review(ask, src, today, acct) -> str:
    from bots.tradegenome_sentinel.lens import review  # noqa: PLC0415
    return review.text(src, today)


TOPICS = {"review": _review, "help": _help, "overview": _overview, "account": _account, "pnl": _pnl, "day": _day, "trades": _trades,
          "missed": _missed, "behaviour": _behaviour, "strategies": _strategies, "instruments": _instruments,
          "market": _market, "time": _not_ready, "learning": _not_ready}
