"""The coach's position size (79_TRADING_VIEW_DECISION_COACH_PLAN.md §4.5–4.6, 82_DECISION_COACH_C1_PLAN.md §5).
Pure: every input is passed in, nothing is read or written here, no order is placed.

Quantity = the risk per trade ÷ the stop distance, then each limit below may only lower it, in this order:
  1  risk per trade      the trade wallet's balance × risk % (half while a brake halves risk)
  2  total open risk     all open trades at their current SL ≤ open_risk_pct of the account
  3  group risk          same-direction trades in the instrument's group ≤ group_risk_pct of the account
  4  margin              order value ≤ leverage_max × the wallet's available balance
  5  exchange rules      rounded DOWN to the lot step; below the smallest order → no trade ("needs ₹X risk"); risk is
                         never raised to reach it
  6  halves              a 50 % plan needs both halves valid, else "Full only at this size"
The answer names the limit that decided the quantity. A hard limit with no room left blocks; a soft one only warns.

Money: prices are USDT. The INR wallet's money is converted at CoinDCX's USDT → INR rate. "The account" for limits
2 and 3 = both wallet balances in INR. Steps 1 and 5 mirror the 📏 Size tool (viewer/static/tradeview.js TV.size)
exactly: the same rounding, the same smallest order (min quantity, min notional ÷ entry, ₹612 ÷ rate ÷ entry).
"""
from __future__ import annotations

from dataclasses import dataclass, field
from decimal import ROUND_CEILING, ROUND_FLOOR, Decimal

MIN_INR = Decimal("612")  # the smallest INR order value CoinDCX enforced on 07-11-2026 (doc 64)
D0 = Decimal(0)


def d(v) -> Decimal:
    return v if isinstance(v, Decimal) else Decimal(str(v))


@dataclass
class Position:
    """An open trade, for the open-risk limits. stop None = no SL (its risk cannot be measured: reported)."""
    market: str
    wallet: str
    side: str  # long | short
    qty: Decimal
    entry: Decimal
    stop: Decimal | None


@dataclass
class Result:
    qty: Decimal = D0
    blocked: str | None = None
    decided_by: str | None = None
    steps: list[dict] = field(default_factory=list)
    warnings: list[str] = field(default_factory=list)
    risk_wallet: Decimal = D0  # the money at risk at this quantity, in the trade wallet's currency
    risk_usdt: Decimal = D0
    notional_usdt: Decimal = D0
    min_qty: Decimal = D0
    needs_risk: Decimal | None = None  # the risk (wallet currency) the smallest order would need, when below it
    halves: tuple[Decimal, Decimal] | None = None
    full_only: bool = False
    half_risk: bool = False

    def to_json(self) -> dict:
        s = lambda v: None if v is None else format(v.normalize(), "f") if isinstance(v, Decimal) else v  # noqa: E731
        return {"qty": s(self.qty), "blocked": self.blocked, "decided_by": self.decided_by,
                "steps": [{k: s(v) for k, v in x.items()} for x in self.steps], "warnings": self.warnings,
                "risk_wallet": s(round(self.risk_wallet, 2)), "risk_usdt": s(round(self.risk_usdt, 4)),
                "notional_usdt": s(round(self.notional_usdt, 2)), "min_qty": s(self.min_qty),
                "needs_risk": s(None if self.needs_risk is None else round(self.needs_risk, 2)),
                "halves": None if self.halves is None else [s(x) for x in self.halves], "full_only": self.full_only,
                "half_risk": self.half_risk}


def _money(v: Decimal, wallet: str) -> str:
    return f"₹{v:,.2f}" if wallet == "INR" else f"${v:,.2f}"


def _floor(q: Decimal, step: Decimal) -> Decimal:
    return (q / step).to_integral_value(ROUND_FLOOR) * step


def _ceil(q: Decimal, step: Decimal) -> Decimal:
    return (q / step).to_integral_value(ROUND_CEILING) * step


def smallest(entry: Decimal, step: Decimal, min_qty: Decimal, min_notional: Decimal, rate: Decimal | None) -> Decimal:
    """CoinDCX's smallest order for this price (TV.size `need`)."""
    need = [min_qty]
    if min_notional > 0:
        need.append(_ceil(min_notional / entry, step))
    if rate and rate > 0:
        need.append(_ceil(MIN_INR / rate / entry, step))
    return max(need)


def to_inr(v_wallet: Decimal, wallet: str, rate: Decimal) -> Decimal:
    return v_wallet if wallet == "INR" else v_wallet * rate


def open_risk_usdt(p: Position) -> Decimal | None:
    """A position's loss to its current SL in USDT; 0 when the SL is at the entry or better; None without an SL."""
    if p.stop is None:
        return None
    loss = (p.entry - p.stop) if p.side == "long" else (p.stop - p.entry)
    return max(D0, d(p.qty) * loss)


def size(*, market: str, side: str, entry, stop, rules: dict, wallets: dict, rate, exchange: dict,
         positions: list[Position] = (), groups: dict | None = None, plan_kind: str = "full", half_risk: bool = False) -> Result:
    """rules: coach.rules.for_market(...) (wallet, risk_pct, limits, group). wallets: balances.load()["wallets"]
    ({"INR": {"balance", "available"}, ...}, wallet currency). exchange: {quantity_increment, min_quantity, min_notional}.
    positions: every open trade (all markets). groups: rules["groups"]."""
    r = Result(half_risk=half_risk)
    entry, stop, rate = d(entry), d(stop), d(rate) if rate is not None else None
    wallet = rules["wallet"]
    lim = rules["limits"]
    step = d(exchange.get("quantity_increment") or "0")
    if step <= 0:
        r.blocked = "CoinDCX's lot rules for this instrument are not known yet"
        return r
    dist = abs(entry - stop)
    if dist <= 0 or (side == "long" and stop >= entry) or (side == "short" and stop <= entry):
        r.blocked = "the stop is not beyond the entry"
        return r
    if not rate or rate <= 0:
        r.blocked = "no USDT → INR rate yet"
        return r
    w = wallets.get(wallet)
    if not w:
        r.blocked = f"no {wallet} wallet balance read yet"
        return r
    bal, avail = d(w["balance"]), d(w["available"])
    to_usdt = (lambda v: v / rate) if wallet == "INR" else (lambda v: v)

    # 1 risk per trade
    pct = d(rules["risk_pct"]) / (2 if half_risk else 1)
    risk_w = bal * pct / 100
    caps = [("risk per trade", to_usdt(risk_w) / dist,
             f"{pct.normalize()} % of {wallet} {_money(bal, wallet)}" + (" (half: a brake is on)" if half_risk else ""))]
    # 2 total open risk, 3 group risk (account = both wallets in INR)
    account_inr = sum((to_inr(d(x["balance"]), cur, rate) for cur, x in wallets.items()), D0)
    used, unknown = D0, []
    grp_used = D0
    group = rules.get("group")
    members = set((groups or {}).get(group, [])) if group else set()
    for p in positions:
        ru = open_risk_usdt(p)
        if ru is None:
            unknown.append(p.market)
            continue
        used += ru * rate
        if p.market in members and p.side == side:
            grp_used += ru * rate
    if unknown:
        r.warnings.append(f"open trade without an SL ({', '.join(sorted(set(unknown)))}): its risk is not counted")
    for key, name, used_inr, applies in (("open_risk_pct", "total open risk", used, True),
                                         ("group_risk_pct", f"{group or 'group'} group risk", grp_used, bool(members))):
        L = lim.get(key) or {}
        if not applies or not L.get("on"):
            continue
        cap_inr = account_inr * d(L["value"]) / 100
        room_inr = cap_inr - used_inr
        note = f"{L['value']} % of the account ₹{round(account_inr):,} · used ₹{round(used_inr):,}"
        if L.get("hard"):
            caps.append((name, max(D0, room_inr / rate) / dist, note))
        elif room_inr < to_inr(risk_w, wallet, rate):
            r.warnings.append(f"{name} over your soft limit ({note})")
    # 4 margin
    L = lim.get("leverage_max") or {}
    if L.get("on"):
        avail_usdt = to_usdt(avail)
        cap = avail_usdt * d(L["value"]) / entry
        note = f"{L['value']}× the {wallet} available {_money(avail, wallet)}"
        if L.get("hard"):
            caps.append(("margin", max(D0, cap), note))
        elif cap < caps[0][1]:
            r.warnings.append(f"margin over your soft leverage limit ({note})")
    raw = min(c[1] for c in caps)
    decided = next(c for c in caps if c[1] == raw)
    r.steps = [{"limit": n, "allows": _floor(q, step), "note": note, "decides": n == decided[0]} for n, q, note in caps]
    # 5 exchange rules
    need = smallest(entry, step, d(exchange.get("min_quantity") or "0"), d(exchange.get("min_notional") or "0"), rate)
    r.min_qty = need
    q = _floor(raw, step)
    r.steps.append({"limit": "exchange rules", "allows": q, "note": f"lot {step.normalize()} · smallest order {need.normalize()}",
                    "decides": False})
    if raw <= 0:
        r.blocked, r.decided_by = f"no room left: {decided[0]} ({decided[2]})", decided[0]
        return r
    if q < need:
        need_w = need * dist * (rate if wallet == "INR" else 1)
        r.blocked, r.decided_by, r.needs_risk = (f"below CoinDCX's smallest order ({need.normalize()}): skip, or this needs "
                                                 f"{'₹' if wallet == 'INR' else '$'}{round(need_w, 2)} risk"), "exchange rules", need_w
        return r
    r.qty, r.decided_by = q, decided[0]
    r.risk_usdt = q * dist
    r.risk_wallet = r.risk_usdt * (rate if wallet == "INR" else 1)
    r.notional_usdt = q * entry
    # 6 halves for a 50 % plan
    if plan_kind == "partial_trail":
        h = _floor(q / 2, step)
        if h >= need and q - h >= need:
            r.halves = (h, q - h)
        else:
            r.full_only = True
            r.warnings.append("each half would be below CoinDCX's smallest order: Full only at this size")
    return r
