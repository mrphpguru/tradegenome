"""THE position evaluator (SC-1 R19 library first; multi-leg plan M3, owner 20 Dec 2026: one builder, one engine).

A rule with `position` (rule format v2) still runs on its chart (strategies/ir_eval.py finds the moments). Over each
chart trade this prices the legs on the stored chain (options/history.py):

  · open at the chart trade's entry: each leg's kind (CE / PE, or the signal's side), expiry rule and strike rule are
    resolved on that moment's chain (options/expiries.py, options/strikes.py); fills per config/option_rules.json ›
    fills (options/pricing.test_fill). Any leg without a price → the whole position is not opened (reason kept).
  · close at the chart trade's exit, or earlier at the first capture where a position exit hits (loss / profit in ₹ or
    % of the premium), or a leg's expiry (settled at its last price that day).
  · money in rupees: gross from the fills, charges per order from options/charges.py (standard rates, brokerage by
    broker), net = gross − charges. Greeks / IV are estimates for display only.

Pure: the chain source is passed in, so tests and replay give the same answers.
"""
from __future__ import annotations

import json
import time as clock
from bisect import bisect_right
from datetime import date, datetime, time, timedelta

from bots.tradegenome_sentinel.options import catalog, charges, expiries, history, pricing, strikes

YEAR_MS = 365 * 86_400_000


KEEP_BACK_MS = 86_400_000  # an open paper trade is kept as it stood a day ago: a price that is stored late still counts
SETTLED_MS = 300_000  # its fills are fixed once prices this much newer are stored


def _kind(leg: dict, sg: int) -> str:
    k = leg["kind"]
    if k == "signal":
        return "CE" if sg == 1 else "PE"
    if k == "signal_opposite":
        return "PE" if sg == 1 else "CE"
    if k == "signal_future":
        return "FUT"
    return k


def _side(leg: dict, sg: int) -> str:
    """A signal_future leg trades with the signal: its side as written on an up signal, the other side on a down one."""
    if leg["kind"] == "signal_future" and sg == -1:
        return "sell" if leg["side"] == "buy" else "buy"
    return leg["side"]


def _years(ms: int, expiry: date, venue: str = "nse") -> float:
    return max(history.expiry_ms(expiry, venue) - ms, 60_000) / YEAR_MS


def _contracts(und: dict, src) -> list:
    """The underlying's stored futures (options/series.contracts), read once per chain source; [] without them."""
    from bots.tradegenome_sentinel.options import series
    conn, prefix = getattr(src, "conn", None), und.get("future_prefix")
    if conn is None or not prefix:
        return []
    cache = src.__dict__.setdefault("_contracts", {}) if hasattr(src, "__dict__") else {}
    k = (prefix, clock.time() // 86_400)  # a paper source lives for weeks: new contracts are listed meanwhile
    cons = cache.get(k)
    if cons is None:
        try:
            cons = cache[k] = series.contracts(conn, prefix)
        except Exception:  # noqa: BLE001 — a chain source with no instruments table: the parity forward
            cons = cache[k] = []
    return cons


def _future(und: dict, snap: history.Snap, expiry: date, src) -> float | None:
    """What a future leg of this expiry trades at. The capture stores the front future only: once the front is another contract, the
    leg's own 1-minute closes are read, so a leg held for weeks is never priced on the month it does not hold."""
    from bots.tradegenome_sentinel.options import series
    cons = _contracts(und, src)
    want = series.settles_on(cons, expiry)
    if want is None or series.front_on(cons, history.ist_day(snap.ms)) == want:
        return snap.future
    day = history.ist_day(snap.ms)
    kept = src.__dict__.setdefault("_own_closes", {})
    k = (want[0], day)
    if k not in kept or (kept[k][0] or [0])[-1] < snap.ms:  # today's list grows
        while len(kept) > 8:
            kept.pop(next(iter(kept)))
        kept[k] = series.day_closes(src.conn, *k)
    at, px = kept[k]
    i = bisect_right(at, snap.ms) - 1
    return px[i] if i >= 0 and snap.ms - at[i] <= history.STALE_MS else None


def base_price(und: dict, snap: history.Snap, lg: dict, src) -> float | None:
    """What a leg's strike is measured against now, as when it was opened (atm_ref): the future its expiry settles on."""
    if lg["kind"] == "FUT":
        return None
    px = _future(und, snap, date.fromisoformat(lg["expiry"]), src) if und.get("future_prefix") else snap.future
    return None if px is None else round(px, 2)


def _bases(legs: list[dict], m: int, und: dict, src) -> dict:
    out: dict = {}
    for lg in legs:
        snap = src.snapshot(m, date.fromisoformat(lg["expiry"]))
        if snap and (v := base_price(und, snap, lg, src)) is not None:
            out[lg["n"]] = v
    return out


def expiry_price(und: dict, snap: history.Snap, expiry: date, t: float, src=None) -> tuple[float | None, str]:
    """The price an expiry's options are priced against (owner 25 Dec 2026, MCX natgas: the stored future_ref is the
    FRONT future, but the January options settle on the January future): (price, "future" | "<Mon> future" |
    "forward"). The capture's own future when it is the contract these options settle on (options/series.settles_on);
    else that contract's own 1-minute close; else the chain's put-call parity forward. An underlying with no
    future_prefix (NSE) keeps the capture's future."""
    from bots.tradegenome_sentinel.options import series
    conn = getattr(src, "conn", None)
    prefix = und.get("future_prefix")
    if not prefix:
        return (snap.future, "future") if snap.future else (pricing.forward(snap.chain, t), "forward")
    cons = _contracts(und, src)
    want = series.settles_on(cons or [], expiry)
    if want is not None:
        if snap.future and series.front_on(cons, history.ist_day(snap.ms)) == want:
            return snap.future, "future"
        px = series.price_at(conn, want[0], snap.ms)
        if px:
            return px, f"{want[1]:%b} future"
    fwd = pricing.forward(snap.chain, t)
    if fwd:
        return fwd, "forward"
    return (snap.future, "future") if snap.future and not cons else (None, "")


def _atm_price(und: dict, snap: history.Snap, t: float, expiry: date | None = None, src=None, ref: str | None = None) -> float | None:
    """The ATM reference of a leg. ref (else the underlying's atm_from in config/option_underlyings.json): "future" =
    the capture's front future (NSE), "expiry_future" = the price of the future this expiry settles on (expiry_price;
    MCX from 25 Dec 2026), anything else = the parity forward."""
    how = ref or und.get("atm_from")
    if how == "expiry_future" and expiry is not None:
        px, _ = expiry_price(und, snap, expiry, t, src)
        if px:
            return px
    if how == "future" and snap.future:
        return snap.future
    return pricing.forward(snap.chain, t) or snap.future


def _open_leg(i: int, lg: dict, t_ms: int, sg: int, src, und: dict, lot, exp: date, ref: str | None,
              done: list, kinds: list) -> tuple[dict | None, str]:
    """One leg opened at t_ms on the expiry `exp`, or (None, why). done / kinds: the strikes and kinds of the legs before
    it (a 'points from leg' rule reads them)."""
    venue, kind = und.get("venue", "nse"), _kind(lg, sg)
    snap = src.snapshot(t_ms, exp)
    if snap is None or not snap.chain:
        return None, f"leg {i + 1}: no stored chain for the {exp} expiry at that moment"
    t = _years(t_ms, exp, venue)
    side = _side(lg, sg)
    sell = side == "sell"
    qty = int(lg.get("lots", 1)) * lot
    if kind == "FUT":
        px, how, k, iv = _future(und, snap, exp, src), "future", None, None
        if not px:
            return None, f"leg {i + 1}: no future price at that moment"
    else:
        if (ref or und.get("atm_from")) == "expiry_future":
            atm_px, atm_from = expiry_price(und, snap, exp, t, src)
        else:
            atm_px, atm_from = _atm_price(und, snap, t, exp, src, ref), _ref_name(und, snap, ref)
        if atm_px is None:
            return None, f"leg {i + 1}: no underlying price at that moment"
        k = strikes.resolve(lg.get("strike") or {}, snap.chain, atm_px, catalog.step(und, snap.chain, atm_px), t, kind,
                            follow=lg["kind"] in ("signal", "signal_opposite"), done=done, kinds=kinds)
        if k is None:
            return None, f"leg {i + 1}: no priced strike for {catalog.strike_words(lg.get('strike') or {}, kind)}"
        q = snap.chain[k][kind]
        px, how = pricing.test_fill(q, sell, und["id"])
        if px is None:
            return None, f"leg {i + 1}: no price for {k:.0f} {kind}"
        f = pricing.forward(snap.chain, t) or atm_px
        m = pricing.mid(q)
        iv = pricing.implied(f, k, t, m, kind == "CE") if m else None
    return {"n": i + 1, "side": side, "kind": kind, "strike": k, "expiry": exp.isoformat(), "lots": int(lg.get("lots", 1)),
            "qty": qty, "entry": round(px, 2), "entry_fill": how, "entry_ms": snap.ms, "iv": iv,
            **({"atm_ref": round(atm_px, 2), "atm_from": atm_from} if kind != "FUT" else {})}, ""


def open_legs(position: dict, t_ms: int, sg: int, src, lot: int | None = None, ref: str | None = None) -> tuple[list[dict] | None, str]:
    """The position's legs opened at t_ms for a signal of side sg (1 up / -1 down), or (None, why). ref: the ATM
    reference (_atm_price); None = the underlying's own atm_from."""
    und = catalog.underlying(position.get("underlying") or "")
    if und is None:
        return None, f"unknown underlying {position.get('underlying')!r}"
    lot = lot or catalog.per_point(und, position.get("size"))
    day = history.ist_day(t_ms)
    listed = src.expiries(day)
    legs = []
    for i, lg in enumerate(position.get("legs") or []):
        exp = expiries.resolve(lg.get("expiry") or {}, listed, day)
        if exp is None:
            return None, f"leg {i + 1}: no {catalog.expiry_words(lg.get('expiry') or {})} listed on {day}"
        got, why = _open_leg(i, lg, t_ms, sg, src, und, lot, exp, ref, [x["strike"] for x in legs], [x["kind"] for x in legs])
        if got is None:
            return None, why
        legs.append(got)
    if not legs:
        return None, "no legs"
    return legs, ""


def _ref_name(und: dict, snap: history.Snap, ref: str | None) -> str:
    how = ref or und.get("atm_from")
    return "future" if how == "future" and snap.future else "forward"


def _quote_close(lg: dict, ms: int, src, und: str) -> tuple[float | None, str, int | None]:
    """The price a leg closes at, at ms: its own fill rule (a buy leg sells at the bid)."""
    exp = date.fromisoformat(lg["expiry"])
    snap = src.snapshot(ms, exp)
    if snap is None:
        return None, "none", None
    if lg["kind"] == "FUT":
        return _future(catalog.underlying(und) or {}, snap, exp, src), "future", snap.ms
    q = (snap.chain.get(lg["strike"]) or {}).get(lg["kind"])
    px, how = pricing.test_fill(q, lg["side"] == "buy", und)
    return px, how, snap.ms


def _pnl(lg: dict, px: float, qty: int | None = None) -> float:
    return (px - lg["entry"]) * (lg["qty"] if qty is None else qty) * (1 if lg["side"] == "buy" else -1)


def premium(legs: list[dict]) -> float:
    """The money paid (debit) or taken (credit) for the option legs at the open, as a positive amount."""
    return abs(sum(lg["entry"] * lg["qty"] * (1 if lg["side"] == "buy" else -1) for lg in legs if lg["kind"] != "FUT"))


def _measure(kind: str, pnl: float, prem: float) -> float | None:
    """The position's result in the exit's own unit: rupees, or % of the premium."""
    if kind.endswith("_inr"):
        return pnl
    return pnl / prem * 100 if prem else None


def _exit_hit(exits: list[dict], pnl: float, prem: float, armed: set | None = None) -> str | None:
    """The first position exit that closes everything at this result. lock_*: once the result reached value, it closes
    when the result falls back to keep (owner 21 Dec 2026: "once ₹1,500 is reached, never fall below ₹500")."""
    armed = set() if armed is None else armed
    for j, x in enumerate(exits):
        k = x["kind"]
        if k not in catalog.MONEY_EXITS:
            continue
        v, got = float(x["value"]), _measure(k, pnl, prem)
        if got is None:
            continue
        if (k.startswith("loss_") and got <= -v) or (k.startswith("profit_") and got >= v):
            return k
        if k.startswith("lock_"):
            if got >= v:
                armed.add(j)
            elif j in armed and got <= float(x.get("keep", 0)):
                return k
    return None


def _charges(lg: dict, und: dict, broker: str | None, seen: dict | None = None) -> float:
    """Charges per order: the open, and each closing order (a leg closed in parts pays for each part). seen: orders already
    worked out for this trade (a path prices the same order thousands of times: 80 % of a long Story, 27 Dec 2026)."""
    seg = und.get("futures_charges_segment") if lg["kind"] == "FUT" else und.get("charges_segment")
    if not seg:
        return 0.0
    day = history.ist_day(lg["entry_ms"]).isoformat()
    buy_open = lg["side"] == "buy"
    seen = {} if seen is None else seen

    def order(px: float, qty, buy: bool) -> float:
        k = (seg, px, qty, buy, day)
        if k not in seen:
            seen[k] = charges.segment_order_inr(seg, px, qty, buy, broker, day)["total"]
        return seen[k]
    total = order(lg["entry"], lg["qty"], not buy_open)
    parts = lg.get("parts") or ([{"px": lg["exit"], "qty": lg["qty"]}] if lg.get("exit") is not None else [])
    for p in parts:
        total += order(p["px"], p["qty"], buy_open)
    return total


def _close(lg: dict, qty: int, v: tuple, why: str) -> None:
    lg["parts"].append({"qty": qty, "px": round(v[0], 2), "fill": v[1], "ms": v[2], "why": why})
    lg["open_qty"] -= qty


LEG_STOPS = ("leg_stop", "leg_trail", "at_cost")  # the closes after which the others may move or close (rule › then)
LEG_WHYS = LEG_STOPS + ("leg_target", "leg_time", "leg_close")


def _level(lg: dict, base: float, x: dict, up: bool) -> float:
    """The price x (%, points, or ₹ on the whole leg) away from base."""
    sg = 1 if up else -1
    if x["unit"] == "pct":
        return base * (1 + sg * float(x["value"]) / 100)
    return base + sg * float(x["value"]) / (lg["qty"] if x["unit"] == "inr" else 1)


def _stop_now(lg: dict) -> float | None:
    """The price this open leg would be stopped at now: its stop, its trailing stop once it locks in a profit, its own fill
    once moved to cost, whichever comes first. For the Story only: _leg_hit decides."""
    r, buy = lg.get("rule") or {}, lg["side"] == "buy"
    at = [_level(lg, lg["entry"], r["stop"], not buy)] if r.get("stop") else []
    if r.get("trail"):
        line = _level(lg, lg.get("best", lg["entry"]), r["trail"], not buy)
        if line >= lg["entry"] if buy else line <= lg["entry"]:
            at.append(line)
    if lg.get("to_cost"):
        at.append(lg["entry"])
    return round(max(at) if buy else min(at), 2) if at else None


def _leg_hit(lg: dict, px: float, m: int) -> str | None:
    """What closes a leg on its own at this price (catalog.leg_rule): its stop, the trailing stop (from the moment it
    would lock in a profit), back at its fill once moved to cost, its target, its closing time. A sold leg loses when
    its price rises, a bought one when it falls."""
    r, buy = lg.get("rule") or {}, lg["side"] == "buy"

    def lost(level: float) -> bool:
        return px <= level if buy else px >= level

    if r.get("stop") and lost(_level(lg, lg["entry"], r["stop"], not buy)):
        return "leg_stop"
    lg["best"] = max(lg.get("best", lg["entry"]), px) if buy else min(lg.get("best", lg["entry"]), px)
    if r.get("trail"):
        line = _level(lg, lg["best"], r["trail"], not buy)
        if (line >= lg["entry"] if buy else line <= lg["entry"]) and lost(line):
            return "leg_trail"
    if lg.get("to_cost") and lost(lg["entry"]):
        return "at_cost"
    if r.get("target") and not lost(_level(lg, lg["entry"], r["target"], buy)):
        return "leg_target"
    if lg.get("out_ms") and m >= lg["out_ms"]:
        return "leg_time"
    return None


def _legs_end(legs: list[dict]) -> str:
    """How a trade ended whose every leg closed on its own."""
    return "leg_stops" if all(lg["parts"][-1]["why"] in LEG_STOPS for lg in legs) else "legs_done"


def _clock_ms(hhmm: str, after: int) -> int:
    """The first moment after `after` at this IST clock time."""
    h, mi = map(int, hhmm.split(":"))
    t = int(datetime.combine(history.ist_day(after), time(h, mi), history.IST).timestamp() * 1000)
    return t if t > after else t + 86_400_000


def run(position: dict, trade: dict, src, broker: str | None = None, lot: int | None = None, path: bool = False,
        ref: str | None = None, kept: dict | None = None, now: int | None = None, back: int = KEEP_BACK_MS) -> dict:
    """See _run. A chain's focus (only the legs' strikes, history.Chain.focus) lives for this one trade: it is dropped
    before (the next trade picks its strikes on the whole chain) and after."""
    drop = getattr(src, "unfocus", None)
    if drop:
        drop()
    try:
        return _run(position, trade, src, broker, lot, path, ref, kept, now, back)
    finally:
        if drop:
            drop()


def _run(position: dict, trade: dict, src, broker: str | None = None, lot: int | None = None, path: bool = False,
         ref: str | None = None, kept: dict | None = None, now: int | None = None, back: int = KEEP_BACK_MS) -> dict:
    """One chart trade priced as the position: {"opened": bool, "why", "legs", "gross_inr", "charges_inr", "net_inr",
    "premium_inr", "max_profit_inr", "max_loss_inr", "exit_kind", "exit_ms", "status"}. An open paper trade (no exit
    yet) is valued at its newest capture and marked "open".

    When to exit (Step 4, owner 21 Dec 2026), checked at each capture, in this order: each leg's own rule (_leg_hit; one
    that stops may move the others to their fill or close them; every leg closed ends the trade, unless one may still
    enter again today), then
    the whole-trade exits: profit / loss / lock in ₹ or % of the premium, half_* (half the lots of every leg, once),
    before_expiry_days (closes on the first capture of the N-th trading day before the nearest leg's expiry). The chart trade's
    own exits (stop, target, time, open N minutes, signal flip) close the rest. A leg entered again (owner 26 Dec 2026)
    is one more entry in `legs` with the same n and again = 1, 2 …; the whole-trade limits count every one.

    path: also return "path", one row per stored price checked: {ms, gross_inr, net_inr (as if every open leg closed
    then, after charges), px {leg n: close price}, base {leg n: the price its strike is measured against}, stop {leg n: where it would be stopped}, idle {leg n: the price a
    stopped leg waiting for its first price would enter again at}} (the Story, owner 21 and 27 Dec 2026).

    now / kept (paper, owner 28 Dec 2026: a trade of any length): with now = the newest minute, an open trade also returns "kept",
    everything this walk knows as it stood `back` ms before the newest price, as plain numbers; given back as kept, the walk
    goes on from there with the same answer as from the start. Its strikes, expiries and fills are then never worked out again."""
    und = catalog.underlying(position.get("underlying") or "") or {}
    uid = und.get("id", "default")
    sg = 1 if trade.get("side") == "long" else -1
    t_in = int(trade["entry_ms"])
    saved = kept
    if kept:
        kept = json.loads(json.dumps(kept))
        legs, t_from = kept["legs"], kept["ms"]
    else:
        legs, why = open_legs(position, t_in, sg, src, lot, ref)
        t_from = t_in
        if legs is None:
            return {"opened": False, "why": why}
    fills = legs[:len(position["legs"])]  # as opened: a leg entered again comes after them
    prem = premium(fills)
    spot = next((lg["entry"] for lg in fills if lg["kind"] == "FUT"), None) or max((lg["strike"] for lg in fills if lg["strike"]), default=1.0)
    lim = pricing.limits([{**lg, "strike": lg["strike"] or 0.0} for lg in fills], spot)
    t_end = trade.get("exit_ms")
    open_now = t_end is None
    exps = sorted({date.fromisoformat(lg["expiry"]) for lg in legs})
    last_ms = min([history.expiry_ms(e, und.get("venue", "nse")) for e in exps] + ([int(t_end)] if t_end else []))
    until = last_ms
    if now and hasattr(src, "latest_ms"):  # the days still to come have no prices to look for
        until = min(last_ms, src.latest_ms(last_ms) or t_from)
    moments = sorted({m for e in exps for m in src.times(e, t_from + 1, until)})

    read_to = 0

    def focus(since: int) -> None:  # FOCUS_DAYS at a time: a trade held for weeks may close on its second day; read only the legs' strikes, a few queries per expiry (an open paper trade is walked again every minute)
        nonlocal read_to
        read_to = min(since + FOCUS_DAYS * 86_400_000, last_ms)
        if hasattr(src, "focus"):
            for i, e in enumerate(exps):
                src.focus(e, sorted({lg["strike"] for lg in legs if lg["kind"] != "FUT" and lg["expiry"] == e.isoformat()}), since, read_to, add=i > 0)

    focus(t_from)
    exits = position.get("exits") or []
    days_before = next((int(x["value"]) for x in exits if x["kind"] == "before_expiry_days"), None)
    traded = {history.ist_day(m) for m in moments} | {date.fromisoformat(d) for d in (kept or {}).get("days", [])}

    def is_open(d: date) -> bool:
        return not expiries.holiday(und.get("venue"), d) and (d in traded or not traded or not min(traded) <= d <= max(traded))
    close_day = expiries.close_day(exps[0], days_before, is_open) if days_before else None
    half = next((x for x in exits if x["kind"] in catalog.HALF_EXITS), None)
    specs, first = position["legs"], {lg["n"]: lg["entry"] for lg in fills}
    for lg in legs if not kept else ():
        lg["open_qty"], lg["parts"], lg["rule"] = lg["qty"], [], catalog.leg_rule(position, specs[lg["n"] - 1])
        if (lg["rule"] or {}).get("at"):
            lg["out_ms"] = _clock_ms(lg["rule"]["at"], t_in)
    waiting: dict[int, dict] = {}  # leg n → its last stopped entry, until it enters again
    used: dict[tuple, int] = {}  # (leg n, IST day) → entries again that day
    last_close = None
    if kept:
        waiting = {legs[i]["n"]: legs[i] for i in kept["waiting"]}
        used = {(n, date.fromisoformat(d)): c for n, d, c in kept["used"]}
        last_close = kept["last_close"]

    def may_enter(lg: dict, m: int) -> bool:
        a = lg["rule"]["again"]
        return (used.get((lg["n"], history.ist_day(m)), 0) < a["times"] and datetime.fromtimestamp(m / 1000, history.IST).strftime("%H:%M") <= a["until"]
                and not (lg.get("out_ms") and m >= lg["out_ms"]))

    def idle_price(lg: dict, m: int) -> float | None:
        if lg["rule"]["again"]["how"] != "first_price":
            return None
        snap = src.snapshot(m, date.fromisoformat(lg["expiry"]))
        if snap is None:
            return None
        px = _future(und, snap, date.fromisoformat(lg["expiry"]), src) if lg["kind"] == "FUT" else pricing.test_fill((snap.chain.get(lg["strike"]) or {}).get(lg["kind"]), lg["side"] == "sell", uid)[0]
        return None if px is None else round(px, 2)

    def enter_again(lg: dict, m: int) -> dict | None:
        """The stopped leg opened again at m by its rule, or None: not yet, or no price."""
        a, n, sell = lg["rule"]["again"], lg["n"], lg["side"] == "sell"
        if a["how"] == "new_strike":
            if m < lg["left_ms"] + a["minutes"] * 60_000:
                return None
            if drop := getattr(src, "unfocus", None):
                drop()
            now = {x["n"]: x for x in legs}  # the newest entry of each leg: 'points from leg' counts from its strike
            got, _ = _open_leg(n - 1, specs[n - 1], m, sg, src, und, lot or catalog.per_point(und, position.get("size")), date.fromisoformat(lg["expiry"]), ref,
                               [now[j]["strike"] for j in range(1, n)], [now[j]["kind"] for j in range(1, n)])
            if got is None:
                focus(m)
                return None
        else:
            snap = src.snapshot(m, date.fromisoformat(lg["expiry"]))
            if snap is None:
                return None
            px, how = (_future(und, snap, date.fromisoformat(lg["expiry"]), src), "future") if lg["kind"] == "FUT" else pricing.test_fill((snap.chain.get(lg["strike"]) or {}).get(lg["kind"]), sell, uid)
            left = lg["parts"][-1]["px"]
            if px is None or not (px <= first[n] if left > first[n] else px >= first[n]):
                return None
            got = {k: lg[k] for k in ("n", "side", "kind", "strike", "expiry", "lots", "qty")} | {"entry": round(px, 2), "entry_fill": how, "entry_ms": snap.ms, "iv": None}
            if (b := base_price(und, snap, lg, src)) is not None:
                got["atm_ref"] = b
        got |= {"open_qty": got["qty"], "parts": [], "rule": lg["rule"], "again": lg.get("again", 0) + 1, **({"out_ms": lg["out_ms"]} if lg.get("out_ms") else {})}
        return got

    exit_kind, exit_at, armed, done_gross, gap, seen, trail = None, None, set((kept or {}).get("armed", [])), (kept or {}).get("done_gross", 0.0), None, (kept or {}).get("seen", t_in), []
    keep_at = min(now, moments[-1]) - back if now and moments else None

    def state(ms: int) -> dict:
        return json.loads(json.dumps({"ms": ms, "legs": legs, "armed": sorted(armed), "done_gross": done_gross, "seen": seen, "last_close": last_close,
                                      "waiting": [i for i, lg in enumerate(legs) if waiting.get(lg["n"]) is lg], "used": [[n, d.isoformat(), c] for (n, d), c in used.items()],
                                      "days": sorted({d.isoformat() for d in traded if d <= history.ist_day(ms)})}))
    if now and not kept and moments and min(now, moments[-1]) >= t_in + SETTLED_MS:
        saved = state(t_in)  # the legs as they opened
    paid: dict[tuple, float] = {}
    if path:  # the start: what closing everything at once would give (the spread and the charges)
        v0 = [_quote_close(lg, t_in, src, uid) for lg in legs]
        if all(v[0] is not None for v in v0):
            g0 = sum(_pnl(lg, v[0]) for lg, v in zip(legs, v0))
            trail.append({"ms": t_in, "gross_inr": round(g0, 2), "px": {lg["n"]: round(v[0], 2) for lg, v in zip(legs, v0)}, "stop": {lg["n"]: _stop_now(lg) for lg in legs},
                          "net_inr": round(g0 - sum(_charges({**lg, "exit": v[0], "parts": None}, und, broker, paid) for lg, v in zip(legs, v0)), 2)})
    for m in moments:
        if keep_at is not None and m > keep_at:  # as it stood before this price
            if m > moments[0]:
                saved = state(moments[bisect_right(moments, m - 1) - 1])
            keep_at = None
        if m > read_to:
            focus(m)
        live = [i for i, lg in enumerate(legs) if lg["open_qty"]]
        vals = {i: _quote_close(legs[i], m, src, uid) for i in live}
        if any(vals[i][0] is None for i in live):
            continue
        if close_day and history.ist_day(m) >= close_day:
            exit_kind, exit_at = "before_expiry_days", m
            break
        then = set()
        for i in live:
            lg = legs[i]
            if hit := _leg_hit(lg, vals[i][0], m):
                done_gross += _pnl(lg, round(vals[i][0], 2), lg["open_qty"])
                _close(lg, lg["open_qty"], vals[i], hit)
                last_close = lg["left_ms"] = m
                if hit in LEG_STOPS:
                    then.add((lg["rule"] or {}).get("then", "stay"))
                if hit in ("leg_stop", "leg_trail") and lg["rule"].get("again"):
                    waiting[lg["n"]] = lg
        live = [i for i in live if legs[i]["open_qty"]]
        if "close" in then:
            for i in live:
                done_gross += _pnl(legs[i], round(vals[i][0], 2), legs[i]["open_qty"])
                _close(legs[i], legs[i]["open_qty"], vals[i], "leg_close")
            exit_kind, exit_at = ("leg_close" if live else _legs_end(legs)), m
            break
        if "to_cost" in then:
            for i in live:
                legs[i]["to_cost"] = legs[i]["kind"] != "FUT"
        if not live and not any(may_enter(lg, m) for lg in waiting.values()):
            exit_kind, exit_at = _legs_end(legs), last_close
            break
        pnl = done_gross + sum(_pnl(legs[i], vals[i][0], legs[i]["open_qty"]) for i in live)
        if path:
            trail.append({"ms": m, "gross_inr": round(pnl, 2), "px": {legs[i]["n"]: round(vals[i][0], 2) for i in live},
                          "stop": {legs[i]["n"]: _stop_now(legs[i]) for i in live}, "base": _bases([legs[i] for i in live], m, und, src), "idle": {n: v for n, lg in waiting.items() if may_enter(lg, m) and (v := idle_price(lg, m)) is not None},
                          "net_inr": round(pnl - sum(_charges({**legs[i], "parts": legs[i]["parts"] + ([{"px": vals[i][0], "qty": legs[i]["open_qty"]}] if i in live else [])}, und, broker, paid)
                                                     for i in range(len(legs))), 2)})
        seen, m_prev = m, seen
        if half and not any(p["why"] == "half" for lg in legs for p in lg["parts"]):
            got = _measure(half["kind"], pnl, prem)
            if got is not None and got >= float(half["value"]):
                for i in live:
                    lg = legs[i]
                    q = (lg["lots"] // 2) * (lg["qty"] // lg["lots"]) if lg["open_qty"] == lg["qty"] else 0
                    if q:
                        done_gross += _pnl(lg, round(vals[i][0], 2), q)
                        _close(lg, q, vals[i], "half")
        if hit := _exit_hit(exits, pnl, prem, armed):
            exit_kind, exit_at = hit, m
            gap = round((m - m_prev) / 60_000) if m_prev else None  # minutes since the last priced check: a fast move between two
            break                                                # stored prices closes past the limit
        for n, lg in list(waiting.items()):
            if m > lg["left_ms"] and may_enter(lg, m) and (got := enter_again(lg, m)):
                legs.append(got)
                del waiting[n]
                used[(n, history.ist_day(m))] = used.get((n, history.ist_day(m)), 0) + 1
                if lg["rule"]["again"]["how"] == "new_strike":
                    focus(m)
    if exit_kind is None:
        if now and open_now and (now > last_ms or moments and moments[-1] >= last_ms - 60_000):  # the last price of the expiry day: it ends here
            open_now, exit_at = False, last_ms
            exit_kind = _legs_end(legs) if not any(lg["open_qty"] for lg in legs) else "expiry"
            exit_at = last_close if exit_kind in ("leg_stops", "legs_done") else exit_at
        elif open_now:
            exit_at = moments[-1] if moments else t_from
        else:
            exit_at = last_ms
            exit_kind = _legs_end(legs) if not any(lg["open_qty"] for lg in legs) else "expiry" if last_ms < int(t_end) else (trade.get("exit_kind") or "chart")
            exit_at = last_close if exit_kind in ("leg_stops", "legs_done") else exit_at
    open_now = exit_kind is None
    missing = []
    for lg in legs:
        if not lg["open_qty"]:
            continue
        px, how, at = _quote_close(lg, exit_at, src, uid)
        if px is None:  # no capture at the exit minute: the leg's last price before it (kept visible)
            before = [*([kept["seen"]] if kept else []), *(m for m in moments if m <= exit_at)]
            for m in reversed(before):
                px, how, at = _quote_close(lg, m, src, uid)
                if px is not None:
                    break
        if px is None:
            missing.append(lg["n"])
            continue
        _close(lg, lg["open_qty"], (px, how, at), "exit")
    if missing:
        return {"opened": True, "why": f"no closing price for leg(s) {', '.join(map(str, missing))}", "legs": legs,
                "status": "no_price"}
    gross = 0.0
    for lg in legs:
        ps = lg["parts"]
        lg["exit"] = round(sum(p["px"] * p["qty"] for p in ps) / lg["qty"], 2)
        lg["exit_fill"], lg["exit_ms"] = ps[-1]["fill"], ps[-1]["ms"]
        gross += sum(_pnl(lg, p["px"], p["qty"]) for p in ps)
        for k in ("open_qty", "to_cost", "rule", "best", "out_ms", "left_ms"):
            lg.pop(k, None)
        if len(ps) == 1 and ps[0]["why"] == "exit":
            lg.pop("parts")
        else:
            lg["stopped"] = next((p["why"] for p in ps if p["why"] in LEG_WHYS), None)
    for lg in legs:  # how far each strike is from the price at its close, or at this look
        if (v := _bases([lg], lg["exit_ms"], und, src).get(lg["n"])) is not None:
            lg["atm_now"] = v
    cost = sum(_charges(lg, und, broker) for lg in legs)
    net = gross - cost
    return {"opened": True, "why": "", "legs": legs, "gross_inr": round(gross, 2), "charges_inr": round(cost, 2),
            "net_inr": round(net, 2), "premium_inr": round(prem, 2), "max_profit_inr": lim["max_profit"],
            "max_loss_inr": lim["max_loss"], "exit_kind": exit_kind if not open_now else None, "exit_ms": None if open_now else exit_at,
            "check_gap_min": gap, **({"path": trail} if path else {}), **({"kept": saved} if now and open_now and saved else {}),
            "status": "open" if open_now else ("win" if net > 0 else "loss")}


FOCUS_DAYS = 4  # days of option prices read at a time for one trade
PATH_ROWS = 800  # a story draws at most about this many prices (a day of minute prices is 375 to 870)


def thin(p: dict, rows: int = PATH_ROWS, step_min: int = 5) -> dict:
    """A trade held for weeks has some 16,000 stored prices, too many for a phone: its path keeps the last one of every few
    minutes ("path_step_min"), the start, the last two, the best and the worst, and every one where a leg or a stop changed.
    The result is untouched: every price was checked before."""
    path = p.get("path") or []
    if len(path) <= 2 * rows:
        return p
    step = step_min
    while len({r["ms"] // (step * 60_000) for r in path}) > rows:
        step += step_min
    keep = {0, len(path) - 2, len(path) - 1, min(range(len(path)), key=lambda i: path[i]["net_inr"]), max(range(len(path)), key=lambda i: path[i]["net_inr"])}
    for i in range(1, len(path)):
        a, b = path[i - 1], path[i]
        if a["ms"] // (step * 60_000) != b["ms"] // (step * 60_000):
            keep.add(i - 1)
        if a["px"].keys() != b["px"].keys() or a.get("stop") != b.get("stop"):
            keep |= {i - 1, i}
    return {**p, "path": [path[i] for i in sorted(keep)], "path_step_min": step}


def waits(ir: dict):
    """One long trade at a time (ir_eval.long_trade): the next start counts once the last one closed, on the day its stop,
    limit or last day closed it. -> (free(entry_ms), took(row, position)); a rule with a closing time is never held back."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    held, until = ir_eval.long_trade(ir), [0]

    def took(x: dict, p: dict) -> None:
        if held and p.get("opened"):
            until[0] = p.get("exit_ms") or x.get("exit_ms") or 1 << 62
    return (lambda ms: not held or ms > until[0]), took


def price_rows(ir: dict, rows: list[dict], src, broker: str | None = None, progress=None) -> list[dict]:
    """Every chart trade of a v2 rule priced as its position (pending orders are left as they are). progress: told each
    day and each priced trade as it happens (publiclab/progress.py)."""
    pos = ir.get("position") or {}
    out = []
    free, took = waits(ir)
    for x in rows:
        if x.get("status") == "pending" or not x.get("entry_ms") or not free(x["entry_ms"]):
            continue
        if progress:
            progress.day(x["entry_ms"])
        out.append({**x, "position": run(pos, x, src, broker)})
        p = out[-1]["position"]
        took(x, p)
        if progress and p.get("opened") and p.get("status") in ("win", "loss"):
            progress.trade(x["entry_ms"], p["net_inr"])
    return out


def summary(priced: list[dict]) -> dict:
    """Money totals of priced trades (closed, opened only): count, wins, net ₹, charges ₹, worst run (₹ drawdown)."""
    done = [x["position"] for x in priced if x["position"].get("opened") and x["position"].get("status") in ("win", "loss")]
    eq, peak, dd = 0.0, 0.0, 0.0
    for p in done:
        eq += p["net_inr"]
        peak = max(peak, eq)
        dd = min(dd, eq - peak)
    return {"trades": len(done), "wins": sum(p["status"] == "win" for p in done), "net_inr": round(sum(p["net_inr"] for p in done), 2),
            "charges_inr": round(sum(p["charges_inr"] for p in done), 2), "worst_drawdown_inr": round(dd, 2),
            "not_opened": sum(not x["position"].get("opened") for x in priced),
            "no_price": sum(x["position"].get("status") == "no_price" for x in priced)}


def chain_for(ir: dict, conn=None, kind=history.Chain):
    """The stored chain a v2 rule's legs are priced on (its underlying's chain, its price mode). kind: how it is read
    (history.SharedDays for many rules on the same days)."""
    pos = ir.get("position") or {}
    und = catalog.underlying(pos.get("underlying") or "")
    if und is None:
        raise ValueError(f"unknown underlying {pos.get('underlying')!r}")
    return kind(conn or history.connect(), und["chain"], pos.get("prices") or "intraday")


TRADE_KEYS = ("entry_ms", "exit_ms", "conf_ms", "side", "entry", "exit", "exit_kind", "status")


def day_moves(minutes: dict, lo: int, hi: int) -> dict[str, float]:
    """How far the market moved on each IST day of [lo, hi), first open to last close: a page can then split a result
    into calm and big-move days without reading prices itself."""
    ends: dict = {}
    for t in sorted(t for t in minutes if lo <= t < hi):
        d = history.ist_day(t).isoformat()
        ends[d] = (ends[d][0] if d in ends else minutes[t][0], minutes[t][3])
    return {d: round(float(c) - float(o), 2) for d, (o, c) in ends.items()}


def explore(ir: dict, lo: int, hi: int, minutes_of=None, chain=None, broker: str | None = None, progress=None) -> dict:
    """Test now for a rule with option legs (multi-leg plan M3): the chart finds the moments over [lo, hi), the legs are
    priced on the stored chain, money in rupees after charges. No verdict: the R bench's random control and sealed
    months do not apply to rupee results yet (the owner decides a verdict rule for option legs)."""
    from bots.tradegenome_sentinel.options import margin
    from bots.tradegenome_sentinel.strategies import bench, ir_eval
    mk = ir_eval.market_of(ir)
    mins = (minutes_of or bench.load_minutes)(mk, lo - 6 * 86_400_000, hi)
    ch = chain or chain_for(ir)
    rows = [x for x in ir_eval.past_ir(ir, mins, since_ms=lo, positions=True, expiries=getattr(ch, "expiries", None))["setups"]
            if x.get("exit_ms") and x["exit_ms"] <= hi]  # a trade held past the window is not a result yet
    priced = price_rows(ir, rows, ch, broker, progress)
    s = summary(priced)
    done = [x for x in priced if x["position"].get("status") in ("win", "loss")]
    return {"trades": s["trades"], "net_r": None, "win_pct": round(100 * s["wins"] / s["trades"], 1) if s["trades"] else None,
            "random_beaten_pct": None, "sealed": None, "second_market": None, "verdict": None,
            "verdict_basis": "Option legs: money result in rupees after charges; no verdict yet", "from_ms": lo, "to_ms": hi,
            "day_moves": day_moves(mins, lo, hi), "money": s, "prices": (ir.get("position") or {}).get("prices") or "intraday",
            "trade_list": [{**{k: x.get(k) for k in TRADE_KEYS}, "status": x["position"].get("status"),
                            "net_inr": x["position"].get("net_inr"), "charges_inr": x["position"].get("charges_inr"),
                            "position_exit": x["position"].get("exit_kind"), "legs": x["position"].get("legs"),
                            "check_gap_min": x["position"].get("check_gap_min"),
                            "margin_inr": margin.at_entry([lg for lg in x["position"].get("legs") or [] if not lg.get("again")], (ir.get("position") or {}).get("underlying") or ""),
                            "why": x["position"].get("why") or None} for x in priced],
            "priced_trades": len(done)}
