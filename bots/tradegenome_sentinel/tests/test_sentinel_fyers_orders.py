"""doc 115 §7: Fyers through the same path as Kotak. A pretend Fyers client: no test can reach Fyers."""
import importlib.util
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.broker import rules, sidecar

spec = importlib.util.spec_from_file_location("fyers_orders", Path(__file__).resolve().parents[3] / "sidecar-fyers" / "orders.py")
F = importlib.util.module_from_spec(spec)
spec.loader.exec_module(F)

GOOD = {"symbol": "NSE:NIFTY26DEC26000CE", "side": "sell", "type": "L", "product": "MARGIN", "quantity": 65, "max_quantity": 65, "price": 101.05, "tag": "Labcn1"}


class Client:
    def __init__(self, reply):
        self.reply, self.sent = reply, []

    def place_order(self, data):
        self.sent.append(data)
        return self.reply

    def __getattr__(self, name):
        return lambda *a, **k: self.reply


@pytest.fixture
def on(monkeypatch):
    monkeypatch.setenv("FYERS_ORDERS_ENABLED", "true")


def test_off_by_default_and_a_wrong_order_never_leaves(monkeypatch):
    monkeypatch.delenv("FYERS_ORDERS_ENABLED", raising=False)
    c = Client({"s": "ok", "id": "1"})
    with pytest.raises(F.Refused, match="switched off"):
        F.place(c, GOOD)
    monkeypatch.setenv("FYERS_ORDERS_ENABLED", "true")
    for bad in ({"type": "MKT"}, {"price": 0}, {"quantity": 130}, {"tag": "a-1"}, {"symbol": "X"}, {"type": "SL", "side": "buy", "trigger": 200, "price": 190}):
        with pytest.raises(F.Refused):
            F.place(c, {**GOOD, **bad})
    assert c.sent == []


def test_yes_no_and_not_known(on):
    c = Client({"s": "ok", "code": 1101, "id": "2612"})
    assert F.place(c, GOOD) == {"order_id": "2612"} and (c.sent[0]["type"], c.sent[0]["side"], c.sent[0]["validity"]) == (1, -1, "DAY")
    with pytest.raises(F.Refused, match="margin"):
        F.place(Client({"s": "error", "code": -201, "message": "margin shortfall"}), GOOD)
    for silent in ({"s": "error", "code": -99, "message": ""}, {"s": "error", "code": 502, "message": "Bad gateway"}, {}, None):
        with pytest.raises(F.Unknown):
            F.place(Client(silent), GOOD)


def test_the_books_in_our_words_and_an_error_is_never_an_empty_book():
    row = {"id": "9", "fyToken": "41", "symbol": "X", "side": 1, "type": 1, "limitPrice": 10, "qty": 65, "orderTag": "1:Labcn1"}
    got = F.orders(Client({"s": "ok", "orderBook": [{**row, "status": s, "filledQty": f} for s, f in ((2, 65), (6, 20), (4, 0), (5, 0), (1, 20), (9, 0), (2, 0))]}))
    assert [o["state"] for o in got] == ["filled", "part", "open", "rejected", "cancelled", "unknown", "unknown"] and got[0]["tag"] == "Labcn1"
    for f in (F.orders, F.net_positions, F.funds):
        with pytest.raises(RuntimeError):
            f(Client({"s": "error", "code": -99, "message": ""}))
    pos = F.net_positions(Client({"s": "ok", "netPositions": [{"fyToken": "1", "netQty": 65, "side": -1}, {"fyToken": "2", "netQty": -65}, {"fyToken": "3", "netQty": 65, "side": 1}]}))
    assert [p["net"] for p in pos] == [-65, -65, 65]
    assert F.funds(Client({"s": "ok", "fund_limit": [{"title": "Available Balance", "equityAmount": 5.0, "commodityAmount": 2.0}]}))["available_inr"] == {"nse": 5.0, "mcx": 2.0}


def test_sentinel_reads_fyers_prices_by_its_own_symbols():
    f = sidecar.Fyers(http=lambda *a: (200, {"s": "ok", "d": [{"n": "NSE:A", "v": {"bid": 1.0, "ask": 1.1, "lp": 1.05}}, {"n": "NSE:B", "v": {"bid": 0}}]}))
    got = f.quotes([{"symbol": "NSE:A", "token": "1"}, {"symbol": "NSE:B", "token": "2"}])
    assert got == {"1": {"bid": 1.0, "ask": 1.1, "ltp": 1.05}, "2": {"bid": None, "ask": None, "ltp": None}}
    assert sidecar.chosen().name == "kotak" and rules.load()["brokers"]["fyers"]["quantity"]["mcx"] == "lots"


class Db:
    def __init__(self, rows):
        self.rows, self.asked = rows, None

    def cursor(self):
        return self

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return None

    def execute(self, sql, args):
        self.asked = (sql % tuple(repr(a) for a in args))

    def fetchall(self):
        return self.rows

    def rollback(self):
        pass


def test_each_broker_finds_the_leg_in_its_own_list_with_its_own_tick():
    leg = {"kind": "CE", "strike": 26000.0, "expiry": "2026-12-29"}
    db = Db([("63922", "NIFTY26DEC26000CE", 65, 5.0, "2026-12-29")])
    c = sidecar.Kotak(conn=db).contract(leg, "nifty")
    assert "source='kotak' AND exchange='nse_fo'" in db.asked and (c["tick"], c["product"], c["counts"]) == (0.05, "NRML", "units")
    db.rows = [("101", "NSE:NIFTY26DEC26000CE", 65, 0.05, "2026-12-29")]
    c = sidecar.Fyers(conn=db).contract(leg, "nifty")
    assert "source='fyers' AND exchange='NFO'" in db.asked and (c["tick"], c["product"]) == (0.05, "MARGIN")
    db.rows *= 2
    with pytest.raises(sidecar.Refused, match="2 contracts"):
        sidecar.Kotak(conn=db).contract({**leg, "kind": "CE"}, "nifty")


def test_quote_calls_keep_inside_fyers_calls_per_second():
    busy = {"s": "error", "code": 429, "message": "You've reached the Standard plan limit of 5 requests/second."}
    good = {"s": "ok", "d": [{"n": "NSE:A", "v": {"bid": 1, "ask": 2, "lp": 1.5}}]}
    replies, waits = [busy, good, good, busy, busy, busy], []
    f = sidecar.Fyers(http=lambda *a: (200, replies.pop(0)))
    f.sleep = waits.append
    ask = lambda: f.quotes([{"symbol": "NSE:A", "token": "1"}])  # noqa: E731
    assert ask()["1"]["bid"] == 1 and f.BUSY_WAIT_S in waits
    waits.clear()
    assert ask()["1"]["ask"] == 2 and 0.3 < waits[0] <= f.QUOTE_GAP_S
    with pytest.raises(RuntimeError, match="5 requests/second"):
        ask()
    assert replies == []
