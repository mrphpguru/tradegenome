"""One market, one position per wallet (account/wallets.py, 65_TWO_WALLETS.md): an INR and a USDT position of the same
pair are kept apart in the lots, the /trades text, the buttons, Close / SL / Target, Place SL and the trail."""
import json
from decimal import Decimal

from bots.tradegenome_sentinel.account import sync, wallets
from bots.tradegenome_sentinel.protect import core
from bots.tradegenome_sentinel.protect.close import buttons
from bots.tradegenome_sentinel.status import now
from bots.tradegenome_sentinel.trail import live
from bots.tradegenome_sentinel.tests.test_sentinel_close import PIN, said, tap, world

XAU = "B-XAU_USDT"
INR_LONG = {"id": "posI", "pair": XAU, "active_pos": 0.004, "avg_price": "4079.77", "margin_currency_short_name": "INR",
            "stop_loss_trigger": 4060.0}
USDT_SHORT = {"id": "posU", "pair": XAU, "active_pos": -0.002, "avg_price": "4085.00", "margin_currency_short_name": "USDT",
              "stop_loss_trigger": None}
BOTH = [INR_LONG, USDT_SHORT]
VIEWS = {XAU: {"wallet": "INR", "position_tpsl": ["4060", None],
               "lots": [{"key": "a", "name": "A", "side": "long", "qty": "0.002", "entry": "4079.00"},
                        {"key": "b", "name": "B", "side": "long", "qty": "0.002", "entry": "4080.54"}]},
         f"{XAU}@USDT": {"wallet": "USDT", "position_tpsl": [None, None],
                         "lots": [{"key": "c", "name": "A", "side": "short", "qty": "0.002", "entry": "4085.00"}]}}


def test_books_and_lookups():
    assert wallets.book(XAU, "INR") == XAU and wallets.book(XAU, "usdt") == f"{XAU}@USDT" and wallets.book(XAU) == XAU
    assert wallets.split(f"{XAU}@USDT") == (XAU, "USDT") and wallets.split(XAU) == (XAU, "INR")
    assert [r["id"] for r in wallets.open_rows(BOTH[::-1], XAU)] == ["posI", "posU"]  # INR first
    assert wallets.find(BOTH, XAU, "USDT")["id"] == "posU" and wallets.find(BOTH, XAU, "INR")["id"] == "posI"
    assert wallets.find(BOTH, XAU) is None  # two open and no wallet named: never a guess
    assert wallets.find([INR_LONG], XAU)["id"] == "posI" and wallets.find(BOTH, XAU, position_id="posU")["id"] == "posU"
    assert wallets.wallet({}) == "INR"  # a row from before USDT was used
    orders = [{"id": 1, "pair": XAU, "margin_currency_short_name": "USDT"}, {"id": 2, "pair": XAU}]
    assert [o["id"] for o in wallets.orders_of(orders, XAU, "USDT")] == [1] and [o["id"] for o in wallets.orders_of(orders, XAU, "INR")] == [2]


def test_each_wallet_has_its_own_fills_size_and_levels():
    fills = [{"pair": XAU, "fill_id": "1", "order_id": "o1", "side": "buy", "quantity": 0.004, "price": 4079.77, "timestamp": 1,
              "margin_currency_short_name": "INR"},
             {"pair": XAU, "fill_id": "2", "order_id": "o2", "side": "sell", "quantity": 0.002, "price": 4085.0, "timestamp": 2,
              "margin_currency_short_name": "USDT"}]
    assert [o.order_id for o in sync.merge(fills, XAU, "INR")] == ["o1"] and [o.order_id for o in sync.merge(fills, XAU, "USDT")] == ["o2"]
    assert len(sync.merge(fills, XAU)) == 2  # without a wallet: every fill, as before
    assert sync.live_position(BOTH, XAU, "USDT") == Decimal("-0.002") and sync.live_position(BOTH, XAU, "INR") == Decimal("0.004")
    assert sync.tpsl(BOTH, XAU, "INR") == ("4060", None) and sync.tpsl(BOTH, XAU, "USDT") == (None, None)


def test_trades_show_the_wallet_the_lot_and_a_hedge_note():
    mine = now.your_trades(VIEWS)
    assert [(t["wallet"], t["side"], t["name"]) for t in mine] == [("INR", "long", "A"), ("INR", "long", "B"), ("USDT", "short", "A")]
    assert mine[2]["sl"] is None and mine[0]["sl"] == 4060.0  # the INR position's SL is not the USDT one's
    text = now.text("/trades", 1793955000000, views=VIEWS, markets={m: None for m in now.LABEL}, rules=[])
    assert "₹ INR · GOLD LONG 0.002 @ 4079.00 · lot A" in text and "$ USDT · GOLD SHORT 0.002 @ 4085.00" in text
    assert "↔ GOLD: one wallet LONG and one SHORT" in text


def test_one_row_of_buttons_per_position(tmp_path):
    cl, *_ = world(tmp_path, "live", positions=BOTH)
    rows = buttons(VIEWS, core.load(cl.path))
    assert [r[0]["text"] for r in rows] == ["✖ Close GOLD ₹ INR", "✖ Close GOLD $ USDT"]
    assert [r[0]["callback_data"] for r in rows] == ["cx|xau|INR", "cx|xau|USDT"]


def test_close_usdt_closes_only_the_usdt_position(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "live", positions=BOTH)
    tap(cl, "cx|xau|USDT")
    cid = next(iter(core.load(cl.path)["closes"]))
    assert "CLOSE SHORT GOLD $ USDT 0.002" in said(calls)[-1]
    for d in PIN:
        tap(cl, f"cxp|{cid}|{d}")
    assert sent == ["posU"]


def test_an_old_button_without_a_wallet_means_inr(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "live", positions=BOTH)
    tap(cl, "cx|xau")
    cid = next(iter(core.load(cl.path)["closes"]))
    for d in PIN:
        tap(cl, f"cxp|{cid}|{d}")
    assert sent == ["posI"]


def test_no_position_in_that_wallet(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "live", positions=[INR_LONG])
    tap(cl, "cs|xau|USDT")
    assert "No open GOLD position in the USDT wallet" in said(calls)[-1] and not core.load(cl.path)["closes"]


def test_usdt_sl_arms_a_usdt_trail(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "live", positions=BOTH)
    tap(cl, "cs|xau|USDT")
    c = next(iter(core.load(cl.path)["closes"].values()))
    assert c["wallet"] == "USDT" and c["side"] == "short" and c["label"] == "GOLD $ USDT"


def test_a_trail_per_wallet(tmp_path):
    req, state = tmp_path / "req.jsonl", tmp_path / "trail.json"
    for tid, w, side, entry, sl in (("tI", "INR", "long", "4079.77", "4060.0"), ("tU", "USDT", "short", "4085.00", "4100.0")):
        live.request("arm", req, id=tid, market="xau", pair=XAU, wallet=w, label=f"GOLD {w}", side=side, qty="0.002", entry=entry,
                     sl=sl, style="candle", rule_key=None, position=f"pos{w[0]}")
    tr = live.Trailer(lambda *a: {"ok": True, "result": {"message_id": 1}}, "t", "42", state, req, tmp_path / "p.json",
                      tmp_path / "a.jsonl", {}, None, lambda *a: {}, lambda t: None, lambda m, n: None, lambda: 1793955000000)
    st = live.load(state)
    tr.apply_requests(st)
    live.save(st, state)
    act = live.active(state)
    assert set(act) == {XAU, f"{XAU}@USDT"} and act[f"{XAU}@USDT"]["wallet"] == "USDT"  # the USDT trail did not end the INR one
    assert live._position(BOTH, XAU, "USDT")["id"] == "posU" and live._position(BOTH, XAU, None)["id"] == "posI"


def test_place_sl_offers_per_wallet(tmp_path):
    st = core.load(tmp_path / "p.json")
    st["mode"] = "dry"
    core.set_pin(st, PIN)
    views = {f"{XAU}@USDT": {"lots": [{"key": "c", "side": "short", "qty": "0.002", "entry": "4085.00", "opened_ms": 1793955000000}]}}
    import bots.tradegenome_sentinel.protect.core as pc
    orig = pc.match
    pc.match = lambda lot, setups: {"stop": 4100.0, "engine": "ema5", "key": "k"}
    try:
        out = pc.propose(st, views, 1793955000000)
    finally:
        pc.match = orig
    assert len(out) == 1 and out[0]["wallet"] == "USDT" and out[0]["label"] == "GOLD $ USDT"
    rows = [INR_LONG, USDT_SHORT]
    out[0]["state"] = "pin"
    why, pid = pc.check(st, out[0], rows, [], {XAU: {"last": "4090"}}, 1793955000000)
    assert (why, pid) == (None, "posU")  # the INR position's SL is not looked at
