"""doc 115 §3: one trade with several legs, against a pretend exchange that can refuse, go silent, half fill and lag.
Every row of doc 114 §8 that touches an order has a test here. Nothing can reach a broker."""
import json

import pytest

from bots.tradegenome_sentinel.auto import legs as L
from bots.tradegenome_sentinel.broker import Refused, Unknown, rules

T0 = 1_796_800_000_000
CE, PE, CH, PH = "CE", "PE", "CH", "PH"
PX = {CE: 100.0, PE: 90.0, CH: 20.0, PH: 18.0}


class Exchange:
    """Fills a limit at the touch at once unless told otherwise. fate[token] = list of what happens to its next orders."""

    def __init__(self, clock):
        self.clock, self.book, self.sent, self.fate, self.px, self.lag, self.hand, self.down, self.dead = clock, {}, [], {}, dict(PX), False, {}, False, False

    def quotes(self, contracts):
        return {c["token"]: {"bid": self.px[c["token"]] - 0.5, "ask": self.px[c["token"]] + 0.5, "ltp": self.px[c["token"]]} for c in contracts}

    def place(self, o):
        fates = self.fate.get(o["token"]) or []
        fate = fates.pop(0) if fates else "fill"
        self.sent.append((o["side"], o["token"], o["type"], o["quantity"], fate))
        if fate == "no":
            raise Refused("margin")
        if fate == "lost":
            raise Unknown("timeout")
        n = f"o{len(self.sent)}"
        r = {"order_id": n, "token": o["token"], "side": o["side"], "quantity": o["quantity"], "price": o["price"], "type": o["type"],
             "trigger": o.get("trigger"), "filled": 0, "avg": 0.0, "state": "open", "why": None}
        self.book[n] = r
        if o["type"] == "L" and fate in ("fill", "silent"):
            self._fill(r, o["quantity"])
        elif fate == "part":
            self._fill(r, 65)
        elif fate == "late no":
            r.update(state="rejected", why="margin")
        if fate == "silent":
            raise Unknown("timeout")
        return n

    def _fill(self, r, q):
        r.update(filled=q, avg=self.px[r["token"]] + (0.5 if r["side"] == "buy" else -0.5), state="filled" if q == r["quantity"] else "part")

    def touch(self, token, px):
        self.px[token] = px
        for r in self.book.values():
            if r["token"] == token and r["type"] == "SL" and r["state"] == "open" and px >= r["trigger"]:
                self._fill(r, r["quantity"])

    def cancel(self, oid):
        if self.book[oid]["state"] in ("open", "part"):
            self.book[oid]["state"] = "cancelled"

    def orders(self):
        if self.down:
            raise RuntimeError("down")
        return [dict(r) for r in self.book.values()]

    def positions(self):
        out = {}
        for r in self.book.values():
            out[r["token"]] = out.get(r["token"], 0) + r["filled"] * (1 if r["side"] == "buy" else -1)
        return {} if self.lag else {k: v + self.hand.get(k, 0) for k, v in out.items()}

    def net(self):
        return {k: v for k, v in self.positions().items() if v}


class World:
    def __init__(self, tmp_path, legs, qty=65):
        self.t, self.path, self.notes = T0, tmp_path / "t.json", []
        self.x = Exchange(lambda: self.t)
        self.allowed = (True, None)
        self.legs = L.Legs(self.x, rules.load(), self.save, note=lambda t, s, **k: self.notes.append(s), clock=lambda: self.t, sleep=self.wait, may_send=lambda: self.allowed)
        self.trade = {"id": "t1", "state": "opening", "safety_stop_pct": 100, "legs": [
            {"slot": str(i + 1), "side": side, "kind": "CE" if tok.startswith("C") else "PE", "want": qty, "quantity": qty, "signal_price": PX[tok], "orders": [],
             "contract": {"token": tok, "symbol": tok, "segment": "nse_fo", "product": "NRML", "tick": 0.05}} for i, (side, tok) in enumerate(legs)]}

    def wait(self, s):
        self.t += int(s * 1000)

    def save(self, t):
        self.path.write_text(json.dumps(t))

    def go(self, passes=1):
        for _ in range(passes):
            self.legs.drive(self.trade)
            self.t += 15_000
        return self.trade

    def exit(self, **want):
        self.legs.follow(self.trade, want)
        return self.go()


CONDOR = [("sell", CE), ("buy", CH), ("sell", PE), ("buy", PH)]
STRADDLE = [("sell", CE), ("sell", PE)]


def test_bought_legs_go_first_and_each_sold_leg_gets_its_stop_then_the_reverse_on_the_way_out(tmp_path):
    w = World(tmp_path, CONDOR)
    assert w.go()["state"] == "open"
    assert [(s, t, k) for s, t, k, *_ in w.x.sent] == [("buy", CH, "L"), ("buy", PH, "L"), ("sell", CE, "L"), ("sell", PE, "L"), ("buy", CE, "SL"), ("buy", PE, "SL")]
    stop = next(r for r in w.x.book.values() if r["type"] == "SL" and r["token"] == CE)
    assert stop["trigger"] == pytest.approx(199.0) and stop["price"] > stop["trigger"]  # sold at 99.5: double
    n = len(w.x.sent)
    w.go(3)
    assert len(w.x.sent) == n  # resting: nothing more is sent
    assert w.exit()["state"] == "closed" and w.x.net() == {}
    assert [s for s, *_ in w.x.sent[n:]] == ["buy", "buy", "sell", "sell"]
    assert not [r for r in w.x.book.values() if r["state"] == "open"]  # no stop left behind


def test_one_leg_refused_undoes_the_other(tmp_path):
    for fate in ("no", "late no"):
        w = World(tmp_path, STRADDLE)
        w.x.fate[PE] = [fate]
        t = w.go()
        assert t["state"] == "undone" and w.x.net() == {} and "margin" in t["why"], fate


def test_a_leg_that_never_fills_is_tried_three_times_then_undone(tmp_path):
    w = World(tmp_path, STRADDLE)
    w.x.fate[PE] = ["rest"] * 5
    t = w.go(2)
    assert t["state"] == "undone" and w.x.net() == {} and sum(1 for s in w.x.sent if s[1] == PE) == 3


def test_a_part_fill_is_completed_for_the_rest_only(tmp_path):
    w = World(tmp_path, STRADDLE, qty=130)
    w.x.fate[CE] = ["part"]
    assert w.go()["state"] == "open"
    assert [q for s, tok, k, q, _ in w.x.sent if tok == CE and k == "L"] == [130, 65] and w.x.net() == {CE: -130, PE: -130}


def test_an_order_without_an_answer_is_found_in_the_book_and_never_sent_again(tmp_path):
    w = World(tmp_path, STRADDLE)
    w.x.fate[CE] = ["silent"]
    assert w.go()["state"] == "open" and w.x.net() == {CE: -65, PE: -65}
    assert sum(1 for s in w.x.sent if s[1] == CE and s[2] == "L") == 1 and "found" in w.notes


def test_an_order_that_never_arrived_is_waited_for_before_it_is_tried_again(tmp_path):
    w = World(tmp_path, STRADDLE)
    w.x.fate[CE] = ["lost"]
    w.go()
    assert sum(1 for s in w.x.sent if s[1] == CE) == 1 and w.trade["state"] == "opening"  # 45 s: not yet 60
    w.go()
    assert w.trade["state"] == "open" and w.x.net() == {CE: -65, PE: -65}


def test_a_crash_after_sending_goes_on_from_the_file(tmp_path):
    w = World(tmp_path, STRADDLE)
    real = w.x.place

    def crash(o):
        real(o)
        raise KeyboardInterrupt
    w.x.place = crash
    with pytest.raises(KeyboardInterrupt):
        w.go()
    w.x.place, w.trade = real, json.loads(w.path.read_text())
    assert w.go()["state"] == "open" and w.x.net() == {CE: -65, PE: -65}


def test_the_stop_at_the_exchange_filled_while_we_were_away(tmp_path):
    w = World(tmp_path, STRADDLE)
    w.go()
    w.x.touch(CE, 201.0)
    n = len(w.x.sent)
    t = w.go(2)
    assert t["state"] == "open" and t["legs"][0]["ended"] == "the stop at the exchange" and len(w.x.sent) == n and w.x.net() == {PE: -65}
    assert w.exit()["state"] == "closed" and w.x.net() == {}


def test_the_stop_filling_in_the_moment_we_cancel_it_never_buys_twice(tmp_path):
    w = World(tmp_path, STRADDLE)
    w.go()
    cancel = w.x.cancel

    def late(oid):
        if w.x.book[oid]["token"] == CE:
            w.x.touch(CE, 201.0)
        cancel(oid)
    w.x.cancel = late
    assert w.exit()["state"] == "closed" and w.x.net() == {}
    assert sum(r["filled"] for r in w.x.book.values() if r["token"] == CE and r["side"] == "buy") == 65


def test_a_leg_closed_by_hand_is_left_alone_and_its_stop_is_taken_away(tmp_path):
    w = World(tmp_path, STRADDLE)
    w.go()
    w.x.hand = {CE: 65}
    t = w.go(4)
    assert t["legs"][0]["ended"] == "closed outside Sentinel" and w.x.net() == {PE: -65}
    assert not [r for r in w.x.book.values() if r["token"] == CE and r["state"] == "open"]
    assert w.exit()["state"] == "closed" and w.x.net() == {}


def test_positions_that_lag_a_fresh_fill_are_not_read_as_closed_by_hand(tmp_path):
    w = World(tmp_path, STRADDLE)
    w.x.lag = True
    w.go()
    w.x.lag = False
    t = w.go(2)
    assert t["state"] == "open" and not any(lg.get("ended") for lg in t["legs"])
    assert sum(1 for s in w.x.sent if s[2] == "SL") == 2  # both stops are there once the doubt is over


def test_no_stop_accepted_means_the_trade_is_closed(tmp_path):
    w = World(tmp_path, [("sell", CE)])
    w.x.fate[CE] = ["fill", "no", "no"]
    t = w.go()
    assert t["state"] == "closed" and w.x.net() == {} and "stop" in t["why"]


def test_a_refused_exit_keeps_trying_slowly_and_says_so(tmp_path):
    w = World(tmp_path, [("buy", CE)])
    w.go()
    w.x.fate[CE] = ["no"] * 3
    t = w.exit()
    assert t["state"] == "closing" and "could not be closed" in t["stuck"] and len(w.x.sent) <= 4
    assert w.go(4)["state"] == "closed" and w.x.net() == {}


def test_nothing_is_sent_without_the_lease_or_when_the_book_cannot_be_read(tmp_path):
    w = World(tmp_path, STRADDLE)
    w.allowed = (False, "another machine")
    assert w.go()["stuck"] == "another machine" and w.x.sent == []
    w.allowed, w.x.down = (True, None), True
    assert "could not be read" in w.go()["stuck"] and w.x.sent == []


def test_yesterdays_stop_is_put_back_the_next_morning(tmp_path):
    w = World(tmp_path, [("sell", CE)])
    w.go()
    w.t += 86_400_000
    keep = w.x.positions()
    w.x.book.clear()
    w.x.positions = lambda: keep
    w.go()
    assert [s[2] for s in w.x.sent] == ["L", "SL", "SL"]


def test_a_price_that_ran_away_is_not_chased(tmp_path):
    w = World(tmp_path, STRADDLE)
    w.x.px[PE] = 70.0
    t = w.go()
    assert t["state"] == "undone" and "away from the rule's price" in t["why"] and w.x.net() == {}


def overnight(tmp_path, legs):
    w = World(tmp_path, legs)
    w.go()
    w.t += 86_400_000
    w.x.book.clear()  # a new day's order book is empty
    w.x.positions = lambda: dict(w.held)
    return w


def test_positions_not_loaded_in_the_morning_never_give_the_trade_up(tmp_path):
    w = overnight(tmp_path, STRADDLE)
    w.held, n = {}, len(w.x.sent)
    t = w.go(10)
    assert t["state"] == "open" and "look in the broker's app" in t["stuck"] and len(w.x.sent) == n and not any(lg.get("ended") for lg in t["legs"])
    w.held = {CE: -65, PE: -65}
    t = w.go(2)
    assert t["stuck"] is None and [s[2] for s in w.x.sent[n:]] == ["SL", "SL"]


def test_one_missing_leg_does_not_keep_the_other_without_its_stop(tmp_path):
    w = overnight(tmp_path, STRADDLE)
    w.held, n = {PE: -65}, len(w.x.sent)
    w.go(3)
    assert [(s[1], s[2]) for s in w.x.sent[n:]] == [(PE, "SL")]
    t = w.go(70)  # over 15 minutes: it is gone
    ce = t["legs"][0]
    assert ce["ended"] == "closed outside Sentinel" and ce["orders"][-1]["guess"] is True
    assert ce["orders"][-1]["avg"] > 199  # sold at 99.5 with a stop at double: booked as that loss, never as a gift


def test_closed_today_in_the_app_is_booked_at_its_real_price(tmp_path):
    w = overnight(tmp_path, [("sell", CE)])
    w.held = {CE: 0}
    w.x.book["app1"] = {"order_id": "app1", "token": CE, "side": "buy", "quantity": 65, "price": 81.0, "type": "L", "trigger": None, "filled": 65, "avg": 80.5, "state": "filled", "why": None}
    t = w.go(4)
    assert t["state"] == "closed" and (t["legs"][0]["orders"][-1]["avg"], t["legs"][0]["orders"][-1]["guess"]) == (80.5, False)


def test_no_stop_is_sent_to_an_exchange_without_prices(tmp_path):
    w = overnight(tmp_path, [("sell", CE)])
    w.held, n, quotes = {CE: -65}, len(w.x.sent), w.x.quotes
    w.x.quotes = lambda cs: {}
    t = w.go(3)
    assert t["state"] == "open" and len(w.x.sent) == n and "is the exchange open" in t["stuck"]
    w.x.quotes = quotes
    assert w.go()["stuck"] is None and w.x.sent[-1][2] == "SL"
