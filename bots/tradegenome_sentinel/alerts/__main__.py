"""Sentinel alerts (34_ALERTS.md). Read-only market data, no orders.

  python -m bots.tradegenome_sentinel.alerts                 the loop (supervisor job "alerts"): every 10 s, both markets
  python -m bots.tradegenome_sentinel.alerts test [xau|natgas]   one test alert through every channel
  python -m bots.tradegenome_sentinel.alerts telegram-setup  finds your chat id (message the bot first), saves it, tests
  python -m bots.tradegenome_sentinel.alerts notify <xau|natgas|system> <title> <text>   a health alert (supervisor)
"""
from __future__ import annotations

import json
import os
import secrets
import urllib.parse
import sys
import time
import traceback
from datetime import UTC, datetime, timedelta, timezone
from decimal import Decimal
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel import appmap  # noqa: E402
from bots.tradegenome_sentinel.alerts import asiabo, asiafvg, cards, ema5, emabuy, engine, newsbr, ngfvg, notify, rsi5232, rsi5232_live, store, strategy_news, trend200  # noqa: E402
from bots.tradegenome_sentinel.data.sessions import closed  # noqa: E402
from bots.tradegenome_sentinel.decisions import core as decisions  # noqa: E402

POLL_SECONDS = 10
WINDOW = timedelta(minutes=15)  # candles fetched per pass (covers a missed pass or two)
SYSTEM = store.Market("system", "SENTINEL", "", 8766, 2)


def log(*a) -> None:
    try:  # a log file opened in the Windows code page cannot take ▲ / ↑: never let logging break an alert pass
        print(datetime.now(UTC).isoformat(timespec="seconds"), *a, flush=True)
    except UnicodeEncodeError:
        line = " ".join(str(x) for x in (datetime.now(UTC).isoformat(timespec="seconds"), *a))
        print(line.encode("ascii", "backslashreplace").decode("ascii"), flush=True)


TF_MS = {"1M": 60_000, "3M": 180_000, "5M": 300_000, "15M": 900_000}


def mark(m: store.Market, at_ms: int, tf: str | None = None, levels=(), names=(), from_ms: int | None = None, to_ms: int | None = None) -> dict:
    """Where the alert happened, for "show": the candle that opened at `at_ms` (on `tf`, else the page's timeframe) and
    the price levels to draw, each with its name (Entry, SL, Target, …; owner 18 Nov: a line must say what it is). The
    link opens the Live chart in Trading view with that mark (the page's ?show=), never a day rebuild. `from_ms`: the
    candle the levels belong to (owner 1 Dec: entry / SL / target lines start at the setup, not across the whole chart)."""
    t = datetime.fromtimestamp(at_ms / 1000, UTC)
    pairs = [(str(x), n) for x, n in zip(levels, [*names, *[None] * len(levels)]) if x is not None]
    lv, nm = [x for x, _ in pairs], [n or "" for _, n in pairs]
    url = (appmap.local_url(m.port, "/") + f"?mode=live&view=trading&show={t.isoformat().replace('+00:00', 'Z')}" + (f"&tf={tf}" if tf else "")
           + (f"&levels={','.join(lv)}" if lv else "") + (f"&names={urllib.parse.quote(','.join(nm))}" if any(nm) else "")
           + (f"&from={datetime.fromtimestamp(from_ms / 1000, UTC).isoformat().replace('+00:00', 'Z')}" if from_ms else "")
           + (f"&to={datetime.fromtimestamp(to_ms / 1000, UTC).isoformat().replace('+00:00', 'Z')}" if to_ms else ""))
    return ({"url": url, "at_ms": at_ms, "tf": tf, "levels": lv, "level_names": nm} | ({"levels_from_ms": from_ms} if from_ms else {})
            | ({"levels_to_ms": to_ms} if to_ms else {}))


def fire(m: store.Market, kind: str, title: str, text: str, url: str, root: Path, push: bool = True,
         settings: dict | None = None, now: datetime | None = None, where: dict | None = None, card: dict | None = None,
         brief: dict | None = None, **ids) -> dict:
    """Record one alert and push it through the switched-on channels. Not pushed (recorded, listed on the page): a
    late setup, while alerts are paused, or with both channels off. `settings` None = every channel (health).
    `where` (mark()) = the candle and levels the page marks on "show"; its link replaces `url`.
    `card` = a strategy step under the card rule (alerts/cards.py, 86_ALERT_CARDS.md): one Telegram card per setup,
    edited at each step, with the step as a reply under it; silent before the setup is ready."""
    bias = setup_bias(m, kind, title, card, ids, now, brief) if card and card.get("ready") else None
    if bias is not None:  # doc 106: every setup carries the bias of its moment; the grade where its cell has a recipe
        ids = {**ids, "bias": {k: v for k, v in bias.items() if k not in ("line", "grade")}, "grade": bias["grade"]}
        if brief:  # the short card (owner 9 Dec 2026): the long text stays on the record for the page and the story
            ids["detail"] = text
            liq_lines = (bias.get("liquidity") or {}).get("lines") or []
            text = cards.brief_text(m.label, {**brief, "side": bias.get("side") or brief.get("side"),
                                              "context": list(brief.get("context") or []) + liq_lines}, bias["grade"], bias["line"], now)
        else:
            text = f"{text}\n{bias['line']}"
    if where:
        url = where["url"]
        ids = {"at_ms": where["at_ms"], "tf": where["tf"], "levels": where["levels"], "level_names": where.get("level_names") or [],
               **{k: where[k] for k in ("levels_from_ms", "levels_to_ms") if where.get(k)}, **ids}
    row = {"id": f"{kind}-{int(time.time() * 1000)}-{secrets.token_hex(2)}", "kind": kind, "at_utc": store.now_iso(),
           "title": title, "text": text, "url": url, **ids}
    # Left and Took it under a trade the trader could place (decisions/, 60_TRADE_DECISIONS.md)
    buttons = decisions.keyboard(row["id"]) if decisions.asks(row) else None
    # Telegram and pop-ups on the trader's devices (Ubuntu: no desktop notification)
    every = ("push", "telegram")
    channels = every if settings is None else tuple(ch for ch in every if settings.get(ch, True))
    skip = None
    if not push:
        skip = "late"
    elif settings is not None and store.snoozed(settings, now or datetime.now(UTC)):
        skip = "paused"
    elif not channels:
        skip = "channels off"
    show = story_url(card["id"], url, where.get("at_ms")) if card and where else url  # a strategy step opens its story on that step (doc 102)
    linked = bool(where or (card and url and kind == "irpaper"))  # an MCX rule has no chart: its card opens the Story page
    tg_buttons = notify.with_show(buttons, notify.phone_url(show)) if linked else buttons
    if card:
        spec = {**card, **({"ask_row": row["id"]} if buttons else {})}
        out = cards.post(m.key, root, spec, row, title, text, tg_buttons, skip is None, channels, notify,
                         card_buttons=lambda c: card_keyboard(c, show if linked else None), push_url=show)
        row["card"] = card["id"]
        row["step"] = {"name": card.get("step"), "ready": bool(card.get("ready")), "after": bool(card.get("after")),
                       "end": card.get("end"), "head": card.get("head")}  # contracts/setup_step.schema.json (doc 96 W2b)
        row["notified"] = {**out, "skipped": skip} if skip else out
    elif skip:
        row["notified"] = {"skipped": skip}
    else:
        row["notified"] = notify.send(title, text, url, channels, buttons=tg_buttons, bot="ops" if kind == "health" else "trade")
    if buttons and row["notified"].get("telegram") == "sent":  # counted as asked only when the buttons reached the phone
        row["ask"] = True
    store.record(m, row, root)
    log("ALERT", m.key, text, row["notified"])
    return row


BIAS_KINDS = ("ema5", "emabuy", "trend200", "ngfvg", "asiabo", "newsbr", "asiafvg", "rsi5232")  # every strategy's setup (doc 106)


def setup_bias(m: store.Market, kind: str, title: str, card: dict, ids: dict, now: datetime | None, brief: dict | None = None) -> dict | None:
    """The bias when a strategy's setup card goes out (its ready step): the chart's own labels (/api/live/bias), the
    cell's grade (config/setup_grades.json), saved in setup_biases once per setup. A read or write failure leaves
    "Bias: not known"; the alert never waits more than BIAS_TIMEOUT_S."""
    from bots.tradegenome_sentinel.context import bias_record, setup_grade
    from bots.tradegenome_sentinel.decisions import core as decisions
    if kind not in BIAS_KINDS:
        return None
    side = SIDE_WORD.get(str((brief or {}).get("side") or "").lower()) or ("short" if " SELL" in title else "long" if " BUY" in title else None)
    key = ids.get(decisions.KEYS.get(kind, ""), card.get("id"))
    at_ms = int((now or datetime.now(UTC)).timestamp() * 1000)
    snap = None
    try:
        from bots.tradegenome_sentinel.status import bias as tg_bias
        view = tg_bias.fetch(m.port, timeout=BIAS_TIMEOUT_S)
        if view.get("status") == "ready":
            snap = bias_record.snapshot(view["rows"])
    except Exception as e:  # noqa: BLE001
        log("BIAS", m.key, f"read failed: {type(e).__name__}: {e}"[:200])
    stop_pts = None
    try:
        stop_pts = abs(float(brief["entry"]) - float(brief["stop"])) if brief and brief.get("entry") is not None and brief.get("stop") is not None else None
    except (TypeError, ValueError):
        pass
    liq = setup_liquidity(m, side, at_ms, brief)
    g = setup_grade.grade(kind, m.key, side, at_ms, stop_pts, snap, liq, (brief or {}).get("ema200"))
    out = {"line": bias_record.line(snap, side), "side": side, "relation": bias_record.relation(side, snap) if snap else None, "liquidity": liq,
           "grade": g, **(snap or {"bias": None})}
    if snap is not None:
        try:
            from bots.tradegenome_sentinel.store import instrument_bars
            from bots.tradegenome_sentinel.store.db import connect
            conn = connect()
            try:
                bias_record.save_setup(conn, kind, instrument_bars.instrument_id(conn, m.pair), str(key), at_ms, side, snap, "live",
                                       grade=(g or {}).get("grade"), liq=(liq or {}).get("trade"))
            finally:
                conn.close()
        except Exception as e:  # noqa: BLE001 - the card still carries it
            log("BIAS", m.key, f"not stored: {type(e).__name__}: {e}"[:200])
    return out


BIAS_TIMEOUT_S = 3
SIDE_WORD = {"long": "long", "buy": "long", "short": "short", "sell": "short"}  # FVG says buy / sell, the others long / short


def setup_liquidity(m: store.Market, side: str | None, at_ms: int, brief: dict | None) -> dict | None:
    """Owner 9 Dec 2026 ("liquidity is important, in depth"): the chart's liquidity picture at the setup
    (/api/live/liquidity_at, context/liquidity_context.py) read against its entry, SL and TP, and the card's lines."""
    from bots.tradegenome_sentinel.context import liquidity_context as lq
    if not brief or brief.get("entry") is None or side not in ("long", "short"):
        return None
    try:
        import json as _json
        import urllib.request
        e = float(brief["entry"])
        with urllib.request.urlopen(appmap.local_url(m.port, f"/api/live/liquidity_at?at={at_ms}:{e}"), timeout=BIAS_TIMEOUT_S) as r:
            pic = _json.loads(r.read().decode("utf-8"))["at"][str(at_ms)]
        stop = float(brief["stop"]) if brief.get("stop") is not None else None
        tp = float(brief["target"]) if brief.get("target") is not None else None
        tr = lq.for_trade(pic, side, e, stop, tp)
        last = pic.get("last_taken") or {}
        return {"trade": {"flow": tr["flow"], "tp": tr["tp"], "sl": tr["sl"], "last": f"{last.get('side', 'none')}-{last.get('after', 'none')}"},
                "lines": lq.lines(pic, tr, side, e, int(brief.get("dp", 2)))}
    except Exception as e:  # noqa: BLE001 - the card goes out without it
        log("LIQ", m.key, f"read failed: {type(e).__name__}: {e}"[:200])
        return None


def ema200_card_line(tag: dict | None, side: str) -> str:
    """The 15M EMA200 on the card, read against the trade (owner 9 Dec 2026: "I do not want to read word by word")."""
    if not tag:
        return "❔ 15M EMA200: not enough candles recorded"
    with_ = (tag["side"] == "below") == (side == "short")
    dist = f" · {abs(tag['dist_atr']):.2f} ATR" if tag.get("dist_atr") is not None else ""
    return (f"{'✅' if with_ else '❌'} Price {tag['side']} 15M EMA200 {tag['ema200']:.2f}{dist} · "
            f"{'with' if with_ else 'against'} the {'sell' if side == 'short' else 'buy'}")


def card_keyboard(c: dict, url: str | None) -> dict | None:
    return cards.keyboard(c, url, notify)


story_url = cards.story_url  # one helper for the loop, the Alerts page and the tests


STORY_KINDS = cards.STORY_KINDS  # strategies whose engine tells its trade's story; the others follow


def open_trades(market_key: str, now: datetime) -> list[dict]:
    """The trader's open journal trades of this market (viewer/journal.py: verified UTC times, read-only)."""
    from bots.tradegenome_sentinel.viewer import journal
    return [t for t in journal.trades_between(market_key, now - timedelta(minutes=1), now + timedelta(minutes=1))
            if t.get("status") == "open"]


def pass_trades(m: store.Market, state: dict, s: dict, now: datetime, cs: list[engine.Candle] | None,
                trades: list[dict], root: Path) -> None:
    """Open-trade alerts: each event once per trade and level; the watched list goes to state for the page."""
    sent = set(state.get("trade_events") or [])
    rows = []
    last = cs[-1].close if cs else None
    levels = lot_levels(state.get("_lot_view"))
    for t in trades:
        if t.get("key") in levels:  # a lot: its current SL / TP orders
            t = {**t, "stop": levels[t["key"]][0], "target": levels[t["key"]][1]}
        pos = engine.position(t)
        if pos is None:
            continue
        rows.append({**engine.watch_row(pos, last, m.dp), "journal_url": t.get("journal_url")})
        if not cs:
            continue
        for ev in engine.trade_events(pos, cs, s, sent):
            state["trade_events"] = sorted(sent)  # before sending: a failure later never re-sends this one
            fire(m, "trade", f"TradeGenome · {m.label} {'LONG' if pos.long else 'SHORT'} · trade #{pos.id}", engine.trade_text(m.label, pos, ev, m.dp),
                 None, root, settings=s, now=now, where=mark(m, ev["candle"].open_ms, None, [ev["level"]]),
                 trade_id=pos.id, event=ev["event"])
    open_ids = {f"{r['id']}|" for r in rows}
    state["trade_events"] = sorted(k for k in sent if any(k.startswith(p) for p in open_ids))  # closed trades: dropped
    state["trades_watch"] = rows


def lot_view(m: store.Market) -> dict | None:
    """This market's lots as the account-sync job last wrote them (38_COINDCX_LOTS.md), or None when missing or stale."""
    from bots.tradegenome_sentinel.account import live as account_live
    from bots.tradegenome_sentinel.account import wallets
    views, stale = account_live.lot_views()
    if stale:
        return None
    found = [views[b] for b in wallets.books(m.pair) if b in views]  # every wallet's lots (65_TWO_WALLETS.md)
    if not found:
        return None
    return {**found[0], "lots": [lot for v in found for lot in v.get("lots") or []]}


def lot_levels(lv: dict | None) -> dict[str, tuple[str | None, str | None]]:
    """journal trade key → the lot's current stop / target: its CoinDCX orders, else what was typed on the page. The
    journal keeps the first stop (the plan R is measured against); alerts follow where the orders are now."""
    out = {}
    for r in (lv or {}).get("lots") or []:
        man = r.get("manual") or {}
        out[r["key"]] = ((r.get("sl") or {}).get("level") or man.get("stop"), (r.get("tp") or {}).get("level") or man.get("target"))
    return out


LOT_ALERT_LEVELS = ("danger", "warn")  # "info" (an order matching no lot) stays on the page only


def pass_lots(m: store.Market, state: dict, s: dict, now: datetime, lv: dict | None, root: Path) -> None:
    """Account checks (an order left over from a closed lot, orders closing more than is held, a lot with no stop, a
    position-level TP / SL over several lots): each once, while it lasts; it can fire again after it was fixed."""
    if lv is None:
        return
    seen = set(state.get("lot_warnings") or [])
    now_keys = set()
    for w in lv.get("warnings") or []:
        if w.get("level") not in LOT_ALERT_LEVELS:
            continue
        now_keys.add(w["key"])
        if w["key"] in seen:
            continue
        seen.add(w["key"])
        state["lot_warnings"] = sorted(seen)  # before sending: a failure later never re-sends this one
        fire(m, "account", f"TradeGenome · {m.label} {'⚠ ' if w['level'] == 'danger' else ''}CoinDCX orders",
             f"{m.label} · {w['text']}", appmap.local_url(m.port, "/?mode=live"), root, settings=s, now=now, warning=w["key"])
    state["lot_warnings"] = sorted(seen & now_keys)


def initial_state(m: store.Market) -> dict:
    return {"alerts": {}}


def key_levels(m: store.Market) -> list[dict]:
    """The live chart's untouched key levels, from this market's viewer (GET /api/alerts/levels)."""
    import json
    import urllib.request
    with urllib.request.urlopen(appmap.local_url(m.port, "/api/alerts/levels"), timeout=10) as r:
        return json.loads(r.read().decode("utf-8"))["levels"]


def pass_levels(m: store.Market, state: dict, s: dict, now: datetime, cs: list[engine.Candle], levels: list[dict],
                root: Path) -> None:
    """One alert per untouched key level when price comes within level_near of it (the last few minutes' candles only;
    never on a candle that traded beyond it, which is a take, not "before")."""
    sent = set(state.get("levels_sent") or [])
    near = Decimal(s["level_near"])
    recent = [c for c in cs if c.open_ms >= int(now.timestamp() * 1000) - 3 * 60_000]
    for lv in levels:
        if lv["id"] in sent:
            continue
        for c in recent:
            p = engine.level_near(lv, c, near) if c.open_ms >= lv["confirmed_at_ms"] else None
            if p is None:
                continue
            # levels at the same price and side (e.g. a PDL that is also a 4H level): one alert naming them all
            same = [x for x in levels if x["side"] == lv["side"] and Decimal(x["price"]) == Decimal(lv["price"])]
            sent.update(x["id"] for x in same)
            state["levels_sent"] = sorted(sent)  # before sending: never twice
            fire(m, "level", f"TradeGenome · {m.label} key level", engine.level_text(m.label, same, p, c, m.dp), None, root,
                 settings=s, now=now, where=mark(m, c.open_ms, None, [lv["price"]]), level_id=lv["id"])
            break
    untouched = {lv["id"] for lv in levels}
    state["levels_sent"] = sorted(k for k in sent if k in untouched)  # taken / expired levels leave the list for good


EMA5_LATE = timedelta(minutes=3)  # an EMA5 candle seen later than this after its close is recorded, not pushed


def ema200_tag(m: store.Market, now: datetime, ms: int) -> dict | None:
    """The 15M EMA 200 side for an EMA5 setup (a recorded fact for the forward split, never a filter). A failure to
    read the recordings leaves the setup untagged; it never stops the setup's message."""
    try:
        return ema5.ema200_side(ema5.recent_minutes(now, days=ema5.EMA200_DAYS, root=m.live_dir), ms)
    except Exception as e:
        log(f"EMA5 EMA200 tag failed: {type(e).__name__}: {e}"[:200], m.key)
        return None


def pass_ema5(m: store.Market, state: dict, s: dict, now: datetime, root: Path, minutes=None) -> None:
    """EMA5 live signals (alerts/ema5.py): a heads-up when a return candle closes, "setup ready" when its confirm
    candle closes, then the trade followed on 1M until its stop or target (the live test's score). Each message once
    (state ema5.sent); setups older than EMA5_LATE (loop restarted, recorder behind) are recorded, never pushed."""
    es, st = s["ema5"], state.setdefault("ema5", {"sent": [], "trades": []})
    minutes = ema5.recent_minutes(now, root=m.live_dir) if minutes is None else minutes
    now_ms = int(now.timestamp() * 1000)
    trades = list(st.get("trades") or [])
    for i, tr in enumerate(trades):
        if tr["status"] not in ("waiting", "open"):
            continue
        trades[i] = tr = ema5.step_trade(tr, minutes)
        st["trades"] = trades  # before sending: a closed trade is never reported twice
        if tr["status"] in ("win", "loss"):
            fire(m, "ema5", f"TradeGenome · {m.label} {ema5.word(tr['side'])} · EMA5 result",
                 ema5.result_text(m.label, tr, ema5.score(trades, m.key), ema5.ema200_split(trades, m.key)),
                 None, root, settings=s, now=now, where=mark(m, tr["exit_ms"], "1M", [tr["entry"], tr["exit"]], ["Entry", "Exit"]),
                 ema5_key=tr["key"], event="result", result=decisions.result_of_trade(tr),
                 card=ema5_card(m, tr, "Result", after=True, end="done"),
                 **({"ema200": tr["ema200"]} if "ema200" in tr else {}))
        elif tr["status"] == "void":
            fire(m, "ema5", f"TradeGenome · {m.label} {ema5.word(tr['side'])} · EMA5 void", ema5.void_text(m.label, tr), None, root, settings=s,
                 now=now, where=mark(m, tr["entry_ms"], "1M", [tr["entry"]], ["Entry"]), ema5_key=tr["key"], event="void",
                 card=ema5_card(m, tr, "Void · no trade", after=True, end="done"))
    st["trades"] = trades[-200:]
    near_trades = list(st.get("near") or [])
    for i, tr in enumerate(near_trades):  # each near miss followed as if taken; its result goes on its card (86_ALERT_CARDS.md)
        if tr["status"] not in ("waiting", "open"):
            continue
        near_trades[i] = tr = ema5.step_trade(tr, minutes)
        st["near"] = near_trades
        if tr["status"] in ("win", "loss", "void") and tr.get("card"):
            fire(m, "ema5_near", f"TradeGenome · {m.label} EMA5 near miss result", ema5.near_result_text(m.label, tr), None, root,
                 settings=s, now=now, where=mark(m, tr.get("exit_ms") or tr["entry_ms"], "1M", [tr["entry"], tr.get("exit") or tr["entry"]], ["Entry", "Exit"]),
                 event="near_result", card={"id": tr["card"], "head": tr.get("card_head", ""), "step": "Result (recorded only)", "after": True, "end": "done"})
    st["near"] = near_trades
    if not es["on"]:
        st["status"] = {"state": "off"}
        return
    newest = max(minutes) if minutes else None
    if newest is not None and newest == st.get("newest_minute") and st.get("status", {}).get("state") != "off":
        return  # no new minute since the last pass
    st["newest_minute"] = newest
    m3 = ema5.m3_candles(minutes)
    em = ema5.ema(m3)
    failed: list[dict] = []
    ready, pending, status = ema5.scan(m3, em, es, failed=failed)
    st["status"] = status
    sent = set(st.get("sent") or [])
    first = not st.get("started")
    for r in ready:
        k = "R|" + ema5.key(r)
        if k in sent:
            continue
        sent.add(k)
        st["sent"] = sorted(sent)  # before sending: never twice
        if first or not ema5.side_on(es, r["side"]):
            continue
        fresh = now_ms - (r["conf_ms"] + ema5.STEP) <= EMA5_LATE.total_seconds() * 1000
        overlap = any(t["status"] in ("waiting", "open") and not t["overlap"] for t in st["trades"])
        tag = ema200_tag(m, now, r["entry_ms"])
        tr0 = ema5.open_trade(r, es, overlap, m.key)
        if fresh:
            st["trades"] = [*st["trades"], tr0 | {"ema200": tag}][-200:]
        lv = ema5.levels(tr0, r["conf_close"])
        fire(m, "ema5", f"TradeGenome · {m.label} {ema5.word(r['side'])} · EMA5 setup", ema5.ready_text(m.label, r, es, overlap, tag),
             None, root, push=fresh, settings=s, now=now, where=mark(m, r["conf_ms"], "3M", [str(r["conf_close"])], ["Confirm close"]),
             ema5_key=ema5.key(r), event="ready", ema200=tag, card=ema5_card(m, r, "Setup ready", ready=True),
             brief={"side": r["side"], "name": "EMA5", "entry": r["conf_close"], "approx": True, "dp": m.dp,
                    "stop": lv[0] if lv else None, "target": lv[1] if lv else None, "entry_note": f"market, at the {ema5.hm(r['entry_ms'])} open",
                    "context": [ema200_card_line(tag, r["side"])] if tag is not None else [], "ema200": tag,
                    "exit": "Sentinel places the SL on CoinDCX at once; the trade ends at the TP or the SL, nothing else."
                    if lv else "The SL is not beyond the entry: void, no trade."})
    if pending and es["heads_up"] and ema5.side_on(es, pending["side"]):
        k = "H|" + ema5.key(pending)
        if k not in sent:
            sent.add(k)
            st["sent"] = sorted(sent)
            if not first:
                fresh = now_ms - (pending["ret_ms"] + ema5.STEP) <= EMA5_LATE.total_seconds() * 1000
                fire(m, "ema5", f"TradeGenome · {m.label} {ema5.word(pending['side'])} · EMA5 forming",
                     ema5.heads_text(m.label, pending), None, root, push=fresh, settings=s, now=now,
                     where=mark(m, pending["ret_ms"], "3M", [str(pending["need"])], ["Ready if close"]), ema5_key=ema5.key(pending), event="heads_up",
                     card=ema5_card(m, pending, "Forming"))
    for f in failed:  # a forming setup whose confirm did not come: its card ends (silent; deleted after the day)
        k = "X|" + ema5.key(f)
        if k in sent or "H|" + ema5.key(f) not in sent or "R|" + ema5.key(f) in sent:
            continue
        sent.add(k)
        st["sent"] = sorted(sent)
        fire(m, "ema5", f"TradeGenome · {m.label} {ema5.word(f['side'])} · EMA5 not confirmed", ema5.failed_text(m.label, f), None, root,
             settings=s, now=now, where=mark(m, f["conf_ms"], "3M", [str(f["need"])], ["Needed"]), ema5_key=ema5.key(f), event="not_confirmed",
             card=ema5_card(m, f, "Not confirmed · ended", end="ended"))
    if es["near_miss"]:
        pass_near(m, st, es, s, m3, em, status, ready, sent, first, now, now_ms, root)
    st["sent"] = sorted(sent)[-500:]
    st["started"] = True


def pass_near(m, st, es, s, m3, em, status, ready, sent, first, now, now_ms, root) -> None:
    """Near misses (alerts/ema5.py near_view): kind "ema5_near", so they stay out of the live test, its score and the chart's
    EMA5 marks. Each message once; old ones are recorded, never pushed; a would-be trade's result is recorded with no message."""
    nfailed: list[dict] = []
    gap, forming, would, nst = ema5.near_view(m3, em, es, status, ready, failed=nfailed)
    open_cards = st.setdefault("near_cards", {})  # card id -> the stage it reached: gap / forming / ready / ended
    late = EMA5_LATE.total_seconds() * 1000
    first = first or not st.get("near_started")  # switched on: what is already in the recording is not news
    st["near_started"] = True
    if gap and es["near_gaps"]:
        k = f"N|{gap['side']}|{gap['at_ms']}"
        if k not in sent:
            sent.add(k)
            st["sent"] = sorted(sent)
            if not first:
                cid = near_card_id(gap["side"], gap["at_ms"])
                open_cards[cid] = "gap"
                fire(m, "ema5_near", f"TradeGenome · {m.label} EMA5 small gap", ema5.near_gap_text(m.label, gap, es), None, root,
                     push=now_ms - (gap["at_ms"] + ema5.STEP) <= late, settings=s, now=now, where=mark(m, gap["at_ms"], "3M", [str(gap["level"])], ["Gap candle"]), event="near_gap", story=gap["story"],
                     card=near_card(m, gap["side"], gap["at_ms"], "Step 1 of 3 · small gap"))
    if forming:
        k = "F|" + ema5.key(forming)
        if k not in sent:
            sent.add(k)
            st["sent"] = sorted(sent)
            if not first:
                open_cards[near_card_id(forming["side"], forming["gap_ms"])] = "forming"
                fire(m, "ema5_near", f"TradeGenome · {m.label} EMA5 near miss forming", ema5.near_forming_text(m.label, forming, es), None, root,
                     push=now_ms - (forming["ret_ms"] + ema5.STEP) <= late, settings=s, now=now, where=mark(m, forming["ret_ms"], "3M", [str(forming["need"])], ["Ready if close"]), event="near_forming", story=forming["story"],
                     card=near_card(m, forming["side"], forming["gap_ms"], "Step 2 of 3 · return candle"))
    for r in would:
        k = "Q|" + ema5.key(r)
        if k in sent:
            continue
        sent.add(k)
        st["sent"] = sorted(sent)
        if first:
            continue
        fresh = now_ms - (r["conf_ms"] + ema5.STEP) <= late
        cid = near_card_id(r["side"], r["gap_ms"])
        open_cards[cid] = "ready"
        spec = near_card(m, r["side"], r["gap_ms"], "Step 3 of 3 · near miss (would be ready)", ready=True)
        if fresh:
            busy = any(t["status"] in ("waiting", "open") and not t["overlap"] for t in st.get("near") or [])
            st["near"] = [*(st.get("near") or []), ema5.open_trade(r, es, busy, m.key) | {"card": cid, "card_head": spec["head"]}][-200:]
        fire(m, "ema5_near", f"TradeGenome · {m.label} EMA5 near miss", ema5.near_ready_text(m.label, r, es), None, root, push=fresh,
             settings=s, now=now, where=mark(m, r["conf_ms"], "3M", [str(r["conf_close"])], ["Confirm close"]), event="near_ready", story=r["story"],
             card=spec)
    # near misses that stopped before step 3: their cards end (silent; deleted after the day)
    for f in nfailed:
        cid = near_card_id(f["side"], f["gap_ms"])
        if open_cards.get(cid) in ("gap", "forming"):
            open_cards[cid] = "ended"
            fire(m, "ema5_near", f"TradeGenome · {m.label} EMA5 near miss ended", ema5.near_ended_text(m.label,
                 f"The {ema5.hm(f['conf_ms'])} candle closed {f['conf_close']:.2f}, needed {'≤' if f['side'] == 'short' else '≥'} {f['need']:.2f}: not confirmed"),
                 None, root, settings=s, now=now, where=mark(m, f["conf_ms"], "3M", [str(f["need"])], ["Needed"]), event="near_ended",
                 card=near_card(m, f["side"], f["gap_ms"], "Ended · not confirmed", end="ended"))
    alive = nst.get("state") in ("armed", "confirm")
    for cid, stage in list(open_cards.items()):
        if stage != "gap":
            if stage in ("ended", "ready"):
                open_cards.pop(cid, None)  # ready: its result is followed on the near trade
            continue
        side, at = cid.split("|")[1], int(cid.split("|")[2])
        if alive and nst.get("side") == side and int(nst.get("since_ms") or 0) == at:
            continue
        if forming and near_card_id(forming["side"], forming["gap_ms"]) == cid:
            continue
        open_cards[cid] = "ended"
        fire(m, "ema5_near", f"TradeGenome · {m.label} EMA5 near miss ended", ema5.near_ended_text(m.label,
             "The gap chain ended without a return candle (cancelled, or the price touched the EMA again)"), None, root,
             settings=s, now=now, where=mark(m, int(nst.get("newest_ms") or at), "3M", [], []), event="near_ended",
             card=near_card(m, side, at, "Ended · no return candle", end="ended"))


def ema5_card(m: store.Market, x: dict, step: str, ready: bool = False, after: bool = False, end: str | None = None) -> dict:
    """An EMA5 setup's card step (alerts/cards.py): one card per return candle, from forming to its result."""
    return {"id": f"ema5|{ema5.key(x) if 'ret_ms' in x else x['key']}", "head": ema5.card_head(m.label, x["side"], x["ret_ms"]),
            "step": step, "ready": ready, "after": after, "end": end}


def emabuy_card(m: store.Market, x: dict, step: str, ready: bool = False, after: bool = False, end: str | None = None) -> dict:
    return {"id": f"emabuy|{emabuy.key(x) if 'ret_ms' in x else x['key']}",
            "head": f"🟢 {m.label} · {emabuy.NAME} · BUY · return candle {cards.hm(x['ret_ms'])}", "step": step, "ready": ready,
            "after": after, "end": end}


NGFVG_STEPS = {"setup": "PENDING · place the limit", "place": "PENDING · place the limit now", "gas report": "Report window · pull the limit",
               "crude report": "Report window · pull the limit", "limit back": "Place the limit back", "filled": "ENTERED · in the trade",
               "result": "Result", "cancelled": "Cancel the limit · not filled", "no trade": "No trade", "skipped": "Skipped",
               "void": "VOID · target reached first, cancel the limit"}
TREND200_STEPS = {"ready": "Setup ready", "no trade": "No trade", "filled": "In the trade", "1R": "+1R · SL to entry + 1",
                  "2R": "+2R · 1R locked", "3R": "+3R · 2R locked", "result": "Result"}


def near_card_id(side: str, gap_ms: int) -> str:
    return f"ema5_near|{side}|{int(gap_ms)}"


def near_card(m: store.Market, side: str, gap_ms: int, step: str, ready: bool = False, end: str | None = None) -> dict:
    """A near miss's card step: one card per gap chain (its first gap candle), from the small gap to the result."""
    return {"id": near_card_id(side, gap_ms), "head": ema5.card_head(m.label, side, gap_ms, near=True), "step": step,
            "ready": ready, "end": end}


EMABUY_LATE = timedelta(minutes=5)  # an EMA buy 15M candle seen later than this after its close is recorded, not pushed
EMABUY_DAYS = 7  # UTC days of recorded minutes read: EMA 34 on 15M candles settles over a few days


def pass_emabuy(m: store.Market, state: dict, s: dict, now: datetime, root: Path, minutes=None) -> None:
    """EMA buy 15M live signals (alerts/emabuy.py): a heads-up when a buy return candle closes, "setup ready" when its
    confirm candle closes, then the buy followed on 1M: skip / void at the entry, "1R reached" when the stop moves to
    the entry, the result at the exit. Each message once (state emabuy.sent); setups older than EMABUY_LATE are
    recorded, never pushed."""
    es, st = s["emabuy"], state.setdefault("emabuy", {"sent": [], "trades": []})
    minutes = ema5.recent_minutes(now, days=EMABUY_DAYS, root=m.live_dir) if minutes is None else minutes
    now_ms = int(now.timestamp() * 1000)
    bars = emabuy.candles(minutes)
    lows = emabuy.trail_lows(bars)
    trades = list(st.get("trades") or [])
    for i, tr in enumerate(trades):
        if tr["status"] not in ("waiting", "open"):
            continue
        was_armed = tr.get("armed_ms")
        trades[i] = tr = emabuy.step_trade(tr, minutes, lows)
        st["trades"] = trades  # before sending: a change is never reported twice
        title = f"TradeGenome · {m.label} BUY · {emabuy.NAME}"
        if tr["status"] in ("win", "loss"):
            fire(m, "emabuy", f"{title} result", emabuy.result_text(m.label, tr, emabuy.score(trades)), None, root, settings=s,
                 now=now, where=mark(m, tr["exit_ms"], "1M", [tr["entry"], tr["exit"]], ["Entry", "Exit"]), emabuy_key=tr["key"], event="result", result=decisions.result_of_trade(tr),
                 card=emabuy_card(m, tr, "Result", after=True, end="done"))
        elif tr["status"] == "void":
            fire(m, "emabuy", f"{title} void", emabuy.void_text(m.label, tr), None, root, settings=s, now=now,
                 where=mark(m, tr["entry_ms"], "1M", [tr["entry"]], ["Entry"]), emabuy_key=tr["key"], event="void",
                 card=emabuy_card(m, tr, "Void · no trade", after=True, end="done"))
        elif tr["status"] == "skip":
            fire(m, "emabuy", f"{title} skipped", emabuy.skip_text(m.label, tr), None, root, settings=s, now=now,
                 where=mark(m, tr["entry_ms"], "15M", [tr["entry"], tr["stop"]], ["Entry", "SL"]), emabuy_key=tr["key"], event="skip",
                 card=emabuy_card(m, tr, "Skipped · no trade", after=True, end="done"))
        elif tr.get("armed_ms") and not was_armed:
            fire(m, "emabuy", f"{title} 1R reached", emabuy.armed_text(m.label, tr), None, root, settings=s, now=now,
                 where=mark(m, tr["armed_ms"], "1M", [tr["entry"], tr["target"]], ["Entry", "1R"]), emabuy_key=tr["key"], event="armed",
                 card=emabuy_card(m, tr, "1R reached · SL to entry", after=True))
    st["trades"] = trades[-200:]
    if not es["on"]:
        st["status"] = {"state": "off"}
        return
    newest = max(minutes) if minutes else None
    if newest is not None and newest == st.get("newest_minute") and st.get("status", {}).get("state") != "off":
        return  # no new minute since the last pass
    st["newest_minute"] = newest
    em = emabuy.ema(bars)
    ready, pending, status = emabuy.scan(bars, em, es)
    st["status"] = status
    sent = set(st.get("sent") or [])
    first = not st.get("started")
    for r in ready:
        k = "R|" + emabuy.key(r)
        if k in sent:
            continue
        sent.add(k)
        st["sent"] = sorted(sent)  # before sending: never twice
        if first:
            continue
        fresh = now_ms - (r["conf_ms"] + emabuy.STEP) <= EMABUY_LATE.total_seconds() * 1000
        overlap = any(t["status"] in ("waiting", "open") and not t["overlap"] for t in st["trades"])
        if fresh:
            st["trades"] = [*st["trades"], emabuy.open_trade(r, es, overlap)][-200:]
        fire(m, "emabuy", f"TradeGenome · {m.label} BUY · {emabuy.NAME} setup", emabuy.ready_text(m.label, r, es, overlap), None, root,
             push=fresh, settings=s, now=now, where=mark(m, r["conf_ms"], "15M", [str(r["conf_close"])], ["Confirm close"]),
             emabuy_key=emabuy.key(r), event="ready", card=emabuy_card(m, r, "Setup ready", ready=True),
             brief={"side": "long", "name": emabuy.NAME, "entry": r["conf_close"], "approx": True, "dp": m.dp,
                    "stop": r["setup_extreme"] - Decimal(es["stop_buffer"]),
                    "target": None if es["trail"] else r["conf_close"] + (r["conf_close"] - r["setup_extreme"] + Decimal(es["stop_buffer"])),
                    "entry_note": f"market, at the {emabuy.hm(r['entry_ms'])} open", "tp_note": "the SL trails from +1R",
                    "exit": "SL on CoinDCX at once; at +1R it moves to the entry, then trails under the last 3 candles' low."
                    if es["trail"] else None})
    if pending and es["heads_up"]:
        k = "H|" + emabuy.key(pending)
        if k not in sent:
            sent.add(k)
            st["sent"] = sorted(sent)
            if not first:
                fresh = now_ms - (pending["ret_ms"] + emabuy.STEP) <= EMABUY_LATE.total_seconds() * 1000
                fire(m, "emabuy", f"TradeGenome · {m.label} BUY · {emabuy.NAME} forming", emabuy.heads_text(m.label, pending),
                     None, root, push=fresh, settings=s, now=now, where=mark(m, pending["ret_ms"], "15M", [str(pending["need"])], ["Ready if close"]),
                     emabuy_key=emabuy.key(pending), event="heads_up", card=emabuy_card(m, pending, "Forming"))
    st["sent"] = sorted(sent)[-500:]
    st["started"] = True


NGFVG_LATE = timedelta(minutes=10)  # an FVG after CHoCH message older than this is recorded, not pushed
_ngfvg_seen: dict[str, int] = {}  # market -> the clock minute of the last read, so the files are read once a minute
_ngfvg_newest: dict[str, int] = {}  # market -> the newest minute already worked on


def pass_ngfvg(m: store.Market, state: dict, s: dict, now: datetime, root: Path, minutes=None) -> None:
    """FVG after CHoCH, rule A (alerts/ngfvg.py, doc 58): one message for each step of a signal, each once (state ngfvg.sent).
    Works once for each new recorded minute. Signals before the first pass are ignored, so a restart never sends old setups."""
    eng = ngfvg.for_market(m.key)
    st = state.setdefault("ngfvg", {"sent": [], "started_ms": int(now.timestamp() * 1000)})
    if minutes is None and _ngfvg_seen.get(m.key) == int(now.timestamp() * 1000) // 60000:
        return
    minutes = eng.minutes(now) if minutes is None else minutes
    if not minutes:
        return
    newest = max(minutes)
    if _ngfvg_newest.get(m.key) == newest:
        _ngfvg_seen[m.key] = int(now.timestamp() * 1000) // 60000
        return
    _ngfvg_newest[m.key] = newest
    _ngfvg_seen[m.key] = int(now.timestamp() * 1000) // 60000
    rows, marks, b3, b15 = eng.structure(minutes)
    sigs, times = eng.signals(rows, marks, b3, b15, st["started_ms"])
    now_ms = int(now.timestamp() * 1000)
    # Owner 13-11-2026 (doc 76): signals from all_from_ms on are alerted in every session, each its own trade, tagged with
    # its session; older ones keep rule A's 18:00-23:00 book. The rule's live score stays rule A's.
    all_from = st.setdefault("all_from_ms", now_ms)
    main = eng.book(rows, times, sigs)
    every = {x["key"]: x for x in eng.book(rows, times, sigs, session=ngfvg.ALL_DAY, exclusive=False) if x["at"] >= all_from}
    for x in every.values():
        x["all_day"] = True
    book = [every.get(x["key"], x) for x in main]
    for x in every.values():
        others = [o for o in every.values() if o is not x and o.get("fill_ms") is not None and o["fill_ms"] <= x.get("ready", 0)
                  and (o["stage"] == "open" or o.get("exit_ms", 0) > x.get("ready", 0))]
        if others:
            o = others[-1]
            x["open_note"] = f"Note: the {o['side'].upper()} FVG trade at {eng.p(o['entry'])} is still open. Rule A takes one at a time; this one is recorded either way."
    st["score"] = ngfvg.score(main)
    st["score_all"] = ngfvg.score(list(every.values()))
    st["last"] = book[-20:]
    st["newest_minute"] = newest
    sent = set(st.get("sent") or [])

    def send(step: str, x: dict, at_ms: int, text: str, tf: str, levels, **extra) -> None:
        k = f"{x['key']}|{step}"
        if k in sent:
            return
        sent.add(k)
        st["sent"] = sorted(sent)  # before sending: never twice
        extra = {"story": ngfvg_story(eng, x), **extra}
        fire(m, "ngfvg", f"TradeGenome · {m.label} {x['side'].upper()} · {ngfvg.NAME} {step}", text, None, root, push=now_ms - at_ms <= NGFVG_LATE.total_seconds() * 1000, settings=s, now=now,
             where=mark(m, at_ms, tf, levels, ["Entry" if x.get("fill_ms") and step in ("filled", "result") else "Pending limit", "SL", "Target"], from_ms=x.get("ready"),
                        to_ms=at_ms if step in ("result", "cancelled", "no trade", "skipped", "void") else None),
             ngfvg_key=x["key"], event=step,
             card={"id": f"ngfvg|{x['key']}", "head": f"{'🟢' if x['side'] in ('long', 'buy') else '🔴'} {m.label} · {ngfvg.NAME} · {x['side'].upper()} · CHoCH {cards.hm(x.get('at'))}",
                   "step": NGFVG_STEPS.get(step, step), "ready": step == "setup", "after": True,
                   "end": "done" if step in ("result", "cancelled", "no trade", "skipped", "void") else None}, **extra)

    for x in book:
        if "entry" not in x or x["ready"] >= x["close_ms"] or x["ticks"] < ngfvg.MIN_STOP:
            continue
        levels = [x["entry"], x["stop"], x["target"]]
        if x["stage"] == "dead" and x["touch_ms"] < x["open_ms"] and f"{x['key']}|setup" not in sent:
            continue
        send("setup", x, x["ready"], eng.setup_text(m.label, x, x["ready"]), "3M", levels,
             brief={"side": x["side"], "name": ngfvg.NAME, "entry": x["entry"], "stop": x["stop"], "target": x["target"], "dp": m.dp,
                    "entry_note": "limit order, waits for price", "take_by_ms": now_ms + 30 * 60_000,
                    "exit": "A resting limit; once filled, SL and TP on CoinDCX. Not filled by 05:30 IST → cancelled, nothing happens."})
        if x["stage"] == "setup" and x["ready"] < x["open_ms"] <= newest + 60_000:
            send("place", x, x["open_ms"], eng.place_text(m.label, x), "3M", levels)
        window = eng.report_window(x["open_ms"])
        if x["stage"] == "setup" and window and x["ready"] < window[0] and x["open_ms"] <= window[0] - ngfvg.REPORT_WARN_MS <= newest + 60_000 < window[1]:
            send(eng.report_step, x, window[0] - ngfvg.REPORT_WARN_MS, eng.report_pull_text(m.label, x), "3M", levels)
        if x["stage"] == "setup" and window and x["ready"] < window[1] and window[1] <= newest + 60_000 and window[1] < x["close_ms"]:
            send("limit back", x, window[1], eng.report_back_text(m.label, x), "3M", levels)
        if x["stage"] in ("open", "closed"):
            send("filled", x, x["fill_ms"], eng.filled_text(m.label, x), "3M", levels)
        if x["stage"] == "closed":
            send("result", x, x["exit_ms"], eng.result_text(m.label, x, st["score_all"] if x.get("all_day") else st["score"]), "3M", levels, result=decisions.result_of_book(x))
        elif x["stage"] == "void":
            send("void", x, x["void_ms"], eng.void_text(m.label, x), "3M", levels)
        elif x["stage"] == "cancelled":
            send("cancelled", x, x["cancel_ms"], eng.cancelled_text(m.label, x), "3M", levels)
        elif x["stage"] == "dead":
            send("no trade", x, x.get("touch_ms", x["ready"]), eng.dead_text(m.label, x), "3M", levels)
        elif x["stage"] == "skipped":
            send("skipped", x, x["touch_ms"], eng.skipped_text(m.label, x), "3M", levels)
    st["sent"] = sorted(sent)[-1000:]


IST = timezone(timedelta(hours=5, minutes=30))


def ngfvg_story(eng, x: dict) -> dict:
    """What "show" draws for an FVG after CHoCH message (owner 18 Nov). The CHoCH is a 15M event, drawn so it reads on
    the 3M chart too: the swing it broke (the last lower high before a buy, higher low before a sell), the swing the stop
    sits beyond, and the 15M candle whose CLOSE broke it, marked on its last 3M candle (where that close happens), with
    the level as a segment from the swing to the break. Then the 3M FVG box from its first candle to the setup."""
    p, buy = eng.p, x.get("s", 1) > 0
    ist = lambda ms: datetime.fromtimestamp(ms / 1000, IST).strftime("%H:%M")  # noqa: E731
    close15 = x["t"] + 12 * 60_000  # the last 3M candle of the 15M candle that closed beyond the swing
    hi, lo = ("above", "below") if buy else ("below", "above")
    marks = [{"ms": close15, "pos": hi, "text": "CHoCH ↑" if buy else "CHoCH ↓", "tip": f"15M candle {ist(x['t'])}–{ist(x['at'])} IST closed "
              f"{'above' if buy else 'below'} {p(x['broke'])}: the first close through the last {'lower high' if buy else 'higher low'} "
              f"→ the 15M swing changes {'up' if buy else 'down'} (a wick through it does not count)"}]
    if x.get("ref"):
        marks.insert(0, {"ms": x["ref"], "pos": hi, "text": f"{'LH' if buy else 'HL'} {p(x['broke'])}",
                         "tip": f"15M {ist(x['ref'])} IST: the last {'lower high' if buy else 'higher low'} of the {'down' if buy else 'up'} move, {p(x['broke'])}"})
    if x.get("origin") and x.get("level") is not None:
        marks.insert(1, {"ms": x["origin"], "pos": lo, "text": f"{'low' if buy else 'high'} {p(x['level'])}",
                         "tip": f"15M {ist(x['origin'])} IST: the swing {'low' if buy else 'high'} before the CHoCH; the SL sits beyond it"})
    boxes, segs = [], []
    if x.get("ref"):
        segs.append({"from_ms": x["ref"], "to_ms": x["at"], "price": str(x["broke"]), "name": f"CHoCH level {p(x['broke'])}"})
    if x.get("candle") is not None and x.get("low") is not None:
        marks.append({"ms": x["candle"], "pos": lo, "text": "FVG", "tip": f"3M FVG {p(x['low'])}–{p(x['high'])} ({x.get('gap')} ticks), the first after the CHoCH"})
        boxes.append({"from_ms": x["candle"] - 180_000, "to_ms": x.get("exit_ms") or x.get("fill_ms") or x.get("ready"),
                      "low": str(x["low"]), "high": str(x["high"]), "name": f"3M FVG {p(x['low'])}–{p(x['high'])}"})
    return {"side": "long" if buy else "short", "marks": marks, "boxes": boxes, "segments": segs}


TREND200_LATE = timedelta(minutes=10)  # an EMA200 trendline F1 message older than this is recorded, not pushed
_trend200_seen: dict[str, int] = {}
_trend200_newest: dict[str, int] = {}


def pass_trend200(m: store.Market, state: dict, s: dict, now: datetime, root: Path, minutes=None) -> None:
    """EMA200 trendline F1 (alerts/trend200.py, doc 67): ready when a strong flat-line break closes on the EMA200 side,
    in the trade when the entry minute is recorded, each step (+1R, +2R, +3R) and the result; no trade for a weak break
    or an out-of-range stop. Each message once (state trend200.sent); breaks before the first pass are never sent."""
    st = state.setdefault("trend200", {"sent": [], "started_ms": int(now.timestamp() * 1000)})
    if not s.get("trend200", {}).get("on", True):
        return
    if minutes is None and _trend200_seen.get(m.key) == int(now.timestamp() * 1000) // 60000:
        return
    minutes = trend200.minutes(now) if minutes is None else minutes
    _trend200_seen[m.key] = int(now.timestamp() * 1000) // 60000
    if not minutes:
        return
    newest = max(minutes)
    if _trend200_newest.get(m.key) == newest:
        return
    _trend200_newest[m.key] = newest
    rows = trend200.book(trend200.prep(minutes))
    trades = [trend200.trade(x) for x in rows if x["stage"] != "busy"]
    st["trades"] = trades[-60:]
    st["score"] = trend200.score([t for t in trades if t["entry_ms"] >= st["started_ms"]])
    st["newest_minute"] = newest
    sent = set(st.get("sent") or [])
    now_ms = int(now.timestamp() * 1000)

    def send(step: str, x: dict, at_ms: int, text: str, tf: str, levels, **extra) -> None:
        k = f"{x['key']}|{step}"
        if k in sent:
            return
        sent.add(k)
        st["sent"] = sorted(sent)  # before sending: never twice
        fire(m, "trend200", f"TradeGenome · {m.label} {'BUY' if x['side'] == 'long' else 'SELL'} · {trend200.NAME} {step}", text, None, root,
             push=now_ms - at_ms <= TREND200_LATE.total_seconds() * 1000, settings=s, now=now,
             where=mark(m, at_ms, tf, levels, extra.pop("names", ())), trend200_key=x["key"], event=step,
             card={"id": f"trend200|{x['key']}", "head": f"{'🟢' if x['side'] == 'long' else '🔴'} {m.label} · {trend200.NAME} · {'BUY' if x['side'] == 'long' else 'SELL'} · break {cards.hm(x['conf_ms'] + trend200.M15)}",
                   "step": TREND200_STEPS.get(step, step), "ready": step == "ready", "after": step not in ("ready", "no trade"),
                   "end": "ended" if step == "no trade" else ("done" if step == "result" else None)}, **extra)

    for x in rows:
        if x["conf_ms"] + trend200.M15 < st["started_ms"] or x["stage"] == "busy":
            continue
        broke = x["conf_ms"] + trend200.M15
        if x["stage"] in ("weak", "stop"):
            send("no trade", x, broke, trend200.no_trade_text(m.label, x), "15M", [x["level"], x.get("stop")], names=["Line", "SL"])
            continue
        send("ready", x, broke, trend200.ready_text(m.label, x), "15M", [x["level"], x.get("stop")], names=["Line", "SL"],
             brief={"side": x["side"], "name": trend200.NAME, "entry": x.get("entry", x.get("entry_est")), "approx": x.get("entry") is None,
                    "stop": x.get("stop"), "target": None, "dp": m.dp, "entry_note": "market, next 1M open", "tp_note": "the SL steps up from +1R",
                    "exit": "SL on CoinDCX at once; +1R → SL to entry + 1, +2R → +1R locked, +3R → +2R locked, then a swing trail."})
        if x["stage"] == "waiting":
            continue
        send("filled", x, x["entry_ms"], trend200.filled_text(m.label, x), "1M", [x["entry"], x["stop"]], names=["Entry", "SL"])
        for step in x.get("steps") or []:
            if step[2] != "trail":  # trail moves are on the trade card and in the state, not a message each
                send(step[2], x, step[0], trend200.step_text(m.label, x, step), "1M", [x["entry"], step[1]], names=["Entry", "SL now"])
        if x["stage"] == "closed":
            tr = trend200.trade(x)
            send("result", x, x["exit_ms"], trend200.result_text(m.label, x, st["score"]), "1M", [x["entry"], x["exit"]], names=["Entry", "Exit"],
                 result=decisions.result_of_trade(tr))
    st["sent"] = sorted(sent)[-1000:]


ASIABO_LATE = timedelta(minutes=10)  # an Asia box breakout message older than this is recorded, not pushed
ASIABO_STEPS = {"box": "Box ready · waiting for a break", "ready": "IN THE TRADE", "time exit": "Time exit now · close",
                "result": "Result", "no trade": "No trade today"}
_asiabo_seen: dict[str, int] = {}
_asiabo_newest: dict[str, int] = {}


def pass_asiabo(m: store.Market, state: dict, s: dict, now: datetime, root: Path, minutes=None) -> None:
    """Asia box breakout 1.0 (alerts/asiabo.py, doc 105): one card a London weekday — box ready (heads-up at the box
    end), in the trade at the break, time exit now at 16:00 London, the result; no trade (silent) when the window ends
    without a trade. Each message once (state asiabo.sent); days before the first pass are never sent."""
    st = state.setdefault("asiabo", {"sent": [], "started_ms": int(now.timestamp() * 1000)})
    cfg = s.get("asiabo") or {}
    if not cfg.get("on", True):
        return
    now_ms = int(now.timestamp() * 1000)
    if minutes is None and _asiabo_seen.get(m.key) == now_ms // 60000:
        return
    minutes = asiabo.minutes(now) if minutes is None else minutes
    _asiabo_seen[m.key] = now_ms // 60000
    if not minutes:
        return
    newest = max(minutes)
    if _asiabo_newest.get(m.key) == newest:
        return
    _asiabo_newest[m.key] = newest
    P = asiabo.prep(minutes)
    rows = asiabo.book(P, now_ms - 10 * 86_400_000)
    trades = [asiabo.trade(x) for x in rows if x["stage"] in ("open", "closed", "skip")]
    st["trades"] = trades[-60:]
    st["score"] = asiabo.score([t for t in trades if (t.get("entry_ms") or 0) >= st["started_ms"]])
    st["newest_minute"] = newest
    st["today"] = {k: rows[-1].get(k) for k in ("day", "stage", "hi", "lo", "buy_level", "sell_level", "buy_stop", "sell_stop")} if rows else None
    sent = set(st.get("sent") or [])

    def send(step: str, x: dict, at_ms: int, text: str, tf: str, levels, names=(), push: bool = True, **extra) -> None:
        k = f"{x['key']}|{step}"
        if k in sent:
            return
        sent.add(k)
        st["sent"] = sorted(sent)  # before sending: never twice
        side = {"long": "BUY", "short": "SELL"}.get(x.get("side"), "")
        fire(m, "asiabo", f"TradeGenome · {m.label} {side + ' · ' if side and step != 'box' else ''}{asiabo.NAME} {step}", text, None, root,
             push=push and now_ms - at_ms <= ASIABO_LATE.total_seconds() * 1000, settings=s, now=now,
             where=mark(m, at_ms, tf, [v for v in levels if v is not None], [n for n, v in zip(names, levels) if v is not None]),
             asiabo_key=x["key"], event=step,
             card={"id": f"asiabo|{x['key'].split('|', 1)[1]}", "head": f"🟦 {m.label} · {asiabo.NAME} · {x['day']}",
                   "step": ASIABO_STEPS.get(step, step), "ready": step == "ready", "after": step in ("time exit", "result"),
                   "end": "ended" if step == "no trade" else ("done" if step == "result" else None)}, **extra)

    for x in rows:
        if "hi" not in x or x["box_to"] < st["started_ms"]:
            continue
        if cfg.get("heads_up", True):
            send("box", x, x["box_to"], asiabo.box_text(m.label, x), "15M", [x["buy_level"], x["sell_level"]], ["Buy above", "Sell below"])
        if x["stage"] in ("none", "skip"):
            if f"{x['key']}|box" in sent:
                send("no trade", x, x["entry_end"], asiabo.no_trade_text(m.label, x), "15M", [x.get("stop")], ["SL"], push=False)
            continue
        if x.get("entry") is None:
            continue
        send("ready", x, x["entry_ms"], asiabo.ready_text(m.label, x), "1M", [x["entry"], x["stop"]], ["Entry", "SL"],
             brief={"side": x["side"], "name": asiabo.NAME, "entry": x["entry"], "stop": x["stop"], "target": None, "dp": m.dp,
                    "entry_note": "market, the break", "tp_note": f"closes at {asiabo.hm(x['exit_at'])} IST",
                    "exit": f"SL on CoinDCX at once; no target; Sentinel closes it at {asiabo.hm(x['exit_at'])} IST if the SL has not hit."})
        if (x["stage"] == "closed" and x["exit_kind"] == "time") or (x["stage"] == "open" and now_ms >= x["exit_at"]):
            send("time exit", x, x["exit_at"], asiabo.time_exit_text(m.label, x), "1M", [x["entry"], x["stop"]], ["Entry", "SL"])
        if x["stage"] == "closed":
            send("result", x, x["exit_ms"], asiabo.result_text(m.label, x, st["score"]), "1M", [x["entry"], x["exit"]], ["Entry", "Exit"],
                 result=decisions.result_of_trade(asiabo.trade(x)))
    st["sent"] = sorted(sent)[-1000:]


ASIAFVG_LATE = timedelta(minutes=10)  # an Asia sweep FVG message older than this is recorded, not pushed
ASIAFVG_STEPS = {"box": "Box ready · watching for a sweep", "limit": "Limit ready · waiting for the fill", "ready": "IN THE TRADE",
                 "+1R": "+1R · move SL", "result": "Result", "no trade": "No trade this session"}
_asiafvg_seen: dict[str, int] = {}
_asiafvg_newest: dict[str, int] = {}


def pass_asiafvg(m: store.Market, state: dict, s: dict, now: datetime, root: Path, minutes=None) -> None:
    """Asia sweep FVG 5M 1.0 (alerts/asiafvg.py, doc 112): one card a NY session — box ready (heads-up at 17:00 NY),
    limit ready (the FVG limit, SL, TP), in the trade at the fill, +1R (move the SL), the result; no trade (silent).
    Each message once (state asiafvg.sent); sessions whose box closed before the first pass are never sent."""
    st = state.setdefault("asiafvg", {"sent": [], "started_ms": int(now.timestamp() * 1000)})
    cfg = s.get("asiafvg") or {}
    if not cfg.get("on", True):
        return
    now_ms = int(now.timestamp() * 1000)
    if minutes is None and _asiafvg_seen.get(m.key) == now_ms // 60000:
        return
    minutes = asiafvg.minutes(now) if minutes is None else minutes
    _asiafvg_seen[m.key] = now_ms // 60000
    if not minutes:
        return
    newest = max(minutes)
    if _asiafvg_newest.get(m.key) == newest:
        return
    _asiafvg_newest[m.key] = newest
    bars = asiafvg.candles(minutes)
    rows = asiafvg.book(bars, now_ms - 10 * 86_400_000)
    trades = [asiafvg.trade(x) for x in rows if x["stage"] in ("open", "closed")]
    st["trades"] = trades[-60:]
    st["score"] = asiafvg.score([t for t in trades if (t.get("entry_ms") or 0) >= st["started_ms"]])
    st["newest_minute"] = newest
    st["today"] = {k: rows[-1].get(k) for k in ("day", "stage", "hi", "lo", "pending")} if rows else None
    sent = set(st.get("sent") or [])

    def send(step: str, x: dict, at_ms: int, text: str, levels, names=(), push: bool = True, **extra) -> None:
        k = f"{x['key']}|{step}"
        if k in sent:
            return
        sent.add(k)
        st["sent"] = sorted(sent)  # before sending: never twice
        side = {"long": "BUY", "short": "SELL", "buy": "BUY", "sell": "SELL"}.get(x.get("side") or (x.get("pending") or {}).get("side"), "")
        fire(m, "asiafvg", f"TradeGenome · {m.label} {side + ' · ' if side and step != 'box' else ''}{asiafvg.NAME} {step}", text, None, root,
             push=push and now_ms - at_ms <= ASIAFVG_LATE.total_seconds() * 1000, settings=s, now=now,
             where=mark(m, at_ms, "5M", [v for v in levels if v is not None], [n for n, v in zip(names, levels) if v is not None]),
             asiafvg_key=x["key"], event=step,
             card={"id": f"asiafvg|{x['key'].split('|', 1)[1]}", "head": f"🟪 {m.label} · {asiafvg.NAME} · {x['day']}",
                   "step": ASIAFVG_STEPS.get(step, step), "ready": step == "ready", "after": step in ("+1R", "result"),
                   "end": "ended" if step == "no trade" else ("done" if step == "result" else None)}, **extra)

    for x in rows:
        if "hi" not in x or x["box_to"] < st["started_ms"]:
            continue
        if cfg.get("heads_up", True):
            send("box", x, x["box_to"], asiafvg.box_text(m.label, x), [x["hi"], x["lo"]], ["Box high", "Box low"])
        p = x.get("pending")
        if p and now_ms < p["valid_to"]:
            send(f"limit {p['fvg_ms']}", x | {"side": p["side"]}, p["fvg_ms"] + asiafvg.M5, asiafvg.limit_text(m.label, p),
                 [p["entry"], p["stop"], p["target"]], ["Limit", "SL", "TP"])
        if x["stage"] == "none":
            if f"{x['key']}|box" in sent:
                send("no trade", x, x["entry_end"], asiafvg.no_trade_text(m.label, x), [], push=False)
            continue
        if x.get("entry") is None:
            continue
        send("ready", x, x["entry_ms"], asiafvg.ready_text(m.label, x), [x["entry"], x["stop"], x["target"]], ["Entry", "SL", "TP"],
             brief={"side": x["side"], "name": asiafvg.NAME, "entry": x["entry"], "stop": x["stop"], "target": x["target"], "dp": m.dp,
                    "entry_note": "limit at the FVG middle", "tp_note": "the other side of the box",
                    "exit": f"SL and TP on CoinDCX; at +1R move the SL to {x['be_px']:.2f}; close at {asiafvg.hm(x['exit_at'])} IST at the latest."})
        if x.get("be_ms"):
            send("+1R", x, x["be_ms"], asiafvg.be_text(m.label, x), [x["entry"], x["be_px"], x["target"]], ["Entry", "New SL", "TP"])
        if x["stage"] == "closed":
            send("result", x, x["exit_ms"], asiafvg.result_text(m.label, x, st["score"]), [x["entry"], x["exit"]], ["Entry", "Exit"],
                 result=decisions.result_of_trade(asiafvg.trade(x)))
    st["sent"] = sorted(sent)[-1000:]


NEWSBR_LATE = timedelta(minutes=5)  # a news bracket message older than this is recorded, not pushed
NEWSBR_STEPS = {"armed": "Release soon · levels next", "ready": "IN THE TRADE", "time exit": "Time exit now · close",
                "result": "Result", "no trade": "No trade"}
_newsbr_seen: dict[str, int] = {}


def _newsbr_release(t0: int) -> dict:
    """What the calendar knew about a release (forecast / previous per line), stored on the card for later analysis."""
    try:
        cal = json.loads((newsbr.NEWS / "calendar.json").read_text(encoding="utf-8")).get("events") or {}
    except (OSError, ValueError):
        return {}
    for k, e in cal.items():
        if e.get("scheduled_ms") == t0:
            return {"event_key": k, "verdict": e.get("verdict"), "lines": {t: {"forecast": v.get("forecast", ""), "previous": v.get("previous", "")}
                                                                          for t, v in (e.get("ff") or {}).items()}}
    return {}


def pass_newsbr(m: store.Market, state: dict, s: dict, now: datetime, root: Path, minutes=None) -> None:
    """News bracket 1.0 (alerts/newsbr.py, doc 107): one card a Fed decision / CPI / jobs release — armed (heads-up
    5 min before), in the trade at the fill, time exit now at +15 min, the result; no trade (silent) when neither level
    is reached in 10 minutes. Each message once (state newsbr.sent); releases before the first pass are never sent."""
    st = state.setdefault("newsbr", {"sent": [], "started_ms": int(now.timestamp() * 1000)})
    cfg = s.get("newsbr") or {}
    if not cfg.get("on", True):
        return
    now_ms = int(now.timestamp() * 1000)
    if minutes is None and _newsbr_seen.get(m.key) == now_ms // 60000:
        return
    evs = newsbr.events()
    near = [e for e in evs if now_ms - 3 * 86_400_000 <= e[0] <= now_ms + newsbr.ARM_MIN * newsbr.M1]
    nxt = next((e for e in evs if e[0] > now_ms), None)
    st["next"] = {"t0": nxt[0], "type": nxt[1], "name": newsbr.TYPES[nxt[1]]} if nxt else None
    _newsbr_seen[m.key] = now_ms // 60000
    if not near:
        return
    minutes = newsbr.minutes(m.key, now) if minutes is None else minutes
    if not minutes:
        return
    b = newsbr.floats(minutes)
    rows = [newsbr.event(b, t0, typ, m.key, now_ms) for t0, typ in near]
    trades = [newsbr.trade(x) for x in rows if x["stage"] in ("open", "closed")]
    old = {t["key"]: t for t in st.get("trades") or []}
    old.update({t["key"]: t for t in trades})
    st["trades"] = sorted(old.values(), key=lambda t: t.get("entry_ms") or 0)[-60:]
    st["score"] = newsbr.score([t for t in st["trades"] if (t.get("entry_ms") or 0) >= st["started_ms"]])
    st["newest_minute"] = max(b)
    sent = set(st.get("sent") or [])

    def send(step: str, x: dict, at_ms: int, text: str, levels, names=(), push: bool = True, **extra) -> None:
        k = f"{x['key']}|{step}"
        if k in sent:
            return
        sent.add(k)
        st["sent"] = sorted(sent)  # before sending: never twice
        side = {"long": "BUY", "short": "SELL"}.get(x.get("side"), "")
        fire(m, "newsbr", f"TradeGenome · {m.label} {side + ' · ' if side else ''}{newsbr.NAME} {step}", text, None, root,
             push=push and now_ms - at_ms <= NEWSBR_LATE.total_seconds() * 1000, settings=s, now=now,
             where=mark(m, at_ms, "1M", [v for v in levels if v is not None], [n for n, v in zip(names, levels) if v is not None]),
             newsbr_key=x["key"], event=step, release={"type": x["type"], "t0": x["t0"], **_newsbr_release(x["t0"])},
             card={"id": f"newsbr|{x['t0']}", "head": f"📰 {m.label} · {newsbr.NAME} · {x['name']} {newsbr.hm(x['t0'])} IST",
                   "step": NEWSBR_STEPS.get(step, step), "ready": step == "ready", "after": step in ("time exit", "result"),
                   "end": "ended" if step == "no trade" else ("done" if step == "result" else None)}, **extra)

    for x in rows:
        if x["t0"] - newsbr.ARM_MIN * newsbr.M1 < st["started_ms"] and f"{x['key']}|armed" not in sent:
            continue
        if x["stage"] == "armed":
            if cfg.get("heads_up", True):
                send("armed", x, x["t0"] - newsbr.ARM_MIN * newsbr.M1, newsbr.armed_text(m.label, x), [])
            continue
        if x["stage"] in ("none", "hole"):
            if f"{x['key']}|armed" in sent:
                send("no trade", x, x["live_to"], newsbr.no_trade_text(m.label, x), [x.get("buy_level"), x.get("sell_level")],
                     ["Buy above", "Sell below"], push=False)
            continue
        if x.get("entry") is None:
            continue
        facts = {"atr": round(x["atr"], 4), "ref": x["ref"], "buy_level": x["buy_level"], "sell_level": x["sell_level"],
                 "slip": round(x["slip"], 4), "both_sides": x["both"], "fill_vs_level": round((x["entry"] - x["level"]) * x["s"], 4)}
        send("ready", x, x["entry_ms"], newsbr.ready_text(m.label, x), [x["entry"], x["stop"]], ["Entry", "SL"], newsbr_facts=facts,
             brief={"side": x["side"], "name": newsbr.NAME, "entry": x["entry"], "stop": x["stop"], "target": None, "dp": m.dp,
                    "entry_note": f"stop order, {x['name']}", "tp_note": f"closes at {newsbr.hm(x['exit_at'])} IST",
                    "exit": f"no target; out at {newsbr.hm(x['exit_at'])} IST (15 min after the release) if the SL has not hit."})
        if (x["stage"] == "closed" and x["exit_kind"] == "time") or (x["stage"] == "open" and now_ms >= x["exit_at"]):
            send("time exit", x, x["exit_at"], f"{engine.side_head(m.label, x['side'] == 'long')}: {newsbr.NAME} TIME EXIT NOW · close the trade\n"
                 f"It is {newsbr.hm(x['exit_at'])} IST: 15 minutes after the release, the rule closes here\nNext: the result card",
                 [x["entry"], x["stop"]], ["Entry", "SL"])
        if x["stage"] == "closed":
            send("result", x, x["exit_ms"], newsbr.result_text(m.label, x, st["score"]), [x["entry"], x["exit"]], ["Entry", "Exit"],
                 result=decisions.result_of_trade(newsbr.trade(x)), path={"best_r": x["best_r"], "worst_r": x["worst_r"]})
    st["sent"] = sorted(sent)[-1000:]


class Rsi5232Io:
    """The outside world of RSI 52/32 (alerts/rsi5232_live.py): NIFTY hourly candles from instrument_bars (the days
    before today built once per IST day, today's re-read each pass), the NSE calendar and listed expiries (re-read each
    IST day), live Kotak option quotes."""

    def __init__(self, pair: str) -> None:
        self.pair, self.conn, self.day, self._cal, self._ex, self.past = pair, None, None, None, [], None

    def _db(self):
        from bots.tradegenome_sentinel.store import db
        if self.conn is None:
            self.conn = db.connect()
        return self.conn

    def reset(self) -> None:
        try:
            if self.conn is not None:
                self.conn.close()
        except Exception:  # noqa: BLE001 - a broken connection is replaced
            pass
        self.conn = None

    def fresh_day(self, now: datetime) -> None:
        from bots.tradegenome_sentinel.data import nse_calendar
        d = rsi5232.ist_date(int(now.timestamp() * 1000))
        if d != self.day:
            conn = self._db()
            conn.commit()
            self._cal = nse_calendar.from_db(conn)
            self._ex, self.past, self.day = [], None, d

    @property
    def cal(self):
        return self._cal

    def hourly(self, since_ms: int) -> list[dict]:
        from bots.tradegenome_sentinel.store import instrument_bars
        conn = self._db()
        conn.commit()  # a new snapshot: Laravel writes minutes all day
        d = self.day
        today0 = int((datetime(d.year, d.month, d.day, tzinfo=UTC) - rsi5232.IST).timestamp() * 1000)
        if self.past is None:
            rows = instrument_bars.minutes(conn, self.pair, since_ms, today0)
            self.past = rsi5232.hourly({int(r[0]): (float(r[4]),) for r in rows}, self._cal)
            del rows
        rows = instrument_bars.minutes(conn, self.pair, today0)
        return self.past + rsi5232.hourly({int(r[0]): (float(r[4]),) for r in rows}, self._cal)

    def expiries(self, today):
        from bots.tradegenome_sentinel.options import kotak_chain
        if not self._ex:
            self._ex = kotak_chain.expiries(self._db(), today)
        return self._ex

    def chain(self, expiry, strikes, typs):
        from bots.tradegenome_sentinel.options import kotak_chain
        return kotak_chain.chain(self._db(), expiry, strikes, tuple(typs))


_rsi5232_io: dict[str, Rsi5232Io] = {}
_rsi5232_seen: dict[str, int] = {}


def rsi5232_card(m: store.Market, pos: dict, step: str, ready: bool = False, after: bool = False, end: str | None = None,
                 tag: str | None = None) -> dict:
    """One card per position (doc 86); its id is the position's key (version 0.2's carry its tag: rsi5232|v0.2:PE|…)."""
    return {"id": f"rsi5232|{pos['key']}", "head": rsi5232.card_head(m.label, pos["side"], pos["since_ms"], tag), "step": step,
            "ready": ready, "after": after, "end": end}


def pass_rsi5232(m: store.Market, state: dict, s: dict, now: datetime, root: Path, io=None) -> None:
    """RSI 52/32 NIFTY options paper (alerts/rsi5232.py, rsi5232_live.py; 104_RSI_5232_NIFTY.md): once a clock minute,
    the hourly RSI signal, the paper position at live Kotak bid / ask, the 18th roll; one card per position. Every version
    in rsi5232.VERSIONS runs on the same engine with its own state (0.1 and 0.2 side by side, doc 104 §7)."""
    es = rsi5232.settings_of(s.get("rsi5232"))
    if not es["on"]:
        for v in rsi5232.VERSIONS:
            state.setdefault(v["state"], {})["status"] = {"state": "off"}
        return
    minute = int(now.timestamp() // 60)
    if io is None:
        if _rsi5232_seen.get(m.key) == minute:
            return
        _rsi5232_seen[m.key] = minute
        io = _rsi5232_io.setdefault(m.key, Rsi5232Io(m.pair))
        try:
            io.fresh_day(now)
        except Exception:
            io.reset()
            raise
    now_ms = int(now.timestamp() * 1000)
    for v in rsi5232.VERSIONS:
        st = state.setdefault(v["state"], {})
        try:
            events = rsi5232_live.step(st, io, now_ms, v["skip_short_days"], v["tag"])
        except Exception:
            if hasattr(io, "reset"):
                io.reset()
            raise
        _rsi5232_cards(m, st, events, s, now, now_ms, root, v["tag"])


def _rsi5232_cards(m: store.Market, st: dict, events: list[dict], s: dict, now: datetime, now_ms: int, root: Path, tag: str | None) -> None:
    title = f"TradeGenome · {m.label} · {rsi5232.NAME}{' ' + tag if tag else ''}"
    for ev in events:
        if ev["event"] in ("open", "join"):
            pos, sig = ev["pos"], ev["sig"]
            sold = pos["legs"][0]
            fire(m, "rsi5232", f"{title} SELL {pos['side']}", rsi5232.open_text(m.label, pos, sig, ev["event"] == "join"), None,
                 root, settings=s, now=now, where=mark(m, sig["ms"] - rsi5232.HOUR_MS, "1H", [str(sig["price"])], ["Signal close"]),
                 rsi5232_key=pos["key"], event="ready", contract=rsi5232.contract(sold),
                 card=rsi5232_card(m, pos, "Paper position opened" if ev["event"] == "open" else "Paper joined the running side",
                                   ready=True, tag=tag))
        elif ev["event"] in ("roll", "hedge_roll"):
            pos = ev["pos"]
            fire(m, "rsi5232", f"{title} {ev['what']}", rsi5232.roll_text(m.label, pos, ev["closed"], ev["what"]), None, root,
                 settings=s, now=now, where=mark(m, now_ms - now_ms % rsi5232.HOUR_MS, "1H"), rsi5232_key=pos["key"], event=ev["event"],
                 card=rsi5232_card(m, pos, ev["what"].capitalize(), after=True, tag=tag))
        elif ev["event"] == "result":
            tr = ev["trade"]
            fire(m, "rsi5232", f"{title} result", rsi5232.result_text(m.label, tr, rsi5232.score(st.get("trades") or []), ev["why"]),
                 None, root, settings=s, now=now, where=mark(m, now_ms - now_ms % rsi5232.HOUR_MS, "1H"), rsi5232_key=tr["key"],
                 event="result", card=rsi5232_card(m, {"key": tr["key"], "side": tr["side"], "since_ms": tr["since_ms"]}, "Result",
                                                   after=True, end="done", tag=tag))
        elif ev["event"] == "sit_out":  # 0.2: told once, silent (no action to take)
            sig = ev["sig"]
            fire(m, "rsi5232", f"{title} sat out", rsi5232.sit_out_text(m.label, sig, ev["gap_days"], tag), None, root, push=False,
                 settings=s, now=now, where=mark(m, sig["ms"] - rsi5232.HOUR_MS, "1H", [str(sig["price"])], ["Signal close"]),
                 event="sit_out")
        elif ev["event"] == "no_price":
            fire(m, "rsi5232", f"{title} waiting for prices", rsi5232.no_price_text(m.label, ev.get("side") or "?", ev["what"]),
                 None, root, push=False, settings=s, now=now, event="no_price")


def pass_market(m: store.Market, state: dict, now: datetime, get, root: Path = store.ROOT, trades=None,
                levels=None, lots_view=None, ema5_minutes=None, emabuy_minutes=None, ngfvg_minutes=None,
                trend200_minutes=None, asiabo_minutes=None, newsbr_minutes=None, asiafvg_minutes=None) -> dict:
    trades = trades or open_trades
    lots_view = lots_view or lot_view
    levels = levels or key_levels
    d = store.load(m, root)
    s = d["settings"]
    state.pop("setups_seen", None)  # SBR / Stage A setup alerts were removed (owner, 18 Nov 2026)
    try:  # setup cards (86_ALERT_CARDS.md): stale ones end, ended-before-ready ones leave Telegram after their day
        for what in cards.sweep(m.key, root, notify):
            log("CARD", m.key, what)
    except Exception as e:  # noqa: BLE001 - never stops the alerts
        log("CARD", m.key, f"sweep failed: {type(e).__name__}: {e}"[:200])
    # the trader's open journal trades: checked around the clock (CoinDCX trades on weekends too)
    open_now = None
    if s["trades"]:
        try:
            open_now = trades(m.key, now)
            if state.get("trades_error"):
                log("journal reachable again", m.key)
            state["trades_error"] = None
        except Exception as e:  # the journal is optional: report once, keep the other alerts going
            err = f"journal not reachable: {type(e).__name__}"
            if state.get("trades_error") != err:
                log(err, m.key, str(e)[:200])
            state["trades_error"] = err
        state["trades_checked_utc"] = now.isoformat(timespec="seconds")
    else:
        state["trades_watch"], state["trades_error"] = [], None
    # the trader's price / zone alerts (paused ones wait; they keep their place)
    done = {r.get("alert_id") for r in store.fired(m, root) if r.get("alert_id")}
    active = [a for a in d["alerts"] if (a["repeat"] or a["id"] not in done) and not a.get("paused")]
    st_all = state.setdefault("alerts", {})
    for k in [k for k in st_all if k not in {a["id"] for a in d["alerts"]}]:
        del st_all[k]  # deleted on the page
    price_on = bool(active) and not (s["session_only"] and closed(now))
    # key levels: market hours only (the levels are session facts)
    lv_now = None
    if s["levels"] and not closed(now):
        try:
            lv_now = levels(m)
            if state.get("levels_error"):
                log("key levels reachable again", m.key)
            state["levels_error"] = None
        except Exception as e:  # the viewer may be restarting: report once, keep the other alerts going
            err = f"key levels not available: {type(e).__name__}"
            if state.get("levels_error") != err:
                log(err, m.key, str(e)[:200])
            state["levels_error"] = err
    cs = None
    if price_on or open_now or lv_now:
        fetch = get(now - WINDOW, now, m.pair)
        if fetch.payload is None:
            log("price fetch failed", m.key, fetch.error)
        else:
            cs = engine.candles_from(fetch.payload, int(now.timestamp() * 1000))
    lv = None
    try:
        lv = lots_view(m)
    except Exception as e:  # the lots are optional: never stop the other alerts
        log("lots not read", m.key, f"{type(e).__name__}: {e}"[:200])
    state["_lot_view"] = lv
    if open_now is not None:
        pass_trades(m, state, s, now, cs, open_now, root)
    state.pop("_lot_view", None)
    pass_lots(m, state, s, now, lv, root)
    if lv_now is not None and cs is not None:
        pass_levels(m, state, s, now, cs, lv_now, root)
    for a in active if price_on and cs is not None else []:
        c, st_all[a["id"]] = engine.step(a, st_all.get(a["id"]), cs)
        if c is None:
            continue
        if a["kind"] == "price":
            text, tf = engine.price_text(m.label, a, c, m.dp), None
        else:
            text, tf = engine.zone_text(m.label, a, c, m.dp), a["zone"].get("tf") or None
        if a.get("note"):
            text += f" · {a['note']}"
        levels = [a["level"]] if a["kind"] == "price" else [a["zone"]["bottom"], a["zone"]["top"]]
        fire(m, a["kind"], f"TradeGenome · {m.label} {a['kind']} alert", text, None, root, settings=s, now=now,
             where=mark(m, c.open_ms, tf, levels), alert_id=a["id"])
    if m.live_dir and "ema5" in m.engines:
        try:
            pass_ema5(m, state, s, now, root, ema5_minutes)
            state.setdefault("ema5", {})["error"] = None
        except Exception as e:  # EMA5 is an experiment: its problem never stops the other alerts
            err = f"EMA5 pass failed: {type(e).__name__}: {e}"[:200]
            if (state.get("ema5") or {}).get("error") != err:
                log(err, m.key, traceback.format_exc(limit=3))
            state.setdefault("ema5", {})["error"] = err
    if m.live_dir and "emabuy" in m.engines:
        try:
            pass_emabuy(m, state, s, now, root, emabuy_minutes)
            state.setdefault("emabuy", {})["error"] = None
        except Exception as e:  # the EMA buy is an experiment: its problem never stops the other alerts
            err = f"EMA buy pass failed: {type(e).__name__}: {e}"[:200]
            if (state.get("emabuy") or {}).get("error") != err:
                log(err, m.key, traceback.format_exc(limit=3))
            state.setdefault("emabuy", {})["error"] = err
    if "trend200" in m.engines:
        try:
            pass_trend200(m, state, s, now, root, trend200_minutes)
            state.setdefault("trend200", {})["error"] = None
        except Exception as e:  # paper and by hand: its problem never stops the other alerts
            err = f"EMA200 trendline pass failed: {type(e).__name__}: {e}"[:200]
            if (state.get("trend200") or {}).get("error") != err:
                log(err, m.key, traceback.format_exc(limit=3))
            state.setdefault("trend200", {})["error"] = err
    if "asiabo" in m.engines:
        try:
            pass_asiabo(m, state, s, now, root, asiabo_minutes)
            state.setdefault("asiabo", {})["error"] = None
        except Exception as e:  # paper and by hand: its problem never stops the other alerts
            err = f"Asia box breakout pass failed: {type(e).__name__}: {e}"[:200]
            if (state.get("asiabo") or {}).get("error") != err:
                log(err, m.key, traceback.format_exc(limit=3))
            state.setdefault("asiabo", {})["error"] = err
    if "newsbr" in m.engines:
        try:
            pass_newsbr(m, state, s, now, root, newsbr_minutes)
            state.setdefault("newsbr", {})["error"] = None
        except Exception as e:  # paper and by hand: its problem never stops the other alerts
            err = f"News bracket pass failed: {type(e).__name__}: {e}"[:200]
            if (state.get("newsbr") or {}).get("error") != err:
                log(err, m.key, traceback.format_exc(limit=3))
            state.setdefault("newsbr", {})["error"] = err
    if "asiafvg" in m.engines:
        try:
            pass_asiafvg(m, state, s, now, root, asiafvg_minutes)
            state.setdefault("asiafvg", {})["error"] = None
        except Exception as e:  # paper and by hand: its problem never stops the other alerts
            err = f"Asia sweep FVG pass failed: {type(e).__name__}: {e}"[:200]
            if (state.get("asiafvg") or {}).get("error") != err:
                log(err, m.key, traceback.format_exc(limit=3))
            state.setdefault("asiafvg", {})["error"] = err
    if "rsi5232" in m.engines:
        try:
            pass_rsi5232(m, state, s, now, root)
            state.setdefault("rsi5232", {})["error"] = None
        except Exception as e:  # paper only: its problem never stops the other alerts
            err = f"RSI 52/32 pass failed: {type(e).__name__}: {e}"[:200]
            if (state.get("rsi5232") or {}).get("error") != err:
                log(err, m.key, traceback.format_exc(limit=3))
            state.setdefault("rsi5232", {})["error"] = err
    if m.key in ngfvg.MARKETS:
        try:
            pass_ngfvg(m, state, s, now, root, ngfvg_minutes)
            state.setdefault("ngfvg", {})["error"] = None
        except Exception as e:  # research on paper and by hand: its problem never stops the other alerts
            err = f"FVG after CHoCH pass failed: {type(e).__name__}: {e}"[:200]
            if (state.get("ngfvg") or {}).get("error") != err:
                log(err, m.key, traceback.format_exc(limit=3))
            state.setdefault("ngfvg", {})["error"] = err
    try:  # block rules on paper (control panel phase 2, SB-3 §4d): the owner's "paper" stages for this market
        pass_irpaper(m, state, s, now, root)
        state.setdefault("irpaper", {})["error"] = None
    except Exception as e:  # paper only: its problem never stops the other alerts
        err = f"Block-rule paper pass failed: {type(e).__name__}: {e}"[:200]
        if (state.get("irpaper") or {}).get("error") != err:
            log(err, m.key, traceback.format_exc(limit=3))
        state.setdefault("irpaper", {})["error"] = err
    return state


def pass_irpaper(m: store.Market, state: dict, s: dict, now: datetime, root: Path, rows=None, minutes=None) -> list[str]:
    """Every approved block rule the owner put on paper for this market (alerts/irpaper.py): one card per setup."""
    from bots.tradegenome_sentinel.alerts import irpaper
    from bots.tradegenome_sentinel.strategies import ir_eval
    live = rows is None
    rows = [r for r in (irpaper.stages() if live else rows) if ir_eval.MARKET.get(r["market"], r["market"]) == m.key]
    st = state.setdefault("irpaper", {})
    if live and irpaper.known_stages() is None:
        return []  # Laravel has not answered since the start: nothing is known to be off paper
    last = irpaper.ending(st, rows, int(now.timestamp() * 1000))
    if live:
        irpaper.keep_ending(m.key, last)
    rows = rows + last
    if not rows:
        return []
    mins = irpaper.market_minutes(m.key, now) if minutes is None else minutes
    out = []
    for row in rows:
        def send(step: str, x: dict, e: dict, row=row) -> None:
            ir, vid = e["ir"], int(row["version_id"])
            # a result is news of when the trade really closed: its legs often close before the chart's own exit, which is then still None
            at = (irpaper._end(x) or x.get("entry_ms") or x["conf_ms"]) if step == "result" else (x.get("entry_ms") if step == "entered" else x["conf_ms"])
            if step == "leg":
                at = x["news"]["at"]
            if step in ("live_off", "seconds"):  # the every-second check (alerts/legwatch.py): news of now
                at = now.timestamp() * 1000
            levels = [float(v) for v in (x.get("entry"), x.get("stop"), x.get("target")) if v is not None]
            names = [n for n, v in zip(("Entry", "SL", "TP"), (x.get("entry"), x.get("stop"), x.get("target"))) if v is not None]
            side = "options" if irpaper.has_legs(ir) else ("BUY" if x["side"] == "long" else "SELL")
            if irpaper.has_legs(ir):  # option legs: the chart shows the moment, the card lists the legs
                levels, names = [], []
            fire(m, "irpaper", f"TradeGenome · {m.label} {side} · {ir['name']} (paper) {step}", irpaper.text(step, x, e, m.label), None if m.port else cards.rule_story_url(f"irpaper|v{vid}|{x['conf_ms']}"), root,
                 push=int(now.timestamp() * 1000) - int(at or 0) <= (24 * 60 if step in ("result", "leg") else 15) * 60_000, settings=s, now=now,
                 where=mark(m, int(at or x["conf_ms"]), None, levels, names) if m.port else None,  # MCX: no chart viewer
                 irpaper_key=f"v{vid}|{x['conf_ms']}", event=step, version=row.get("version_number"),
                 card={"id": f"irpaper|v{vid}|{x['conf_ms']}", "head": f"🧩 {m.label} · {ir['name']} · paper",
                       "step": {"ready": "Order placed (paper)", "entered": "IN THE TRADE (paper)", "result": "Result",
                                "leg": "One leg changed", "live_off": "Live prices stopped", "seconds": "Checked every second"}[step],
                       "ready": step == "ready", "after": step in ("entered", "leg", "result", "live_off", "seconds"), "end": "done" if step == "result" else None})
        out += irpaper.step(st, row, mins, now, send)
    return out


rule_markets = store.rule_markets


def pass_rule_market(m: store.Market, state: dict, now: datetime, root: Path = store.ROOT) -> dict:
    """One rule-only market: its block rules on paper (irpaper), nothing else."""
    if not any(ir_eval_market(r) == m.key for r in irpaper_rows()) and not any(isinstance(x, dict) and x.get("row") for x in (state.get("irpaper") or {}).values()):
        return state
    s = store.load(m, root)["settings"]
    try:
        pass_irpaper(m, state, s, now, root)
        state.setdefault("irpaper", {})["error"] = None
    except Exception as e:  # paper only: its problem never stops the other alerts
        err = f"Block-rule paper pass failed: {type(e).__name__}: {e}"[:200]
        if (state.get("irpaper") or {}).get("error") != err:
            log(err, m.key, traceback.format_exc(limit=3))
        state.setdefault("irpaper", {})["error"] = err
    return state


def irpaper_rows() -> list[dict]:
    from bots.tradegenome_sentinel.alerts import irpaper
    return irpaper.stages()


def ir_eval_market(row: dict) -> str:
    from bots.tradegenome_sentinel.strategies import ir_eval
    return ir_eval.MARKET.get(row["market"], row["market"])


def pass_strategy_news(m: store.Market, state: dict, now: datetime, root: Path = store.ROOT) -> None:
    """A strategy put on paper or taken off, or one that can't be worked out: written to the lists, nothing is sent."""
    from bots.tradegenome_sentinel.alerts import irpaper
    rows = irpaper.known_stages()
    mine = None if rows is None else [r for r in rows if ir_eval_market(r) == m.key]

    def name_of(r: dict) -> str | None:
        e = irpaper.export(r.get("ir_file") or "")
        return e and e["ir"]["name"] + (f", version {r['version_number']}" if r.get("version_number") else "")
    now_ms = int(now.timestamp() * 1000)
    names = {e: decisions.NAMES.get(e, e) for e in (*m.engines, *(("ngfvg",) if m.key in ngfvg.MARKETS else ()))}
    if on := [*(mine or []), *irpaper.ending_now(m.key)]:
        names["irpaper"] = " and ".join(dict.fromkeys(name_of(r) or "A builder strategy" for r in on))
    url = appmap.local_url(m.port, "/?mode=live") if m.port else None
    for row in (*strategy_news.stage_rows(state, mine, name_of, now_ms, url, {str(r["version_id"]) for r in irpaper.ending_now(m.key)}), *strategy_news.trouble_rows(state, names, now_ms, url)):
        store.record(m, row, root)
        log("NEWS", m.key, row["title"], row["text"])


def loop() -> None:
    from bots.tradegenome_sentinel.live.feed import http_get
    states = {k: store.load_state(m) or initial_state(m) for k, m in store.MARKETS.items()}
    rules = rule_markets()
    rstates = {k: store.load_state(m) or {} for k, m in rules.items()}
    for k, m in store.MARKETS.items():
        store.save_state(m, states[k])
    log(f"alerts up: {', '.join(m.label for m in store.MARKETS.values())}; telegram "
        f"{'on' if all(notify.telegram_config()) else 'off'}")
    while True:
        for k, m in store.MARKETS.items():
            try:
                states[k] = pass_market(m, states[k], datetime.now(UTC), http_get)
                pass_strategy_news(m, states[k], datetime.now(UTC))
                store.save_state(m, states[k])
            except Exception:  # one market's problem never stops the other or the loop
                log("pass failed", k, traceback.format_exc(limit=3))
        for k, m in rules.items():
            try:
                rstates[k] = pass_rule_market(m, rstates[k], datetime.now(UTC))
                pass_strategy_news(m, rstates[k], datetime.now(UTC))
                store.save_state(m, rstates[k])
            except Exception:  # noqa: BLE001
                log("pass failed", k, traceback.format_exc(limit=3))
        time.sleep(POLL_SECONDS)


def telegram_setup() -> int:
    from bots.tradegenome_sentinel.store.db import SENTINEL_ENV, _read_env
    token, chat = notify.telegram_config()
    if not token:
        print("Add SENTINEL_TELEGRAM_TOKEN=<token from @BotFather> to bots/tradegenome_sentinel/.env first.")
        return 2
    if not chat:
        chats = notify.find_chat_id(token)
        if not chats:
            print("No chat found: open your bot in Telegram, send it any message (e.g. /start), then run this again.")
            return 2
        chat = chats[-1]["id"]
        env = _read_env(SENTINEL_ENV)
        if "SENTINEL_TELEGRAM_CHAT_ID" not in env:
            with open(SENTINEL_ENV, "a", encoding="utf-8") as f:
                f.write(f"\nSENTINEL_TELEGRAM_CHAT_ID={chat}\n")
        print(f"chat {chats[-1]['name'] or chat} saved")
    print("test:", notify.telegram("TradeGenome Sentinel: Telegram alerts are on."))
    return 0


def main(argv: list[str]) -> int:
    if not argv:
        loop()
        return 0
    cmd = argv[0]
    if cmd == "test":
        m = store.MARKETS.get(argv[1] if len(argv) > 1 else "natgas", store.MARKETS["natgas"])
        s = {**store.load(m)["settings"], "snooze_until": None}  # the market's channels; a pause never hides a test
        fire(m, "test", f"TradeGenome · {m.label} test alert", f"{m.label} test alert · alerts reach you here",
             appmap.local_url(m.port, "/?mode=live"), store.ROOT, settings=s)
        return 0
    if cmd == "telegram-setup":
        return telegram_setup()
    if cmd == "notify" and len(argv) >= 4:
        m = store.MARKETS.get(argv[1], SYSTEM)
        fire(m, "health", argv[2], argv[3], appmap.local_url(m.port, "/?mode=live"), store.ROOT)
        return 0
    print(__doc__)
    return 2


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
