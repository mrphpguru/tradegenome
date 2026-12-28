"""One trade with several legs on NSE or MCX (doc 115 §3): the only code that decides which leg order goes out, when.

A trade is a small record: its legs (contract, side, quantity it should hold) and every order it ever sent. `drive`
compares what each leg should hold (`want`) with what the broker says was filled, and sends the difference:
  · every BUY before any SELL: the bought leg first on the way in, the sold leg first on the way out, so a sold leg is
    never left without its cover by our own ordering;
  · limit orders only; one not filled in wait_s is cancelled, read back, and sent again at the new price;
  · on the way in, too many tries, a price too far away or a refusal undoes the whole trade (never half a position);
    on the way out it keeps trying, pass after pass, and says so;
  · each sold option leg held also has a stop resting at the exchange (safety_stop_pct). Before we buy a leg back
    its stop is cancelled and read back, so the two can never both fill.
Never twice: the record is saved BEFORE an order leaves. An order without a clear answer is looked up in the broker's
book and never sent again; not there after lost_after_s = it never arrived. Every read failure sends nothing.
"""
from __future__ import annotations

import math
import time
from decimal import ROUND_CEILING, ROUND_FLOOR, Decimal

from bots.tradegenome_sentinel.broker import Refused, Unknown

LIVE = ("open", "part", "unknown")  # a status word we do not know counts as live: never assume it is gone
OPEN_STATES = ("opening", "open", "closing", "undoing")


def to_tick(price: float, tick: float, up: bool) -> float:
    """The price moved to the contract's own step: up for a buy, down for a sell, never below one step."""
    t = Decimal(str(tick))
    n = (Decimal(str(price)) / t).to_integral_value(rounding=ROUND_CEILING if up else ROUND_FLOOR)
    return float(max(n, Decimal(1)) * t)


def limit_price(q: dict, buy: bool, tick: float, protect_pct: float, last_ok: bool = False) -> float | None:
    """The other side's best price, moved by protect_pct so it fills. last_ok (exits): the last price when the book is empty."""
    px = (q or {}).get("ask" if buy else "bid") or ((q or {}).get("ltp") if last_ok else None)
    return to_tick(px * (1 + (protect_pct if buy else -protect_pct) / 100), tick, buy) if px else None


def moved(price: float, signal: float, side: str) -> float:
    """How many % worse than the rule's own price this one is (below 0 = better)."""
    return (price / signal - 1) * 100 * (1 if side == "buy" else -1)


def held(leg: dict) -> int:
    """What this leg holds now, from its own filled orders (always ≥ 0 in the leg's own direction)."""
    return sum(o["filled"] * (1 if o["side"] == leg["side"] else -1) for o in leg["orders"])


def live(leg: dict, kind: str | None = None) -> list[dict]:
    return [o for o in leg["orders"] if o["state"] in LIVE + ("sending",) and (kind is None or o["kind"] == kind)]


def average(leg: dict, entry: bool) -> float | None:
    """The average price of the leg's entry orders, or of the orders that closed it."""
    rows = [o for o in leg["orders"] if o["filled"] and (o["side"] == leg["side"]) is entry]
    n = sum(o["filled"] for o in rows)
    return sum(o["avg"] * o["filled"] for o in rows) / n if n else None


class Legs:
    def __init__(self, broker, cfg: dict, save, note=lambda *a: None, clock=lambda: int(time.time() * 1000), sleep=time.sleep,
                 may_send=lambda: (True, None)) -> None:
        """save(trade): keep the record on disk, raising if it cannot (then nothing leaves). note(trade, state, **facts):
        one line in the append-only log. may_send: the lease; without it nothing is sent, entry or exit."""
        self.b, self.cfg, self.save, self.note, self.now, self.sleep, self.may_send = broker, cfg, save, note, clock, sleep, may_send

    # ---- what the broker says -----------------------------------------------------------------------------------------
    def refresh(self, t: dict) -> None:
        """Every order that is not finished, read back. Raises when the book cannot be read."""
        mine = [(lg, o) for lg in t["legs"] for o in live(lg)]
        if not mine:
            return
        rows = {r["order_id"]: r for r in self.b.orders()}
        taken = {o["order_id"] for lg in t["legs"] for o in lg["orders"] if o.get("order_id")}
        for lg, o in mine:
            if not o.get("order_id"):  # sent without a clear answer: which row in the book is it?
                like = [r for r in rows.values() if r.get("tag") == o["tag"]] or [r for r in rows.values() if r["order_id"] not in taken and r["order_id"] not in o["before"] and r["token"] == lg["contract"]["token"]
                        and r["side"] == o["side"] and r["quantity"] == o["quantity"] and abs(r["price"] - o["price"]) < 1e-6]
                if len(like) == 1:
                    o["order_id"] = like[0]["order_id"]
                    taken.add(o["order_id"])
                    self.note(t, "found", order_id=o["order_id"], tag=o["tag"])
                elif not like and self.now() - o["at_ms"] >= self.cfg["drive"]["lost_after_s"] * 1000:
                    o.update(state="lost", why="never arrived at the broker")
                    self.note(t, "lost", tag=o["tag"])
                    continue
                else:
                    continue
            r = rows.get(o["order_id"])
            if r is None:
                if o["day"] != _day(self.now()):  # a day order of an earlier day is over; the positions say what it did
                    o["state"] = "expired"
                continue
            if (r["filled"], r["state"]) != (o["filled"], o["state"]):
                o.update(filled=int(r["filled"]), avg=float(r["avg"] or 0), state=r["state"], why=r.get("why"))
                self.note(t, "order", order_id=o["order_id"], order_state=o["state"], filled=o["filled"], avg=o["avg"], why=o["why"])

    # ---- sending ------------------------------------------------------------------------------------------------------
    def _send(self, t: dict, lg: dict, kind: str, side: str, qty: int, price: float, trigger: float | None = None) -> dict:
        t["sent"] = t.get("sent", 0) + 1
        c = lg["contract"]
        o = {"kind": kind, "side": side, "quantity": qty, "price": price, "trigger": trigger, "tag": f"{t['id']}n{t['sent']}", "at_ms": self.now(),
             "day": _day(self.now()), "before": [r["order_id"] for r in self.b.orders()], "order_id": None, "state": "sending", "filled": 0, "avg": 0.0, "why": None}
        lg["orders"].append(o)
        self.save(t)  # on disk before it leaves: a crash after this line can never send it a second time
        self.note(t, "sending", tag=o["tag"], leg=lg["slot"], kind=kind, side=side, quantity=qty, price=price, trigger=trigger)
        try:
            o["order_id"] = self.b.place({"segment": c["segment"], "token": c["token"], "symbol": c["symbol"], "side": side, "type": "SL" if trigger else "L",
                                          "product": c["product"], "quantity": qty, "max_quantity": lg["quantity"], "price": price, "trigger": trigger, "tag": o["tag"]})
            o["state"] = "open"
            self.note(t, "sent", tag=o["tag"], order_id=o["order_id"])
        except Refused as e:
            o.update(state="rejected", why=str(e))
            self.note(t, "refused", tag=o["tag"], why=str(e))
        except Unknown as e:
            o["why"] = str(e)
            self.note(t, "no_answer", tag=o["tag"], why=str(e))
        except Exception as e:  # noqa: BLE001 - not a clear no: read the book
            o["why"] = repr(e)[:200]
            self.note(t, "no_answer", tag=o["tag"], why=o["why"])
        self.save(t)
        return o

    def _cancel(self, t: dict, o: dict) -> None:
        """Asks; the next read says what happened (it may have filled first)."""
        if not o.get("order_id") or o.get("cancel_ms") and self.now() - o["cancel_ms"] < 3000:
            return
        o["cancel_ms"] = self.now()
        try:
            self.b.cancel(o["order_id"])
        except (Refused, Unknown) as e:
            self.note(t, "cancel_no", order_id=o["order_id"], why=str(e))

    def _undo(self, t: dict, why: str) -> None:
        t.update(state="undoing", why=why)
        for lg in t["legs"]:
            lg["want"] = 0
        self.note(t, "undoing", why=why)

    # ---- one look, at most one round of orders ------------------------------------------------------------------------
    def step(self, t: dict) -> bool:
        """True while something is still to be done now; False when the trade rests as it should."""
        self.refresh(t)
        for lg in t["legs"]:
            self._settle(t, lg)
        if t["state"] == "opening" and all(held(lg) == lg["want"] for lg in t["legs"]):
            t["state"] = "open"
            self.note(t, "open", legs=[{"slot": lg["slot"], "avg": average(lg, True)} for lg in t["legs"]])
        todo = [lg for lg in t["legs"] if held(lg) != lg["want"]]
        if not todo:
            if t["state"] in ("closing", "undoing", "open") and not any(lg["want"] for lg in t["legs"]):
                return self._finish(t)
            t["stuck"] = None
            return self._stops(t)
        if any(live(lg, "entry") + live(lg, "exit") for lg in t["legs"]):
            return self._wait(t, todo)
        side_of = lambda lg: lg["side"] if held(lg) < lg["want"] else ("sell" if lg["side"] == "buy" else "buy")  # noqa: E731
        now = [lg for lg in todo if side_of(lg) == "buy"] or todo  # buys first; sells only when no buy is left
        quotes = self.b.quotes([lg["contract"] for lg in now])
        was = t["state"]
        for lg in now:
            o = self._order(t, lg, side_of(lg), quotes.get(lg["contract"]["token"]) or {})
            if t["state"] != was or (o and o["state"] == "rejected"):  # undoing now, or a no: look again before the next leg
                break
        return True

    def _settle(self, t: dict, lg: dict) -> None:
        """A leg that lost quantity by itself (its resting stop filled) is over: it is never bought or sold again."""
        got = held(lg)
        if t["state"] == "open" and got < lg["want"] and lg.get("full"):
            lg["want"], lg["ended"] = got, "the stop at the exchange"
            self.note(t, "leg_stopped", leg=lg["slot"], held=got)
        if got and got == lg["want"]:
            lg["full"] = True

    def _wait(self, t: dict, todo: list[dict]) -> bool:
        for lg in todo:
            for o in live(lg, "entry") + live(lg, "exit"):
                wait = self.cfg["entry" if o["kind"] == "entry" else "exit"]["wait_s"] * 1000
                if self.now() - o["at_ms"] >= wait:
                    self._cancel(t, o)
                if self.now() - o["at_ms"] >= self.cfg["drive"]["lost_after_s"] * 1000:
                    t["stuck"] = f"leg {lg['slot']}'s order has no clear answer ({o.get('why') or o['state']})"
        return True

    def _not_entered(self, t: dict, lg: dict, why: str) -> None:
        """On the way in the whole trade is undone; a leg entering again later is left out alone."""
        if t["state"] == "opening":
            return self._undo(t, f"leg {lg['slot']} {why}")
        lg.update(want=0, ended=f"not entered: {why}")
        self.note(t, "leg_not_entered", leg=lg["slot"], why=why)

    def _by_hand(self, t: dict, lg: dict, ltp: float = 0.0) -> bool | None:
        """Closed in the broker's own app? Then this leg is over here too: an exit or a resting stop would open the
        opposite. None = the positions disagree, but for less than hand_after_s (they can lag a fresh fill): wait."""
        net, d = self.b.positions(), self.cfg["drive"]
        there = net.get(lg["contract"]["token"], 0) * (1 if lg["side"] == "buy" else -1)
        gone = held(lg) - max(there, 0)
        if gone <= 0:
            lg.pop("gone_ms", None)
            if lg.pop("missing", None):
                t["stuck"] = None
            return False
        since = self.now() - lg.setdefault("gone_ms", self.now())
        # A leg closed today still has its row (net 0). No row at all for a leg of an earlier day: gone, or not loaded yet.
        missing = lg["contract"]["token"] not in net and max(o["day"] for o in lg["orders"] if o["filled"]) != _day(self.now())
        if missing and since >= d["hand_after_s"] * 1000:
            lg["missing"] = True
            t["stuck"] = f"leg {lg['slot']} is not in the broker's positions: look in the broker's app. Nothing is sent for it"
        if since < d["missing_after_s" if missing else "hand_after_s"] * 1000:
            return None
        px, guess = self._closing_price(lg, gone, ltp)
        lg["orders"].append({"kind": "by_hand", "side": "sell" if lg["side"] == "buy" else "buy", "quantity": gone, "price": 0.0, "trigger": None, "tag": "",
                             "at_ms": self.now(), "day": _day(self.now()), "before": [], "order_id": None, "state": "filled", "filled": gone,
                             "avg": px, "guess": guess, "why": "not in the broker's positions"})
        lg.pop("missing", None)
        lg["ended"] = "closed outside Sentinel"
        lg["want"] = min(lg["want"], held(lg))
        self.note(t, "closed_by_hand", leg=lg["slot"], quantity=gone)
        return True

    def _closing_price(self, lg: dict, gone: int, ltp: float | None) -> tuple[float, bool]:
        """What it was closed at, and whether that is our guess: the fill in today's order book, else the worse guess (a
        sold leg at its stop's limit), so an unknown loss never shows as a profit and never loosens the day's limit."""
        ours, side = {o["order_id"] for o in lg["orders"] if o.get("order_id")}, "sell" if lg["side"] == "buy" else "buy"
        rows = [r for r in self.b.orders() if r["token"] == lg["contract"]["token"] and r["side"] == side and r["filled"] and r["order_id"] not in ours]
        n = sum(r["filled"] for r in rows)
        if n >= gone:
            return sum(r["avg"] * r["filled"] for r in rows) / n, False
        if not ltp:
            try:
                ltp = (self.b.quotes([lg["contract"]]).get(lg["contract"]["token"]) or {}).get("ltp")
            except Exception:  # noqa: BLE001 - no price: the guess below
                ltp = None
        stops = [o["price"] for o in lg["orders"] if o["kind"] == "stop" and o["state"] != "rejected"]
        if lg["side"] == "sell":
            return float(max([*stops[-1:], ltp or 0.0, 0.0 if stops else average(lg, True) or 0.0])), True
        return float(ltp or 0.0), True

    def _order(self, t: dict, lg: dict, side: str, q: dict) -> dict | None:
        entry = held(lg) < lg["want"]
        qty, c = abs(lg["want"] - held(lg)), lg["contract"]
        rule = self.cfg["entry" if entry else "exit"]
        if entry:
            tries = sum(o["kind"] == "entry" for o in lg["orders"])
            last = next((o for o in reversed(lg["orders"]) if o["kind"] == "entry"), None)
            if last and last["state"] == "rejected":
                return self._not_entered(t, lg, f"was refused: {last['why']}")
            if tries >= rule["tries"]:
                return self._not_entered(t, lg, f"did not fill in {tries} tries")
            price = limit_price(q, side == "buy", c["tick"], rule["protect_pct"])
            if price is None:
                return self._not_entered(t, lg, "has no price on the other side")
            far = moved(price, lg["signal_price"], side)
            if far > rule["slip_pct"] + rule["protect_pct"]:
                return self._not_entered(t, lg, f"moved {far:.1f}% away from the rule's price")
            return self._send(t, lg, "entry", side, qty, price)
        for o in live(lg, "stop"):  # its resting stop goes first, and is read back before anything else is sent
            self._cancel(t, o)
        if live(lg, "stop"):
            return None
        if self._by_hand(t, lg, q.get("ltp")) is not False:
            return None
        last = next((o for o in reversed(lg["orders"]) if o["kind"] == "exit"), None)
        if last and last["state"] == "rejected":
            t["stuck"] = f"leg {lg['slot']} could not be closed: {last['why']}"
            if self.now() - last["at_ms"] < self.cfg["exit"]["after_refusal_s"] * 1000:
                return None
        tries = sum(o["kind"] == "exit" for o in lg["orders"])
        price = limit_price(q, side == "buy", c["tick"], rule["protect_pct"], last_ok=True)
        if price is None or tries >= 3:
            t["stuck"] = f"leg {lg['slot']} is still open after {tries} tries" if price else f"leg {lg['slot']} has no price to close at"
        if price is not None:
            return self._send(t, lg, "exit", side, qty, price)
        return None

    def close_all(self, t: dict, why: str) -> None:
        for lg in t["legs"]:
            lg["want"] = 0
        t.update(state="closing", why=why)
        self.note(t, "closing", why=why)

    # ---- the stop that rests at the exchange ---------------------------------------------------------------------------
    def _stops(self, t: dict) -> bool:
        """Each sold option leg held has one stop at the exchange for what it holds. A day order: put back each morning."""
        if t["state"] != "open":
            return False
        sent, doubt = False, []
        for lg in [x for x in t["legs"] if held(x)]:
            hand = self._by_hand(t, lg)
            if hand is None:
                doubt.append(lg["slot"])  # looked at again next pass; no order goes out for a leg in doubt, the others keep their stops
            sent = sent or bool(hand)
        for lg in t["legs"]:
            if lg["slot"] in doubt:
                continue
            got = held(lg)
            if not got:
                for o in live(lg, "stop"):  # nothing left to protect: a stop left behind would open a new position
                    self._cancel(t, o)
                    sent = True
            if lg["side"] != "sell" or lg["kind"] == "FUT" or not got or not t.get("safety_stop_pct"):
                continue
            mine = live(lg, "stop")
            if mine and mine[0]["quantity"] != got:
                self._cancel(t, mine[0])
                sent = True
                continue
            if mine:
                continue
            bad = [o for o in lg["orders"] if o["kind"] == "stop" and o["state"] == "rejected" and o["day"] == _day(self.now())]
            if len(bad) >= 2:  # no stop at the exchange = the trade is not kept
                t.update(state="closing", why=f"the exchange refused leg {lg['slot']}'s stop: {bad[-1]['why']}")
                for x in t["legs"]:
                    x["want"] = 0
                self.note(t, "closing", why=t["why"])
                return True
            if not (self.b.quotes([lg["contract"]]).get(lg["contract"]["token"]) or {}).get("ask"):
                t["stuck"] = f"leg {lg['slot']} has no seller's price: is the exchange open? Its stop goes out with the first price"
                return sent  # a stop sent to a closed exchange is refused, and two refusals close the trade
            trig = to_tick(average(lg, True) * (1 + t["safety_stop_pct"] / 100), lg["contract"]["tick"], True)
            self._send(t, lg, "stop", "buy", got, to_tick(trig * (1 + self.cfg["stop_order"]["limit_beyond_pct"] / 100), lg["contract"]["tick"], True), trig)
            sent = True
        return sent

    def _finish(self, t: dict) -> bool:
        rest = [o for lg in t["legs"] for o in live(lg)]
        for o in rest:
            self._cancel(t, o)
        if rest:
            return True
        t["stuck"] = None
        t.update(state="undone" if t["state"] == "undoing" else "closed", done_ms=self.now())
        self.note(t, t["state"], why=t.get("why"))
        return False

    # ---- a pass --------------------------------------------------------------------------------------------------------
    def drive(self, t: dict) -> dict:
        """Follows the trade until it rests or max_s is over; the next pass goes on from the record."""
        d, end = self.cfg["drive"], self.now() + self.cfg["drive"]["max_s"] * 1000
        while t["state"] in OPEN_STATES:
            ok, why = self.may_send()
            if not ok:
                t["stuck"] = why
                break
            try:
                more = self.step(t)
            except Exception as e:  # noqa: BLE001 - the broker could not be read: nothing sent, tried again next pass
                t["stuck"] = f"the broker could not be read ({str(e)[:120] or type(e).__name__})"
                self.save(t)
                break
            self.save(t)
            if not more or self.now() >= end:
                break
            self.sleep(d["poll_s"])
        return t

    def follow(self, t: dict, want: dict[str, int]) -> None:
        """The rule's own exits: want = what each leg should hold now. Only ever less than before: more is a new leg."""
        if t["state"] not in ("opening", "open"):
            return
        for lg in t["legs"]:
            w = min(want.get(lg["slot"], 0), lg["want"])
            if w != lg["want"]:
                lg["want"] = w
                self.note(t, "leg_exit", leg=lg["slot"], want=w)
        if not any(lg["want"] for lg in t["legs"]):
            t["state"] = "closing"


def _day(ms: int) -> str:
    from bots.tradegenome_sentinel.broker import rules
    return rules.day_of(ms)


def whole(x: float) -> int | None:
    return int(round(x)) if math.isclose(x, round(x), abs_tol=1e-6) and round(x) > 0 else None
