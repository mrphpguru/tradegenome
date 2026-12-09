"""Liquidity around a setup (owner 9 Dec 2026: "we must also know from which side liquidity was taken and where the
market is moving … liquidity is important, in depth: analyse, record and display").

From the chart's own liquidity facts (facts/liquidity.py lq-0.2: 1H / 4H swing levels, equal highs / lows pools, PDH /
PDL, each with its lifecycle events taken / sweep / run), as the viewer serves them (rows with confirmed_at_ms and
events[at_ms]). Everything is read as known at the instant t (confirmed and events at or before t, never later):

  above / below   the nearest untaken buy-side level above the price and sell-side level below it
  last_taken      the newest level taken in the last LOOKBACK_MS: its side (buy = highs, sell = lows), what followed
                  (sweep = closed back inside, run = kept going, open = not judged yet) and when
  flow            where that take points: buy-side swept or sell-side run → down; sell-side swept or buy-side run → up
  for a trade     target side: is the nearest level on the target's side before the TP (in the way) or beyond it
                  (a magnet); stop side: is a level just beyond the SL (within NEAR_SL_R of risk) — a sweep target

Facts only: shown on the card, stored with the setup, split on the Strategies page. Never a filter.
"""
from __future__ import annotations

LOOKBACK_MS = 24 * 3_600_000
NEAR_SL_R = 0.5
KINDS = ("liq.level", "liq.pool", "liq.pdh", "liq.pdl")


def name(f: dict) -> str:
    k = f["kind"]
    if k in ("liq.pdh", "liq.pdl"):
        return k[-3:].upper()
    if k == "liq.pool":
        return f"{f['tf']} EQ {'highs' if f['side'] == 'buy_side' else 'lows'}"
    return f"{f['tf']} {'high' if f['side'] == 'buy_side' else 'low'}"


def _events_by(f: dict, t: int) -> list[dict]:
    return [e for e in f.get("events") or [] if e["at_ms"] <= t]


def at(facts: list[dict], t: int, price: float) -> dict:
    """The liquidity picture at t for a price (see the module doc)."""
    above = below = None
    last = None
    for f in facts:
        if f.get("kind") not in KINDS or f.get("confirmed_at_ms", t + 1) > t:
            continue
        ev = _events_by(f, t)
        p = float(f["price"])
        if not ev:  # untaken
            if f["side"] == "buy_side" and p > price and (above is None or p < above["price"]):
                above = {"name": name(f), "price": p, "kind": f["kind"], "tf": f.get("tf")}
            if f["side"] == "sell_side" and p < price and (below is None or p > below["price"]):
                below = {"name": name(f), "price": p, "kind": f["kind"], "tf": f.get("tf")}
            continue
        taken = next((e for e in ev if e["kind"] == "taken"), None)
        if taken and t - taken["at_ms"] <= LOOKBACK_MS and (last is None or taken["at_ms"] > last["at_ms"]):
            after = next((e["kind"] for e in ev if e["kind"] in ("sweep", "run")), "open")
            last = {"side": "buy" if f["side"] == "buy_side" else "sell", "name": name(f), "price": p, "at_ms": taken["at_ms"],
                    "after": after}
    flow = None
    if last and last["after"] in ("sweep", "run"):
        flow = {("buy", "sweep"): "down", ("sell", "run"): "down", ("sell", "sweep"): "up", ("buy", "run"): "up"}[(last["side"], last["after"])]
    return {"above": above, "below": below, "last_taken": last, "flow": flow}


def for_trade(pic: dict, side: str, entry: float, stop: float | None, target: float | None) -> dict:
    """The picture read against a trade: flow with / against, the target side (before / beyond the TP, none), the stop
    side (a level just beyond the SL or clear)."""
    short = side == "short"
    risk = abs(entry - stop) if stop is not None else None
    tp_lv = pic["below"] if short else pic["above"]
    sl_lv = pic["above"] if short else pic["below"]
    flow = pic.get("flow")
    out = {"flow": None if flow is None else ("with" if (flow == "down") == short else "against"),
           "tp": None, "tp_level": tp_lv, "sl": None, "sl_level": sl_lv}
    if tp_lv is not None:
        dist = abs(entry - tp_lv["price"])
        out["tp_dist_r"] = round(dist / risk, 2) if risk else None
        if target is not None:
            out["tp"] = "beyond" if abs(entry - target) <= dist else "before"
        else:
            out["tp"] = "ahead"
    if sl_lv is not None and stop is not None and risk:
        beyond = (sl_lv["price"] - stop) if short else (stop - sl_lv["price"])
        out["sl"] = "near" if 0 <= beyond <= NEAR_SL_R * risk else ("inside" if beyond < 0 else "clear")
        out["sl_dist"] = round(beyond, 4)
    return out


def trade_values(market: str, trades: list[dict], settings: dict | None = None) -> list[dict | None]:
    """For the Strategies page: each trade's liquidity reading at its entry minute, from its market's chart
    (/api/live/liquidity_at). A trade without an entry price gets its entry minute's open from the bar store; a rule
    with a risk-multiple target (EMA5: 1R) gets that target back. None where nothing could be read."""
    import json
    import urllib.request
    from decimal import Decimal

    from bots.tradegenome_sentinel import appmap
    from bots.tradegenome_sentinel.alerts import store
    m = store.MARKETS[market]
    need = [int(t["entry_ms"]) for t in trades if t.get("entry") in (None, "")]
    opens = {}
    if need:
        from datetime import UTC, datetime

        from bots.tradegenome_sentinel.store import instrument_bars
        from bots.tradegenome_sentinel.store.db import connect
        conn = connect()
        try:
            iid = instrument_bars.instrument_id(conn, m.pair)
            with conn.cursor() as c:
                for i in range(0, len(need), 400):
                    part = need[i:i + 400]
                    c.execute("SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', ts_utc) * 1000, open FROM instrument_bars WHERE instrument_id=%s "
                              "AND granularity='m1' AND ts_utc IN (" + ",".join(["%s"] * len(part)) + ")",
                              (iid, *[datetime.fromtimestamp(x / 1000, UTC).strftime("%Y-%m-%d %H:%M:%S") for x in part]))
                    opens.update({int(a): float(b) for a, b in c.fetchall()})
        finally:
            conn.close()
    pts = []
    for t in trades:
        e = float(t["entry"]) if t.get("entry") not in (None, "") else opens.get(int(t["entry_ms"]))
        pts.append(e)
    pics: dict[str, dict] = {}
    q = [f"{int(t['entry_ms'])}:{e}" for t, e in zip(trades, pts) if e is not None]
    for i in range(0, len(q), 200):
        with urllib.request.urlopen(appmap.local_url(m.port, "/api/live/liquidity_at?at=" + ",".join(q[i:i + 200])), timeout=60) as r:
            pics.update(json.loads(r.read().decode("utf-8")).get("at") or {})
    tr_r = Decimal(str((settings or {}).get("target_r") or 0)) if (settings or {}).get("target_mode") == "risk" else None
    out = []
    for t, e in zip(trades, pts):
        pic = pics.get(str(int(t["entry_ms"])))
        if pic is None or e is None or t.get("side") not in ("long", "short"):
            out.append(None)
            continue
        sgn = -1 if t["side"] == "short" else 1
        risk = float(t["risk_pts"]) if t.get("risk_pts") else None
        stop = float(t["stop"]) if t.get("stop") not in (None, "") else (e - sgn * risk if risk else None)
        tp = float(t["target"]) if t.get("target") not in (None, "") else (e + sgn * risk * float(tr_r) if risk and tr_r else None)
        tr = for_trade(pic, t["side"], e, stop, tp)
        last = pic.get("last_taken") or {}
        out.append({"flow": tr["flow"] or "none", "tp": tr["tp"] or "none", "sl": tr["sl"] or "none",
                    "last": f"{last.get('side', 'none')}-{last.get('after', 'none')}"})
    return out


def _p(v: float, dp: int) -> str:
    return f"{v:,.{dp}f}"


def lines(pic: dict, tr: dict, side: str, entry: float, dp: int = 2) -> list[str]:
    """The card's liquidity lines, each with ✅ / ❌ / ⚪ against the trade."""
    word = "sell" if side == "short" else "buy"
    out = []
    lt = pic.get("last_taken")
    if lt:
        from bots.tradegenome_sentinel.alerts.cards import hm
        what = {"sweep": "swept back", "run": "broke and ran", "open": "taken, not judged yet"}[lt["after"]]
        head = {"down": "heading down", "up": "heading up"}.get(pic.get("flow") or "", "")
        icon = {"with": "✅", "against": "❌"}.get(tr.get("flow") or "", "⚪")
        out.append(f"{icon} Last taken: {lt['side']}-side {lt['name']} {_p(lt['price'], dp)} at {hm(lt['at_ms'])} · {what}"
                   + (f" → {head} · {tr['flow']} the {word}" if head else ""))
    else:
        out.append("⚪ Last taken: no level taken in the last 24 h")
    lv = tr.get("tp_level")
    arrow = "↓" if side == "short" else "↑"
    if lv:
        dist = abs(entry - lv["price"])
        state = {"beyond": ("✅", "beyond the TP"), "before": ("❌", "before the TP (in the way)"), "ahead": ("✅", "ahead (no TP)")}[tr["tp"]]
        out.append(f"{state[0]} Next liquidity {arrow}: {lv['name']} {_p(lv['price'], dp)} · {dist:.{dp}f} pts · {state[1]}")
    else:
        out.append(f"⚪ Next liquidity {arrow}: none untaken")
    sl = tr.get("sl_level")
    if sl and tr.get("sl") == "near":
        out.append(f"❌ Liquidity {'↑' if side == 'short' else '↓'} near SL: {sl['name']} {_p(sl['price'], dp)} · {abs(tr['sl_dist']):.{dp}f} pts beyond the SL")
    elif sl and tr.get("sl") == "inside":
        out.append(f"⚪ Liquidity {'↑' if side == 'short' else '↓'} before the SL: {sl['name']} {_p(sl['price'], dp)}")
    elif sl:
        out.append(f"✅ Stop side clear: nearest {sl['name']} {_p(sl['price'], dp)} well beyond the SL")
    return out
