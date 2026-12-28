"""Markets and the Strategies page of one market (doc 83, mockup 136, owner 28 Dec 2026): every market of NSE, MCX and Crypto with its
price and its strategies, the same rows as Today (coach/trades.py) with their paper record beside their own test. Pure: the home server
passes what its background refresh read; nothing here reads a file, sends or orders. Words describe, never instruct.

    compose(...) -> {"now_ms", "hours", "trouble", "markets": [{key, x, name, title, sub, price, dp, change_pct, spark, port, "running": [...], "tested": [...]}]}
"""
from __future__ import annotations

from datetime import datetime, timedelta

from bots.tradegenome_sentinel import session_catalog
from bots.tradegenome_sentinel.coach import trades as ct

XS = ("NSE", "MCX", "Crypto")
EARLY = 10  # as strategies/tracker.EARLY: fewer paper trades say nothing yet
WIN_GAP = 15  # points of win rate under the test before the page says so


def verdict(n: dict | None) -> list[str]:
    """[tone, words]: how the paper record stands beside the strategy's own test."""
    k = (n or {}).get("n") or 0
    if not k:
        return ["", "No paper trade yet"]
    if k < EARLY:
        return ["", f"Too early to judge, {k} trade{'s' if k != 1 else ''}"]
    t = n.get("test")
    if not t:
        return ["", "No test to compare with"]
    if n.get("fall") and t.get("fall") and n["fall"] > t["fall"]:
        return ["stop", "Fell deeper than its test ever did"]
    if n.get("last20") is not None:
        return ["hold", f"Weak lately: {n['last20']} of its last 20 trades won"]
    if t.get("won") is not None and 100 * n["won"] / k <= t["won"] - WIN_GAP:
        return ["hold", f"Won {n['won']} of {k}, its test won {t['won']:.0f}%"]
    return ["go", "In line with its test"]


def in_rupees(n: dict | None, rate: float | None) -> dict | None:
    """The numbers of a strategy counted in dollars, in rupees; no rate = the counts alone."""
    if not n:
        return n
    x = lambda v: None if v is None or not rate else round(v * rate, 2)  # noqa: E731
    t = n.get("test")
    return {**n, "net": x(n.get("net")), "fall": n.get("fall"), "test": t and {**t, "avg": x(t["avg"])}}


def hours(x: str, now_ms: int, trading=None, live: list[dict] | None = None) -> dict:
    """{"open", "say"}: whether the exchange trades now and until or from when. trading(day) → bool: its own calendar."""
    if x == "Crypto":
        on = any(m.get("session") for m in live or []) or not live
        return {"open": on, "say": "Open" if on else "Closed now"}
    m, t = session_catalog.market(x.lower()), ct._at(now_ms)
    ms = lambda d, hm: int(datetime(d.year, d.month, d.day, *map(int, hm.split(":")), tzinfo=ct.IST).timestamp() * 1000)  # noqa: E731
    if ct.trading_now("mcx_" if x == "MCX" else "nifty", now_ms, trading):
        return {"open": True, "say": f"Open until {ct.clock(ms(t.date(), session_catalog.mcx_close(t) if x == 'MCX' else m['close']))}"}
    for k in range(12):
        d = t.date() + timedelta(days=k)
        if (trading(d) if trading else d.weekday() < 5) and ms(d, m["open"]) > now_ms:
            return {"open": False, "say": f"Closed, opens {ct.when(ms(d, m['open']), now_ms)}"}
    return {"open": False, "say": "Closed"}


def feed_word(m: dict) -> str | None:
    """What is wrong with a chart's feed, the Feed Guard's own word first; None when it runs."""
    if m.get("guard") in ("restarting", "queued for restart") and not (m.get("fresh") and m.get("state") not in ("DOWN", "STARTING")):
        return "Chart restarting"
    if m.get("state") == "DOWN":
        return "Chart not running"
    if m.get("state") == "STARTING":
        return "Chart starting"
    if m.get("session") is not False and not m.get("fresh"):
        return "Feed late"
    return None


def compose(trades: list[dict], live: list[dict], fronts: dict, heads: dict, pages: dict, tested: list[dict], names: dict, now_ms: int, rate: float | None = None,
            calendars: dict | None = None, system: dict | None = None) -> dict:
    """trades: Today's rows; live: the home page's chart markets; fronts: home/prices.read(); heads: "engine|market" (RSI: "rsi5232|version") →
    tracker.headline() + "cur"; pages: the same key or "v<version id>" → the strategy's page id; tested: strategy:stages --tested; names: market → name."""
    lv = {m["key"]: m for m in live}
    keys = list(dict.fromkeys([*names, *lv, *(t["market"] for t in trades)]))
    open_x = {x: hours(x, now_ms, (calendars or {}).get(x), [m for m in live if ct.exchange(m["key"]) == x]) for x in XS}
    on = {(t["id"].split("|")[0], t["market"]) for t in trades}
    out = []
    for k in keys:
        x, m, f = ct.exchange(k), lv.get(k), fronts.get(k)
        name = names.get(k) or (m or {}).get("name") or k
        running, seen = [], set()
        for t in (t for t in trades if t["market"] == k):
            head = t["id"].split("|")[0]
            key = "|".join(t["id"].split("|")[:2]) if head == "rsi5232" else head if t["id"].startswith("v") else f"{head}|{k}"
            h = heads.get(key)
            n = t.get("nums") or in_rupees(h, 1 if (h or {}).get("cur") == "₹" else rate)
            if t.get("nums") and h:  # RSI 52/32: its own trades, the test of the tracker
                n = {**n, "since_ms": h.get("since_ms"), "test": h.get("test")}
            row = {f: t.get(f) for f in ("name", "state", "say", "ends", "inr", "side", "look", "cant", "url", "today", "stage")}
            again = key in seen  # a second open trade of one strategy: its record is counted once
            seen.add(key)
            running.append(row | {"page": pages.get(key), "again": again, "nums": n, "verdict": verdict(n)} | ({"today": {"n": 0, "inr": None}} if again else {}))
        done = [{f: r.get(f) for f in ("name", "version_number", "unit", "trades", "net", "fall", "path")} for r in tested
                if r["market"] == k and (f"v{r['version_id']}", k) not in on and not str(r["name"]).startswith("TEST ")]  # TEST …: made by the page tests
        price = (m or {}).get("price")
        use = f and (price is None or not open_x[x]["open"])
        price = f["price"] if use else None if price is None else float(price)
        prev = (f or {}).get("prev")
        out.append({"key": k, "x": x, "name": name, "title": name if x == "NSE" else f"{x} {name}", "sub": (f or {}).get("sub") or "CoinDCX", "word": feed_word(m) if m else None,
                    "price": price, "dp": m["dp"] if m else (f or {}).get("dp", 2), "change_pct": round((price / prev - 1) * 100, 2) if prev and price else (m or {}).get("change_pct"),
                    "base": prev or (m or {}).get("open"), "spark": f["spark"] if f else [p[1] for p in (m or {}).get("spark") or []][::2], "port": (m or {}).get("port"), "running": running, "tested": done})
    out.sort(key=lambda r: XS.index(r["x"]))
    s = system or {}
    trouble = [w for w, bad in (("The database is off", s.get("mysql") is False), ("Alerts look stopped", (s.get("alerts_age") or 0) > 10)) if bad] + [f"{r['title']}: {r['word'].lower()}" for r in out if r["word"]]
    return {"now_ms": now_ms, "hours": open_x, "trouble": trouble, "markets": out}
