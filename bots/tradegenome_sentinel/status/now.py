"""/price (also /now), /trades and /price gold on Telegram: a few hundred bytes instead of the viewer, for a weak network.
Owner, 07-11-2026: "in low network Sentinel connect not able to load heavy viewer. So want best way to get market and
trade information".

    /price            all four markets + bitcoin and ether, your open trades, Sentinel's open rule trades, the next news
    /price gold       one market in detail (today's range, last 15M candle, a setup forming, its next news)
    /trades           only the trades
A 🔄 button under each answer updates the same message in place.

Read-only: prices from Sentinel's own 1-minute recorder, your trades from the account-sync lots view (CoinDCX read-only
key), rule trades from the alerts job's state. Facts only: distances and P&L, never what to do. P&L is before fees.
"""
from __future__ import annotations

import json

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.news import calendar, candles, catalog

MIN = 60_000
LABEL = {"xau": "GOLD", "xag": "SILVER", "natgas": "NATGAS", "cl": "CRUDE", "btc": "BTC", "eth": "ETH"}
DP = {"xau": 2, "xag": 2, "natgas": 3, "cl": 2, "btc": 1, "eth": 2}
WORDS = {"gold": "xau", "xau": "xau", "silver": "xag", "xag": "xag", "natgas": "natgas", "gas": "natgas", "ng": "natgas",
         "crude": "cl", "oil": "cl", "cl": "cl", "btc": "btc", "bitcoin": "btc", "eth": "eth", "ether": "eth",
         "ethereum": "eth"}
# recorded by their viewers (8776, 8778); while a recording is behind, /price reads CoinDCX's public candles itself
CRYPTO = {"btc": "B-BTC_USDT", "eth": "B-ETH_USDT"}
STALE_MS = 3 * MIN
RULES = {"ema5": "EMA5", "emabuy": "EMA buy 15M", "ngfvg": "FVG after CHoCH", "trend200": "EMA200 trendline F1", "asiabo": "Asia box breakout", "newsbr": "News bracket", "asiafvg": "Asia sweep FVG 5M"}


def _p(m: str, v) -> str:
    return "—" if v is None else f"{float(v):.{DP[m]}f}"


def _s(m: str, v: float) -> str:
    return f"{v:+.{DP[m]}f}"


def parse(text: str) -> dict:
    words = text.lower().split()
    cmd = words[0].lstrip("/").split("@")[0] if words else "price"
    return {"trades_only": cmd == "trades", "market": next((WORDS[w] for w in words[1:] if w in WORDS), None)}


def day_start_ms(now_ms: int) -> int:
    """The CoinDCX day starts 00:00 UTC (05:30 IST), the same as the daily archive."""
    return now_ms - now_ms % 86_400_000


def crypto_minutes(m: str, day0: int, now_ms: int) -> dict:
    """Today's 1-minute candles for bitcoin / ether from CoinDCX's public candles (the same feed as the recorder); the
    newest one is the minute still forming. Empty when the fetch fails."""
    from datetime import UTC, datetime

    from bots.tradegenome_sentinel.live import feed
    r = feed.http_get(datetime.fromtimestamp(day0 / 1000, UTC), datetime.fromtimestamp(now_ms / 1000, UTC), CRYPTO[m])
    rows = (r.payload or {}).get("data") or [] if r.status == 200 else []
    return dict(sorted((int(x["time"]), (float(x["open"]), float(x["high"]), float(x["low"]), float(x["close"])))
                       for x in rows if day0 <= int(x["time"]) <= now_ms))


def market_now(m: str, now_ms: int, minutes: dict | None = None) -> dict | None:
    day0 = day_start_ms(now_ms)
    if minutes is None:
        minutes = candles.minutes(m, day0, now_ms + MIN)
        if m in CRYPTO and (not minutes or now_ms - (max(minutes) + MIN) > STALE_MS):
            minutes = crypto_minutes(m, day0, now_ms) or minutes
    mm = minutes
    if not mm:
        return None
    t = max(mm)
    day = [v for k, v in mm.items() if k >= day0]
    first = mm[min(k for k in mm if k >= day0)] if day else None
    return {"t": t, "price": mm[t][3], "age_ms": now_ms - (t + MIN), "open": first[0] if first else None,
            "high": max(v[1] for v in day) if day else None, "low": min(v[2] for v in day) if day else None, "minutes": mm}


def _level(x) -> float | None:
    try:
        return float(x) if x not in (None, "") else None
    except (TypeError, ValueError):
        return None


def your_trades(views: dict) -> list[dict]:
    """Open lots from the account-sync view, with SL / target from the lot's orders, the page's typed level, or the
    position's own SL / TP."""
    from bots.tradegenome_sentinel.account import wallets
    out = []
    for m, mk in store.MARKETS.items():
        for w in wallets.WALLETS:  # each wallet is its own position (65_TWO_WALLETS.md)
            v = views.get(wallets.book(mk.pair, w)) or {}
            pos_sl, pos_tp = (list(v.get("position_tpsl") or []) + [None, None])[:2]
            for lot in v.get("lots") or []:
                man = lot.get("manual") or {}
                sl = _level((lot.get("sl") or {}).get("level")) or _level(man.get("stop")) or _level(pos_sl)
                tp = _level((lot.get("tp") or {}).get("level")) or _level(man.get("target")) or _level(pos_tp)
                out.append({"market": m, "wallet": w, "side": lot.get("side"), "qty": float(lot.get("qty") or 0),
                            "entry": float(lot.get("entry")), "sl": sl, "tp": tp, "name": lot.get("name"),
                            "opened_ms": lot.get("opened_ms"), "lots": len(v.get("lots") or [])})
    return out


def rule_trades(root=store.ROOT) -> list[dict]:
    """Sentinel's open (or waiting-to-fill) rule trades from the alerts job's state, read-only."""
    out = []
    for m in store.MARKETS.values():
        st = store.load_state(m, root) or {}
        for eng in ("ema5", "emabuy", "trend200", "asiabo", "newsbr", "asiafvg"):
            for tr in (st.get(eng) or {}).get("trades") or []:
                if tr.get("status") in ("open", "waiting"):
                    stop = _level(tr.get("trail_stop")) or _level(tr.get("stop")) or _level(tr.get("stop_level"))
                    out.append({"market": m.key, "rule": eng, "side": tr.get("side"), "entry": _level(tr.get("entry")),
                                "sl": stop, "tp": _level(tr.get("target")) if not tr.get("trail") else None,
                                "status": tr["status"], "trail": bool(tr.get("trail")), "armed": bool(tr.get("armed_ms"))})
        for x in (st.get("ngfvg") or {}).get("last") or []:
            if x.get("stage") in ("open", "setup"):
                out.append({"market": m.key, "rule": "ngfvg", "side": "long" if x.get("s") == 1 else "short",
                            "entry": _level(x.get("entry")), "sl": _level(x.get("stop")), "tp": _level(x.get("target")),
                            "status": "open" if x["stage"] == "open" else "waiting", "trail": False, "armed": False})
    return out


def trade_lines(t: dict, price: float | None, qty: float | None = None) -> list[str]:
    m = t["market"]
    sign = 1 if t["side"] == "long" else -1
    head = f"{LABEL[m]} {str(t['side']).upper()}" + (f" {qty:g}" if qty else "") + f" @ {_p(m, t['entry'])}"
    if t.get("wallet"):  # your CoinDCX trades: which wallet's position (and lot) this is
        from bots.tradegenome_sentinel.account import wallets
        head = f"{wallets.tag(t['wallet'])} · " + head + (f" · lot {t['name']}" if t.get("lots", 0) > 1 and t.get("name") else "")
    if price is None or t["entry"] is None:
        return [head + " · price not available"]
    if t.get("status") == "waiting":
        return [f"{head} · limit waiting · now {_p(m, price)} ({_p(m, abs(price - t['entry']))} away)"]
    pts = sign * (price - t["entry"])
    money = f" ({pts * qty:+.2f} USDT before fees)" if qty else ""
    out = [f"{head} · now {_p(m, price)} · {'🟢' if pts >= 0 else '🔴'} {_s(m, pts)} pts{money}"]
    bits = []
    if t.get("sl") is not None:
        d = sign * (price - t["sl"])
        bits.append(f"SL {_p(m, t['sl'])}: {_p(m, d)} away" if d > 0 else f"SL {_p(m, t['sl'])}: price is past it")
    else:
        bits.append("⚠ NO SL found")
    if t.get("tp") is not None:
        d = sign * (t["tp"] - price)
        bits.append(f"target {_p(m, t['tp'])}: {_p(m, d)} away" if d > 0 else f"target {_p(m, t['tp'])}: price is past it")
    elif t.get("trail"):
        bits.append("trailing (no fixed target)" + (", SL at or above entry" if t.get("armed") else ""))
    else:
        bits.append("no target set")
    if t.get("sl") is not None and t.get("tp") is not None:
        risk, reward = abs(t["entry"] - t["sl"]), abs(t["tp"] - t["entry"])
        if risk > 0:
            bits.append(f"{pts / risk:+.2f}R of {reward / risk:.2f}R")
    out.append("   " + " · ".join(bits))
    return out


def next_news(now_ms: int, markets: list[str], limit: int = 1) -> list[str]:
    try:
        st = json.loads((native.STORAGE / "news" / "calendar.json").read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return []
    from bots.tradegenome_sentinel.news import impact
    stats = impact.all_stats()
    out = []
    for _, e in calendar.upcoming(st, now_ms, 8 * 24 * 60 * MIN):
        ms = [m for m in markets if catalog.tier(e["type"], m) == 1]
        if ms:
            mins = (e["scheduled_ms"] - now_ms) // MIN
            when = f"in {mins} min" if mins < 60 else f"in {mins // 60}h {mins % 60:02d}m" if mins < 2880 else f"in {mins // 1440}d {mins % 1440 // 60:02d}h"
            out.append(f"📅 {catalog.ist(e['scheduled_ms'], '%a %d %b %H:%M')} · {e['name']} · "
                       f"{', '.join(LABEL[m] for m in ms)} · {when}")
            out.append(impact.severity_line(e["type"], stats, indent="   "))
            if len(out) >= 2 * limit:
                break
    return out


def text(query: str, now_ms: int, views: dict | None = None, stale: str | None = None, rules: list | None = None,
         markets: dict | None = None) -> str:
    q = parse(query)
    if views is None:
        from bots.tradegenome_sentinel.account import live as account_live
        views, stale = account_live.lot_views()
    keys = [q["market"]] if q["market"] else list(LABEL)
    if q["trades_only"]:
        keys = [m for m in keys if m not in CRYPTO]
    mk = markets if markets is not None else {m: market_now(m, now_ms) for m in keys}
    price = {m: (v or {}).get("price") for m, v in mk.items()}
    lines = [f"💹 NOW · {catalog.ist(now_ms, '%a %d %b %H:%M:%S')} IST"]
    if not q["trades_only"]:
        for m in keys:
            v = mk.get(m)
            if not v:
                lines.append(f"{LABEL[m]:<7} no recent price")
                continue
            ch = f" ({_s(m, v['price'] - v['open'])} today)" if v.get("open") is not None else ""
            age = f" · ⚠ {v['age_ms'] // MIN} min old" if v["age_ms"] > STALE_MS else ""
            lines.append(f"{LABEL[m]:<7} {_p(m, v['price'])}{ch}{age}")
            if q["market"]:
                lines.append(f"   today (from 05:30 IST): high {_p(m, v['high'])} · low {_p(m, v['low'])} · "
                             f"range {_p(m, v['high'] - v['low'])}")
                t15 = v["t"] - v["t"] % (15 * MIN)
                bar = [x for k, x in v["minutes"].items() if t15 <= k <= v["t"]]
                if bar:
                    lines.append(f"   this 15M candle ({catalog.ist(t15)}): O {_p(m, bar[0][0])} H {_p(m, max(b[1] for b in bar))} "
                                 f"L {_p(m, min(b[2] for b in bar))} C {_p(m, bar[-1][3])}")
    if not q["trades_only"] and not q["market"]:
        lines.insert(1 + len([m for m in keys if m not in CRYPTO]), "")
    mine = [t for t in your_trades(views or {}) if t["market"] in keys]
    lines.append("\n📍 YOUR TRADES (CoinDCX)")
    if stale:
        lines.append(f"⚠ {stale}")
    if mine:
        try:
            from bots.tradegenome_sentinel.trail import live as trail_live, styles as trail_styles
            trails = trail_live.active()
        except Exception:  # noqa: BLE001 - a status line must never fail the answer
            trails = {}
        from bots.tradegenome_sentinel.account import wallets
        shown = set()
        sides = {}
        for t in mine:
            sides.setdefault(t["market"], set()).add(t["side"])
        for m_, s_ in sides.items():
            if len(s_) > 1:
                lines.append(f"↔ {LABEL[m_]}: one wallet LONG and one SHORT. Each keeps its own SL and target.")
        for t in mine:
            lines += trade_lines(t, price.get(t["market"]), t["qty"])
            bk = wallets.book(store.MARKETS[t["market"]].pair, t.get("wallet"))
            tr = trails.get(bk)
            if tr and bk not in shown:
                shown.add(bk)
                lines.append(f"   📈 trailing · {trail_styles.NAMES[tr['style']]} · SL {tr['sl_plan']}"
                             + (" (dry run)" if tr.get("mode") == "dry" else ""))
    elif not stale:
        lines.append("none open")
    rules = rule_trades() if rules is None else rules
    rules = [r for r in rules if r["market"] in keys]
    lines.append("\n🤖 SENTINEL RULE TRADES")
    if rules:
        for r in rules:
            ln = trade_lines(r, price.get(r["market"]))
            ln[0] = f"{RULES[r['rule']]} · " + ln[0]
            lines += ln
    else:
        lines.append("none open")
    if q["market"] and not q["trades_only"]:
        try:
            from bots.tradegenome_sentinel.news.__main__ import forming_setups
            f = forming_setups(now_ms).get(q["market"])
            if f:
                lines.append(f"\n🔔 Setup in the last 20 min: {f['title']}")
        except Exception:  # noqa: BLE001 - a status line must never fail the answer
            pass
    news = next_news(now_ms, [m for m in keys if m not in CRYPTO], 2 if q["market"] else 1)
    if news and not q["trades_only"]:
        lines.append("")
        lines += news
    return "\n".join(lines)


def keyboard(query: str, rows: list | None = None) -> dict:
    """🔄 Refresh, then any extra rows (the ✖ Close buttons while Close from Telegram is on)."""
    q = " ".join(query.split()[:2])[:50]
    return {"inline_keyboard": [[{"text": "🔄 Refresh", "callback_data": f"now|{q}"}], *(rows or [])]}
