"""doc 115: the sidecar's order door. A pretend Kotak client: no test can reach Kotak."""
import pytest
from fastapi.testclient import TestClient

import main
import neo_client
import orders
from config import config

GOOD = {"segment": "nse_fo", "symbol": "NIFTY26DEC26000CE", "side": "sell", "type": "L", "product": "NRML",
        "quantity": 65, "max_quantity": 65, "price": 101.05, "tag": "tg1"}


class Kotak:
    def __init__(self, reply=None, book=None, pos=None):
        self.sent, self.reply, self.book, self.pos = [], reply, book, pos

    def place_order(self, **kw):
        self.sent.append(kw)
        if isinstance(self.reply, Exception):
            raise self.reply
        return {"nOrdNo": "2612", "stat": "Ok", "stCode": 200} if self.reply is None else self.reply

    def cancel_order(self, order_id):
        return self.reply or {"stat": "Ok", "result": order_id}

    def order_report(self):
        return self.book

    def positions(self):
        return self.pos


@pytest.fixture
def kotak(monkeypatch):
    def use(**kw):
        k = Kotak(**kw)
        monkeypatch.setattr(neo_client._state, "client", k)
        monkeypatch.setattr(config, "ORDERS_ENABLED", True)
        monkeypatch.setattr(config, "MAX_CALLS_PER_SECOND", 1000.0)
        orders._sent_tags.clear()
        return k
    return use


def test_nothing_is_sent_while_the_switch_is_off(kotak, monkeypatch):
    k = kotak()
    monkeypatch.setattr(config, "ORDERS_ENABLED", False)
    for f, a in ((orders.place, GOOD), (orders.cancel, "1")):
        with pytest.raises(orders.Refused, match="switched off"):
            f(a)
    assert k.sent == []


def test_a_limit_order_goes_out_once_with_kotaks_own_words(kotak):
    k = kotak()
    assert orders.place(GOOD) == {"order_id": "2612"}
    s = k.sent[0]
    assert (s["transaction_type"], s["order_type"], s["price"], s["quantity"], s["validity"]) == ("S", "L", "101.05", "65", "DAY")
    with pytest.raises(orders.Unknown, match="already sent"):
        orders.place(GOOD)
    assert len(k.sent) == 1


@pytest.mark.parametrize("bad", [{"type": "MKT"}, {"price": 0}, {"quantity": 130}, {"quantity": 0}, {"segment": "nse_cm"}, {"side": "x"},
                                 {"tag": ""}, {"type": "SL", "side": "buy", "trigger": 200, "price": 190}])
def test_a_wrong_order_never_leaves(kotak, bad):
    k = kotak()
    with pytest.raises(orders.Refused):
        orders.place({**GOOD, **bad})
    assert k.sent == []


def test_a_no_and_a_silence_are_different_answers(kotak):
    kotak(reply={"stat": "Not_Ok", "stCode": 100008, "errMsg": "unauthorized"})
    with pytest.raises(orders.Refused, match="fixed address"):
        orders.place(GOOD)
    kotak(reply=TimeoutError())
    with pytest.raises(orders.Unknown):
        orders.place(GOOD)
    kotak(reply={"Error": ConnectionError("reset")})  # the SDK returns its exceptions instead of raising them
    with pytest.raises(orders.Unknown):
        orders.place(GOOD)
    kotak(reply={"Error Message": "Complete the 2fa process before accessing this application"})
    with pytest.raises(orders.Refused, match="2fa"):
        orders.place(GOOD)
    kotak(reply={})
    with pytest.raises(orders.Unknown):
        orders.place({**GOOD, "tag": "tg2"})


def test_the_order_book_in_our_words_and_an_error_is_never_an_empty_book(kotak):
    row = {"nOrdNo": "9", "tok": "41", "trdSym": "X", "exSeg": "nse_fo", "trnsTp": "B", "prcTp": "L", "prc": "10.00", "qty": 65}
    kotak(book={"stat": "Ok", "data": [{**row, "ordSt": "complete", "fldQty": 65, "avgPrc": "9.95"}, {**row, "ordSt": "open", "fldQty": 20},
                                       {**row, "ordSt": "trigger pending"}, {**row, "ordSt": "rejected", "rejRsn": "margin"},
                                       {**row, "ordSt": "cancelled", "fldQty": 20}, {**row, "ordSt": "something new"},
                                       {**row, "ordSt": "complete", "fldQty": 0}]})
    got = orders.orders()
    assert [o["state"] for o in got] == ["filled", "part", "open", "rejected", "cancelled", "unknown", "unknown"]
    assert got[0]["avg"] == 9.95 and got[0]["side"] == "buy" and got[3]["why"] == "margin"
    kotak(book={"stat": "Not_Ok", "errMsg": "No Data", "stCode": 5203})
    assert orders.orders() == []
    kotak(book={"stat": "Not_Ok", "errMsg": "session expired", "stCode": 401})
    with pytest.raises(RuntimeError, match="session expired"):
        orders.orders()


def test_net_positions_count_the_legs_carried_over_from_yesterday(kotak):
    kotak(pos={"data": [{"tok": "41", "trdSym": "X", "exSeg": "nse_fo", "prod": "NRML", "cfSellQty": "65", "flBuyQty": "0"},
                        {"tok": "42", "trdSym": "Y", "exSeg": "nse_fo", "prod": "NRML", "cfSellQty": "65", "flBuyQty": "65"}]})
    assert [p["net"] for p in orders.net_positions()] == [-65, 0]


def test_the_doors_need_the_key_and_answer_409_or_504(kotak, monkeypatch):
    monkeypatch.setattr(config, "SHARED_SECRET", "s")
    c, h = TestClient(main.app), {"X-Sidecar-Key": "s"}
    kotak(reply=TimeoutError())
    assert c.post("/orders/place", json=GOOD).status_code == 401
    assert c.post("/orders/place", json=GOOD, headers=h).status_code == 504
    assert c.post("/orders/place", json={**GOOD, "type": "MKT"}, headers=h).status_code == 409


def test_the_margin_question_sends_no_order_and_needs_no_switch(kotak, monkeypatch):
    k, asked = kotak(), []
    monkeypatch.setattr(config, "ORDERS_ENABLED", False)
    k.margin_required = lambda **kw: asked.append(kw) or {"data": {"ordMrgn": "250000.5", "avlCash": "7", "stat": "Ok", "stCode": 200}}
    got = orders.margin("mcx_fo", "580377", 7529, 100)
    assert got == {"order_margin_inr": 250000.5, "answer": {"ordMrgn": "250000.5", "stat": "Ok", "stCode": 200}}
    assert asked[0]["quantity"] == "100" and asked[0]["transaction_type"] == "B" and asked[0]["order_type"] == "L" and k.sent == []
    k.margin_required = lambda **kw: {"stat": "Not_Ok", "stCode": 1009, "errMsg": "Invalid Quantity"}
    with pytest.raises(RuntimeError, match="Invalid Quantity"):
        orders.margin("mcx_fo", "580377", 7529, 1)


def test_calls_leave_over_the_registered_ipv4_only():
    import socket

    import urllib3.util.connection as c
    assert c.allowed_gai_family() == socket.AF_INET
