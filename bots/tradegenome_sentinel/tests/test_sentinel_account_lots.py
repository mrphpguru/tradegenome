"""Lots (38_COINDCX_LOTS.md Step 1): each entry order its own trade, closes by linked order else oldest first, the
order links and the checks. The owner's example of 2026-10-25: long 100 @ 3.572, then another 200 @ 3.610."""
from decimal import Decimal as D

from bots.tradegenome_sentinel.account import lots, sync

NG = "B-NATGAS_USDT"
T0 = 1_800_000_000_000  # after LOTS_FROM
FAR = 10 ** 15


def o(oid, side, qty, price, fee="0", ms=0):
    q, p = D(qty), D(price)
    return sync.Order(oid, side, q, q * p, D(fee), T0 + ms, T0 + ms)


def order(oid, side, typ, qty, level, created=0, cat=None):
    lv = {"stop_price": level, "price": 0} if typ.startswith("stop") or typ.startswith("take_profit") else {"price": level, "stop_price": 0}
    return {"id": oid, "pair": NG, "side": side, "order_type": typ, "remaining_quantity": qty, "total_quantity": qty,
            "order_category": cat, "created_at": created, **lv}


def build(orders, links=None, split=0):
    return lots.build(orders, NG, set(), FAR, links or {}, split)


def test_each_entry_order_is_its_own_lot():
    ls, pos, flat, waiting = build([o("a", "buy", "100", "3.572"), o("b", "buy", "200", "3.610", ms=60_000)])
    assert [(x.name, x.key, x.direction, x.open_qty, x.entry) for x in ls] == [
        ("A", f"dcx:{NG}:a", "long", D(100), D("3.572")), ("B", f"dcx:{NG}:b", "long", D(200), D("3.610"))]
    assert pos == 300 and flat is None and waiting is None
    assert [f["kind"] for f in ls[1].fills] == ["entry"]


def test_a_close_goes_to_its_linked_lot_else_the_oldest_first():
    orders = [o("a", "buy", "100", "3.572"), o("b", "buy", "200", "3.610", ms=1),
              o("x", "sell", "200", "3.650", fee="0.2", ms=2),  # B's own target order
              o("y", "sell", "100", "3.600", ms=3)]  # closed by hand: oldest first → A
    ls, pos, flat, _ = build(orders, {"x": f"dcx:{NG}:b"})
    a, b = ls
    assert [(f["order_id"], f["kind"], f["quantity"]) for f in a.fills] == [("a", "entry", "100"), ("y", "exit", "100")]
    assert [(f["order_id"], f["kind"], f["fee"]) for f in b.fills] == [("b", "entry", "0"), ("x", "exit", "0.2")]
    assert a.closed and b.closed and pos == 0 and flat == T0 + 3


def test_an_unlinked_close_bigger_than_the_oldest_lot_spills_into_the_next_with_the_fee_split():
    ls, *_ = build([o("a", "buy", "100", "3.572"), o("b", "buy", "200", "3.610", ms=1), o("z", "sell", "150", "3.6", fee="0.3", ms=2)])
    a, b = ls
    assert (a.fills[-1]["kind"], a.fills[-1]["quantity"], a.fills[-1]["fee"]) == ("exit", "100", "0.2")
    assert (b.fills[-1]["kind"], b.fills[-1]["quantity"], b.fills[-1]["fee"]) == ("partial_exit", "50", "0.1")
    assert b.open_qty == 150


def test_a_flip_closes_every_lot_and_opens_a_new_one():
    ls, pos, _, _ = build([o("a", "buy", "100", "3.5"), o("b", "buy", "200", "3.6", ms=1), o("f", "sell", "400", "3.55", ms=2)])
    assert [(x.name, x.direction, x.open_qty) for x in ls] == [("A", "long", 0), ("B", "long", 0), ("A", "short", 100)]
    assert pos == -100


def test_before_lots_from_a_cycle_stays_one_trade_exactly_as_p2():
    orders = [o("a", "buy", "100", "3.572", fee="0.1"), o("b", "buy", "200", "3.610", fee="0.2", ms=1),
              o("c", "sell", "50", "3.6", fee="0.05", ms=2), o("d", "sell", "250", "3.62", fee="0.25", ms=3),
              o("e", "sell", "100", "3.6", ms=4)]
    old, pos, flat, w = sync.group(orders, NG, set(), FAR)
    new, pos2, flat2, w2 = lots.build(orders, NG, set(), FAR, {}, FAR)
    assert [(t.key, t.direction, t.fills, t.open_qty) for t in old] == [(t.key, t.direction, t.fills, t.open_qty) for t in new]
    assert (pos, flat, w) == (pos2, flat2, w2) and not any(t.split for t in new)


def test_unsettled_orders_stop_the_journal_build_like_p2():
    ls, pos, _, waiting = lots.build([o("a", "buy", "100", "3.5"), o("b", "buy", "200", "3.6", ms=1)], NG, {"b"}, FAR, {}, 0)
    assert len(ls) == 1 and pos == 100 and waiting.order_id == "b"


def test_orders_link_to_the_lot_of_the_same_quantity_and_keep_their_link():
    ls, *_ = build([o("a", "buy", "100", "3.572"), o("b", "buy", "200", "3.610", ms=1)])
    oo = [order("s1", "sell", "stop_market", 100, 3.55, 1), order("t1", "sell", "limit_order", 100, 3.65, 2),
          order("s2", "sell", "stop_market", 200, 3.58, 3), order("p", "sell", "stop_market", 0, 3.5, 4, "complete_tpsl"),
          order("odd", "sell", "limit_order", 150, 3.7, 5), order("add", "buy", "limit_order", 50, 3.5, 6)]
    links = lots.link(ls, oo, NG, {})
    a, b = (x.key for x in ls)
    assert links == {"s1": a, "t1": a, "s2": b}
    assert lots.link(ls, oo, NG, {"s1": b}) ["s1"] == b  # an existing link is kept


def test_two_lots_of_the_same_size_get_one_stop_each():
    ls, *_ = build([o("a", "buy", "100", "3.5"), o("b", "buy", "100", "3.6", ms=1)])
    links = lots.link(ls, [order("s1", "sell", "stop_market", 100, 3.4, 1), order("s2", "sell", "stop_market", 100, 3.55, 2)], NG, {})
    assert links == {"s1": ls[0].key, "s2": ls[1].key}


def test_the_view_shows_each_lot_with_its_orders_and_the_checks():
    ls, *_ = build([o("a", "buy", "100", "3.572"), o("b", "buy", "200", "3.610", ms=1)])
    oo = [order("s1", "sell", "stop_market", 100, 3.55), order("t1", "sell", "limit_order", 100, 3.65),
          order("odd", "sell", "limit_order", 150, 3.7)]
    links = lots.link(ls, oo, NG, {})
    v = lots.view(ls, oo, NG, links, D(300), T0 + 10 * 60_000, ("3.4", None))
    a, b = v["lots"]
    assert (a["name"], a["qty"], a["entry"], a["sl"]["level"], a["tp"]["level"]) == ("A", "100", "3.572", "3.55", "3.65")
    assert b["sl"] is None and b["tp"] is None
    keys = {w["key"].split("|")[0] for w in v["warnings"]}
    assert keys == {"nosl", "postpsl", "unlinked"} and v["complete"]
    assert "Lot B (long 200 @ 3.61) has no stop-loss order" in " ".join(w["text"] for w in v["warnings"])


def test_an_order_left_over_from_a_closed_lot_and_over_covering_stops_are_dangers():
    ls, *_ = build([o("a", "buy", "100", "3.572"), o("b", "buy", "200", "3.610", ms=1), o("t1", "sell", "100", "3.65", ms=2)],
                   {"t1": f"dcx:{NG}:a"})
    oo = [order("s1", "sell", "stop_market", 100, 3.55), order("s2", "sell", "stop_market", 200, 3.58),
          order("s3", "sell", "stop_market", 200, 3.5)]
    links = {"s1": f"dcx:{NG}:a", **lots.link(ls, oo, NG, {"s1": f"dcx:{NG}:a"})}
    v = lots.view(ls, oo, NG, links, D(200), T0, (None, None))
    dangers = [w for w in v["warnings"] if w["level"] == "danger"]
    assert {w["key"].split("|")[0] for w in dangers} == {"leftover", "over"}
    assert v["leftover"][0]["id"] == "s1" and v["leftover"][0]["lot"] == "A"
    assert [r["name"] for r in v["lots"]] == ["B"] and v["lots"][0]["extra"][0]["id"] == "s3"


def test_a_new_lot_gets_two_minutes_before_no_stop_is_raised_and_a_mismatch_is_flagged():
    ls, *_ = build([o("a", "buy", "100", "3.5")])
    assert not lots.view(ls, [], NG, {}, D(100), T0 + 60_000)["warnings"]
    v = lots.view(ls, [], NG, {}, D(300), T0 + 3 * 60_000)
    assert {w["key"].split("|")[0] for w in v["warnings"]} == {"nosl", "incomplete"} and not v["complete"]


def test_typed_levels_are_validated_saved_and_cleared(tmp_path):
    p = tmp_path / "lot_levels.json"
    assert lots.save_levels(f"dcx:{NG}:b", "3.58", "", p) == {f"dcx:{NG}:b": {"stop": "3.58"}}
    assert lots.save_levels(f"dcx:{NG}:b", "", None, p) == {}
    for bad in (("x", "1", None), (f"dcx:{NG}:b", "-1", None), (f"dcx:{NG}:b", "abc", None)):
        try:
            lots.save_levels(*bad, p)
            raise AssertionError(bad)
        except ValueError:
            pass


def test_the_portfolio_shows_each_lot_with_live_pnl_and_its_own_sl_tp_amounts():
    from bots.tradegenome_sentinel.account import view
    ls, *_ = build([o("a", "buy", "100", "3.572"), o("b", "buy", "200", "3.610", ms=1)])
    oo = [order("s1", "sell", "stop_market", 100, 3.55), order("t1", "sell", "limit_order", 100, 3.65)]
    lv = lots.view(ls, oo, NG, lots.link(ls, oo, NG, {}), D(300), T0)
    lv["lots"][1]["manual"] = {"stop": "3.58"}
    rows = [{"pair": NG, "active_pos": 300, "avg_price": "3.5973333", "locked_margin": 100}]
    p = view.portfolio(rows, "102", {NG: {"last": "3.6", "mark": "3.6"}}, {NG: lv})["positions"][0]
    a, b = p["lots"]
    # A: 100 × (3.6 − 3.572) = 2.8; SL 3.55 → −2.2; TP 3.65 → +7.8.  B: 200 × (3.6 − 3.61) = −2; typed SL 3.58 → −6
    assert (a["pnl_usdt"], a["at_sl_usdt"], a["at_tp_usdt"], a["sl_source"]) == ("2.8", "-2.2", "7.8", "order")
    assert (b["pnl_usdt"], b["pnl_inr"], b["at_sl_usdt"], b["at_sl_inr"], b["sl_source"], b["tp_source"]) == ("-2", "-204", "-6", "-612", "manual", None)
    assert [w["key"].split("|")[0] for w in p["warnings"]] == []  # B's stop is typed but B is under 2 min old


def test_the_page_and_server_wire_the_lots():
    from pathlib import Path
    viewer = Path(__file__).resolve().parents[1] / "viewer"
    app, server = (viewer / "static" / "app.js").read_text(encoding="utf-8"), (viewer / "server.py").read_text(encoding="utf-8")
    for hook in ("lotRows(p, n)", '"/api/lots/levels"', "lotOf.set(o.id, l.name)", 'class="lotedit"'):
        assert hook in app, hook
    assert '"/api/lots/levels"' in server and "save_levels" in server


def test_a_sentinel_trail_quiets_the_whole_position_warnings():
    ls, *_ = build([o("a", "buy", "100", "3.572"), o("b", "buy", "200", "3.610", ms=1)])
    oo = [order("s1", "sell", "stop_market", 100, 3.55), order("odd", "sell", "limit_order", 150, 3.7)]
    links = lots.link(ls, oo, NG, {})
    v = lots.view(ls, oo, NG, links, D(300), T0 + 10 * 60_000, ("3.4", "3.9"), managed=True)
    assert {w["key"].split("|")[0] for w in v["warnings"]} == {"unlinked"}
    v = lots.view(ls, oo, NG, links, D(300), T0 + 10 * 60_000, (None, None), managed=True)
    assert {w["key"].split("|")[0] for w in v["warnings"]} == {"nosl", "unlinked"}  # no position SL: still told


def test_lot_without_its_own_orders_shows_the_position_sl_tp():
    """13-11-2026: CoinDCX's SL / TP set on the position (create_tpsl) showed as "no stop-loss order" on the lot."""
    from decimal import Decimal
    from bots.tradegenome_sentinel.account import view
    lv = {"lots": [{"name": "A", "side": "short", "qty": "0.2", "entry": "3919.66", "sl": None, "tp": None, "manual": None}],
          "position_tpsl": ["3931.47", "3898.43"]}
    r = view.lot_rows(lv, Decimal("3919.46"), Decimal("102"))[0]
    assert (r["stop_loss"], r["take_profit"], r["sl_source"], r["tp_source"]) == ("3931.47", "3898.43", "position", "position")
    assert r["at_sl_usdt"] == "-2.362" and r["at_tp_usdt"] == "4.246"
    typed = view.lot_rows({**lv, "lots": [{**lv["lots"][0], "manual": {"stop": "3925"}}]}, Decimal("3919.46"), None)[0]
    assert typed["stop_loss"] == "3925" and typed["sl_source"] == "manual" and typed["tp_source"] == "position"
    none = view.lot_rows({**lv, "position_tpsl": [None, None]}, None, None)[0]
    assert none["stop_loss"] is None and none["sl_source"] is None
