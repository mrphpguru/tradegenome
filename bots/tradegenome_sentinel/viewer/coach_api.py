"""/api/coach (82_DECISION_COACH_C1_PLAN.md §7): one market's coach answer for Trading view. Reads only — the alert
loop's state, the live recorder's minutes, the live chart's bias and key levels, the news calendar, the journal, the
wallet balances and the CoinDCX portfolio — and computes once per minute (the engines' inputs change once a minute).
Nothing is written or ordered. A source that cannot be read is named in `missing`; the answer goes on without it.
"""
from __future__ import annotations

import json
import threading
import time
from datetime import datetime, timedelta, timezone
from decimal import Decimal

from bots.tradegenome_sentinel.account import balances
from bots.tradegenome_sentinel.alerts import ema5, emabuy, ngfvg
from bots.tradegenome_sentinel.alerts import engine as alerts_engine
from bots.tradegenome_sentinel.alerts import store as alerts_store
from bots.tradegenome_sentinel.coach import answer as ca
from bots.tradegenome_sentinel.coach import inputs as ci
from bots.tradegenome_sentinel.coach import rules as cr
from bots.tradegenome_sentinel.coach import setups as cs

UTC = timezone.utc
NEWS_BACK_MS = 60 * 60_000
_LOCK = threading.Lock()
_CACHE: dict = {}  # market key → (minute ms, answer)
_LONG: dict = {}  # market key → (epoch s, 22 days of minutes) for the ATR median, read once an hour


def _root(m):
    if m.live_dir:
        return m.live_dir
    eng = ngfvg.MARKETS.get(m.key)
    return eng.live_dir() if eng else None


def _minutes(m, now: datetime) -> dict:
    root = _root(m)
    if root is None:
        return {}
    hit = _LONG.get(m.key)
    if not hit or time.time() - hit[0] > 3600:
        hit = _LONG[m.key] = (time.time(), ema5.recent_minutes(now, days=22, root=root))
    return {**hit[1], **ema5.recent_minutes(now, days=2, root=root)}


def _news(key: str, now_ms: int):
    from bots.tradegenome_sentinel.data import native
    from bots.tradegenome_sentinel.news import calendar as ncal
    st = json.loads((native.STORAGE / "news" / "calendar.json").read_text(encoding="utf-8"))
    return ncal.nearest_tier1(st, key, now_ms, 8 * 86_400_000, NEWS_BACK_MS)


def _journal(now_ms: int) -> list[dict]:
    from bots.tradegenome_sentinel.viewer import journal
    d0 = ci.day_start(now_ms)
    t = datetime.fromtimestamp(d0 / 1000, UTC)
    start = min(datetime(t.year, t.month, 1, tzinfo=UTC), t - timedelta(days=t.weekday()))
    end = datetime.fromtimestamp(now_ms / 1000, UTC) + timedelta(minutes=1)
    out = []
    for k in journal.SYMBOLS:
        out += [{**t, "market_key": k} for t in journal.trades_between(k, start, end)]
    return out


def _risk_by_market(rules: dict, wallets: dict, rate) -> dict:
    """market key → its risk per trade in INR (its wallet × its risk %), for the R of journal trades without one."""
    out = {}
    for k in alerts_store.MARKETS:
        r = cr.for_market(rules, k)
        w = (wallets or {}).get(r["wallet"])
        if w:
            v = Decimal(str(w["balance"])) * Decimal(r["risk_pct"]) / 100
            out[k] = v * rate if r["wallet"] == "USDT" and rate else v if r["wallet"] == "INR" else None
    return out


def build(m, live, portfolio: dict, instrument_rules, now_ms: int | None = None) -> dict:
    """m: alerts.store.Market; live: the viewer's LiveSource (None: live off); portfolio: PORTFOLIO.get();
    instrument_rules(pair, wallet) → CoinDCX's lot rules."""
    now_ms = now_ms or int(time.time() * 1000)
    now = datetime.fromtimestamp(now_ms / 1000, UTC)
    missing: list[str] = []

    def read(name, fn, default=None):
        try:
            return fn()
        except Exception as e:  # noqa: BLE001 - one source missing never breaks the card
            missing.append(f"{name} ({type(e).__name__})")
            return default

    doc = cr.load()
    mr = cr.for_market(doc["rules"], m.key)
    states = read("alert state", lambda: alerts_store.load_state(m) or {}, {})
    settings = read("alert settings", lambda: alerts_store.load(m)["settings"], {})
    minutes = read("live minutes", lambda: _minutes(m, now), {})
    m3, bars15 = ema5.m3_candles(minutes), emabuy.candles(minutes)
    setups = read("setups", lambda: cs.current(states, m.key, now_ms, m3=m3, bars15=bars15, settings=settings), [])
    view = read("bias", lambda: live.bias_view() if live is not None else None)
    if not view or view.get("status") != "ready":
        missing.append("bias (live chart not ready)")
        view = None
    status = read("feed", lambda: live.status() if live is not None else {}, {})
    atr15, ratio = ci.atr(bars15)
    price = (view or {}).get("price")
    if price is None and minutes:
        price = minutes[max(minutes)][3]
    snap = getattr(live, "snap", None) if live is not None else None
    levels = read("key levels", lambda: alerts_engine.key_levels(snap["source"]["facts"], int(snap["asof"].timestamp() * 1000)) if snap else [], [])
    liq = ci.liquidity([{**lv, "name": alerts_engine.level_name(lv)} for lv in levels], price)
    news = read("news", lambda: _news(m.key, now_ms))
    from bots.tradegenome_sentinel import session_catalog as sc
    sid = read("session", lambda: sc.session_of(now_ms, m.key))
    bal = balances.load()
    wallets = bal["wallets"]
    if bal["stale"]:
        missing.append("wallet balance (older than 15 min)" if wallets else "wallet balance (not read yet)")
    rate = Decimal(str(portfolio.get("rate"))) if portfolio.get("rate") else None
    w = (wallets or {}).get(mr["wallet"])
    risk_money = Decimal(str(w["balance"])) * Decimal(mr["risk_pct"]) / 100 if w else None
    account = None
    if wallets and rate:
        account = sum((Decimal(str(x["balance"])) * (rate if cur == "USDT" else 1) for cur, x in wallets.items()), Decimal(0))
    trades = read("journal", lambda: _journal(now_ms), [])
    me = ci.self_stats(trades, now_ms, rate, _risk_by_market(doc["rules"], wallets, rate), account)
    ledger = read("account record", lambda: ci.month_ledger(now_ms, rate))  # the brake's base: the 1st + brought in (owner 20 Nov)
    if ledger:
        me["month_pct"], me["month_base"] = ledger["pct"], {k: str(round(v, 2)) for k, v in ledger.items()}
    ctx = {"now_ms": now_ms, "bias": ci.bias(view), "atr_ratio": ratio, "atr15": atr15, "price": price, "news": news,
           "session": {"name": sc.label(sid, short=False)} if sid else None,
           "feed_stale": bool(status.get("session_open") and status.get("feed_fresh") is False),
           "liquidity": liq, **me}
    exchange = read("lot rules", lambda: instrument_rules(m.pair, mr["wallet"]), {}) or {}
    sizing = None
    if wallets:
        sizing = {"wallets": wallets, "rate": rate, "exchange": exchange,
                  "positions": ci.positions(portfolio, {mk.pair: k for k, mk in alerts_store.MARKETS.items()})}
    out = ca.build(market=m.key, rules_doc=doc, setups=setups, ctx=ctx, replay=cr.measured(), sizing=sizing)
    s = lambda v: None if v is None else str(v)  # noqa: E731
    ones = [(ms, minutes[ms]) for ms in sorted(minutes)][-16:-1]  # the last 15 closed 1M candles
    trs1 = ci._trs(ones) if len(ones) > 1 else []
    last1 = ones[-1][1] if ones else None
    out["facts"] = {  # raw numbers for the auto job's gates (99_AUTO_TRADE_EXECUTION.md §12 step 1b): one owner, the coach
        "bias": ctx["bias"], "atr15": s(atr15), "atr_ratio": s(ratio), "feed_stale": ctx["feed_stale"],
        "atr1": s(sum(trs1, Decimal(0)) / len(trs1)) if trs1 else None,
        "last1_range": s(last1[1] - last1[2]) if last1 else None, "last1_ms": ones[-1][0] if ones else None,
        "day_r": s(me["day"]["r"]), "day_trades": me["day"]["trades"], "losses_in_row": me["day"]["losses_in_row"],
        "last_loss_ms": me["day"]["last_loss_ms"], "week_r": s(me.get("week_r")), "missing": missing}
    out.update({"label": m.label, "missing": missing, "price": None if price is None else str(price),
                "atr15": None if atr15 is None else str(round(atr15, 4)), "liquidity": liq,
                "balances_age_s": bal["age_s"]})
    return out


_BUSY: set = set()  # markets whose answer is being computed


def _refresh(m, live, portfolio_fn, instrument_rules, minute: int) -> None:
    try:
        out = build(m, live, portfolio_fn(), instrument_rules)
    except Exception as e:  # noqa: BLE001 - the card says why
        out = {"error": f"{type(e).__name__}: {e}"}
    with _LOCK:
        _CACHE[m.key] = (minute, out)
        _BUSY.discard(m.key)


def get(m, live, portfolio_fn, instrument_rules, wait_s: float = 30.0) -> dict:
    """This minute's answer, computed once in the background (a phone polls every 5 s, the other viewers every 20 s). A
    request never waits on a new minute: it gets the last answer while the new one is computed. Only the very first one
    is waited for (up to wait_s)."""
    minute = int(time.time() // 60)
    with _LOCK:
        hit = _CACHE.get(m.key)
        if (not hit or hit[0] != minute) and m.key not in _BUSY:
            _BUSY.add(m.key)
            threading.Thread(target=_refresh, args=(m, live, portfolio_fn, instrument_rules, minute), daemon=True).start()
    if hit:
        return hit[1]
    end = time.time() + wait_s
    while time.time() < end:
        time.sleep(0.2)
        with _LOCK:
            if m.key in _CACHE:
                return _CACHE[m.key][1]
    return {"error": "the coach is still computing its first answer"}


# ---- Other markets (owner, 18 Nov): reviewing gold, a setup on crude still shows. Each viewer computes its own answer;
# this asks the other viewers for theirs and keeps only the setups (open, ready, forming), one line each.
SHOWN = ("open", "ready", "forming")
_OTHERS: dict = {"at": 0.0, "data": None}


def summary(key: str, label: str, port: int, a: dict) -> dict:
    """One market's setups from its /api/coach answer, for the strip on the other markets' pages."""
    cards = [{"name": c["setup"]["name"], "side": c["setup"]["side"], "stage": c["setup"]["stage"],
              "state": c["verdict"]["state"], "title": c["verdict"]["title"], "reason": c["verdict"]["reason"],
              "phase": c["setup"].get("phase"), "now": c["setup"].get("now"), "story": c["setup"].get("story")}  # doc 102 chip
             for c in a.get("cards") or [] if c["setup"]["stage"] in SHOWN]
    return {"key": key, "label": label, "port": port, "cards": cards, "error": a.get("error")}


def _fetch(port: int, timeout: float = 8.0) -> dict:
    import urllib.request
    try:
        from bots.tradegenome_sentinel import appmap
        with urllib.request.urlopen(appmap.local_url(port, "/api/coach"), timeout=timeout) as r:
            return json.loads(r.read().decode("utf-8"))
    except Exception as e:  # noqa: BLE001 - one viewer down never hides the others
        return {"error": type(e).__name__}


def trades(fetch=None) -> dict:
    """Every strategy trade outside the setups (builder rules, RSI 52/32, paper engines), as the Today page has them: the home
    service is the one owner (home/server.py coach_trades); a viewer only passes them on, so nothing is computed here."""
    import urllib.request
    from bots.tradegenome_sentinel import appmap
    try:
        if fetch:
            return fetch()
        with urllib.request.urlopen(appmap.local_url(appmap.port_of("sentinel"), "/api/coach/trades"), timeout=6) as r:
            return json.loads(r.read().decode("utf-8"))
    except Exception as e:  # noqa: BLE001 - the chart goes on without them
        return {"trades": [], "error": type(e).__name__}


def others(own: str, fetch=_fetch, ttl: float = 20.0) -> dict:
    """{"markets": [summary, ...]}: every other market with a live strategy, setups first (ready, open, forming)."""
    if _OTHERS["data"] is not None and time.time() - _OTHERS["at"] < ttl and _OTHERS["data"]["own"] == own:
        return _OTHERS["data"]
    from concurrent.futures import ThreadPoolExecutor
    keys = [k for k in cr.live_engines() if k != own and k in alerts_store.MARKETS]
    with ThreadPoolExecutor(max_workers=len(keys) or 1) as ex:
        answers = list(ex.map(lambda k: fetch(alerts_store.MARKETS[k].port), keys))
    rank = {"ready": 0, "open": 1, "forming": 2}
    rows = [summary(k, alerts_store.MARKETS[k].label, alerts_store.MARKETS[k].port, a) for k, a in zip(keys, answers)]
    rows.sort(key=lambda r: min((rank[c["stage"]] for c in r["cards"]), default=9))
    data = {"own": own, "markets": rows}
    _OTHERS.update(at=time.time(), data=data)
    return data


# ---- The shadow week (doc 82 §9 step 6): the viewer records its own market's card once a minute, whether or not a page
# is open, only when something changes (coach/shadow.py).
def shadow_loop(m, live, portfolio_fn, instrument_rules, stop=None, every_s: float = 20.0, record=None) -> None:
    from bots.tradegenome_sentinel.coach import shadow
    record = record or shadow.append
    state, done = {}, None
    record([{"at_ms": int(time.time() * 1000), "market": m.key, "stage": "start", "engine": None, "key": None,
             "state": None, "reason": "the recorder started (viewer start)"}])  # the report's coverage begins here
    while not (stop and stop.is_set()):
        try:
            get(m, live, portfolio_fn, instrument_rules, wait_s=120)
            with _LOCK:
                hit = _CACHE.get(m.key)
            if hit and hit[0] != done:
                done = hit[0]
                rows, state = shadow.transitions(state, hit[1], hit[0] * 60_000)
                if rows:
                    record(rows)
        except Exception as e:  # noqa: BLE001 - the recorder never stops the viewer
            print(f"coach shadow: {type(e).__name__}: {e}", flush=True)
        if stop:
            stop.wait(every_s)
        else:
            time.sleep(every_s)


def start_shadow(m, live, portfolio_fn, instrument_rules, stop=None):
    if m.key not in cr.live_engines():
        return None
    t = threading.Thread(target=shadow_loop, args=(m, live, portfolio_fn, instrument_rules, stop), daemon=True)
    t.start()
    return t
