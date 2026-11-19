"""The Alerts page across every market (owner 19 Nov 2026): Now (what is watching), History (what happened, with each
setup's outcome and the trader's Left / Took), and each strategy's results. Read-only: alerts are still written only by
each market's viewer (the page posts through the home server to it).

    history(days, now)        every fired message of every market, newest first, with its category, outcome and decision
    results()                 each live strategy's live score per market (trades, won, net)
    watching(answers, levels) per market: active alerts, watched trades, key levels and the strategies' state
    channels()                per market: Telegram / toast / sound / paused
"""
from __future__ import annotations

from datetime import UTC, datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.decisions import core as decisions

SETUP_KINDS = ("ema5", "emabuy", "trend200", "ngfvg")
CATEGORY = {"ema5_near": "near", "price": "price", "zone": "price", "level": "levels", "trade": "trades"}
CATEGORIES = [("setups", "Setups"), ("near", "Near misses"), ("price", "My price alerts"), ("levels", "Key levels"),
              ("trades", "Trades"), ("system", "System")]
DEFAULT_OFF = ("near", "system")  # owner 19 Nov: most of the volume; shown only when switched on


def category(row: dict) -> str:
    k = row.get("kind")
    if k in SETUP_KINDS:
        return "setups"
    return CATEGORY.get(k, "system")


def _ms(row: dict) -> int:
    try:
        return int(datetime.fromisoformat(row["at_utc"].replace("Z", "+00:00")).timestamp() * 1000)
    except (KeyError, ValueError):
        return 0


def history(days: int = 7, now: datetime | None = None, root=store.ROOT, droot=decisions.ROOT) -> list[dict]:
    now = now or datetime.now(UTC)
    since = int((now - timedelta(days=days)).timestamp() * 1000)
    found = decisions._results(root)
    chosen: dict[tuple, dict] = {}
    for d in decisions.load(droot):
        c = chosen.setdefault((d["market"], d["engine"], str(d["key"])), {"action": None, "notes": []})
        if d["action"] in decisions.ACTIONS:
            c["action"] = d["action"]
        if d.get("text"):
            c["notes"].append(d["text"])
    out = []
    for key, m in store.MARKETS.items():
        for r in store.fired(m, root):
            at = _ms(r)
            if at < since:
                continue
            t = decisions.trade_of(r)
            res = found.get((key, *t)) if t else None
            c = chosen.get((key, *t)) if t else None
            out.append({"id": r.get("id"), "market": key, "label": m.label, "port": m.port, "dp": m.dp, "at_ms": at,
                        "kind": r.get("kind"), "event": r.get("event"), "category": category(r), "title": r.get("title"),
                        "text": r.get("text"), "url": r.get("url"),
                        "trade": None if not t else {"engine": t[0], "key": t[1], "name": decisions.NAMES.get(t[0], t[0])},
                        "outcome": decisions.outcome(res) if t else None, "result": res,
                        "decision": None if not c else c["action"], "notes": [] if not c else c["notes"]})
    return sorted(out, key=lambda x: -x["at_ms"])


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


def results(root=store.ROOT) -> list[dict]:
    from bots.tradegenome_sentinel.coach import rules as cr
    out = []
    for key, engines in cr.live_engines().items():
        m = store.MARKETS.get(key)
        if not m:
            continue
        st = store.load_state(m, root) or {}
        for eng in engines:
            if eng == "ema5":
                sc = store.ema5_view(st.get("ema5") or {}, key)["score"]
            elif eng == "emabuy":
                sc = store.emabuy_view(st.get("emabuy") or {})["score"]
            elif eng == "trend200":
                sc = store.trend200_view(st.get("trend200") or {})["score"]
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
                    "toast": bool(s.get("toast", True)), "sound": bool(s.get("sound")),
                    "paused_until": s.get("snooze_until") if store.snoozed(s, now) else None})
    return out


def _dist(level, price, atr) -> dict | None:
    if level is None or price is None:
        return None
    d = Decimal(str(level)) - Decimal(str(price))
    return {"pts": str(d), "atr": None if not atr else str(round(abs(d) / Decimal(str(atr)), 1))}


def _line(card: dict | None) -> str:
    if not card:
        return "no setup forming"
    s = card["setup"]
    if s.get("ready_if"):
        return f"ready if {s['ready_if']}"
    if s.get("entry"):
        return f"entry {s['entry']} · SL {s['stop']}" + (f" · {s['note']}" if s.get("note") else "")
    return s.get("note") or ""


def watching(answers: dict, levels: dict, root=store.ROOT) -> list[dict]:
    """answers: market → its /api/coach answer; levels: market → its /api/alerts/levels rows. Per market: the
    strategies' state (a coach card, else "watching"), your active alerts with their distance from price, the trades
    the loop watches, and the nearest untouched key levels."""
    from bots.tradegenome_sentinel.alerts import engine
    from bots.tradegenome_sentinel.coach import rules as cr
    live = cr.live_engines()
    out = []
    for key, m in store.MARKETS.items():
        v = store.view(m, root)
        a = answers.get(key) or {}
        price, atr = a.get("price"), a.get("atr15")
        cards = {c["setup"]["engine"]: c for c in a.get("cards") or []}
        strategies = []
        for eng in live.get(key, []):
            c = cards.get(eng)
            strategies.append({"engine": eng, "name": decisions.NAMES.get(eng, eng),
                               "stage": c["setup"]["stage"] if c else "watching",
                               "side": c["setup"]["side"] if c else None,
                               "line": _line(c),
                               "verdict": c["verdict"] if c else None})
        mine = [{"id": x["id"], "kind": x["kind"], "level": x.get("level"), "zone": x.get("zone"), "direction": x.get("direction"),
                 "repeat": x["repeat"], "paused": x.get("paused"), "note": x.get("note"),
                 "dist": _dist(x.get("level") if x["kind"] == "price" else None, price, atr)}
                for x in v["alerts"] if x.get("active")]
        lv = sorted(({"name": engine.level_name(x), "price": x["price"], "dist": _dist(x["price"], price, atr)} for x in levels.get(key) or []),
                    key=lambda x: abs(Decimal(x["dist"]["pts"])) if x["dist"] else Decimal(10**9))
        out.append({"market": key, "label": m.label, "port": m.port, "dp": m.dp, "price": price, "atr15": atr,
                    "strategies": strategies, "alerts": mine, "trades": v.get("trades") or [], "levels": lv[:3],
                    "levels_n": len(lv), "levels_on": bool(v["settings"].get("levels")),
                    "coach_error": a.get("error")})
    return out
