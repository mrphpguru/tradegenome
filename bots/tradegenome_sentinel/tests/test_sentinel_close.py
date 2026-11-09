"""Close from Telegram (protect/close.py, 63_CLOSE_FROM_TELEGRAM.md): only the full exit can be sent, its own switch, the
same PIN and lock as Place SL, every check on a fresh read, a typed PIN is deleted, and an old tap closes nothing."""
import json

import pytest

from bots.tradegenome_sentinel.account import client
from bots.tradegenome_sentinel.protect import core, orders
from bots.tradegenome_sentinel.protect.close import Closer, buttons

CHAT = "42"
PIN = "482916"
NOW = 1793955000000
POS = [{"id": "pos1", "pair": "B-XAU_USDT", "active_pos": 0.4, "avg_price": "4079.77"}]
VIEWS = {"B-XAU_USDT": {"lots": [{"key": "k", "side": "long", "qty": "0.4", "entry": "4079.77"}]}}


def world(tmp_path, close_mode="dry", positions=None, after=None):
    st = core.load(tmp_path / "p.json")
    st["close_mode"] = close_mode
    core.set_pin(st, PIN)
    core.save(st, tmp_path / "p.json", NOW)
    calls, sent, clock = [], [], {"now": NOW}
    reads_seen = {"n": 0}

    def api(token, method, params):
        calls.append((method, params))
        return {"ok": True, "result": {"message_id": 7}}

    def positions_read(pair):
        reads_seen["n"] += 1
        if sent and after is not None:
            return after
        return POS if positions is None else positions
    reads = {"positions": positions_read, "prices": lambda: {"B-XAU_USDT": {"last": "4090.10"}}}
    cl = Closer(api, "t", CHAT, tmp_path / "p.json", tmp_path / "a.jsonl", reads, lambda pid: sent.append(pid) or {"ok": 1},
                lambda: clock["now"], trail_requests=tmp_path / "req.jsonl")
    return cl, calls, sent, clock


def tap(cl, data, chat=CHAT):
    cl.press({"id": "q", "data": data, "message": {"message_id": 7, "chat": {"id": int(chat)}}})


def said(calls):
    return [p["text"] for m, p in calls if m == "sendMessage"]


def start_and_pin(cl, pin=PIN):
    tap(cl, "cx|xau")
    cid = next(iter(core.load(cl.path)["closes"]))
    for d in pin:
        tap(cl, f"cxp|{cid}|{d}")
    return cid


# ---- the order -----------------------------------------------------------------------------------------------------------


def test_only_the_exit_and_the_position_stop_can_be_sent():
    assert orders.ALLOWED == {orders.TPSL_PATH, orders.EXIT_PATH, orders.CANCEL_PATH, orders.ORDER_PATH}
    assert orders.exit_body("pos1") == {"id": "pos1"}
    for path in ("/exchange/v1/derivatives/futures/positions/add_margin", "/exchange/v1/derivatives/futures/orders/edit"):
        with pytest.raises(orders.OrderError, match="refused"):
            orders._post(path, {}, None, ("k", "s"))
    with pytest.raises(client.AccountError, match="refused"):  # the read-only client still cannot reach it
        client.call(orders.EXIT_PATH, {}, creds=("k", "s"))
    with pytest.raises(orders.OrderError, match="no position"):
        orders.exit_body("")


def test_the_signed_exit_holds_only_the_position_id():
    sent = {}

    class R:
        def __enter__(self):
            return self

        def __exit__(self, *a):
            return False

        def read(self):
            return b'{"message": "success"}'

    def opener(req, timeout):
        sent["url"], sent["body"] = req.full_url, json.loads(req.data)
        return R()
    orders.exit_position("pos1", opener=opener, creds=("k", "s"))
    assert sent["url"].endswith("/positions/exit") and set(sent["body"]) == {"id", "timestamp"}


# ---- the switch ----------------------------------------------------------------------------------------------------------


def test_buttons_only_while_close_is_on(tmp_path):
    cl, *_ = world(tmp_path, "off")
    assert buttons(VIEWS, core.load(cl.path)) == []
    st = core.load(cl.path)
    st["close_mode"] = "dry"
    assert buttons(VIEWS, st) == [[{"text": "✖ Close GOLD ₹ INR", "callback_data": "cx|xau|INR"}, {"text": "🛡 SL", "callback_data": "cs|xau|INR"},
                                   {"text": "🎯 Target", "callback_data": "cg|xau|INR"}]]
    assert buttons({}, st) == []
    st["locked"] = True
    assert buttons(VIEWS, st) == []


def test_off_means_nothing_offered(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "off")
    tap(cl, "cx|xau")
    assert not core.load(cl.path)["closes"] and "OFF" in said(calls)[-1] and not sent


def test_place_sl_switch_does_not_turn_close_on(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "off")
    st = core.load(cl.path)
    st["mode"] = "live"
    core.save(st, cl.path, NOW)
    tap(cl, "cx|xau")
    assert not core.load(cl.path)["closes"] and not sent


def test_phone_lock_turns_close_off(tmp_path):
    from bots.tradegenome_sentinel.decisions.__main__ import Listener
    from bots.tradegenome_sentinel.protect.flow import Protector
    cl, calls, sent, _ = world(tmp_path, "live")
    pr = Protector(cl.api, "t", CHAT, cl.path, tmp_path / "a.jsonl")
    me = Listener("t", CHAT, cl.api, tmp_path / "d", tmp_path / "al", protector=pr, closer=cl)
    for text in ("/lock", "/unlock", "/close", "/live"):
        me.handle({"message": {"message_id": 1, "chat": {"id": int(CHAT)}, "text": text}})
    assert core.load(cl.path)["close_mode"] == "off"
    tap(cl, "cx|xau")
    assert not sent and not core.load(cl.path)["closes"]


# ---- the flow ------------------------------------------------------------------------------------------------------------


def test_offer_shows_the_fresh_position_and_pnl(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "dry")
    tap(cl, "cx|xau")
    text = said(calls)[-1]
    assert "DRY RUN" in text and "CLOSE LONG GOLD ₹ INR 0.4 at market" in text and "+10.33 pts ≈ +4.13 USDT" in text
    assert not sent


def test_dry_run_checks_everything_and_sends_nothing(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "dry")
    cid = start_and_pin(cl)
    assert not sent and core.load(cl.path)["closes"][cid]["state"] == "done" and "DRY RUN ✅" in said(calls)[-1]


def test_live_closes_once_and_reads_it_back(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "live", after=[])
    cid = start_and_pin(cl)
    assert sent == ["pos1"] and "✅ Closed LONG GOLD ₹ INR 0.4" in said(calls)[-1]
    for d in PIN:  # the same PIN again sends nothing
        tap(cl, f"cxp|{cid}|{d}")
    assert sent == ["pos1"]


def test_live_exit_accepted_but_still_open_is_told(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "live", after=POS)
    start_and_pin(cl)
    assert sent == ["pos1"] and "still 0.4 open" in said(calls)[-1]


@pytest.mark.parametrize("now_rows, why", [
    ([], "already closed"),
    ([{**POS[0], "active_pos": -0.4}], "other side"),
    ([{**POS[0], "active_pos": 0.8}], "now 0.8, not 0.4"),
    ([{**POS[0], "id": ""}], "no position id"),
])
def test_anything_changed_means_nothing_closed(tmp_path, now_rows, why):
    cl, calls, sent, _ = world(tmp_path, "live")
    tap(cl, "cx|xau")
    cl.reads["positions"] = lambda pair: now_rows
    cid = next(iter(core.load(cl.path)["closes"]))
    for d in PIN:
        tap(cl, f"cxp|{cid}|{d}")
    assert not sent and why in said(calls)[-1] and "NOT closed" in said(calls)[-1]


def test_an_old_tap_closes_nothing(tmp_path):
    cl, calls, sent, clock = world(tmp_path, "live")
    tap(cl, "cx|xau")
    cid = next(iter(core.load(cl.path)["closes"]))
    clock["now"] = NOW + 3 * 60_000
    for d in PIN:
        tap(cl, f"cxp|{cid}|{d}")
    assert not sent and "2 minutes" in said(calls)[-1]


def test_cancel_and_other_chat(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "live")
    tap(cl, "cx|xau", chat="99")
    assert not core.load(cl.path)["closes"]
    tap(cl, "cx|xau")
    cid = next(iter(core.load(cl.path)["closes"]))
    tap(cl, f"cxno|{cid}")
    for d in PIN:
        tap(cl, f"cxp|{cid}|{d}")
    assert not sent and "Not closed" in said(calls)[-1]


def test_three_wrong_pins_lock_both_switches(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "live")
    st = core.load(cl.path)
    st["mode"] = "live"
    core.save(st, cl.path, NOW)
    tap(cl, "cx|xau")
    cid = next(iter(core.load(cl.path)["closes"]))
    for _ in range(3):
        for d in "000001":
            tap(cl, f"cxp|{cid}|{d}")
    st = core.load(cl.path)
    assert st["locked"] and st["mode"] == "off" and st["close_mode"] == "off" and not sent and "locked" in said(calls)[-1]


def test_a_failed_read_or_exit_is_told_and_not_retried(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "live")

    def boom(pid):
        raise orders.OrderError("CoinDCX refused: HTTP 400 x")
    cl.exit = boom
    start_and_pin(cl)
    assert "NOT closed: CoinDCX refused" in said(calls)[-1]
    cid = next(iter(core.load(cl.path)["closes"]))
    assert core.load(cl.path)["closes"][cid]["state"] == "failed"


def test_typed_pin_is_deleted_and_used_once(tmp_path):
    from bots.tradegenome_sentinel.decisions.__main__ import Listener
    cl, calls, sent, _ = world(tmp_path, "live", after=[])
    me = Listener("t", CHAT, cl.api, tmp_path / "d", tmp_path / "al", closer=cl)
    tap(cl, "cx|xau")
    me.handle({"message": {"message_id": 55, "chat": {"id": int(CHAT)}, "text": PIN}})
    assert ("deleteMessage", {"chat_id": CHAT, "message_id": "55"}) in calls and sent == ["pos1"]
    me.handle({"message": {"message_id": 56, "chat": {"id": int(CHAT)}, "text": PIN}})  # nothing waiting now
    assert sent == ["pos1"]


def test_six_digits_with_nothing_waiting_is_an_ordinary_message(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "live")
    assert not cl.typed_pin({"message_id": 1, "chat": {"id": int(CHAT)}, "text": PIN})
    assert not any(m == "deleteMessage" for m, _ in calls)


def test_a_new_close_replaces_the_waiting_one(tmp_path):
    cl, calls, sent, _ = world(tmp_path, "live")
    tap(cl, "cx|xau")
    first = next(iter(core.load(cl.path)["closes"]))
    tap(cl, "cx|xau")
    st = core.load(cl.path)
    assert st["closes"][first]["state"] == "replaced" and sum(c["state"] == "pin" for c in st["closes"].values()) == 1


# ---- move SL (CoinDCX moves the existing position SL in place: same order, new trigger; tested live 07-11-2026) --------

SHORT = [{"id": "pos1", "pair": "B-XAU_USDT", "active_pos": -0.002, "avg_price": "4079.74", "stop_loss_trigger": 4100.0}]


def sl_world(tmp_path, mode="live", rows=None, last="4085.00"):
    from bots.tradegenome_sentinel.protect.close import Closer as C
    st = core.load(tmp_path / "p.json")
    st["close_mode"] = mode
    core.set_pin(st, PIN)
    core.save(st, tmp_path / "p.json", NOW)
    calls, stops, box = [], [], {"rows": rows if rows is not None else SHORT, "last": last}

    def api(token, method, params):
        calls.append((method, params))
        return {"ok": True, "result": {"message_id": 9}}

    def positions(pair):
        if stops:
            return [{**box["rows"][0], "stop_loss_trigger": float(stops[-1][1])}] if box["rows"] else []
        return box["rows"]
    reads = {"positions": positions, "prices": lambda: {"B-XAU_USDT": {"last": box["last"]}}}
    cl = C(api, "t", CHAT, tmp_path / "p.json", tmp_path / "a.jsonl", reads, None, lambda: NOW,
           lambda pid, stop: stops.append((pid, stop)) or {"ok": 1}, tmp_path / "req.jsonl")
    cl.rule_key = lambda market, side: box.get("rule_key")
    return cl, calls, stops, box


def keys(calls):
    return [json.loads(p["reply_markup"]) for m, p in calls if "reply_markup" in p]


def pin(cl, cid):
    for d in PIN:
        tap(cl, f"cxp|{cid}|{d}")


def test_sl_offer_shows_entry_and_one_step_tighter(tmp_path):
    cl, calls, stops, _ = sl_world(tmp_path, last="4075.00")
    tap(cl, "cs|xau")
    text, kb = said(calls)[-1], keys(calls)[-1]
    assert "🛡 MOVE SL" in text and "SL now: 4100.0" in text and not stops
    labels = [r[0]["text"] for r in kb["inline_keyboard"]]
    assert labels == ["→ entry 4079.74", "5 tighter → 4095.00", "Tighten 25% → 4093.75", "Tighten 50% → 4087.50",
                      "Lock 50% of profit → 4077.37", "📈 Trail (Sentinel moves it)", "Cancel"]


def test_no_profit_no_lock_button(tmp_path):
    cl, calls, _, _ = sl_world(tmp_path, last="4085.00")  # short above entry: no open profit to lock
    tap(cl, "cs|xau")
    labels = [r[0]["text"] for r in keys(calls)[-1]["inline_keyboard"]]
    assert labels == ["5 tighter → 4095.00", "Tighten 25% → 4096.25", "Tighten 50% → 4092.50", "📈 Trail (Sentinel moves it)", "Cancel"]


def test_entry_is_not_offered_when_price_is_past_it(tmp_path):
    cl, calls, _, _ = sl_world(tmp_path, last="4070.00")  # short below entry: entry is a profit lock? no, for a short the SL must be above 4070
    tap(cl, "cs|xau")
    labels = [r[0]["text"] for r in keys(calls)[-1]["inline_keyboard"]]
    assert labels[0] == "→ entry 4079.74"  # 4079.74 > 4070: allowed, it locks the entry
    cl, calls, _, _ = sl_world(tmp_path / "b", last="4090.00")
    tap(cl, "cs|xau")
    labels = [r[0]["text"] for r in keys(calls)[-1]["inline_keyboard"]]
    assert "→ entry 4079.74" not in labels  # price 4090 is above entry: an SL there would close at once


def test_live_move_sends_the_position_stop_and_reads_it_back(tmp_path):
    cl, calls, stops, _ = sl_world(tmp_path)
    tap(cl, "cs|xau")
    cid = next(iter(core.load(cl.path)["closes"]))
    tap(cl, f"cxs|{cid}|4095.00")
    pin(cl, cid)
    assert stops == [("pos1", "4095.00")] and "✅ SL moved" in said(calls)[-1] and "4095.0" in said(calls)[-1]
    pin(cl, cid)
    assert len(stops) == 1


def test_typed_price_then_typed_pin(tmp_path):
    from bots.tradegenome_sentinel.decisions.__main__ import Listener
    cl, calls, stops, _ = sl_world(tmp_path)
    me = Listener("t", CHAT, cl.api, tmp_path / "d", tmp_path / "al", closer=cl)
    tap(cl, "cs|xau")
    me.handle({"message": {"message_id": 60, "chat": {"id": int(CHAT)}, "text": "4092.5"}})
    me.handle({"message": {"message_id": 61, "chat": {"id": int(CHAT)}, "text": PIN}})
    assert stops == [("pos1", "4092.50")] and ("deleteMessage", {"chat_id": CHAT, "message_id": "61"}) in calls


@pytest.mark.parametrize("price, why", [
    ("4105", "wider than the SL"),
    ("4080", "past the price"),
    ("4100", "already 4100"),
    ("4400", "wider than the SL"),
])
def test_only_tightening_is_allowed(tmp_path, price, why):
    cl, calls, stops, _ = sl_world(tmp_path, last="4085.00")
    tap(cl, "cs|xau")
    cid = next(iter(core.load(cl.path)["closes"]))
    tap(cl, f"cxs|{cid}|{price}")
    assert why in said(calls)[-1] and core.load(cl.path)["closes"][cid]["state"] == "choose" and not stops


def test_price_moved_past_the_new_sl_before_the_pin(tmp_path):
    cl, calls, stops, box = sl_world(tmp_path)
    tap(cl, "cs|xau")
    cid = next(iter(core.load(cl.path)["closes"]))
    tap(cl, f"cxs|{cid}|4090")
    box["last"] = "4091.00"
    pin(cl, cid)
    assert not stops and "SL NOT moved" in said(calls)[-1] and "past the price" in said(calls)[-1]


def test_sl_changed_in_the_app_meanwhile(tmp_path):
    cl, calls, stops, box = sl_world(tmp_path)
    tap(cl, "cs|xau")
    cid = next(iter(core.load(cl.path)["closes"]))
    tap(cl, f"cxs|{cid}|4095")
    box["rows"] = [{**SHORT[0], "stop_loss_trigger": 4098.0}]
    pin(cl, cid)
    assert not stops and "SL changed to 4098" in said(calls)[-1]


def test_no_sl_yet_places_one(tmp_path):
    cl, calls, stops, _ = sl_world(tmp_path, rows=[{**SHORT[0], "stop_loss_trigger": 0.0}])
    tap(cl, "cs|xau")
    assert "SL now: none" in said(calls)[-1]
    cid = next(iter(core.load(cl.path)["closes"]))
    tap(cl, f"cxs|{cid}|4100")
    pin(cl, cid)
    assert stops == [("pos1", "4100.00")]


def test_sl_dry_run_sends_nothing(tmp_path):
    cl, calls, stops, _ = sl_world(tmp_path, mode="dry")
    tap(cl, "cs|xau")
    cid = next(iter(core.load(cl.path)["closes"]))
    tap(cl, f"cxs|{cid}|4095")
    pin(cl, cid)
    assert not stops and "DRY RUN ✅" in said(calls)[-1] and "4095.00" in said(calls)[-1]


def test_far_sl_refused_when_none_set(tmp_path):
    cl, calls, stops, _ = sl_world(tmp_path, rows=[{**SHORT[0], "stop_loss_trigger": 0.0}])
    tap(cl, "cs|xau")
    cid = next(iter(core.load(cl.path)["closes"]))
    tap(cl, f"cxs|{cid}|4400")
    assert "more than 5%" in said(calls)[-1] and not stops


# ---- arming a trail (the trail job does the moving: tests/test_sentinel_trail.py) ------------------------------------------


def arm(cl, style, box=None):
    tap(cl, "cs|xau")
    cid = next(iter(core.load(cl.path)["closes"]))
    tap(cl, f"cxt|{cid}|menu")
    tap(cl, f"cxt|{cid}|{style}")
    pin(cl, cid)
    return cid


def requests_of(tmp_path):
    p = tmp_path / "req.jsonl"
    return [json.loads(x) for x in p.read_text().splitlines()] if p.exists() else []


def test_trail_menu_offers_a_only_with_an_open_ema_buy_trade(tmp_path):
    cl, calls, _, box = sl_world(tmp_path)
    tap(cl, "cs|xau")
    cid = next(iter(core.load(cl.path)["closes"]))
    tap(cl, f"cxt|{cid}|menu")
    labels = [r[0]["text"] for r in keys(calls)[-1]["inline_keyboard"]]
    assert labels == ["B · R-steps", "C · 15M candle trail", "D · 1R behind best", "Cancel"]
    cl2, calls2, _, box2 = sl_world(tmp_path / "b")
    box2["rule_key"] = "long|9"
    tap(cl2, "cs|xau")
    cid = next(iter(core.load(cl2.path)["closes"]))
    tap(cl2, f"cxt|{cid}|menu")
    assert [r[0]["text"] for r in keys(calls2)[-1]["inline_keyboard"]][0].startswith("A · Rule trail")


def test_arming_sends_no_order_and_hands_the_trail_over(tmp_path):
    cl, calls, stops, _ = sl_world(tmp_path)
    arm(cl, "rsteps")
    reqs = requests_of(tmp_path)
    assert not stops and len(reqs) == 1 and reqs[0]["kind"] == "arm" and reqs[0]["style"] == "rsteps"
    assert reqs[0]["sl"] == "4100.0" and reqs[0]["side"] == "short" and "📈 Trail armed" in said(calls)[-1]


def test_no_trail_without_an_sl_on_the_loss_side(tmp_path):
    cl, calls, stops, _ = sl_world(tmp_path, rows=[{**SHORT[0], "stop_loss_trigger": 0.0}])
    tap(cl, "cs|xau")
    assert not any(r[0]["text"].startswith("📈") for r in keys(calls)[-1]["inline_keyboard"])
    cid = next(iter(core.load(cl.path)["closes"]))
    tap(cl, f"cxt|{cid}|rsteps")
    assert not requests_of(tmp_path)


def test_arming_refused_when_the_sl_changed_meanwhile(tmp_path):
    cl, calls, stops, box = sl_world(tmp_path)
    tap(cl, "cs|xau")
    cid = next(iter(core.load(cl.path)["closes"]))
    tap(cl, f"cxt|{cid}|menu")
    tap(cl, f"cxt|{cid}|candle")
    box["rows"] = [{**SHORT[0], "stop_loss_trigger": 4090.0}]
    pin(cl, cid)
    assert not requests_of(tmp_path) and "Trail NOT armed" in said(calls)[-1]


def test_stop_trailing_button_files_a_stop_request(tmp_path):
    cl, calls, _, _ = sl_world(tmp_path)
    tap(cl, "trs|tabc")
    assert requests_of(tmp_path) == [{**requests_of(tmp_path)[0], "kind": "stop", "id": "tabc"}]


# ---- 🎯 target (CoinDCX moves the target in place too, closer or further; cancel removes it; tested live 07-11-2026) --------

TP_ORDER = {"id": "tp1", "pair": "B-XAU_USDT", "order_type": "take_profit_market", "status": "untriggered", "stop_price": 4040.0}


def tp_world(tmp_path, mode="live", tp=4040.0, last="4075.00"):
    from bots.tradegenome_sentinel.protect.close import Closer as C
    st = core.load(tmp_path / "p.json")
    st["close_mode"] = mode
    core.set_pin(st, PIN)
    core.save(st, tmp_path / "p.json", NOW)
    calls, sent, box = [], [], {"tp": tp, "sl": 4100.0, "last": last, "orders": [TP_ORDER] if tp else []}

    def api(token, method, params):
        calls.append((method, params))
        return {"ok": True, "result": {"message_id": 11}}

    def positions(pair):
        return [{"id": "pos1", "pair": pair, "active_pos": -0.002, "avg_price": "4079.74", "stop_loss_trigger": box["sl"],
                 "take_profit_trigger": box["tp"] or 0.0}]

    def target(pid, price):
        sent.append(("target", pid, price))
        box["tp"] = float(price)
        return {"ok": 1}

    def cancel(order, pair):
        from bots.tradegenome_sentinel.protect import orders as o
        if order.get("order_type") not in o.TP_TYPES:
            raise o.OrderError("refused")
        sent.append(("cancel", order["id"], pair))
        box["tp"] = 0.0
        return {"ok": 1}
    reads = {"positions": positions, "prices": lambda: {"B-XAU_USDT": {"last": box["last"]}}, "orders": lambda: box["orders"]}
    cl = C(api, "t", CHAT, tmp_path / "p.json", tmp_path / "a.jsonl", reads, None, lambda: NOW, None, tmp_path / "req.jsonl",
           target, cancel)
    cl.rule_target = lambda market, side: box.get("rule_target")
    return cl, calls, sent, box


def tp_start(cl):
    tap(cl, "cg|xau")
    return next(iter(core.load(cl.path)["closes"]))


def test_cancel_can_only_take_a_target_order():
    for bad in ({**TP_ORDER, "order_type": "stop_market"}, {**TP_ORDER, "pair": "B-XAG_USDT"}, {**TP_ORDER, "status": "filled"}, {}):
        with pytest.raises(orders.OrderError, match="only an untriggered target"):
            orders.cancel_target(bad, "B-XAU_USDT", creds=("k", "s"))
    assert orders.target_body("pos1", "4040") == {"id": "pos1", "take_profit": {"stop_price": "4040", "order_type": "take_profit_market"}}


def test_target_menu(tmp_path):
    cl, calls, _, box = tp_world(tmp_path)
    box["rule_target"] = "4060.00"
    tp_start(cl)
    labels = [r[0]["text"] for r in keys(calls)[-1]["inline_keyboard"]]
    assert "🎯 TARGET" in said(calls)[-1] and "Target now: 4040.0" in said(calls)[-1]
    assert labels == ["1R → 4059.48", "1.5R → 4049.35", "2R → 4039.22", "3R → 4018.96", "Rule target → 4060.00",
                      "25% further → 4031.25", "25% closer → 4048.75", "💰 Book 50% at a level + trail the rest",
                      "🗑 Remove target 4040.0", "📈 At target, trail instead", "Cancel"]


def test_set_a_target_closer_or_further(tmp_path):
    for price in ("4050", "4030"):
        cl, calls, sent, _ = tp_world(tmp_path / price)
        cid = tp_start(cl)
        tap(cl, f"cxs|{cid}|{price}")
        pin(cl, cid)
        assert sent == [("target", "pos1", f"{price}.00")] and "✅ Target set" in said(calls)[-1] and "SL is unchanged" in said(calls)[-1]


@pytest.mark.parametrize("price, why", [("4080", "at or past the price"), ("3800", "more than 5%"), ("4040", "already 4040")])
def test_target_refused(tmp_path, price, why):
    cl, calls, sent, _ = tp_world(tmp_path)
    cid = tp_start(cl)
    tap(cl, f"cxs|{cid}|{price}")
    assert why in said(calls)[-1] and not sent


def test_remove_the_target(tmp_path):
    cl, calls, sent, _ = tp_world(tmp_path)
    cid = tp_start(cl)
    tap(cl, f"cxs|{cid}|remove")
    pin(cl, cid)
    assert sent == [("cancel", "tp1", "B-XAU_USDT")] and "✅ Target removed" in said(calls)[-1]


def test_remove_refused_when_no_target_order(tmp_path):
    cl, calls, sent, box = tp_world(tmp_path)
    cid = tp_start(cl)
    tap(cl, f"cxs|{cid}|remove")
    box["orders"] = [{**TP_ORDER, "order_type": "stop_market"}]  # only the SL order is there
    pin(cl, cid)
    assert not sent and "no target order" in said(calls)[-1]


def test_target_changed_in_the_app_meanwhile(tmp_path):
    cl, calls, sent, box = tp_world(tmp_path)
    cid = tp_start(cl)
    tap(cl, f"cxs|{cid}|4050")
    box["tp"] = 4045.0
    pin(cl, cid)
    assert not sent and "target changed to 4045" in said(calls)[-1]


def test_at_target_trail_instead(tmp_path):
    cl, calls, sent, _ = tp_world(tmp_path)
    cid = tp_start(cl)
    tap(cl, f"cxs|{cid}|trail")
    pin(cl, cid)
    reqs = requests_of(tmp_path)
    assert sent == [("cancel", "tp1", "B-XAU_USDT")] and len(reqs) == 1
    r = reqs[0]
    assert r["style"] == "candle" and r["start_at"] == "4040.0" and r["start_r"] == pytest.approx(1.9615, abs=1e-3)
    assert "trail starts when the price reaches it" in said(calls)[-1]


def test_dry_target_sends_nothing(tmp_path):
    cl, calls, sent, _ = tp_world(tmp_path, mode="dry")
    cid = tp_start(cl)
    tap(cl, f"cxs|{cid}|4050")
    pin(cl, cid)
    assert not sent and "DRY RUN ✅" in said(calls)[-1]


def test_no_target_yet_offers_r_targets_only(tmp_path):
    cl, calls, _, _ = tp_world(tmp_path, tp=None)
    tp_start(cl)
    labels = [r[0]["text"] for r in keys(calls)[-1]["inline_keyboard"]]
    assert labels == ["1R → 4059.48", "1.5R → 4049.35", "2R → 4039.22", "3R → 4018.96", "💰 Book 50% at a level + trail the rest", "Cancel"]



# ---- 💰 book 50% at target (the opposite-side order nets into the position: tested live 07-11-2026) ------------------------


def test_book_order_is_at_most_half_and_on_the_opposite_side():
    b = orders.book_body("B-XAU_USDT", "short", "0.2", "-0.4", 24, "INR")["order"]
    assert b["side"] == "buy" and b["total_quantity"] == 0.2 and b["order_type"] == "market_order" and b["leverage"] == 24.0
    assert orders.book_body("B-XAU_USDT", "long", "0.2", "0.4", 24, "INR")["order"]["side"] == "sell"
    for qty, size in (("0.3", "0.4"), ("0", "0.4"), ("-0.1", "0.4"), ("0.1", "0")):
        with pytest.raises(orders.OrderError, match="at most half"):
            orders.book_body("B-XAU_USDT", "long", qty, size, 24, "INR")


def book_world(tmp_path, qty=-0.4, mode="live"):
    cl, calls, sent, box = tp_world(tmp_path, mode=mode)
    cl.reads["positions"] = lambda pair: [{"id": "pos1", "pair": pair, "active_pos": qty, "avg_price": "4079.74",
                                           "stop_loss_trigger": box["sl"], "take_profit_trigger": box["tp"] or 0.0}]
    cl.reads["inr"] = lambda: "102.0"
    return cl, calls, sent, box


def test_book_arms_with_the_backstop_on_coindcx(tmp_path):
    cl, calls, sent, box = book_world(tmp_path)
    cid = tp_start(cl)
    tap(cl, f"cxs|{cid}|bookmenu")
    kb = keys(calls)[-1]["inline_keyboard"]
    assert [b["text"] for b in kb[0]] == ["✅ Trail C · 15M candle", "Trail B · R-steps"]
    assert [r[0]["text"] for r in kb[1:]] == ["💰 at 4059.48 (1R) · then trail C", "💰 at 4049.35 (1.5R) · then trail C",
                                              "💰 at 4039.22 (2R) · then trail C", "💰 at 4018.96 (3R) · then trail C",
                                              "💰 at 4040.00 (your target) · then trail C", "Cancel"]
    assert "BOOK 50% + TRAIL" in [p["text"] for m, p in calls if m == "editMessageText"][-1]
    tap(cl, f"cxs|{cid}|bk_4040.00")
    c = core.load(cl.path)["closes"][cid]
    assert c["part"] == "0.2" and c["backstop"] == "4018.96" and c["backstop_r"] == "3"  # target 4040 is 1.96R: backstop 3R
    pin(cl, cid)
    r = requests_of(tmp_path)[0]
    assert sent == [("target", "pos1", "4018.96")] and r["book"] == {"at": "4040.00", "frac": "0.5", "backstop": "4018.96"}
    assert r["style"] == "candle" and "💰 Armed" in said(calls)[-1]


def test_book_refused_below_the_minimum_order(tmp_path):
    cl, calls, sent, _ = book_world(tmp_path, qty=-0.002)
    cid = tp_start(cl)
    tap(cl, f"cxs|{cid}|bookmenu")
    tap(cl, f"cxs|{cid}|bk_4059.48")
    assert "612 INR minimum" in said(calls)[-1] and core.load(cl.path)["closes"][cid]["state"] == "choose"


def test_book_with_trail_b_and_dry_run(tmp_path):
    cl, calls, sent, _ = book_world(tmp_path, mode="dry")
    cid = tp_start(cl)
    tap(cl, f"cxs|{cid}|bookmenu")
    tap(cl, f"cxs|{cid}|bks_rsteps")
    kb = keys(calls)[-1]["inline_keyboard"]
    assert [b["text"] for b in kb[0]] == ["Trail C · 15M candle", "✅ Trail B · R-steps"] and kb[1][0]["text"].endswith("then trail B")
    assert "trail chosen: B · R-steps" in [p["text"] for m, p in calls if m == "editMessageText"][-1]
    tap(cl, f"cxs|{cid}|bk_4040.00")
    pin(cl, cid)
    r = requests_of(tmp_path)[0]
    assert not sent and r["style"] == "rsteps" and r["book"]["at"] == "4040.00" and "DRY RUN ✅" in said(calls)[-1]


def test_book_not_armed_when_the_backstop_is_not_confirmed(tmp_path):
    cl, calls, sent, box = book_world(tmp_path)
    cl.target = lambda pid, price: sent.append(("target", pid, price)) or {"ok": 1}  # "accepted" but nothing changes
    cid = tp_start(cl)
    tap(cl, f"cxs|{cid}|bookmenu")
    tap(cl, f"cxs|{cid}|bk_4040.00")
    pin(cl, cid)
    assert not requests_of(tmp_path) and "nothing was armed" in said(calls)[-1]



def test_book_with_no_target_yet(tmp_path):
    cl, calls, sent, box = book_world(tmp_path)
    box["tp"], box["orders"] = None, []
    cid = tp_start(cl)
    tap(cl, f"cxs|{cid}|bookmenu")
    tap(cl, f"cxs|{cid}|bk_4059.48")
    pin(cl, cid)
    r = requests_of(tmp_path)[0]
    assert sent == [("target", "pos1", "4018.96")] and r["book"]["at"] == "4059.48" and r["start_r"] == pytest.approx(1.0, abs=1e-3)
