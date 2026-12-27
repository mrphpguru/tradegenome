"""The one real test order (doc 115 §9): capped, sent once, always cancelled, never sold."""
from __future__ import annotations

from datetime import date

import pytest

from bots.tradegenome_sentinel.broker import Refused, Unknown, try_order

C = {"token": "1", "symbol": "NIFTY26D2927000CE", "segment": "nse_fo", "lot": 65, "tick": 0.05, "product": "NRML", "counts": "units"}


class Fake:
    name = "kotak"

    def __init__(self, on_place=None, fill=False, stuck=False):
        self.on_place, self.fill, self.stuck, self.sent, self.cancels, self.book = on_place, fill, stuck, [], 0, []

    def contract(self, leg, underlying, size=None):
        return {**C, "strike": leg["strike"]}

    def place(self, o):
        self.sent.append(o)
        if isinstance(self.on_place, Refused):
            raise self.on_place
        self.book.append({"order_id": "9", "token": "1", "side": "buy", "quantity": o["quantity"], "price": o["price"], "filled": 65 if self.fill else 0,
                          "avg": o["price"] if self.fill else 0, "state": "filled" if self.fill else "open", "state_words": "complete" if self.fill else "open", "why": None})
        if self.on_place:
            raise self.on_place
        return "9"

    def cancel(self, oid):
        self.cancels += 1
        if self.stuck:
            raise Unknown("no answer")
        self.book[0].update(state="cancelled", state_words="cancelled")

    def orders(self):
        return [dict(x) for x in self.book]


def go(b, tmp_path):
    p = try_order.pick(b, CHAIN, date(2026, 12, 29))
    return try_order.run(b, try_order.order(p, "t1"), tmp_path / "kotak.json", sleep=lambda s: None, say=lambda s: None)


CHAIN = {26900.0: {"CE": {"bid": 9.0, "ask": 9.1}}, 27000.0: {"CE": {"bid": 5.95, "ask": 6.05}}, 27100.0: {"CE": {"bid": 3.0, "ask": 3.1}}, 27200.0: {"CE": {"bid": None, "ask": 0.1}}}


def test_picks_one_lot_inside_the_cap_and_rests_far_below():
    p = try_order.pick(Fake(), CHAIN, date(2026, 12, 29))
    assert p["contract"]["strike"] == 27000.0 and p["price"] == 2.95
    assert p["ask"] * 65 <= try_order.MAX_INR < 9.1 * 65
    with pytest.raises(Refused):
        try_order.pick(Fake(), {26900.0: CHAIN[26900.0]}, date(2026, 12, 29))


def test_places_reads_cancels_and_never_again(tmp_path):
    b = Fake()
    rec = go(b, tmp_path)
    assert try_order.words(rec).startswith("PASSED") and rec["words"] == ["open", "cancelled"]
    assert len(b.sent) == 1 and b.sent[0]["quantity"] == b.sent[0]["max_quantity"] == 65 and b.sent[0]["side"] == "buy"
    with pytest.raises(Refused):
        go(b, tmp_path)
    assert len(b.sent) == 1


def test_no_clear_answer_is_looked_up_and_cancelled(tmp_path):
    b = Fake(on_place=Unknown("lost"))
    assert try_order.words(go(b, tmp_path)).startswith("PASSED")
    assert len(b.sent) == 1 and b.cancels == 1


def test_a_fill_is_told_and_not_sold(tmp_path):
    b = Fake(fill=True)
    assert try_order.words(go(b, tmp_path)).startswith("BOUGHT 65")
    assert len(b.sent) == 1 and b.cancels == 0


def test_refused_and_stuck_are_said_plainly(tmp_path):
    assert try_order.words(go(Fake(on_place=Refused("no")), tmp_path / "a")).startswith("REFUSED: no")
    b = Fake(stuck=True)
    assert try_order.words(go(b, tmp_path / "b")).startswith("NOT CLEAR") and b.cancels > 3


def test_a_quote_call_stays_under_the_50_symbols_kotak_refuses(monkeypatch):
    import io
    import json

    from bots.tradegenome_sentinel.options import kotak_chain
    sizes = []

    def answer(req, timeout):
        ask = json.loads(req.data)["instruments"]
        sizes.append(len(ask))
        return io.BytesIO(json.dumps({"quotes": [{"token": a["instrument_token"], "ltp": 1} for a in ask]}).encode())
    monkeypatch.setattr(kotak_chain, "_env", lambda: {"KOTAK_SIDECAR_URL": "http://x", "KOTAK_SIDECAR_SECRET": "k"})
    monkeypatch.setattr(kotak_chain.urllib.request, "urlopen", answer)
    assert len(kotak_chain.quotes([str(i) for i in range(130)])) == 130 and max(sizes) < 50
