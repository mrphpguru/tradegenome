"""Lots: each entry order on CoinDCX is its own trade, though CoinDCX nets them into one position
(38_COINDCX_LOTS.md, Step 1, read-only). Pure functions; the account-sync job runs them and the viewer shows the result.

  build    orders (merged per order, sync.merge) → lots. From LOTS_FROM on, every order that opens or adds to the
           position opens a lot (key dcx:<pair>:<its order id>); before it, a flat → flat cycle stays one trade as in P2
           (sync.group), so trades already in the journal never change. A reducing order closes the lot its order was
           linked to (the lot's own SL / TP order), the rest — and every unlinked close — oldest lot first (FIFO).
           An order that flips the position closes every lot and opens a new one with the rest.
  link     open reduce-side orders → lots: an order keeps the lot it was linked to; a new one goes to the open lot
           whose open quantity equals the order's quantity (one without that kind of order first, then the oldest).
           A position-level TP / SL (closes everything) is never linked.
  checks   what can hurt: an order left over from a closed lot, stop or target orders for more than is held, a lot
           with no stop order, a position-level TP / SL while several lots are open, fills that do not add up.
"""
from __future__ import annotations

from dataclasses import dataclass, field
from decimal import ROUND_DOWN, Decimal

from bots.tradegenome_sentinel.account.sync import FEE_DP, SETTLE_MS, Order, Trade, _iso, _num
from bots.tradegenome_sentinel.data import native

LOTS_VIEW = native.STORAGE / "logs" / "account_lots.json"  # gitignored (account data): the open lots, orders, checks
LOT_LEVELS = native.STORAGE / "logs" / "lot_levels.json"  # gitignored: SL / TP typed on the page for a lot with no order

LOTS_FROM = "2026-10-26T00:00:00Z"  # owner 2026-10-25: lots for new positions only; older trades stay as imported
STOP_TYPES = ("stop_market", "stop_limit")
GRACE_MS = 120_000  # a new lot gets 2 min to have its stop placed before "no stop order" is raised


@dataclass
class Lot(Trade):
    name: str = ""
    entry: Decimal = Decimal(0)  # quantity-weighted price of its entry / scale-in fills
    qty_in: Decimal = Decimal(0)
    opened_ms: int = 0
    split: bool = True  # False: a pre-LOTS_FROM cycle kept whole (scale-ins join it)


def _letters(i: int) -> str:
    s = ""
    i += 1
    while i:
        i, r = divmod(i - 1, 26)
        s = chr(65 + r) + s
    return s


def build(orders: list[Order], pair: str, open_ids: set[str], now_ms: int, links: dict[str, str],
          split_from_ms: int) -> tuple[list[Lot], Decimal, int | None, Order | None]:
    """(lots, position after the settled orders, time of the last flat moment or None, first unsettled order) — the
    same contract as sync.group. Pass open_ids=set() and a far-future now_ms to take every order (the live view)."""
    lots: list[Lot] = []
    pos, flat_ms, cycle_split, n = Decimal(0), None, True, 0
    for o in orders:
        if o.order_id in open_ids or now_ms - o.last_ms < SETTLE_MS:
            return lots, pos, flat_ms, o
        signed = o.qty if o.side == "buy" else -o.qty
        left, fee_left = signed, o.fee
        parts: list[tuple[Lot, str, Decimal]] = []
        while left != 0:
            open_lots = [x for x in lots if x.open_qty > 0]
            if pos == 0 or (pos > 0) == (left > 0):
                if pos == 0:
                    cycle_split, n = o.first_ms >= split_from_ms, 0
                if pos != 0 and not cycle_split:
                    lot, kind = open_lots[-1], "scale_in"
                else:
                    lot = Lot(f"dcx:{pair}:{o.order_id}", pair, "long" if left > 0 else "short", name=_letters(n),
                              opened_ms=o.first_ms, split=cycle_split)
                    lots.append(lot)
                    n, kind = n + 1, "entry"
                part = abs(left)
                lot.entry = (lot.entry * lot.qty_in + o.price * part) / (lot.qty_in + part)
                lot.qty_in += part
                lot.open_qty += part
            else:
                want = links.get(o.order_id)
                lot = next((x for x in open_lots if x.key == want), None) or open_lots[0]
                part = min(abs(left), lot.open_qty)
                lot.open_qty -= part
                kind = "exit" if lot.open_qty == 0 else "partial_exit"
            parts.append((lot, kind, part))
            step = part if left > 0 else -part
            pos += step
            left -= step
        for i, (lot, kind, part) in enumerate(parts):  # the fee is split by quantity; the last part takes the rest
            fee = fee_left if i == len(parts) - 1 else (o.fee * part / o.qty).quantize(FEE_DP, rounding=ROUND_DOWN)
            fee_left -= fee
            lot.fills.append({"order_id": o.order_id, "kind": kind, "quantity": _num(part), "price": _num(o.price),
                              "fee": _num(fee), "executed_at": _iso(o.first_ms)})
        if pos == 0:
            flat_ms = o.first_ms
    return lots, pos, flat_ms, None


def _qty(o: dict) -> Decimal:
    for k in ("remaining_quantity", "total_quantity"):
        try:
            v = Decimal(str(o.get(k) or 0))
        except ArithmeticError:
            v = Decimal(0)
        if v > 0:
            return v
    return Decimal(0)


def _level(o: dict) -> Decimal | None:
    t = str(o.get("order_type") or "")
    for k in (("stop_price", "price") if t in STOP_TYPES or t.startswith("take_profit") else ("price", "stop_price")):
        try:
            v = Decimal(str(o.get(k) or 0))
        except ArithmeticError:
            continue
        if v > 0:
            return v
    return None


def order_kind(o: dict) -> str:
    """sl | tp for a reduce-side order: stops guard, everything else (take-profit, limit) takes profit."""
    return "sl" if str(o.get("order_type") or "") in STOP_TYPES else "tp"


def link(lots: list[Lot], orders: list[dict], pair: str, prev: dict[str, str]) -> dict[str, str]:
    """order id → lot key for this pair's open reduce-side orders, plus every earlier link (a filled order's link is
    what assigns its fill; links of orders long gone are pruned by the caller)."""
    open_lots = [x for x in lots if x.open_qty > 0]
    out = dict(prev)
    if not open_lots:
        return out
    long = open_lots[0].direction == "long"
    taken: dict[str, set[str]] = {}
    mine = [o for o in orders if o.get("pair") == pair and (o.get("side") == "sell") == long and o.get("order_category") != "complete_tpsl" and _qty(o) > 0]
    for o in mine:
        if out.get(o.get("id")) in {x.key for x in lots}:
            taken.setdefault(out[o["id"]], set()).add(order_kind(o))
    for o in sorted(mine, key=lambda o: (o.get("created_at") or 0, o.get("id") or "")):
        if o.get("id") in out:
            continue
        same = [x for x in open_lots if x.open_qty == _qty(o)]
        if not same:
            continue
        k = order_kind(o)
        lot = next((x for x in same if k not in taken.get(x.key, set())), same[0])
        out[o["id"]] = lot.key
        taken.setdefault(lot.key, set()).add(k)
    return out


def view(lots: list[Lot], orders: list[dict], pair: str, links: dict[str, str], live_qty: Decimal, now_ms: int,
         position_tpsl: tuple[str | None, str | None] = (None, None), managed: bool = False) -> dict:
    """What the page shows and the alerts check: the open lots with their SL / TP orders, the unlinked and left-over
    orders, and the warnings (each with a stable key, so an alert fires once)."""
    by = {x.key: x for x in lots}
    open_lots = [x for x in lots if x.open_qty > 0]
    total = sum(((x.open_qty if x.direction == "long" else -x.open_qty) for x in open_lots), Decimal(0))
    long = open_lots[0].direction == "long" if open_lots else live_qty > 0
    rows = {x.key: {"key": x.key, "name": x.name, "side": x.direction, "qty": _num(x.open_qty), "qty_in": _num(x.qty_in),
                    "entry": _num(x.entry), "opened_ms": x.opened_ms, "split": x.split, "sl": None, "tp": None, "extra": []}
            for x in open_lots}
    unlinked, leftover, warns = [], [], []
    cover = {"sl": Decimal(0), "tp": Decimal(0)}
    for o in orders:
        if o.get("pair") != pair or _qty(o) <= 0 or o.get("order_category") == "complete_tpsl":
            continue
        if (o.get("side") == "sell") != long:
            continue  # adds to the position: a pending entry, not a stop or target
        k, q, lv = order_kind(o), _qty(o), _level(o)
        cover[k] += q
        ref = {"id": o.get("id"), "kind": k, "type": o.get("order_type"), "side": o.get("side"), "qty": _num(q),
               "level": _num(lv) if lv is not None else None}
        lot = by.get(links.get(o.get("id")))
        if lot is not None and lot.open_qty == 0:
            leftover.append({**ref, "lot": lot.name, "lot_key": lot.key})
            warns.append({"key": f"leftover|{o.get('id')}", "level": "danger",
                          "text": f"Lot {lot.name} is closed, but its {'stop' if k == 'sl' else 'target'} order "
                                  f"({o.get('side')} {_num(q)} @ {ref['level']}) is still open on CoinDCX. Cancel it: when it "
                                  f"fills it closes part of another lot, or opens a new position."})
        elif lot is not None:
            r = rows[lot.key]
            if r[k] is None:
                r[k] = ref
            else:
                r["extra"].append(ref)
        else:
            unlinked.append(ref)
    held = abs(live_qty)
    for k, what in (("sl", "Stop"), ("tp", "Target")):
        if cover[k] > held:
            warns.append({"key": f"over|{k}|{_num(cover[k])}|{_num(held)}", "level": "danger",
                          "text": f"{what} orders on CoinDCX would close {_num(cover[k])}, but you hold {_num(held)}: "
                                  f"the extra {_num(cover[k] - held)} would open a position the other way."})
    for r in rows.values():
        if r["sl"] is None and now_ms - r["opened_ms"] >= GRACE_MS and (len(rows) > 1 and not managed or not position_tpsl[0]):
            warns.append({"key": f"nosl|{r['key']}", "level": "warn",
                          "text": f"Lot {r['name']} ({r['side']} {r['qty']} @ {r['entry']}) has no stop-loss order on CoinDCX."})
    # a Sentinel trail / booking (doc 64) manages the position as one: its own TP / SL closing all lots is intended
    if len(rows) > 1 and not managed and (position_tpsl[0] or position_tpsl[1]):
        warns.append({"key": f"postpsl|{position_tpsl[0]}|{position_tpsl[1]}", "level": "warn",
                      "text": "The position's own TP / SL is set: it closes ALL lots at once. Use a separate stop / "
                              "target order per lot instead."})
    for u in unlinked:
        warns.append({"key": f"unlinked|{u['id']}", "level": "info",
                      "text": f"Order {u['side']} {u['qty']} @ {u['level']} matches no lot's quantity: when it fills it "
                              f"closes the oldest lot first."})
    if total != live_qty:
        warns.append({"key": f"incomplete|{_num(total)}|{_num(live_qty)}", "level": "warn",
                      "text": f"The fills add up to {_num(total)}, CoinDCX shows {_num(live_qty)}: lots may be "
                              f"incomplete until the next sync."})
    return {"pair": pair, "lots": sorted(rows.values(), key=lambda r: r["opened_ms"]), "unlinked": unlinked,
            "leftover": leftover, "warnings": warns, "complete": total == live_qty,
            "position_tpsl": list(position_tpsl)}  # the position's own SL / TP, read by the news warnings


def save_levels(key: str, stop, target, path=None) -> dict:
    """The SL / TP typed on the page for a lot that has no order of that kind on CoinDCX (blank clears it). Sentinel
    only records it: no order is placed. Returns every typed level. ValueError on a bad key or number."""
    import json
    if not isinstance(key, str) or not key.startswith("dcx:") or len(key) > 64:
        raise ValueError("unknown lot")
    row = {}
    for name, v in (("stop", stop), ("target", target)):
        if v in (None, ""):
            continue
        try:
            d = Decimal(str(v))
        except ArithmeticError:
            raise ValueError(f"{name} is not a number") from None
        if not d.is_finite() or d <= 0:
            raise ValueError(f"{name} must be above 0")
        row[name] = _num(d)
    path = path or LOT_LEVELS
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        data = {}
    if row:
        data[key] = row
    else:
        data.pop(key, None)
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps(data, indent=1), encoding="utf-8")
    tmp.replace(path)
    return data
