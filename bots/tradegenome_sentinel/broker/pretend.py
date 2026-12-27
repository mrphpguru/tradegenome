"""The dry run's broker (broker/__init__.py): real contracts and real prices from the real broker, orders that go nowhere.
A limit fills at the other side's best price when it reaches it; a resting stop fills when the price touches its
trigger. Nothing here can send anything: the real broker object is only asked for contracts and quotes."""
from __future__ import annotations


class Pretend:
    name = "dry run"

    def __init__(self, prices, book: dict | None = None) -> None:
        self.prices = prices  # .contract() and .quotes() only
        self.book = book if book is not None else {}
        self.book.setdefault("orders", {})
        self.book.setdefault("n", 0)

    def contract(self, leg, underlying, size=None):
        return self.prices.contract(leg, underlying, size)

    def quotes(self, contracts):
        return self.prices.quotes(contracts)

    def place(self, o: dict) -> str:
        self.book["n"] += 1
        oid = f"dry{self.book['n']}"
        self.book["orders"][oid] = {"order_id": oid, "token": o["token"], "segment": o["segment"], "side": o["side"], "type": o["type"], "price": o["price"],
                                    "trigger": o.get("trigger"), "quantity": o["quantity"], "filled": 0, "avg": 0.0, "state": "open", "why": None}
        self._match()
        return oid

    def cancel(self, order_id: str) -> None:
        x = self.book["orders"][str(order_id)]
        if x["state"] == "open":
            x["state"] = "cancelled"

    def _match(self) -> None:
        live = [x for x in self.book["orders"].values() if x["state"] == "open"]
        if not live:
            return
        qs = self.quotes([{"token": t, "segment": s} for t, s in sorted({(x["token"], x["segment"]) for x in live})])
        for x in live:
            q, buy = qs.get(x["token"]) or {}, x["side"] == "buy"
            px = q.get("ask") if buy else q.get("bid")
            if not px:
                continue
            if x["type"] == "SL" and not (px >= x["trigger"] if buy else px <= x["trigger"]):
                continue
            if (px <= x["price"]) if buy else (px >= x["price"]):
                x.update(filled=x["quantity"], avg=px, state="filled")

    def orders(self) -> list[dict]:
        self._match()
        return [dict(x) for x in self.book["orders"].values()]

    def positions(self) -> dict[str, int]:
        out: dict[str, int] = {}
        for x in self.book["orders"].values():
            out[x["token"]] = out.get(x["token"], 0) + x["filled"] * (1 if x["side"] == "buy" else -1)
        return out

    def funds(self) -> None:
        return None  # a dry run has no money of its own
