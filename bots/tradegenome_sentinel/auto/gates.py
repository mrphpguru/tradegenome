"""Entry gates (98_AUTO_TRADE_CONTROL_PANEL.md §3), the size and the exact order body (99_AUTO_TRADE_EXECUTION.md §3).

Pure: every fact is passed in, nothing is read, written or sent here.

A gate's result is ok = True (passed), False (failed) or None (not checked). None has two kinds:
- "off" / "n/a": the setting switches it off, or it does not apply (e.g. R:R for a trailing strategy);
- "not wired": the fact it needs is not connected to the auto job yet. A not-wired gate never counts as passed:
  it is listed on every decision, and LIVE stays closed while any hard gate is not wired.

Level: hard fails block; soft fails warn on a One-click card and block in the Auto modes (nobody reads a warning).
The size is the coach's calculator (coach/size.py, owner 27 Nov: reuse the maths, keep the settings apart) fed with the
panel's numbers: the smaller of the strategy's risk and your limit, your total open risk and leverage limits, then your
max quantity for the market.
"""
from __future__ import annotations

from dataclasses import asdict, dataclass, field
from decimal import ROUND_CEILING, ROUND_DOWN, ROUND_FLOOR, Decimal

from bots.tradegenome_sentinel import perp_rules
from bots.tradegenome_sentinel.coach import rules as coach_rules
from bots.tradegenome_sentinel.coach import size as coach_size

FRESH_MS = 120_000
SPIKE_ATR = Decimal(4)        # a 1M candle wider than 4 × ATR(1M), in the last 3 min: a bad tick or a news spike (doc 98 §3.3)
SPIKE_RECENT_MS = 3 * 60_000
COOL_OFF_MS = 15 * 60_000     # 2 losses in a row → 15 min without entries (doc 98 §3.5)
LIQ_MM = perp_rules.liquidation_share()  # liquidation estimate, config/perp_rules.json (one owner, owner 23 Dec 2026)
VOTE = {"long": "bull", "short": "bear"}
# Owner 30 Nov 2026: an automated strategy trades AS TESTED. These panel filters were not part of any strategy's test,
# so they never filter an automated trade (shown as n/a); the strategy's own tested window decides instead. Safety checks
# (data, spread, spike, chasing, margin, daily loss, streak, trades a day, open trades / orders, book, one idea) stay.
AS_TESTED_OFF = {"session", "news", "open / close minutes", "bias", "stop width × ATR", "reward : risk"}
OFF_WHY = "n/a: automation runs as tested (owner 30 Nov)"
SESSION_ALLOWS = {"asia": {"asia"}, "london": {"london"}, "newyork": {"new_york"}, "ldn_ny": {"london", "new_york"}}
AUTO_MODES = {"auto_veto", "auto"}


@dataclass
class Gate:
    name: str
    ok: bool | None
    level: str = "hard"  # hard | soft
    detail: str = ""
    wired: bool = True


@dataclass
class Facts:
    now_ms: int
    price: Decimal | None = None  # the pair's last price, read just now
    session: str | None = None  # session_catalog.session_of id
    news: dict | None = None  # the nearest tier-1 event {name, at_ms}
    wallets: dict | None = None  # account.balances.load()["wallets"]
    rate: Decimal | None = None  # USDT → INR
    exchange: dict = field(default_factory=dict)  # CoinDCX lot rules for the pair + wallet
    positions: list = field(default_factory=list)  # every open trade as coach.size.Position
    book_busy: bool | None = None  # this pair + wallet already holds a position
    trades_today_cell: int = 0
    trades_today_all: int = 0
    # step 1b (owner 30 Nov 2026): every fact from its one owner; None = not read now → the gate FAILS (fail closed)
    health: dict | None = None          # the strategy tracker: {"settings_ok": bool, "level": ok|early|watch|alert}
    since_open_min: float | None = None  # data/sessions.py: minutes since the market (re)opened; None = closed now
    to_close_min: float | None = None    # minutes until the next daily break, close or weekend
    feed: dict | None = None            # the market viewer's /api/live/status: {"fresh": bool, "why": str}
    spread: Decimal | None = None       # CoinDCX order book: best ask − best bid
    coach: dict | None = None           # the coach's raw facts (viewer /api/coach "facts"): bias, ATR, today's R, streak, week
    leverage: Decimal | None = None     # the pair's leverage in this wallet (CoinDCX)
    available: Decimal | None = None    # the wallet's free balance (wallet currency)
    open_orders: int | None = None      # open orders on this pair + wallet
    open_positions: int | None = None   # open positions, every pair and wallet
    group_busy: str | None = None       # an open position on a correlated market (same group), e.g. "xag short"
    half_risk: str | None = None        # set by evaluate(): why the size is halved (3 losses in a row, weekly brake)
    timings: dict = field(default_factory=dict)  # ms per read (the parallel step-1b reads), logged with the decision


def d(v) -> Decimal:
    return v if isinstance(v, Decimal) else Decimal(str(v))


def _level(rules: dict, key: str | None, default: str = "hard") -> str:
    return str(rules.get(key, default)) if key else default


def _not_wired(name: str, level: str = "hard") -> Gate:
    return Gate(name, None, level, "not wired yet", wired=False)


def evaluate(sig: dict, market: str, rules: dict, account: dict, facts: Facts) -> list[Gate]:
    """Every gate of doc 98 §3 for one signal in one cell, in the order of the doc."""
    entry, stop = d(sig["entry"]), d(sig["stop"])
    risk = abs(entry - stop)
    long = sig["side"] == "long"
    g: list[Gate] = []
    # 3.1 strategy
    age = facts.now_ms - int(sig["at_ms"])
    g.append(Gate("signal fresh", age <= FRESH_MS, "hard", f"{age // 1000} s old (≤ {FRESH_MS // 1000} s)"))
    if sig.get("window"):  # the strategy's own tested window (its frozen rule), at the setup's time
        from bots.tradegenome_sentinel import session_catalog  # noqa: PLC0415
        w = session_catalog.strategy_window(sig["window"])
        inside = session_catalog.in_strategy_window(sig["window"], int(sig["at_ms"]))
        g.append(Gate("tested window", inside, "hard", f"{'inside' if inside else 'outside'} the tested {w['start']}-{w['end']} IST window"))
    h = facts.health
    g.append(Gate("version + health", False, "hard", "strategy health not read") if h is None else
             Gate("version + health", bool(h.get("settings_ok")) and h.get("level") != "alert", "hard",
                  ("live engine runs this version" if h.get("settings_ok") else "the live engine is NOT on this version's settings")
                  + f" · health {h.get('level')}"))
    # 3.2 time
    allowed = set(rules.get("sessions") or [])
    sid = facts.session
    if sid is None:
        g.append(Gate("session", None, "hard", "session not known", wired=False))
    else:
        ok = bool(SESSION_ALLOWS.get(sid, set()) & allowed)
        g.append(Gate("session", ok, "hard", f"{sid} · allowed: {', '.join(sorted(allowed)) or 'none'}"))
    nl, nmin = _level(rules, "news_level"), int(d(rules.get("news_min", "0")))
    if nl == "off" or nmin == 0:
        g.append(Gate("news", None, "hard", "off"))
    else:
        n = facts.news
        near = n is not None and abs(int(n["at_ms"]) - facts.now_ms) <= nmin * 60_000
        g.append(Gate("news", not near, nl, f"{n['name']} in {(int(n['at_ms']) - facts.now_ms) // 60_000} min" if near
                      else f"no tier-1 news within ±{nmin} min"))
    om, cm = d(rules.get("open_skip_min", "0")), d(rules.get("close_skip_min", "0"))
    if facts.since_open_min is None:
        g.append(Gate("open / close minutes", False, "hard", "the market is closed now"))
    else:
        early, late = Decimal(str(facts.since_open_min)) < om, facts.to_close_min is not None and Decimal(str(facts.to_close_min)) < cm
        g.append(Gate("open / close minutes", not (early or late), "hard",
                      f"{int(facts.since_open_min)} min after the open (skip {om.normalize()})" if early else
                      f"{int(facts.to_close_min)} min before the break / close (skip {cm.normalize()})" if late else
                      f"{int(facts.since_open_min)} min after the open"
                      + (f", {int(facts.to_close_min)} min before the break" if facts.to_close_min is not None else "")))
    c = facts.coach or {}
    # 3.3 market state
    f = facts.feed
    stale = f is None or not f.get("fresh")
    g.append(Gate("data fresh (Feed Guard)", not stale, "hard", "fresh" if not stale else
                  ("the chart page did not answer" if f is None else f.get("why") or "feed not fresh")))
    if facts.spread is None:
        g.append(Gate("spread", False, "hard", "order book not read"))
    else:
        lim = d(rules.get("spread_r", "0")) * risk
        g.append(Gate("spread", facts.spread <= lim, "hard", f"{facts.spread.normalize()} (≤ {lim:.6g})"))
    al = _level(rules, "stop_atr_level", "soft")
    atr15 = d(c["atr15"]) if c.get("atr15") else None
    if al == "off":
        g.append(Gate("stop width × ATR", None, "hard", "off"))
    elif not atr15:
        g.append(Gate("stop width × ATR", False, al, "ATR(15M) not read"))
    else:
        n = risk / atr15
        g.append(Gate("stop width × ATR", n <= d(rules.get("stop_atr_max", "3")), al, f"{n:.2f} × ATR(15M) (≤ {rules.get('stop_atr_max')})"))
    bl = _level(rules, "bias_level", "soft")
    if bl == "off":
        g.append(Gate("bias", None, "hard", "off"))
    elif "bias" not in c:
        g.append(Gate("bias", False, bl, "bias not read"))
    else:
        b = c.get("bias") or {}
        against = [tf for tf in ("15M", "1H") if b.get(tf) and b[tf] != VOTE[sig["side"]]]
        g.append(Gate("bias", not against, bl, f"against the {' and '.join(against)} bias" if against else
                      " · ".join(f"{tf} {b.get(tf) or 'flat'}" for tf in ("15M", "1H"))))
    if not c.get("atr1") or not c.get("last1_range"):
        g.append(Gate("spike", False, "hard", "1M candles not read"))
    else:
        big = d(c["last1_range"]) > SPIKE_ATR * d(c["atr1"]) and facts.now_ms - int(c.get("last1_ms") or 0) <= SPIKE_RECENT_MS
        g.append(Gate("spike", not big, "hard", f"last 1M range {d(c['last1_range']).normalize()} vs ATR(1M) {d(c['atr1']):.4f}"))
    # 3.4 price at the moment of placing
    p = facts.price
    if p is None:
        g.append(Gate("price", False, "hard", "no live price"))
    else:
        cl = _level(rules, "chase_level")
        past = (p - entry) if long else (entry - p)
        lim = d(rules.get("chase_r", "0")) * risk
        if sig.get("entry_type") == "limit":
            g.append(Gate("chasing", None, "hard", "n/a: a limit order waits at its own price"))
        else:
            g.append(Gate("chasing", None, "hard", "off") if cl == "off" else
                     Gate("chasing", past <= lim, cl, f"price {p} is {past:+} past the entry (limit {lim.normalize()})"))
        side_ok = p > stop if long else p < stop
        g.append(Gate("stop side", side_ok, "hard", f"price {p} · SL {stop}"))
    tgt = sig.get("target")
    rl = _level(rules, "rr_level")
    if sig.get("trail") or tgt is None:
        g.append(Gate("reward : risk", None, rl, "n/a: the rule trails, no fixed target"))
    elif rl == "off":
        g.append(Gate("reward : risk", None, "hard", "off"))
    else:
        rr = abs(d(tgt) - entry) / risk if risk else Decimal(0)
        g.append(Gate("reward : risk", rr >= d(rules.get("min_rr", "0")), rl, f"{rr:.2f} (≥ {rules.get('min_rr')})"))
    # 3.5 risk and account (size is its own step, see plan())
    mt, mta = int(d(rules.get("max_trades_day", "0"))), int(d(account.get("max_trades_day", "0")))
    g.append(Gate("trades today, this strategy", facts.trades_today_cell < mt, "hard", f"{facts.trades_today_cell} of {mt}"))
    g.append(Gate("trades today, all", facts.trades_today_all < mta, "hard", f"{facts.trades_today_all} of {mta}"))
    day_r = c.get("day_r")
    floors = [(d(account.get("daily_loss_floor_r", "-3")), "all trades"), (d(rules.get("daily_loss_r", "-3")), "this strategy's stop")]
    if "day_r" not in c:
        g.append(Gate("daily loss stop", False, "hard", "today's R not read"))
    elif day_r is None:
        g.append(Gate("daily loss stop", False, "hard", "today's R not known (a closed trade without its R or money)"))
    else:
        hit = [f"{v.normalize()} R ({w})" for v, w in floors if d(day_r) <= v]
        g.append(Gate("daily loss stop", not hit, "hard", f"today {d(day_r):+.2f} R" + (f" ≤ {hit[0]}" if hit else "")))
    sl_ = _level(rules, "loss_streak")
    run, last = int(c.get("losses_in_row") or 0), c.get("last_loss_ms")
    if sl_ == "off":
        g.append(Gate("losses in a row", None, "hard", "off"))
    elif "losses_in_row" not in c:
        g.append(Gate("losses in a row", False, sl_, "today's trades not read"))
    else:
        cool = run >= 2 and last and facts.now_ms - int(last) < COOL_OFF_MS
        if run >= 3:
            facts.half_risk = f"{run} losses in a row: half risk"
        g.append(Gate("losses in a row", not cool, sl_, f"{run} in a row" + (f", cool-off until {COOL_OFF_MS // 60_000} min after the last" if cool else "")
                      + (" · half risk" if run >= 3 else "")))
    wk, brake = c.get("week_r"), d(rules.get("weekly_brake_r", "-6"))
    if wk is not None and d(wk) <= brake:
        facts.half_risk = facts.half_risk or f"week {d(wk):+.2f} R ≤ {brake.normalize()} R: half risk"
    g.append(Gate("weekly brake", True, "hard", "week R not known: full risk" if wk is None else
                  f"week {d(wk):+.2f} R" + (" · half risk" if d(wk) <= brake else "")))
    mo = int(d(account.get("max_open_trades", "3")))
    g.append(Gate("open Sentinel trades", False, "hard", "positions not read") if facts.open_positions is None else
             Gate("open Sentinel trades", facts.open_positions < mo, "hard", f"{facts.open_positions} open (max {mo})"))
    # 3.6 conflicts
    g.append(Gate("book busy", None, "hard", "positions not read", wired=False) if facts.book_busy is None else
             Gate("book busy", not facts.book_busy, "hard", "a position is open on this pair + wallet" if facts.book_busy else "flat"))
    g.append(Gate("open orders", False, "hard", "orders not read") if facts.open_orders is None else
             Gate("open orders", facts.open_orders == 0, "hard", f"{facts.open_orders} open on this pair + wallet"))
    yours = facts.book_busy is None or facts.open_orders is None
    g.append(Gate("your hand", False if yours else not (facts.book_busy or facts.open_orders), "hard",
                  "positions / orders not read" if yours else "flat, no order on this book" if not (facts.book_busy or facts.open_orders)
                  else "you hold a position or an order on this book"))
    g.append(Gate("one idea one risk", facts.group_busy is None, "hard",
                  "no correlated trade open" if facts.group_busy is None else f"already open: {facts.group_busy}"))
    if facts.since_open_min is None:  # the market itself is closed: never an automated entry
        g.append(Gate("market open", False, "hard", "the market is closed now"))
    return [Gate(x.name, None, x.level, OFF_WHY) if x.name in AS_TESTED_OFF else x for x in g]


def still_live(sig: dict, price: Decimal | None, now_ms: int) -> Gate:
    """A missed setup taken late (doc 109): only while the strategy's own trade for it is still open, price is on the
    right side of its current SL and short of its target, and before its own exit time. The chase limit (price past
    the entry) stays the panel's "chasing" gate, measured from the strategy's entry."""
    name = "setup still live"
    st = sig.get("status")
    if st != "open":
        return Gate(name, False, "hard", "the strategy has not entered yet: use ▶ Place" if st == "waiting"
                    else f"the strategy's trade is {st or 'not known'}, no longer open")
    if price is None:
        return Gate(name, False, "hard", "no live price")
    long, stop = sig["side"] == "long", d(sig["stop"])
    if (price <= stop) if long else (price >= stop):
        return Gate(name, False, "hard", f"price {price} is past the SL {stop}")
    tgt = sig.get("target")
    if tgt is not None and not sig.get("trail") and ((price >= d(tgt)) if long else (price <= d(tgt))):
        return Gate(name, False, "hard", f"price {price} already reached the target {tgt}")
    ex = sig.get("exit_at_ms")
    if ex and now_ms >= int(ex):
        return Gate(name, False, "hard", "past the strategy's own exit time")
    return Gate(name, True, "hard", f"the strategy's trade is open · SL {stop}" + (f" · target {tgt}" if tgt and not sig.get("trail") else ""))


def late_facts(sig: dict, price: Decimal | None, now_ms: int) -> dict:
    """How late, in minutes and in R past the strategy's entry (for the card and the record)."""
    entry, stop = d(sig["entry"]), d(sig["stop"])
    risk = abs(entry - stop)
    past = None if price is None else ((price - entry) if sig["side"] == "long" else (entry - price))
    return {"price": None if price is None else str(price), "min": max(0, (now_ms - int(sig["at_ms"])) // 60_000),
            "r": None if past is None or not risk else f"{past / risk:.2f}"}


def margin(sig: dict, size: dict | None, wallet: str, facts: Facts) -> Gate:
    """After the size: the wallet can carry the margin, and the liquidation price is beyond the SL by ≥ 1 R."""
    q = d(size["qty"]) if size and size.get("qty") else None
    if q is None:
        return Gate("margin / liquidation", None, "hard", "n/a: no quantity")
    if facts.leverage is None or facts.available is None:
        return Gate("margin / liquidation", False, "hard", "leverage or free balance not read")
    entry, stop = d(sig["entry"]), d(sig["stop"])
    risk, lev = abs(entry - stop), facts.leverage
    need = q * entry / lev * (facts.rate if wallet == "INR" and facts.rate else 1)
    long = sig["side"] == "long"
    liq = entry * (1 - LIQ_MM / lev) if long else entry * (1 + LIQ_MM / lev)
    room = (stop - liq) if long else (liq - stop)
    ok = need <= facts.available and room >= risk
    return Gate("margin / liquidation", ok, "hard",
                f"margin {need:.2f} of {facts.available:.2f} free · liquidation ≈ {liq:.4f}, {room / risk if risk else 0:.1f} R beyond the SL")


def _group(market: str) -> str | None:
    return next((k for k, ms in coach_rules.GROUPS.items() if market in ms), None)


def plan(sig: dict, market: str, wallet: str, rules: dict, account: dict, qty_ceiling: dict, facts: Facts) -> dict:
    """The quantity for this cell (owner 27 Nov 2026), by the cell's method:
    - risk: risk ÷ SL distance (the coach's calculator: open risk, leverage, lot step, smallest order);
    - fixed_capped: the fixed quantity, reduced when the SL is far so the risk stays within the cell's risk;
    - fixed: the fixed quantity, SKIPPED (never resized) when its risk is above your max risk per trade or the open-risk /
      margin limits leave no room for it.
    Risk = % of the wallet, or a fixed amount in the wallet's currency; never above your max risk per trade %.
    Then the max quantity for this market × wallet (your limit, under the code ceiling)."""
    w = (facts.wallets or {}).get(wallet)
    if not w:
        return {"qty": None, "blocked": f"no {wallet} wallet balance read"}
    ceiling = (qty_ceiling.get(market) or {}).get(wallet)
    if ceiling is None:
        return {"qty": None, "blocked": f"no max quantity for {market} in the {wallet} wallet yet (owner decision)"}
    cap = min(d(account.get(f"max_qty_{market}_{wallet}", ceiling)), d(ceiling))
    bal, max_pct = d(w["balance"]), d(account.get("max_risk_pct", "0"))
    if rules.get("risk_by") == "money":
        want = d(rules.get("risk_money", "0")) / bal * 100 if bal > 0 else Decimal(0)
    else:
        want = d(rules.get("risk_pct", "0"))
    method = rules.get("size_method", "risk")
    pct = max_pct if method == "fixed" else min(want, max_pct)
    if facts.half_risk:  # 3 losses in a row or the weekly brake (doc 98 §3.5): half the risk, never more
        pct = pct / 2
    crules = {"wallet": wallet, "risk_pct": str(pct), "group": _group(market),
              "limits": {"open_risk_pct": {"on": True, "hard": True, "value": str(account.get("max_open_risk_pct"))},
                         "leverage_max": {"on": True, "hard": True, "value": str(account.get("max_leverage"))}}}
    kind = "partial_trail" if rules.get("book_half") == "yes" and d(rules.get("target_r", "0")) > 0 else "full"
    r = coach_size.size(market=market, side=sig["side"], entry=sig["entry"], stop=sig["stop"], rules=crules,
                        wallets=facts.wallets, rate=facts.rate, exchange=facts.exchange, positions=facts.positions,
                        groups=coach_rules.GROUPS, plan_kind=kind)
    out = {**r.to_json(), "method": method, "risk_pct_used": format(pct.normalize(), "f"), "max_qty": format(cap.normalize(), "f"),
           "half_risk": facts.half_risk}
    step = d(facts.exchange.get("quantity_increment") or "0")
    floor = (lambda q: (q / step).to_integral_value(ROUND_FLOOR) * step) if step > 0 else (lambda q: q)
    fixed = floor(d(rules.get("size_qty", "0")))
    if method == "fixed":
        if fixed <= 0:
            return {**out, "qty": None, "blocked": "fixed size: no quantity set for this cell"}
        if fixed > cap:
            return {**out, "qty": None, "blocked": f"fixed size {fixed.normalize()} is above your max quantity {cap.normalize()}"}
        if r.blocked or fixed > r.qty:
            return {**out, "qty": None, "blocked": f"fixed size {fixed.normalize()} risks more than your limits allow "
                                                   f"(max {max_pct.normalize()} % of the wallet, open risk, margin): skipped, never resized"}
        q, by = fixed, "fixed size"
    else:
        if r.blocked:
            return {**out, "qty": None}
        q, by = r.qty, r.decided_by
        if method == "fixed_capped":
            if fixed <= 0:
                return {**out, "qty": None, "blocked": "fixed size: no quantity set for this cell"}
            if fixed <= q:
                q, by = fixed, "fixed size"
            else:
                by = f"reduced from {fixed.normalize()}: the SL is far ({by})"
        if q > cap:
            q, by = floor(cap), "your max quantity"
        if q < r.min_qty or q <= 0:
            return {**out, "qty": None, "blocked": "below CoinDCX's smallest order after your max quantity"}
    per = abs(d(sig["entry"]) - d(sig["stop"])) * (facts.rate if wallet == "INR" and facts.rate else 1)
    out.update({"qty": format(q.normalize(), "f"), "decided_by": by, "risk_wallet": str((q * per).quantize(Decimal("0.01"), ROUND_DOWN))})
    half = floor(q / 2)  # owner 9 Dec 2026: a Half button beside Full (grade-led size); only when CoinDCX takes it
    if half > 0 and half >= r.min_qty:
        out.update({"half_qty": format(half.normalize(), "f"), "half_risk_wallet": str((half * per).quantize(Decimal("0.01"), ROUND_DOWN))})
    return out


def body(order_type: str, sig: dict, pair: str, wallet: str, qty: str, rules: dict, exchange: dict) -> dict:
    """The exact entry order (CoinDCX futures orders/create). Leverage is the pair's own, read just before a live send."""
    side = "buy" if sig["side"] == "long" else "sell"
    o = {"side": side, "pair": pair, "total_quantity": qty, "leverage": "the pair's own (read before sending)",
         "notification": "no_notification", "margin_currency_short_name": wallet}
    if sig.get("entry_type") == "limit":  # the strategy's own price, resting until filled or cancelled
        price = d(sig["entry"])
        tick = d(exchange.get("price_increment") or "0")
        if tick > 0:  # on the tick grid, never worse than the strategy's price: a buy rounds down, a sell up
            price = (price / tick).to_integral_value(ROUND_FLOOR if side == "buy" else ROUND_CEILING) * tick
        o.update({"order_type": "limit_order", "price": format(price.normalize(), "f"), "time_in_force": "good_till_cancel"})
        return {"order": o, "cancel": sig.get("cancel") or "when the strategy cancels the setup (05:30 IST if not filled)"}
    if order_type == "ioc_limit":
        entry, risk = d(sig["entry"]), abs(d(sig["entry"]) - d(sig["stop"]))
        tick = d(exchange.get("price_increment") or "0")
        raw = entry + d(rules.get("slippage_r", "0")) * risk if side == "buy" else entry - d(rules.get("slippage_r", "0")) * risk
        if tick > 0:  # never past the cap: a buy rounds down, a sell up
            raw = (raw / tick).to_integral_value(ROUND_FLOOR if side == "buy" else ROUND_CEILING) * tick
        o.update({"order_type": "limit_order", "price": format(raw.normalize(), "f"), "time_in_force": "immediate_or_cancel"})
    else:
        o["order_type"] = "market_order"
    return {"order": o}


def explain(gates: list[Gate], names: list[str]) -> str:
    """The failed checks WITH their numbers (owner 9 Dec 2026: "chasing" alone said nothing; do it for all):
    'chasing (price 3800.93 is +6.46 past the entry, limit 4.467)'."""
    by = {}
    for g in gates:
        by.setdefault(g.name, g)
    out = []
    for n in names:
        g = by.get(n)
        out.append(f"{n} ({g.detail})" if g is not None and g.detail else n)
    return ", ".join(out)


def verdict(gates: list[Gate], mode: str) -> dict:
    strict = mode in AUTO_MODES
    hard = [x for x in gates if x.ok is False and (x.level == "hard" or strict)]
    soft = [x for x in gates if x.ok is False and x.level == "soft" and not strict]
    nw = [x.name for x in gates if not x.wired and x.level == "hard"]
    return {"pass": not hard, "failed": [x.name for x in hard], "warnings": [x.name for x in soft], "not_wired": nw,
            "failed_why": explain(hard, [x.name for x in hard]),
            "gates": [asdict(x) for x in gates]}
