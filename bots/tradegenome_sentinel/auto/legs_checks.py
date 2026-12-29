"""The checks before a trade with legs opens on NSE or MCX (doc 115 §4). Each gives {name, ok, why}; ok None = not known,
which counts as a no for a real order. Money is in rupees after charges; every limit is the owner's, from
the Auto trade page (broker/rules.owned): a real order is refused while one of them is not set, the dry run uses the proposed number."""
from __future__ import annotations

import time
from datetime import date, datetime
from datetime import time as clock

from bots.tradegenome_sentinel.auto.legs import limit_price, moved
from bots.tradegenome_sentinel.broker import rules
from bots.tradegenome_sentinel.options import catalog, charges, expiries, history, margin

REAL_ONLY = ("the owner's switch", "the broker's order door", "stage", "paper gate", "money in the account", "order size words",
             "order size", "lots",
             "risk of this trade", "risk of all open trades", "loss of the day", "open trades")  # his limits: told in a dry run, they stop a real order


def _c(name: str, ok, why: str = "") -> dict:
    return {"name": name, "ok": ok, "why": why}


def fees(legs: list[dict], und: dict, broker: str, day: str) -> float:
    """Charges of opening every leg at its price and closing it at the same one."""
    total = 0.0
    for lg in legs:
        seg = und.get("futures_charges_segment") if lg["kind"] == "FUT" else und.get("charges_segment")
        for sell in (False, True):
            total += charges.segment_order_inr(seg, lg["entry"], round(lg["qty"]), sell, broker, day)["total"]
    return total


def planned_loss(legs: list[dict], feed: dict, sig: dict, safety_pct: float | None) -> tuple[float | None, str]:
    """The most this trade plans to lose before charges, and which limit says so: the rule's own ₹ or % loss exit, every
    leg's own stop hit, the structure's worst (bought legs cover the sold ones), or every resting safety stop hit."""
    paid = sum(lg["entry"] * lg["qty"] for lg in legs if lg["side"] == "buy" and lg["kind"] != "FUT")
    cash = abs(sum(lg["entry"] * lg["qty"] * (1 if lg["side"] == "buy" else -1) for lg in legs if lg["kind"] != "FUT"))
    ways: list[tuple[float, str]] = []
    for x in feed.get("exits") or []:
        if x["kind"] == "loss_inr":
            ways.append((float(x["value"]), "the rule's own loss exit"))
        elif x["kind"] == "loss_pct_of_premium" and cash:
            ways.append((cash * float(x["value"]) / 100, "the rule's own loss exit"))
    if sig.get("max_loss_inr") is not None:
        ways.append((abs(float(sig["max_loss_inr"])), "the bought legs cover the rest"))
    each = []
    for lg in legs:
        st = ((feed.get("leg_rules") or {}).get(str(lg["n"])) or {}).get("stop")
        each.append(None if not st else lg["entry"] * lg["qty"] * float(st["value"]) / 100 if st["unit"] == "pct" else
                    float(st["value"]) * (1 if st["unit"] == "inr" else lg["qty"]))
    if all(e is not None for e in each):
        ways.append((sum(each), "every leg's own stop"))
    if safety_pct and not any(lg["kind"] == "FUT" for lg in legs):
        ways.append((sum(lg["entry"] * lg["qty"] * safety_pct / 100 for lg in legs if lg["side"] == "sell") + paid, "the stops resting at the exchange"))
    return min(ways) if ways else (None, "no limit on the loss")


CALENDAR = {"nse": "NSE_IDX", "mcx": "MCX_FUT"}  # the calendar rows that speak for each exchange (market:calendar-keep)
_rows: dict[str, tuple[float, date, object]] = {}


def _calendar_row(venue: str, day: date):
    """Today's row of Laravel's trading calendar, read once a minute. None = nothing unusual known, or the database is away."""
    hit = _rows.get(venue)
    if hit and hit[1] == day and time.monotonic() - hit[0] < 60:
        return hit[2]
    try:
        from bots.tradegenome_sentinel.data import nse_calendar
        from bots.tradegenome_sentinel.store import db
        conn = db.connect()
        try:
            row = nse_calendar.one_day(conn, CALENDAR[venue], day)
        finally:
            conn.close()
    except Exception:  # noqa: BLE001 - an exit must not wait for the calendar: the usual hours count
        row = hit[2] if hit and hit[1] == day else None
    _rows[venue] = (time.monotonic(), day, row)
    return row


def hours(venue: str, now_ms: int) -> tuple[int, int] | None:
    """When orders are taken on the day of now_ms (open, close), without the NSE pre-open; None = closed all day."""
    from bots.tradegenome_sentinel import session_catalog
    if venue not in CALENDAR:
        return None
    day = history.ist_day(now_ms)
    at = lambda t: int(datetime.combine(day, t, history.IST).timestamp() * 1000)  # noqa: E731
    row = _calendar_row(venue, day)
    if row is not None:
        return (at(row.open), at(row.close)) if row.trading else None
    c = session_catalog.catalog()["indian"][venue]
    if day.isoweekday() not in c["days"]:
        return None
    opens = next(b["start"] for b in c["buckets"] if b["id"] != "nse_pre")
    return at(clock.fromisoformat(opens)), at(history.day_close(day, venue))


def session_open(venue: str, now_ms: int) -> bool:
    h = hours(venue, now_ms)
    return h is not None and h[0] <= now_ms < h[1]


def last_call(expiry: str, venue: str, now_ms: int, cfg: dict) -> bool:
    """Must a leg of this expiry be closed now, whatever its rule says? (venues.*.out_before_expiry)"""
    x = ((cfg["venues"].get(venue) or {}).get("out_before_expiry")) or None
    h = hours(venue, now_ms)
    if not x or not h:
        return False
    day, last = history.ist_day(now_ms), expiries.close_day(date.fromisoformat(expiry), x["days"])
    return day > last or (day == last and now_ms >= h[1] - x["minutes"] * 60_000)


def check(feed: dict, sig: dict, plan: list[dict], quotes: dict, now_ms: int, *, real: bool, cfg: dict, open_risk: float, open_trades: int, day_net: float,
          positions: dict | None, others: set[str], funds: float | None, gate: tuple[bool | None, str], orders_on: bool | None, broker: str, pin: bool = False) -> dict:
    """open_risk, open_trades, day_net: this exchange's own. plan: the legs with their contract, qty in the underlying's money units and order quantity (legs_run.plan)."""
    und = catalog.underlying(feed["underlying"]) or {}
    venue, e = und.get("venue", ""), cfg["entry"]
    v, lim = cfg["venues"].get(venue) or {}, lambda n: rules.limit(cfg, n, real, venue)  # noqa: E731
    out = []
    age, fresh = (now_ms - sig["at_ms"]) / 1000, e["signal_fresh_pin_s" if pin else "signal_fresh_s"]
    out.append(_c("signal fresh", 0 <= age <= fresh, f"{age:.0f} s old, at most {fresh}"))
    out.append(_c("rule running", now_ms - feed["at_ms"] <= e["file_fresh_s"] * 1000, f"its last look was {(now_ms - feed['at_ms']) / 1000:.0f} s ago"))
    out.append(_c("market open", session_open(venue, now_ms), "the exchange is closed"))
    left = min((date.fromisoformat(lg["contract"]["expiry"]) - history.ist_day(now_ms)).days for lg in plan)
    need = v.get("no_entry_days_before_expiry", 0)
    late = any(last_call(lg["contract"]["expiry"], venue, now_ms, cfg) for lg in plan)
    out.append(_c("expiry", left >= need and not late, "too close to the expiry to open" if late else f"{left} days to expiry, at least {need}"))
    lots = lim("max_lots")
    out.append(_c("lots", None if lots is None else all(lg["lots"] <= lots for lg in plan), f"at most {lots} a leg" if lots else "your limit is not set"))
    fz = (v.get("freeze_qty") or {}).get(feed["underlying"])
    out.append(_c("order size", all(lg["lots"] == 1 or (fz and lg["quantity"] <= fz) for lg in plan), "larger than one lot needs the exchange's limit per order in the settings"))
    out.append(_c("order size words", all(lg["contract"]["counts"] in ("units", "lots") for lg in plan), "the broker has not confirmed if it counts units or lots here"))
    wide, none = [], []
    for lg in plan:
        q = quotes.get(lg["contract"]["token"]) or {}
        if not q.get("bid") or not q.get("ask"):
            none.append(lg["slot"])
        elif (q["ask"] - q["bid"]) / ((q["ask"] + q["bid"]) / 2) * 100 > e["max_spread_pct"]:
            wide.append(lg["slot"])
    out.append(_c("prices", not none, f"no price on both sides for leg {', '.join(none)}"))
    out.append(_c("spread", not wide, f"wider than {e['max_spread_pct']}% on leg {', '.join(wide)}"))
    far = []  # every leg before the first order: a leg sold and bought back at once costs money for nothing (dry run of 28 Dec 2026)
    for lg in plan:
        px = limit_price(quotes.get(lg["contract"]["token"]) or {}, lg["side"] == "buy", lg["contract"]["tick"], e["protect_pct"])
        if px and (m := moved(px, lg["entry"], lg["side"])) > e["slip_pct"] + e["protect_pct"]:
            far.append(f"leg {lg['slot']} {m:.1f}%")
    out.append(_c("price moved", not far, f"worse than the rule's price by more than {e['slip_pct']}%: {', '.join(far)}"))
    busy = [lg["contract"]["symbol"] for lg in plan if lg["contract"]["token"] in others or (positions or {}).get(lg["contract"]["token"])]
    out.append(_c("your own trades", None if positions is None else not busy, f"already held: {', '.join(busy)}" if busy else "positions could not be read"))
    loss, how = planned_loss(plan, feed, sig, lim("safety_stop_pct"))
    cost = fees(plan, und, broker, rules.day_of(now_ms))
    risk = None if loss is None else round(loss + cost, 2)
    top = lim("risk_per_trade_inr")
    out.append(_c("risk of this trade", None if risk is None or top is None else risk <= top,
                  "your ₹ limit is not set" if top is None else how if risk is None else f"plans to lose up to ₹{risk:,.0f} ({how}), at most ₹{top:,.0f}"))
    allr = lim("open_risk_inr")
    out.append(_c("risk of all open trades", None if risk is None or allr is None else open_risk + risk <= allr,
                  "your ₹ limit is not set" if allr is None else f"₹{open_risk + (risk or 0):,.0f} together, at most ₹{allr:,.0f}"))
    dayl = lim("day_loss_inr")
    out.append(_c("loss of the day", None if dayl is None or risk is None else day_net - risk >= -dayl,
                  "your ₹ limit is not set" if dayl is None else f"today ₹{day_net:,.0f} and this trade may lose ₹{risk or 0:,.0f}, together at most ₹{dayl:,.0f}"))
    n = lim("max_open_trades")
    out.append(_c("open trades", None if n is None else open_trades < n, "your limit is not set" if n is None else f"{open_trades} open, at most {n}"))
    out.append(_c("safety stop", lim("safety_stop_pct") is not None or not any(lg["side"] == "sell" for lg in plan), "how far the stop at the exchange sits is not set"))
    need_inr = margin.at_entry([{**lg, "entry_ms": now_ms, "expiry": lg["expiry"]} for lg in plan], feed["underlying"])
    out.append(_c("money in the account", None if need_inr is None or funds is None else funds >= need_inr,
                  "could not be read" if funds is None else f"needs about ₹{need_inr or 0:,.0f} (our estimate), ₹{funds:,.0f} free"))
    out.append(_c("the owner's switch", bool((cfg.get("real_orders") or {}).get(venue)), f"real orders are off for {venue.upper()} on the Auto trade page"))
    out.append(_c("the broker's order door", orders_on, "the sidecar's own order switch is off"))
    out.append(_c("stage", rules.one_click(cfg, feed["version_id"], feed["market"]), "the rule is not on One-click on the Auto trade page"))
    out.append(_c("paper gate", gate[0], gate[1]))
    failed = [c for c in out if c["ok"] is not True and (real or c["name"] not in REAL_ONLY)]
    return {"pass": not failed, "failed": [c["name"] for c in failed], "why": "; ".join(f"{c['name']}: {c['why']}" for c in failed),
            "for_real": [c["name"] for c in out if c["ok"] is not True], "checks": out, "risk_inr": risk, "risk_from": how, "margin_inr": need_inr}
