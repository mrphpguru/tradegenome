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

from datetime import date, timedelta

from bots.tradegenome_sentinel.options import catalog, charges, expiries, history, pricing, strikes

YEAR_MS = 365 * 86_400_000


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
    cons = None
    if conn is not None:
        cache = src.__dict__.setdefault("_contracts", {}) if hasattr(src, "__dict__") else {}
        cons = cache.get(prefix)
        if cons is None:
            try:
                cons = cache[prefix] = series.contracts(conn, prefix)
            except Exception:  # noqa: BLE001 — a chain source with no instruments table: the parity forward
                cons = cache[prefix] = []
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


def open_legs(position: dict, t_ms: int, sg: int, src, lot: int | None = None, ref: str | None = None) -> tuple[list[dict] | None, str]:
    """The position's legs opened at t_ms for a signal of side sg (1 up / -1 down), or (None, why). ref: the ATM
    reference (_atm_price); None = the underlying's own atm_from."""
    und = catalog.underlying(position.get("underlying") or "")
    if und is None:
        return None, f"unknown underlying {position.get('underlying')!r}"
    lot = lot or catalog.per_point(und, position.get("size"))
    venue = und.get("venue", "nse")
    day = history.ist_day(t_ms)
    listed = src.expiries(day)
    legs, done, kinds = [], [], []
    for i, lg in enumerate(position.get("legs") or []):
        kind = _kind(lg, sg)
        exp = expiries.resolve(lg.get("expiry") or {}, listed, day)
        if exp is None:
            return None, f"leg {i + 1}: no {catalog.expiry_words(lg.get('expiry') or {})} listed on {day}"
        snap = src.snapshot(t_ms, exp)
        if snap is None or not snap.chain:
            return None, f"leg {i + 1}: no stored chain for the {exp} expiry at that moment"
        t = _years(t_ms, exp, venue)
        side = _side(lg, sg)
        sell = side == "sell"
        qty = int(lg.get("lots", 1)) * lot
        if kind == "FUT":
            if not snap.future:
                return None, f"leg {i + 1}: no future price at that moment"
            px, how, k, iv = snap.future, "future", None, None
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
        done.append(k)
        kinds.append(kind)
        legs.append({"n": i + 1, "side": side, "kind": kind, "strike": k, "expiry": exp.isoformat(), "lots": int(lg.get("lots", 1)),
                     "qty": qty, "entry": round(px, 2), "entry_fill": how, "entry_ms": snap.ms, "iv": iv,
                     **({"atm_ref": round(atm_px, 2), "atm_from": atm_from} if kind != "FUT" else {})})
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
        return snap.future, "future", snap.ms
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


def _charges(lg: dict, und: dict, broker: str | None) -> float:
    """Charges per order: the open, and each closing order (a leg closed in parts pays for each part)."""
    seg = und.get("futures_charges_segment") if lg["kind"] == "FUT" else und.get("charges_segment")
    if not seg:
        return 0.0
    day = history.ist_day(lg["entry_ms"]).isoformat()
    buy_open = lg["side"] == "buy"
    total = charges.segment_order_inr(seg, lg["entry"], lg["qty"], not buy_open, broker, day)["total"]
    parts = lg.get("parts") or ([{"px": lg["exit"], "qty": lg["qty"]}] if lg.get("exit") is not None else [])
    for p in parts:
        total += charges.segment_order_inr(seg, p["px"], p["qty"], buy_open, broker, day)["total"]
    return total


def _close(lg: dict, qty: int, v: tuple, why: str) -> None:
    lg["parts"].append({"qty": qty, "px": round(v[0], 2), "fill": v[1], "ms": v[2], "why": why})
    lg["open_qty"] -= qty


def _leg_stop_hit(lg: dict, px: float, pct: float) -> str | None:
    """A leg's own stop (owner 21 Dec 2026): pct against its fill (a sold leg's price up, a bought leg's down), or back
    at its fill once moved to cost."""
    buy = lg["side"] == "buy"
    if pct and ((px <= lg["entry"] * (1 - pct / 100)) if buy else (px >= lg["entry"] * (1 + pct / 100))):
        return "leg_stop"
    if lg.get("to_cost") and ((px <= lg["entry"]) if buy else (px >= lg["entry"])):
        return "at_cost"
    return None


def run(position: dict, trade: dict, src, broker: str | None = None, lot: int | None = None, path: bool = False,
        ref: str | None = None) -> dict:
    """See _run. A chain's focus (only the legs' strikes, history.Chain.focus) lives for this one trade: it is dropped
    before (the next trade picks its strikes on the whole chain) and after."""
    drop = getattr(src, "unfocus", None)
    if drop:
        drop()
    try:
        return _run(position, trade, src, broker, lot, path, ref)
    finally:
        if drop:
            drop()


def _run(position: dict, trade: dict, src, broker: str | None = None, lot: int | None = None, path: bool = False,
         ref: str | None = None) -> dict:
    """One chart trade priced as the position: {"opened": bool, "why", "legs", "gross_inr", "charges_inr", "net_inr",
    "premium_inr", "max_profit_inr", "max_loss_inr", "exit_kind", "exit_ms", "status"}. An open paper trade (no exit
    yet) is valued at its newest capture and marked "open".

    When to exit (Step 4, owner 21 Dec 2026), checked at each capture, in this order: each leg's own stop (leg_stop.pct;
    others_to_cost moves the legs still open to their fill once one leg stops; every leg stopped closes the trade), then
    the whole-trade exits: profit / loss / lock in ₹ or % of the premium, half_* (half the lots of every leg, once),
    before_expiry_days (closes on the first capture of the day N days before the nearest leg's expiry). The chart trade's
    own exits (stop, target, time, open N minutes, signal flip) close the rest.

    path: also return "path", one row per stored price checked: {ms, gross_inr, net_inr (as if every open leg closed
    then, after charges), px {leg n: close price}} (the Story's money line, owner 21 Dec 2026)."""
    und = catalog.underlying(position.get("underlying") or "") or {}
    uid = und.get("id", "default")
    sg = 1 if trade.get("side") == "long" else -1
    t_in = int(trade["entry_ms"])
    legs, why = open_legs(position, t_in, sg, src, lot, ref)
    if legs is None:
        return {"opened": False, "why": why}
    prem = premium(legs)
    spot = next((lg["entry"] for lg in legs if lg["kind"] == "FUT"), None) or max((lg["strike"] for lg in legs if lg["strike"]), default=1.0)
    lim = pricing.limits([{**lg, "strike": lg["strike"] or 0.0} for lg in legs], spot)
    t_end = trade.get("exit_ms")
    open_now = t_end is None
    exps = sorted({date.fromisoformat(lg["expiry"]) for lg in legs})
    last_ms = min([history.expiry_ms(e, und.get("venue", "nse")) for e in exps] + ([int(t_end)] if t_end else []))
    moments = sorted({m for e in exps for m in src.times(e, t_in + 1, last_ms)})
    if hasattr(src, "focus") and not open_now:  # a closed trade: read only the legs' strikes, a few queries per expiry
        for i, e in enumerate(exps):
            src.focus(e, [lg["strike"] for lg in legs if lg["kind"] != "FUT" and lg["expiry"] == e.isoformat()], t_in, last_ms, add=i > 0)
    exits = position.get("exits") or []
    ls = position.get("leg_stop") or {}
    pct = float(ls.get("pct") or 0)
    days_before = next((int(x["value"]) for x in exits if x["kind"] == "before_expiry_days"), None)
    close_day = exps[0] - timedelta(days=days_before) if days_before else None
    half = next((x for x in exits if x["kind"] in catalog.HALF_EXITS), None)
    for lg in legs:
        lg["open_qty"], lg["parts"] = lg["qty"], []
    exit_kind, exit_at, armed, done_gross, gap, seen, trail = None, None, set(), 0.0, None, t_in, []
    if path:  # the start: what closing everything at once would give (the spread and the charges)
        v0 = [_quote_close(lg, t_in, src, uid) for lg in legs]
        if all(v[0] is not None for v in v0):
            g0 = sum(_pnl(lg, v[0]) for lg, v in zip(legs, v0))
            trail.append({"ms": t_in, "gross_inr": round(g0, 2), "px": {lg["n"]: round(v[0], 2) for lg, v in zip(legs, v0)},
                          "net_inr": round(g0 - sum(_charges({**lg, "exit": v[0], "parts": None}, und, broker) for lg, v in zip(legs, v0)), 2)})
    for m in moments:
        vals = [_quote_close(lg, m, src, uid) for lg in legs]
        live = [i for i, lg in enumerate(legs) if lg["open_qty"]]
        if any(vals[i][0] is None for i in live):
            continue
        if close_day and history.ist_day(m) >= close_day:
            exit_kind, exit_at = "before_expiry_days", m
            break
        if pct or any(legs[i].get("to_cost") for i in live):
            stopped = False
            for i in live:
                lg = legs[i]
                if lg["kind"] != "FUT" and (hit := _leg_stop_hit(lg, vals[i][0], pct)):
                    done_gross += _pnl(lg, round(vals[i][0], 2), lg["open_qty"])
                    _close(lg, lg["open_qty"], vals[i], hit)
                    stopped = True
            if stopped and ls.get("others_to_cost"):
                for lg in legs:
                    if lg["open_qty"] and lg["kind"] != "FUT":
                        lg["to_cost"] = True
            live = [i for i, lg in enumerate(legs) if lg["open_qty"]]
            if not live:
                exit_kind, exit_at = "leg_stops", m
                break
        pnl = done_gross + sum(_pnl(legs[i], vals[i][0], legs[i]["open_qty"]) for i in live)
        if path:
            trail.append({"ms": m, "gross_inr": round(pnl, 2), "px": {legs[i]["n"]: round(vals[i][0], 2) for i in live},
                          "net_inr": round(pnl - sum(_charges({**legs[i], "parts": legs[i]["parts"] + ([{"px": vals[i][0], "qty": legs[i]["open_qty"]}] if legs[i]["open_qty"] else [])}, und, broker)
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
    if exit_kind is None:
        if open_now:
            exit_at = moments[-1] if moments else t_in
        else:
            exit_at = last_ms
            exit_kind = "expiry" if last_ms < int(t_end) else (trade.get("exit_kind") or "chart")
    open_now = exit_kind is None
    missing = []
    for lg in legs:
        if not lg["open_qty"]:
            continue
        px, how, at = _quote_close(lg, exit_at, src, uid)
        if px is None:  # no capture at the exit minute: the leg's last price before it (kept visible)
            back = [m for m in moments if m <= exit_at]
            for m in reversed(back):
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
        lg.pop("open_qty", None)
        lg.pop("to_cost", None)
        if len(ps) == 1 and ps[0]["why"] == "exit":
            lg.pop("parts")
        else:
            lg["stopped"] = next((p["why"] for p in ps if p["why"] in ("leg_stop", "at_cost")), None)
    cost = sum(_charges(lg, und, broker) for lg in legs)
    net = gross - cost
    return {"opened": True, "why": "", "legs": legs, "gross_inr": round(gross, 2), "charges_inr": round(cost, 2),
            "net_inr": round(net, 2), "premium_inr": round(prem, 2), "max_profit_inr": lim["max_profit"],
            "max_loss_inr": lim["max_loss"], "exit_kind": exit_kind if not open_now else None, "exit_ms": None if open_now else exit_at,
            "check_gap_min": gap, **({"path": trail} if path else {}),
            "status": "open" if open_now else ("win" if net > 0 else "loss")}


def price_rows(ir: dict, rows: list[dict], src, broker: str | None = None) -> list[dict]:
    """Every chart trade of a v2 rule priced as its position (pending orders are left as they are)."""
    pos = ir.get("position") or {}
    out = []
    for x in rows:
        if x.get("status") == "pending" or not x.get("entry_ms"):
            continue
        out.append({**x, "position": run(pos, x, src, broker)})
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


def chain_for(ir: dict, conn=None):
    """The stored chain a v2 rule's legs are priced on (its underlying's chain, its price mode)."""
    pos = ir.get("position") or {}
    und = catalog.underlying(pos.get("underlying") or "")
    if und is None:
        raise ValueError(f"unknown underlying {pos.get('underlying')!r}")
    return history.Chain(conn or history.connect(), und["chain"], pos.get("prices") or "intraday")


TRADE_KEYS = ("entry_ms", "exit_ms", "conf_ms", "side", "entry", "exit", "exit_kind", "status")


def explore(ir: dict, lo: int, hi: int, minutes_of=None, chain=None, broker: str | None = None) -> dict:
    """Test now for a rule with option legs (multi-leg plan M3): the chart finds the moments over [lo, hi), the legs are
    priced on the stored chain, money in rupees after charges. No verdict: the R bench's random control and sealed
    months do not apply to rupee results yet (the owner decides a verdict rule for option legs)."""
    from bots.tradegenome_sentinel.options import margin
    from bots.tradegenome_sentinel.strategies import bench, ir_eval
    mk = ir_eval.market_of(ir)
    mins = (minutes_of or bench.load_minutes)(mk, lo - 6 * 86_400_000, hi)
    ch = chain or chain_for(ir)
    rows = [x for x in ir_eval.past_ir(ir, mins, since_ms=lo, positions=True, expiries=getattr(ch, "expiries", None))["setups"]
            if (x.get("exit_ms") or hi) <= hi]
    priced = price_rows(ir, rows, ch, broker)
    s = summary(priced)
    done = [x for x in priced if x["position"].get("status") in ("win", "loss")]
    return {"trades": s["trades"], "net_r": None, "win_pct": round(100 * s["wins"] / s["trades"], 1) if s["trades"] else None,
            "random_beaten_pct": None, "sealed": None, "second_market": None, "verdict": None,
            "verdict_basis": "Option legs: money result in rupees after charges; no verdict yet", "from_ms": lo, "to_ms": hi,
            "money": s, "prices": (ir.get("position") or {}).get("prices") or "intraday",
            "trade_list": [{**{k: x.get(k) for k in TRADE_KEYS}, "status": x["position"].get("status"),
                            "net_inr": x["position"].get("net_inr"), "charges_inr": x["position"].get("charges_inr"),
                            "position_exit": x["position"].get("exit_kind"), "legs": x["position"].get("legs"),
                            "check_gap_min": x["position"].get("check_gap_min"),
                            "margin_inr": margin.at_entry(x["position"].get("legs") or [], (ir.get("position") or {}).get("underlying") or ""),
                            "why": x["position"].get("why") or None} for x in priced],
            "priced_trades": len(done)}
