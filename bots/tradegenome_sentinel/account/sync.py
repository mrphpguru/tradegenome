"""CoinDCX fills → journal trades (36_COINDCX_ACCOUNT_SYNC.md P2). The journal stores and calculates; this only groups
and sends (POST internal/sentinel/trades/sync, idempotent: a trade is found by its key, only new broker orders are added).

  merge     the pieces of one order (one order can fill in 25 pieces) → one fill: summed quantity, weighted price,
            summed fee (USDT, as CoinDCX gives it: owner checked ₹12.4 in the app = 0.1467 USDT), first piece's time
  settled   an order is sent only when it is no longer open on CoinDCX and its last piece is ≥ SETTLE old, so a fill's
            quantity never changes after it is written; nothing after an unsettled order is sent either
  group     flat → flat = one trade: entry, scale-ins, partial exits, exit. An order that flips the position is split:
            the closing part ends the trade, the rest opens the next one; its fee is split by quantity
  check     the position rebuilt from the fills since the last flat moment must equal CoinDCX's live position, or
            nothing is written (a missing fill or a start that was not flat would make every trade after it wrong)
"""
from __future__ import annotations

from dataclasses import dataclass, field
from datetime import UTC, datetime, timedelta
from decimal import ROUND_DOWN, Decimal

SETTLE_MS = 20_000
FEE_DP = Decimal("0.00000001")  # trade_legs.fees decimal(20, 8)


@dataclass
class Order:
    order_id: str
    side: str  # buy | sell
    qty: Decimal
    value: Decimal
    fee: Decimal
    first_ms: int
    last_ms: int

    @property
    def price(self) -> Decimal:
        return self.value / self.qty


@dataclass
class Trade:
    key: str
    pair: str
    direction: str  # long | short
    fills: list[dict] = field(default_factory=list)
    open_qty: Decimal = Decimal(0)

    @property
    def closed(self) -> bool:
        return self.open_qty == 0 and len(self.fills) > 1


def merge(rows: list[dict], pair: str, wallet: str | None = None) -> list[Order]:
    """Fills → orders. With `wallet`, only that wallet's fills (each wallet is its own position: 65_TWO_WALLETS.md)."""
    from bots.tradegenome_sentinel.account import wallets
    by: dict[str, Order] = {}
    seen = set()
    for r in rows:
        if r.get("pair") != pair or r.get("fill_id") in seen or (wallet and wallets.wallet(r) != wallet):
            continue
        seen.add(r.get("fill_id"))
        q, p, f, ts = Decimal(str(r["quantity"])), Decimal(str(r["price"])), Decimal(str(r.get("fee_amount") or 0)), int(float(r["timestamp"]))
        o = by.get(r["order_id"])
        if o is None:
            by[r["order_id"]] = Order(r["order_id"], r["side"], q, q * p, f, ts, ts)
        else:
            o.qty, o.value, o.fee = o.qty + q, o.value + q * p, o.fee + f
            o.first_ms, o.last_ms = min(o.first_ms, ts), max(o.last_ms, ts)
    return sorted(by.values(), key=lambda o: (o.first_ms, o.order_id))


def _iso(ms: int) -> str:
    return datetime.fromtimestamp(ms / 1000, UTC).isoformat(timespec="milliseconds").replace("+00:00", "Z")


def _num(v: Decimal) -> str:
    return format(v.normalize(), "f")


def group(orders: list[Order], pair: str, open_ids: set[str], now_ms: int) -> tuple[list[Trade], Decimal, int | None, Order | None]:
    """(trades, position after the settled orders, time of the last flat moment or None, first unsettled order)."""
    trades: list[Trade] = []
    pos, flat_ms, cur = Decimal(0), None, None
    for o in orders:
        if o.order_id in open_ids or now_ms - o.last_ms < SETTLE_MS:
            return trades, pos, flat_ms, o
        signed = o.qty if o.side == "buy" else -o.qty
        left, fee_left = signed, o.fee
        while left != 0:
            if pos == 0:
                cur = Trade(f"dcx:{pair}:{o.order_id}", pair, "long" if left > 0 else "short")
                trades.append(cur)
                part, kind = abs(left), "entry"
            elif (pos > 0) == (left > 0):
                part, kind = abs(left), "scale_in"
            else:
                part = min(abs(left), abs(pos))
                kind = "exit" if part == abs(pos) else "partial_exit"
            last_part = part == abs(left)
            fee = fee_left if last_part else (o.fee * part / o.qty).quantize(FEE_DP, rounding=ROUND_DOWN)
            fee_left -= fee
            cur.fills.append({"order_id": o.order_id, "kind": kind, "quantity": _num(part), "price": _num(o.price),
                              "fee": _num(fee), "executed_at": _iso(o.first_ms)})
            step = part if left > 0 else -part
            pos += step
            left -= step
            cur.open_qty = abs(pos)
        if pos == 0:  # flat after the whole order (a flipping order passes zero inside itself and is not flat)
            flat_ms = o.first_ms
    return trades, pos, flat_ms, None


def tpsl(positions: list[dict], pair: str, wallet: str | None = None) -> tuple[str | None, str | None]:
    from bots.tradegenome_sentinel.account import wallets
    for p in positions:
        if p.get("pair") == pair and p.get("active_pos") and (wallet is None or wallets.wallet(p) == wallet):
            s, t = p.get("stop_loss_trigger"), p.get("take_profit_trigger")
            return (_num(Decimal(str(s))) if s else None, _num(Decimal(str(t))) if t else None)
    return None, None


def live_position(positions: list[dict], pair: str, wallet: str | None = None) -> Decimal:
    from bots.tradegenome_sentinel.account import wallets
    return next((Decimal(str(p.get("active_pos") or 0)) for p in positions if p.get("pair") == pair
                 and (wallet is None or wallets.wallet(p) == wallet)), Decimal(0))


def date_chunks(since: datetime, until: datetime, days: int = 7) -> list[tuple[str, str]]:
    """Date ranges for the fill history, each overlapping the next by one day (whether to_date is inclusive is not
    documented); the overlap's fills come back twice and merge() drops them by fill_id."""
    out, a = [], since
    while True:
        b = min(a + timedelta(days=days), until)
        out.append((a.strftime("%Y-%m-%d"), b.strftime("%Y-%m-%d")))
        if b.date() >= until.date():  # a further chunk would start on the last day, which CoinDCX refuses when that is tomorrow
            return out
        a = b
