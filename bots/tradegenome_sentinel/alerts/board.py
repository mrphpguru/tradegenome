"""The Alerts page across every market (owner 19 Nov 2026): Now (what is watching), History (what happened, with each
setup's outcome and the trader's Left / Took), and each strategy's results. Read-only: alerts are still written only by
each market's viewer (the page posts through the home server to it).

    history(days, now)        every fired message of every market, newest first, with its category, outcome and decision
    results()                 each live strategy's live score per market (trades, won, net)
    watching(answers, levels) per market: active alerts, watched trades, key levels and the strategies' state
    channels()                per market: pop-up / Telegram / sound / paused
"""
from __future__ import annotations

import re
from datetime import UTC, datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.decisions import core as decisions

SETUP_KINDS = ("ema5", "emabuy", "trend200", "ngfvg", "asiabo", "newsbr", "asiafvg", "rsi5232", "irpaper")  # every strategy, the builder's too (owner 28 Dec 2026: they were filed under System, which is off)
CATEGORY = {"ema5_near": "near", "price": "price", "zone": "price", "level": "levels", "trade": "trades"}
CATEGORIES = [("setups", "Setups"), ("near", "Near misses"), ("price", "My price alerts"), ("levels", "Key levels"),
              ("trades", "Trades"), ("system", "System")]
DEFAULT_OFF = ("near", "system")  # owner 19 Nov: most of the volume; shown only when switched on


def category(row: dict) -> str:
    k = row.get("kind")
    if k in SETUP_KINDS or k in ("stage", "trouble"):  # put on paper / taken off, can't be worked out (alerts/strategy_news.py)
        return "setups"
    return CATEGORY.get(k, "system")


OPTION_KINDS = ("irpaper", "rsi5232")  # their messages carry the result in words and rupees, not as a saved result
NO_ORDER = " Paper only: no real order."


def _said(row: dict) -> dict | None:
    """The result a builder trade's or an RSI 52/32 trade's own message states: {"outcome", "money"} (money None in points)."""
    text = row.get("text") or ""
    if row.get("event") != "result" or row.get("kind") not in OPTION_KINDS:
        return None
    if row["kind"] == "rsi5232":
        m = re.search(r"Trade (-?[\d.]+) pts after charges \(₹(-?)([\d,]+)", text)
        return m and {"outcome": "won" if float(m[1]) > 0 else "lost", "money": f"{'−' if m[2] else '+'}₹{m[3]}"}
    if "\nNo trade" in text:
        return {"outcome": "no trade", "money": None}
    m = re.search(r"Result: (win|loss)(?: ([+−]₹[\d,]+))?", text)
    return m and {"outcome": {"win": "won", "loss": "lost"}[m[1]], "money": m[2]}


def _line(row: dict) -> str:
    """What this step says, in one line. A builder message starts with the strategy's name, so its second line is the news."""
    lines = [x.strip() for x in (row.get("text") or "").split("\n") if x.strip()]
    if not lines:
        return ""
    if row.get("kind") == "irpaper" and len(lines) > 1:
        rest = lines[2:] if lines[1].endswith(":") or row.get("event") in ("leg", "seconds") else []
        news = re.sub(r"^\d\d:\d\d: ", "", lines[1])  # the row shows the time itself
        if news.startswith("Result: "):
            news, rest = news[8:9].upper() + news[9:], [x.split(". Strike ")[0] for x in lines[2:]]  # legs that closed with the trade have no message of their own
        return " ".join(f"{x}." if x[-1] not in ".:!?" else x for x in [news, *rest]).replace(NO_ORDER, "")
    if row.get("kind") == "rsi5232" and row.get("event") == "result":
        return " · ".join([lines[0], *(x for x in lines if x.startswith("Trade "))])
    return lines[0]


def _name(row: dict, label: str, numbers: dict) -> str | None:
    """A builder trade by its strategy and version ("NIFTY 50 straddle, version 5"); None for every other alert."""
    if row.get("kind") != "irpaper":
        return None
    name = (row.get("text") or "").split("\n")[0].removeprefix(f"{label} · ").removesuffix(" (paper)")
    no = row.get("version") or numbers.get(str(row.get("irpaper_key") or "").split("|")[0])
    return name + (f", version {no}" if no else "")


def _numbers() -> dict:
    """Version numbers of the rules on now, for messages sent before the number was kept with them."""
    from bots.tradegenome_sentinel.strategies import tracker
    # the running rules only; a message sent since 28 Dec 2026 carries its own number
    return {f"v{r['version_id']}": r.get("version_number") for r in tracker._stage_rows() or []}


def _ms(row: dict) -> int:
    try:
        return int(datetime.fromisoformat(row["at_utc"].replace("Z", "+00:00")).timestamp() * 1000)
    except (KeyError, ValueError):
        return 0


AFTER_MIN = 60  # owner 19 Nov: what price did in the hour after a plain price alert fired


def after_price(minutes: dict, at_ms: int, level, up: bool, now_ms: int) -> dict | None:
    """What price did after a price alert fired at the minute opening `at_ms` through `level` (up: crossed upward).
    From the recorded 1M candles after that minute, at most AFTER_MIN of them: the move at +15 min and +1 h (close −
    level), how far it ran on (best high / low beyond the level) and came back (worst the other way), and the first
    close back through the level. `minutes`: open ms → (o, h, l, c). Facts only; None when no minute is recorded yet."""
    lv = Decimal(str(level))
    after = sorted(t for t in minutes if at_ms + 60_000 <= t < at_ms + 60_000 * (AFTER_MIN + 1))
    after = [t for t in after if t + 60_000 <= now_ms]
    if not after:
        return None
    sign = 1 if up else -1
    run = back = Decimal(0)
    back_at = None
    at = {}
    for t in after:
        o, h, l, c = minutes[t]
        run = max(run, sign * ((h if up else l) - lv))
        back = max(back, sign * (lv - (l if up else h)))
        if back_at is None and sign * (c - lv) < 0:
            back_at = (t - at_ms) // 60_000
        for k, n in (("m15", 15), ("h1", AFTER_MIN)):
            if (t - at_ms) // 60_000 <= n:
                at[k] = c - lv
    mins = len(after)  # closed minutes since the alert minute
    return {"m15": None if mins < 15 else str(at["m15"]), "h1": None if mins < AFTER_MIN else str(at["h1"]),
            "now": str(minutes[after[-1]][3] - lv), "minutes": int(mins), "ran": str(run), "back": str(back),
            "closed_back_min": None if back_at is None else int(back_at), "up": up}


def _price_rows_after(rows: list[dict], now_ms: int, read_minutes) -> None:
    """Adds `after` to the fired price alerts in `rows` (read_minutes(market, since_ms) → minutes)."""
    need: dict[str, int] = {}
    for r in rows:
        if r["kind"] == "price" and r.get("levels"):
            need[r["market"]] = min(need.get(r["market"], r["fire_ms"]), r["fire_ms"])
    cache = {}
    for mk, since in need.items():
        try:
            cache[mk] = read_minutes(mk, since)
        except Exception:  # noqa: BLE001 - no after line, never a broken page
            cache[mk] = {}
    for r in rows:
        if r["market"] in cache and r["kind"] == "price" and r.get("levels"):
            up = "↑" in (r.get("text") or "")
            r["after"] = after_price(cache[r["market"]], r["fire_ms"], r["levels"][0], up, now_ms)


def recorded_minutes(market: str, since_ms: int, now: datetime | None = None) -> dict:
    """The live recorder's settled 1M candles of a market from `since_ms` (alerts/ema5.recent_minutes)."""
    from bots.tradegenome_sentinel.alerts import ema5, ngfvg
    m = store.MARKETS[market]
    root = m.live_dir or (ngfvg.MARKETS[market].live_dir() if market in ngfvg.MARKETS else None)
    if root is None:
        return {}
    now = now or datetime.now(UTC)
    days = min(31, (now - datetime.fromtimestamp(since_ms / 1000, UTC)).days + 2)
    return ema5.recent_minutes(now, days=days, root=root)


def history(days: int = 7, now: datetime | None = None, root=store.ROOT, droot=decisions.ROOT, read_minutes=None, orders=None) -> list[dict]:
    """orders(since ms) → what the order programs did (strategy_news.order_steps); the real files only with the real store."""
    from bots.tradegenome_sentinel.alerts import strategy_news
    orders = orders or (strategy_news.order_steps if root == store.ROOT else lambda since: [])
    numbers = _numbers() if root == store.ROOT else {}
    now = now or datetime.now(UTC)
    since = int((now - timedelta(days=days)).timestamp() * 1000)
    markets = {**store.MARKETS, **store.rule_markets()}
    sent = {k: store.fired(m, root) for k, m in markets.items()}
    found = decisions._results(root, sent)
    chosen: dict[tuple, dict] = {}
    for d in decisions.load(droot):
        c = chosen.setdefault((d["market"], d["engine"], str(d["key"])), {"action": None, "notes": []})
        if d["action"] in decisions.ACTIONS:
            c["action"] = d["action"]
        if d.get("text"):
            c["notes"].append(d["text"])
    out = []
    for key, m in markets.items():
        for r in sent[key]:
            at = _ms(r)
            if at < since:
                continue
            t = decisions.trade_of(r)
            res = found.get((key, *t)) if t else None
            c = chosen.get((key, *t)) if t else None
            said = _said(r)
            out.append({"id": r.get("id"), "market": key, "label": m.label, "port": m.port, "dp": m.dp, "at_ms": at,
                        "kind": r.get("kind"), "event": r.get("event"), "category": category(r), "title": r.get("title"),
                        "text": r.get("text"), "url": r.get("url"),
                        "trade": None if not t else {"engine": t[0], "key": t[1], "name": decisions.NAMES.get(t[0], t[0])},
                        "outcome": said["outcome"] if said else decisions.outcome(res) if t else None, "money": (said or {}).get("money"), "result": res,
                        "name": _name(r, m.label, numbers), "line": _line(r),
                        "decision": None if not c else c["action"], "notes": [] if not c else c["notes"],
                        "fire_ms": r.get("at_ms") or at, "levels": r.get("levels"), "card": r.get("card")})
    _add_orders(out, orders(since))
    _price_rows_after(out, int(now.timestamp() * 1000), read_minutes or (lambda mk, since: recorded_minutes(mk, since, now)))
    return sorted(group_cards(out, root), key=lambda x: -x["at_ms"])


def _add_orders(rows: list[dict], steps: list[dict]) -> None:
    """What the order programs did, as steps of the setup's own card. A step without its card in the window is left out, unless
    a real order was involved."""
    card_of = {(r["market"], r["trade"]["engine"], r["trade"]["key"]): r["card"] for r in rows if r.get("card") and r.get("trade")}
    first = {}
    for r in rows:
        if r.get("card"):
            first.setdefault((r["market"], r["card"]), r)
    for i, s in enumerate(steps):
        cid = s.get("card") or card_of.get((s["market"], *s["trade"]))
        own = first.get((s["market"], cid))
        if own is None and not s["real"]:
            continue
        base = own or {"market": s["market"], "label": s["market"].upper(), "port": 0, "dp": 2, "trade": None, "name": None, "card": None, "url": None, "category": "setups"}
        rows.append({**{k: base.get(k) for k in ("market", "label", "port", "dp", "trade", "name", "card", "url", "category")}, "id": f"order-{s['market']}-{s['at_ms']}-{i}", "at_ms": s["at_ms"],
                     "kind": "order", "event": "order", "title": s["step"], "text": s["line"], "line": s["line"], "step": s["step"],
                     "outcome": None, "money": None, "result": None, "decision": None, "notes": [], "fire_ms": s["at_ms"], "levels": None})


def group_cards(rows: list[dict], root=store.ROOT) -> list[dict]:
    """The card rule on the page (86_ALERT_CARDS.md): a setup's steps are one row, its newest step on top, every step
    (oldest first) in `steps`, its card's head as the title. Rows without a card stay as they are."""
    from bots.tradegenome_sentinel.alerts import cards
    groups: dict[tuple, list[dict]] = {}
    out = []
    for r in rows:
        if r.get("card"):
            groups.setdefault((r["market"], r["card"]), []).append(r)
        else:
            out.append(r)
    heads: dict[str, dict] = {}
    for (mk, cid), rs in groups.items():
        rs.sort(key=lambda x: x["at_ms"])
        heads.setdefault(mk, cards.load(mk, root))
        c = heads[mk].get(cid) or {}
        names = {st.get("row"): st.get("step") for st in c.get("steps") or []}
        decided = next((x for x in reversed(rs) if x.get("decision") or x.get("notes")), None)
        own = [x for x in rs if x.get("kind") != "order"] or rs
        end = next((x for x in reversed(own) if x.get("outcome") in ("won", "lost", "no trade") and x.get("kind") == "irpaper"), None)  # the every-second check comes after the result
        top = dict(end or own[-1])
        done = next((x for x in reversed(own) if x.get("kind") == "rsi5232" and x.get("money")), None)
        if done:
            top |= {"outcome": done["outcome"], "money": done["money"]}
        elif top.get("kind") == "irpaper" and not end:
            top["outcome"] = "open"
        if decided:  # Left / Took and notes were saved on the setup's ready step; they belong to the whole card
            top["decision"], top["notes"] = decided.get("decision"), decided.get("notes")
        top["card_head"] = f"{top['label']} · {top['name']}" if top.get("name") else c.get("head") or top.get("title")
        top["story_url"] = cards.story_url(cid, next((x.get("url") for x in reversed(rs) if x.get("url")), None)) if cards.has_story(cid) else None
        top["card_state"] = c.get("state")
        top["steps"] = [{"id": x["id"], "at_ms": x["at_ms"], "event": x.get("event"), "step": x.get("step") or names.get(x["id"]) or x.get("event"),
                         "line": x.get("line") or (x.get("text") or "").split("\n")[0], "url": x.get("url")} for x in rs]
        top["step"] = next(s["step"] for s in top["steps"] if s["id"] == top["id"])
        out.append(top)
    return out


def _norm(score: dict | None) -> dict | None:
    if not score:
        return None
    won = score.get("won", score.get("wins"))
    net = score.get("net_r")
    unit = "R"
    if net is None and score.get("net_pts") is not None:
        net, unit = score["net_pts"], "pts"
    return {"trades": score.get("trades", 0), "won": won, "net": None if net is None else str(net), "unit": unit,
            "open": score.get("open")}


def results(root=store.ROOT, trades: list[dict] | None = None) -> list[dict]:
    """trades: the coach's list (coach/trades.py), for the builder rules and RSI 52/32, whose result is in rupees."""
    from bots.tradegenome_sentinel.coach import rules as cr
    out = [{"market": t["market"], "label": t["label"], "port": 0, "engine": "rule", "name": t["name"], "since": "since it went on paper",
            "score": {**t["score"], "unit": "₹", "open": None}} for t in trades or [] if t.get("score")]
    for key, engines in cr.live_engines().items():
        m = store.MARKETS.get(key)
        if not m:
            continue
        st = store.load_state(m, root) or {}
        for eng in engines:
            if eng == "rsi5232" and trades:
                continue
            if eng == "ema5":
                sc = store.ema5_view(st.get("ema5") or {}, key)["score"]
            elif eng == "emabuy":
                sc = store.emabuy_view(st.get("emabuy") or {})["score"]
            elif eng == "trend200":
                sc = store.trend200_view(st.get("trend200") or {})["score"]
            elif eng == "asiabo":
                sc = store.asiabo_view(st.get("asiabo") or {})["score"]
            elif eng == "asiafvg":
                sc = store.asiafvg_view(st.get("asiafvg") or {})["score"]
            elif eng == "newsbr":
                sc = store.newsbr_view(st.get("newsbr") or {})["score"]
            else:
                ng = st.get(eng) or {}
                sc = ng.get("score_all") or ng.get("score")
            out.append({"market": key, "label": m.label, "port": m.port, "engine": eng, "name": decisions.NAMES.get(eng, eng),
                        "score": _norm(sc), "since": "since it went live on this market"})
    return out


def channels(root=store.ROOT) -> list[dict]:
    now = datetime.now(UTC)
    out = []
    for key, m in store.MARKETS.items():
        s = store.load(m, root)["settings"]
        from bots.tradegenome_sentinel import appmap
        out.append({"market": key, "label": m.label, "port": m.port, "url": appmap.local_url(m.port, "/?mode=live&drawer=alerts"),
                    "telegram": bool(s.get("telegram", True)),
                    "push": bool(s.get("push", True)), "sound": bool(s.get("sound")),
                    "paused_until": s.get("snooze_until") if store.snoozed(s, now) else None})
    return out


def _dist(level, price, atr) -> dict | None:
    if level is None or price is None:
        return None
    d = Decimal(str(level)) - Decimal(str(price))
    return {"pts": str(d), "atr": None if not atr else str(round(abs(d) / Decimal(str(atr)), 1))}


def _setup_line(card: dict | None) -> str:
    if not card:
        return "no setup forming"
    s = card["setup"]
    if s.get("ready_if"):
        return f"ready if {s['ready_if']}"
    if s.get("entry"):
        return f"entry {s['entry']} · SL {s['stop']}" + (f" · {s['note']}" if s.get("note") else "")
    return s.get("note") or ""


TRADE_STAGE = {"open": "open", "over": "over", "waiting": "watching"}


def _trade_line(t: dict) -> dict:
    """A strategy trade the coach speaks about beside its setups (coach/trades.py), as one line of Watching."""
    return {"engine": t["id"].split("|")[0], "name": t["name"], "stage": TRADE_STAGE[t["state"]], "side": None, "verdict": None, "url": t.get("url"), "inr": t.get("inr"),
            "line": " ".join(x for x in (t["say"], t.get("ends") if t["state"] == "open" else "") if x)}


def watching(answers: dict, levels: dict, root=store.ROOT, trades: list[dict] | None = None) -> list[dict]:
    """answers: market → its /api/coach answer; levels: market → its /api/alerts/levels rows. Per market: the
    strategies' state (a coach card, else "watching"), your active alerts with their distance from price, the trades
    the loop watches, and the nearest untouched key levels."""
    from bots.tradegenome_sentinel.alerts import engine
    from bots.tradegenome_sentinel.coach import rules as cr
    live = cr.live_engines()
    out = []
    mine = {}
    for t in trades or []:
        mine.setdefault(t["market"], []).append(t)
    for key, m in store.MARKETS.items():
        v = store.view(m, root)
        a = answers.get(key) or {}
        price, atr = a.get("price"), a.get("atr15")
        cards = {c["setup"]["engine"]: c for c in a.get("cards") or []}
        strategies = []
        said = {t["id"].split("|")[0] for t in mine.get(key, [])}
        for eng in live.get(key, []):
            if eng in said:
                continue
            c = cards.get(eng)
            strategies.append({"engine": eng, "name": decisions.NAMES.get(eng, eng),
                               "stage": c["setup"]["stage"] if c else "watching",
                               "side": c["setup"]["side"] if c else None,
                               "line": _setup_line(c),
                               "verdict": c["verdict"] if c else None})
        strategies += [_trade_line(t) for t in mine.get(key, [])]
        own = [{"id": x["id"], "kind": x["kind"], "level": x.get("level"), "zone": x.get("zone"), "direction": x.get("direction"),
                 "repeat": x["repeat"], "paused": x.get("paused"), "note": x.get("note"),
                 "dist": _dist(x.get("level") if x["kind"] == "price" else None, price, atr)}
                for x in v["alerts"] if x.get("active")]
        lv = sorted(({"name": engine.level_name(x), "price": x["price"], "dist": _dist(x["price"], price, atr)} for x in levels.get(key) or []),
                    key=lambda x: abs(Decimal(x["dist"]["pts"])) if x["dist"] else Decimal(10**9))
        out.append({"market": key, "label": m.label, "port": m.port, "dp": m.dp, "price": price, "atr15": atr,
                    "strategies": strategies, "alerts": own, "trades": v.get("trades") or [], "levels": lv[:3],
                    "levels_n": len(lv), "levels_on": bool(v["settings"].get("levels")),
                    "coach_error": a.get("error")})
    for key in dict.fromkeys(k for k in mine if k not in store.MARKETS):  # MCX: builder rules only, no chart and no price alert there
        out.append({"market": key, "label": mine[key][0]["label"], "port": 0, "dp": 2, "price": None, "atr15": None, "strategies": [_trade_line(t) for t in mine[key]],
                    "alerts": [], "trades": [], "levels": [], "levels_n": 0, "levels_on": False, "rules_only": True, "coach_error": None})
    return out


# ---- Settings forms (owner 19 Nov 2026) --------------------------------------------------------------------------------
# Delivery is set once for all markets; key levels and open-trade alerts per market (points, with the ATR beside them);
# per strategy only the alert preferences are editable. The strategy's own rule numbers are shown read only: changing
# them is a new version of the strategy (doc 81), not an alert setting.
DELIVERY = ("telegram", "push", "session_only", "sound")
PREFS = {"ema5": ("on", "heads_up", "near_miss", "near_gaps", "near_min"), "emabuy": ("on", "heads_up"), "trend200": ("on",), "asiabo": ("on", "heads_up"), "newsbr": ("on", "heads_up"), "asiafvg": ("on", "heads_up")}
PREF_WORDS = {"on": "setups", "heads_up": "a heads-up while forming", "near_miss": "near misses", "near_gaps": "small-gap messages",
              "near_min": "from a gap of"}  # words inside the Settings sentences ("Send setups, a heads-up while forming, …")
MARKET_KEYS = ("levels", "level_near", "trades", "near", "pnl_loss", "pnl_gain")


def _rules(key: str, eng: str, s: dict) -> dict:
    from bots.tradegenome_sentinel.alerts import asiabo, asiafvg, ema5, emabuy, newsbr, ngfvg, trend200
    from bots.tradegenome_sentinel.strategies import tracker
    st = next((x for x in tracker.registry()["strategies"] if x["engine"] == eng), {})
    if eng == "ema5":
        cur, ref = ema5.settings_of(s.get("ema5"), key), ema5.rule_06(key)
    elif eng == "emabuy":
        cur, ref = emabuy.settings_of(s.get("emabuy")), emabuy.RULE_10
    elif eng == "trend200":
        cur, ref = trend200.settings_of(s.get("trend200")), {"version": trend200.VERSION}
    elif eng == "asiabo":
        cur, ref = asiabo.settings_of(s.get("asiabo")), {"version": asiabo.VERSION}
    elif eng == "asiafvg":
        cur, ref = asiafvg.settings_of(s.get("asiafvg")), {"version": asiafvg.VERSION}
    elif eng == "newsbr":
        cur, ref = newsbr.settings_of(s.get("newsbr")), {"version": newsbr.VERSION}
    else:
        cur = ref = ngfvg.settings_of()
    rule = {k: v for k, v in cur.items() if k not in PREFS.get(eng, ()) and k in ref}
    differs = {k: {"now": v, "version": ref[k]} for k, v in rule.items() if str(ref.get(k)) != str(v)}
    prefs = {k: cur.get(k) for k in PREFS.get(eng, ())}
    return {"engine": eng, "name": decisions.NAMES.get(eng, eng), "id": st.get("id"), "version": st.get("version"),
            "prefs": prefs, "rule": rule, "differs": differs}


def settings_forms(answers: dict, root=store.ROOT) -> dict:
    from bots.tradegenome_sentinel import appmap
    from bots.tradegenome_sentinel.coach import rules as cr
    live = cr.live_engines()
    markets, delivery = [], {}
    now = datetime.now(UTC)
    for key, m in store.MARKETS.items():
        s = store.load(m, root)["settings"]
        for k in DELIVERY:
            delivery.setdefault(k, []).append(bool(s.get(k, True)))
        markets.append({"market": key, "label": m.label, "dp": m.dp, "atr15": (answers.get(key) or {}).get("atr15"),
                        **{k: s.get(k) for k in MARKET_KEYS}, "paused_until": s.get("snooze_until") if store.snoozed(s, now) else None,
                        "strategies": [_rules(key, eng, s) for eng in live.get(key, [])],
                        "strategies_url": appmap.local_url(m.port, "/strategies"),
                        "settings_url": appmap.local_url(m.port, "/?mode=live&drawer=alerts")})
    return {"delivery": {k: (all(v) if all(v) or not any(v) else None) for k, v in delivery.items()},  # None = differs by market
            "snooze_minutes": list(store.SNOOZE_MINUTES), "markets": markets, "words": PREF_WORDS}


def clean_patch(patch: dict) -> dict:
    """What the Settings tab may change: delivery, key levels, open-trade alerts, pause, and each strategy's alert
    preferences. Anything else (a strategy's rule numbers) is refused here, before it reaches a viewer."""
    out = {}
    for k, v in (patch or {}).items():
        if k in DELIVERY or k in MARKET_KEYS or k == "snooze_minutes":
            out[k] = v
        elif k in PREFS and isinstance(v, dict):
            bad = [x for x in v if x not in PREFS[k]]
            if bad:
                raise ValueError(f"{decisions.NAMES.get(k, k)} {', '.join(bad)} is part of the strategy's rule: change it as a new version")
            out[k] = v
        else:
            raise ValueError(f"{k} is not a setting this page changes")
    return out
