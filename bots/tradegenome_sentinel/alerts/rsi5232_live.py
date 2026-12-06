"""RSI 52/32 NIFTY options — the live paper step (104_RSI_5232_NIFTY.md). The rule is alerts/rsi5232.py; this module
keeps the paper position in the alert state and says what happened; alerts/__main__.py pass_rsi5232 fires the cards.

`io` gives the outside world, so tests run on fakes:
  io.hourly(since_ms) -> [candle]                   NIFTY 1-hour candles (rsi5232.hourly) from instrument_bars
  io.cal                                            the NSE calendar (data/nse_calendar.py)
  io.expiries(today) -> [date]                      listed NIFTY option expiries (Kotak, instrument_master)
  io.chain(expiry, strikes, typs) -> {k: {typ: quote}}   live Kotak quotes (options/kotak_chain.py)

State (state["rsi5232"]): pos (the open paper position), trades (closed, newest last), done_ms (newest final candle
worked on), pending (an action waiting for prices), rolled (months whose roll is done), status, started.
An action whose prices are missing waits as `pending` and is tried again on the next pass (the card says so once).
"""
from __future__ import annotations

from datetime import UTC, date, datetime

from bots.tradegenome_sentinel.alerts import rsi5232 as R

TRADE_UNTIL = (15, 45)  # IST: NIFTY options trade to 15:45 from 7 Dec 2026 (closing auction 15:30–15:40)
KEEP = 300


def _ist(ms: int) -> datetime:
    return datetime.fromtimestamp(ms / 1000, UTC) + R.IST


def can_trade(now_ms: int, cal) -> bool:
    t = _ist(now_ms)
    if not cal.day(t.date()).trading:
        return False
    return (9, 15) <= (t.hour, t.minute) < TRADE_UNTIL


def _hedge(io, d: date, expiry: date, k: float, typ: str) -> tuple[float, dict] | None:
    """The hedge strike k, else the nearest strike further out of the money (up to 1,000 points) with a price."""
    ks = [k + s if typ == "CE" else k - s for s in range(0, 1001, 50)]
    ch = io.chain(expiry, ks, (typ,))
    for kk in ks:
        q = (ch.get(kk) or {}).get(typ)
        if q and (q.get("ltp") or q.get("bid") or q.get("ask")):
            return kk, q
    return None


def open_position(io, side: str, now_ms: int, spot: float, after_roll: bool) -> tuple[dict | None, str]:
    """A new paper position for `side` at live prices, or (None, why)."""
    d = R.ist_date(now_ms)
    ex = io.expiries(d)
    typ = side
    pick = e = ch = None
    for skip in (0, 1):
        e = R.quarterly_after(ex, d, skip)
        if e is None:
            continue
        ch = io.chain(e, R.candidates(spot), ("CE", "PE"))
        pick = R.choose(ch, spot, typ, R.years(now_ms, e))
        if pick:
            break
    if not pick:
        return None, "no quarterly strike could be priced"
    he = R.hedge_expiry(ex, d, after_roll)
    hk = R.hedge_strike(pick["strike"], typ)
    got = _hedge(io, d, he, hk, typ) if he else None
    sq = ch[pick["strike"]][typ]
    sold = R.leg("sold", typ, e, pick["strike"], sq.get("token"), now_ms, sq)
    if sold["open_px"] is None:
        return None, "the sold option has no price"
    legs = [sold]
    if got:
        legs.append(R.leg("hedge", typ, he, got[0], got[1].get("token"), now_ms, got[1]))
    return {"side": side, "spot": spot, "delta": pick["delta"], "iv": pick["iv"], "forward": pick["forward"], "legs": legs,
            "closed": [], "rolls": []}, ""


def _quote(io, lg: dict) -> dict | None:
    e = date.fromisoformat(lg["expiry"])
    return (io.chain(e, [lg["strike"]], (lg["typ"],)).get(lg["strike"]) or {}).get(lg["typ"])


def close_legs(io, legs: list[dict], now_ms: int, why: str) -> tuple[list[dict], bool]:
    out, ok = [], True
    for lg in legs:
        c = R.close_leg(lg, now_ms, _quote(io, lg), why)
        ok = ok and c["net_pts"] is not None
        out.append(c)
    return out, ok


def status(st: dict, bars: list[dict], now_ms: int) -> dict:
    side, r = R.side_now(bars)
    last = bars[-1] if bars else None
    return {"state": "in" if st.get("pos") else "waiting", "rsi": r, "signal_side": side,
            "last_candle_ms": last["close_ms"] if last else None, "nifty": last["close"] if last else None,
            "pending": (st.get("pending") or {}).get("what")}


def gap_days(sigs: list[dict], sig: dict) -> int | None:
    """Calendar days between the IST day of the signal before `sig` and the IST day of `sig` (version 0.2's measure)."""
    i = next((k for k, x in enumerate(sigs) if x["ms"] == sig["ms"]), None)
    if not i:
        return None
    return (R.ist_date(sig["ms"]) - R.ist_date(sigs[i - 1]["ms"])).days


def step(st: dict, io, now_ms: int, skip_short_days: int | None = None, tag: str | None = None) -> list[dict]:
    """One pass. Returns events for the cards: {"event": open|join|result|roll|hedge_roll|no_price|sit_out, ...}.
    `skip_short_days` (version 0.2, doc 104 §7): a signal that comes ≤ that many calendar days after the previous
    signal closes the open position as usual but opens nothing — flat until the next signal, judged the same way."""
    cal = io.cal
    since = now_ms - R.WARM_DAYS * 86_400_000
    bars = R.final(io.hourly(since), now_ms)
    st["status"] = status(st, bars, now_ms)
    if not bars:
        return []
    sigs = R.signals(bars)
    events: list[dict] = []
    if not st.get("started"):
        st["started"], st["done_ms"] = True, bars[-1]["close_ms"]
        if not st.get("pos") and sigs:
            g = gap_days(sigs, sigs[-1]) if skip_short_days else None
            if g is not None and g <= skip_short_days:  # 0.2: the running side came from a quick flip — start flat
                st["sat_out"] = {"sig": sigs[-1], "gap_days": g, "ms": now_ms}
            else:
                st["pending"] = {"what": "join", "sig": sigs[-1]}
    new = [s for s in sigs if s["ms"] > st.get("done_ms", 0)]
    st["done_ms"] = bars[-1]["close_ms"]
    if new:
        sig = new[-1]
        held = (st.get("pos") or {}).get("side") or ((st.get("pending") or {}).get("sig") or {}).get("side")
        sat = (st.get("sat_out") or {}).get("sig", {}).get("side")
        if sig["side"] != (held or sat) or (st.get("pending") or {}).get("what") == "join":
            g = gap_days(sigs, sig) if skip_short_days else None
            if g is not None and g <= skip_short_days:
                st["pending"] = {"what": "sit_out", "sig": sig, "gap_days": g, "skipped": len(new) - 1}
            else:
                st["pending"] = {"what": "flip" if st.get("pos") else "open", "sig": sig, "skipped": len(new) - 1}
    d = R.ist_date(now_ms)
    month = d.strftime("%Y-%m")
    if (st.get("pos") and month not in (st.get("rolled") or []) and d == R.roll_day(d, cal)
            and now_ms >= R.roll_ms(d, cal) and not st.get("pending")):
        st["pending"] = {"what": "roll", "month": month}
    if not st.get("pending") or not can_trade(now_ms, cal):
        return events
    p = st["pending"]
    spot = bars[-1]["close"]
    if p["what"] == "sit_out":  # 0.2: close what is open, open nothing
        if st.get("pos"):
            closed, ok = close_legs(io, st["pos"]["legs"], now_ms, "signal")
            if not ok:
                return _no_price(st, events, "closing the position")
            trade = _finish(st, closed, now_ms, "opposite signal")
            events.append({"event": "result", "trade": trade, "why": "opposite RSI signal"})
        st["sat_out"] = {"sig": p["sig"], "gap_days": p["gap_days"], "ms": now_ms}
        st["pending"] = None
        events.append({"event": "sit_out", "sig": p["sig"], "gap_days": p["gap_days"]})
        return events
    if p["what"] in ("flip", "open", "join"):
        if st.get("pos"):
            closed, ok = close_legs(io, st["pos"]["legs"], now_ms, "signal")
            if not ok:
                return _no_price(st, events, "closing the position")
            trade = _finish(st, closed, now_ms, "opposite signal")
            events.append({"event": "result", "trade": trade, "why": "opposite RSI signal"})
        pos, why = open_position(io, p["sig"]["side"], now_ms, spot, R.after_roll(now_ms, cal))
        if pos is None:
            st["pos"] = None
            return _no_price(st, events, why, side=p["sig"]["side"])
        pos.update(key=(f"{tag}:" if tag else "") + R.key(p["sig"]["side"], p["sig"]["ms"]), since_ms=now_ms, signal=p["sig"], joined=p["what"] == "join")
        st["pos"], st["pending"], st["sat_out"] = pos, None, None
        events.append({"event": "join" if pos["joined"] else "open", "pos": pos, "sig": p["sig"]})
        return events
    if p["what"] == "roll":
        pos = st["pos"]
        sold = pos["legs"][0]
        e = date.fromisoformat(sold["expiry"])
        if (e.year, e.month) == (d.year, d.month):  # the sold leg expires this month: roll both
            closed, ok = close_legs(io, pos["legs"], now_ms, "roll")
            if not ok:
                return _no_price(st, events, "rolling to the next quarterly")
            new, why = open_position(io, pos["side"], now_ms, spot, True)
            if new is None:
                return _no_price(st, events, why)
            pos["closed"] += closed
            pos["legs"], pos["delta"], pos["rolled_ms"] = new["legs"], new["delta"], now_ms
            pos["rolls"].append({"ms": now_ms, "what": "main"})
            events.append({"event": "roll", "pos": pos, "closed": closed, "what": "rolled to the next quarterly"})
        else:
            hedges = [lg for lg in pos["legs"] if lg["role"] == "hedge"]
            he = R.hedge_expiry(io.expiries(d), d, True)
            if hedges and (date.fromisoformat(hedges[0]["expiry"]).year, date.fromisoformat(hedges[0]["expiry"]).month) <= (d.year, d.month):
                closed, ok = close_legs(io, hedges, now_ms, "hedge_roll")
                got = _hedge(io, d, he, hedges[0]["strike"], hedges[0]["typ"]) if he else None
                if not ok or not got:
                    return _no_price(st, events, "rolling the hedge")
                pos["closed"] += closed
                pos["legs"] = [sold, R.leg("hedge", sold["typ"], he, got[0], got[1].get("token"), now_ms, got[1])]
                pos["rolled_ms"] = now_ms
                pos["rolls"].append({"ms": now_ms, "what": "hedge"})
                events.append({"event": "hedge_roll", "pos": pos, "closed": closed, "what": "hedge rolled to next month"})
        st["rolled"] = [*(st.get("rolled") or []), p["month"]][-24:]
        st["pending"] = None
    return events


def _no_price(st: dict, events: list[dict], why: str, side: str | None = None) -> list[dict]:
    p = st["pending"]
    if not p.get("told"):
        p["told"] = True
        events.append({"event": "no_price", "what": why, "side": side or (st.get("pos") or {}).get("side") or p.get("sig", {}).get("side")})
    p["tries"] = p.get("tries", 0) + 1
    return events


def _finish(st: dict, closed: list[dict], now_ms: int, why: str) -> dict:
    pos = st["pos"]
    legs = pos["closed"] + closed
    net = round(sum(lg["net_pts"] for lg in legs if lg["net_pts"] is not None), 2)
    trade = {"key": pos["key"], "side": pos["side"], "since_ms": pos["since_ms"], "until_ms": now_ms, "joined": pos.get("joined"),
             "signal": pos["signal"], "delta": pos.get("delta"), "rolls": pos.get("rolls"), "legs": legs, "net_pts": net,
             "why": why}
    st["trades"] = [*(st.get("trades") or []), trade][-KEEP:]
    st["pos"] = None
    return trade
