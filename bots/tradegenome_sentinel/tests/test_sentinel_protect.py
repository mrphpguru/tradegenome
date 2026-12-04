"""Place SL with the PIN (protect/, 61_PLACE_SL.md): the one order that can be sent, the PIN and its lock, every check on
the fresh read, dry run, and that the phone can approve or turn off but never turn on."""
import json
from datetime import UTC, datetime

import pytest

from bots.tradegenome_sentinel.account import client
from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.protect import core, orders
from bots.tradegenome_sentinel.protect.flow import Protector

CHAT = "42"
PIN = "482916"
NOW = 1793955000000
GOLD = store.MARKETS["xau"]


def _iso(ms):
    return datetime.fromtimestamp(ms / 1000, UTC).isoformat(timespec="seconds")


def world(tmp_path, mode="dry", lot=None, position=None, orders_=(), last="4085", setup=None, tp_fails=False):
    aroot = tmp_path / "a"
    store.save_state(GOLD, {"emabuy": {"trades": [{"key": "long|1", "side": "long", "entry": "4080.00", "stop": "4060.00", "status": "open", **(setup or {})}]}}, aroot)
    store.record(GOLD, {"id": "emabuy-1", "kind": "emabuy", "at_utc": _iso(NOW - 30 * 60_000), "title": "t", "text": "x", "emabuy_key": "long|1",
                        "event": "ready", "notified": {"telegram": "sent"}}, aroot)
    st = core.load(tmp_path / "p.json")
    st["mode"] = mode
    core.set_pin(st, PIN)
    core.save(st, tmp_path / "p.json", NOW)
    calls, placed, targets = [], [], []

    def api(token, method, params):
        calls.append((method, params))
        return {"ok": True, "result": {"message_id": 5}}
    pos = position if position is not None else [{"id": "pos1", "pair": "B-XAU_USDT", "active_pos": 0.4, "stop_loss_trigger": None}]
    reads = {"positions": lambda pair: pos, "orders": lambda: list(orders_), "prices": lambda: {"B-XAU_USDT": {"last": last}}}
    def place_tp(pid, price):
        if tp_fails:
            raise orders.OrderError("CoinDCX refused: HTTP 400 tp")
        targets.append((pid, price))
        return {"ok": 1}
    pr = Protector(api, "t", CHAT, tmp_path / "p.json", tmp_path / "audit.jsonl", reads, lambda pid, stop: placed.append((pid, stop)) or {"ok": 1},
                   aroot, lambda: NOW, place_tp)
    pr.targets = targets
    views = {"B-XAU_USDT": {"lots": [lot or {"key": "dcx:B-XAU_USDT:o1", "side": "long", "qty": "0.4", "entry": "4079.77", "opened_ms": NOW - 60_000, "sl": None}]}}
    return pr, views, calls, placed


def tap(pr, data, chat=CHAT):
    pr.press({"id": "c", "data": data, "message": {"message_id": 5, "chat": {"id": int(chat)}}})


def said(calls):
    return [p["text"] for m, p in calls if m == "sendMessage"]


def offer_and_pin(pr, views, pin=PIN):
    pr.tick(views)
    pid = next(iter(core.load(pr.path)["proposals"]))
    tap(pr, f"sl|{pid}")
    for d in pin:
        tap(pr, f"pin|{pid}|{d}")
    return pid


# ---- the one order ---------------------------------------------------------------------------------------------------------


def test_only_the_position_stop_loss_can_be_sent():
    assert orders.ALLOWED == {orders.TPSL_PATH, orders.EXIT_PATH, orders.CANCEL_PATH, orders.ORDER_PATH}
    assert orders.body("pos1", "4060.00") == {"id": "pos1", "stop_loss": {"stop_price": "4060.00", "order_type": "stop_market"}}
    with pytest.raises(orders.OrderError, match="refused"):
        orders._post("/exchange/v1/derivatives/futures/orders/edit", {}, None, ("k", "s"))
    with pytest.raises(client.AccountError, match="refused"):  # the read-only client still cannot reach it
        client.call(orders.TPSL_PATH, {}, creds=("k", "s"))
    with pytest.raises(orders.OrderError, match="no trade key"):
        orders.place_stop("pos1", "4060", creds=("", ""))


def test_the_signed_request_holds_only_the_position_and_its_stop():
    sent = {}

    class R:
        def __enter__(self):
            return self

        def __exit__(self, *a):
            return False

        def read(self):
            return b'{"ok": true}'

    def opener(req, timeout):
        sent["url"], sent["body"] = req.full_url, json.loads(req.data)
        return R()
    orders.place_stop("pos1", "4060.00", opener=opener, creds=("k", "s"))
    assert sent["url"].endswith("/positions/create_tpsl") and set(sent["body"]) == {"id", "stop_loss", "timestamp"}


# ---- the PIN -------------------------------------------------------------------------------------------------------------


def test_pin_rules_and_storage(tmp_path):
    st = core.load(tmp_path / "p.json")
    for bad in ("12345", "111111", "123456", "654321", "12a456"):
        with pytest.raises(ValueError):
            core.set_pin(st, bad)
    core.set_pin(st, PIN)
    core.save(st, tmp_path / "p.json", NOW)
    assert PIN not in (tmp_path / "p.json").read_text() and core.pin_ok(st, PIN) and not core.pin_ok(st, "482917")


def test_three_wrong_pins_lock_and_only_the_machine_unlocks(tmp_path):
    pr, views, calls, placed = world(tmp_path)
    pid = offer_and_pin(pr, views, "000001")
    for _ in range(2):
        for d in "000001":
            tap(pr, f"pin|{pid}|{d}")
    st = core.load(pr.path)
    assert st["locked"] and st["mode"] == "off" and not placed and "locked" in said(calls)[-1]
    for d in PIN:  # the right PIN now changes nothing
        tap(pr, f"pin|{pid}|{d}")
    assert not placed


def test_the_phone_can_turn_off_but_never_on(tmp_path):
    from bots.tradegenome_sentinel.decisions.__main__ import Listener
    pr, views, calls, placed = world(tmp_path)
    me = Listener("t", CHAT, pr.api, tmp_path / "d", tmp_path / "a", protector=pr)
    for text in ("/lock", "/unlock", "/live", "/on"):
        me.handle({"message": {"message_id": 1, "chat": {"id": int(CHAT)}, "text": text}})
    assert core.load(pr.path)["mode"] == "off"
    pr.tick(views)
    assert not core.load(pr.path)["proposals"]


# ---- the flow --------------------------------------------------------------------------------------------------------------


def test_dry_run_checks_everything_and_sends_nothing(tmp_path):
    pr, views, calls, placed = world(tmp_path)
    pr.tick(views)
    assert "LONG GOLD ₹ INR filled" in said(calls)[0] and "🛡 SL 4060.00 (EMA buy 15M rule)" in said(calls)[0] and "DRY RUN" in said(calls)[0]
    pr.tick(views)  # a lot is offered once
    assert len(said(calls)) == 1
    pid = next(iter(core.load(pr.path)["proposals"]))
    tap(pr, f"sl|{pid}")
    for d in PIN:
        tap(pr, f"pin|{pid}|{d}")
    assert not placed and "DRY RUN ✅ All checks passed" in said(calls)[-1]
    edits = [p["text"] for m, p in calls if m == "editMessageText"]
    assert any("●●●○○○" in e for e in edits) and not any(PIN in e for e in edits)


def test_live_places_once_with_the_fresh_position(tmp_path):
    pr, views, calls, placed = world(tmp_path, mode="live")
    pid = offer_and_pin(pr, views)
    assert placed == [("pos1", "4060.00")] and said(calls)[-1].startswith("✅ SL placed")
    tap(pr, f"sl|{pid}")
    for d in PIN:
        tap(pr, f"pin|{pid}|{d}")
    assert len(placed) == 1
    assert [json.loads(x)["event"] for x in (tmp_path / "audit.jsonl").read_text().splitlines()] == ["offered", "placed"]


@pytest.mark.parametrize("change, why", [
    ({"position": []}, "the position is closed"),
    ({"position": [{"id": "p", "pair": "B-XAU_USDT", "active_pos": 0.6}]}, "is now 0.6"),
    ({"position": [{"id": "p", "pair": "B-XAU_USDT", "active_pos": -0.4}]}, "other side"),
    ({"position": [{"id": "p", "pair": "B-XAU_USDT", "active_pos": 0.4, "stop_loss_trigger": "4050"}]}, "already has an SL"),
    ({"orders_": [{"pair": "B-XAU_USDT", "order_type": "stop_market", "stop_price": "4055"}]}, "stop order is already open"),
    ({"last": "4059"}, "already past the SL"),
    ({"last": "4400"}, "more than 5%"),
])
def test_anything_changed_means_nothing_placed(tmp_path, change, why):
    pr, views, calls, placed = world(tmp_path, mode="live", **change)
    offer_and_pin(pr, views)
    assert not placed and said(calls)[-1].startswith("⛔ NOT placed") and why in said(calls)[-1]


def test_a_failed_read_or_order_is_told_and_not_retried(tmp_path):
    pr, views, calls, placed = world(tmp_path, mode="live")
    pr.reads = {**pr.reads, "orders": lambda: (_ for _ in ()).throw(client.AccountError("down"))}
    offer_and_pin(pr, views)
    assert not placed and "could not be read" in said(calls)[-1]
    pr2, views2, calls2, _ = world(tmp_path / "b", mode="live")
    pr2.place = lambda pid, stop: (_ for _ in ()).throw(orders.OrderError("CoinDCX refused: HTTP 400"))
    offer_and_pin(pr2, views2)
    assert "⛔ NOT placed: CoinDCX refused" in said(calls2)[-1]


def test_expired_not_now_and_other_chat(tmp_path):
    pr, views, calls, placed = world(tmp_path, mode="live")
    pr.tick(views)
    pid = next(iter(core.load(pr.path)["proposals"]))
    tap(pr, f"sl|{pid}", chat="99")
    assert core.load(pr.path)["proposals"][pid]["state"] == "offered"
    pr.now_ms = lambda: NOW + core.EXPIRE_MS + 1
    tap(pr, f"sl|{pid}")
    assert "10 minutes" in said(calls)[-1] and not placed
    pr3, views3, calls3, placed3 = world(tmp_path / "c", mode="live")
    pr3.tick(views3)
    pid3 = next(iter(core.load(pr3.path)["proposals"]))
    tap(pr3, f"slno|{pid3}")
    tap(pr3, f"sl|{pid3}")
    assert core.load(pr3.path)["proposals"][pid3]["state"] == "dismissed" and not placed3


@pytest.mark.parametrize("lot_change, setup", [
    ({"side": "short"}, None),  # no setup on that side
    ({"opened_ms": NOW - 20 * 60_000}, None),  # not a fresh fill
    ({"sl": "4050"}, None),  # already protected
    ({"entry": "4110"}, None),  # more than 1R from the setup's entry
    ({}, {"stop": "4090.00"}),  # the rule's SL is above a long entry
])
def test_no_proposal_without_a_clean_match(tmp_path, lot_change, setup):
    lot = {"key": "dcx:B-XAU_USDT:o1", "side": "long", "qty": "0.4", "entry": "4079.77", "opened_ms": NOW - 60_000, "sl": None, **lot_change}
    pr, views, calls, placed = world(tmp_path, lot=lot, setup=setup)
    pr.tick(views)
    assert not said(calls)


def test_two_lots_get_no_proposal(tmp_path):
    pr, views, calls, placed = world(tmp_path)
    views["B-XAU_USDT"]["lots"].append({**views["B-XAU_USDT"]["lots"][0], "key": "dcx:B-XAU_USDT:o2"})
    pr.tick(views)
    assert not said(calls)



# ---- SL + TP with one PIN (owner 25 Nov 2026) ----------------------------------------------------------------------------


def keys_of(calls, i=0):
    msgs = [p for m, p in calls if m == "sendMessage" and "reply_markup" in p]
    return [b["callback_data"].split("|")[0] for row in json.loads(msgs[i]["reply_markup"])["inline_keyboard"] for b in row]


def pin_in(pr, pid, first):
    tap(pr, f"{first}|{pid}")
    for d in PIN:
        tap(pr, f"pin|{pid}|{d}")


def test_the_card_shows_the_rule_target_and_offers_both(tmp_path):
    pr, views, calls, _ = world(tmp_path, mode="live", setup={"target": "4120.00"})
    pr.tick(views)
    card = said(calls)[0]
    assert "🎯 TP 4120.00 (rule target) · +40.23 pts ≈ +$16.09 · 2.0R" in card
    assert keys_of(calls) == ["slt", "sl", "tpc", "slno"]


def test_sl_and_tp_with_one_pin_sl_first(tmp_path):
    pr, views, calls, placed = world(tmp_path, mode="live", setup={"target": "4120.00"})
    pr.tick(views)
    pid = next(iter(core.load(pr.path)["proposals"]))
    pin_in(pr, pid, "slt")
    assert placed == [("pos1", "4060.00")] and pr.targets == [("pos1", "4120.00")]
    assert said(calls)[-1].startswith("✅ SL + TP placed: LONG GOLD ₹ INR 0.4, SL 4060.00 + TP 4120.00")
    events = [json.loads(x)["event"] for x in (tmp_path / "audit.jsonl").read_text().splitlines()]
    assert events == ["offered", "placed", "tp placed"]


def test_sl_only_sends_no_tp(tmp_path):
    pr, views, calls, placed = world(tmp_path, mode="live", setup={"target": "4120.00"})
    pr.tick(views)
    pid = next(iter(core.load(pr.path)["proposals"]))
    pin_in(pr, pid, "sl")
    assert placed == [("pos1", "4060.00")] and pr.targets == [] and said(calls)[-1].startswith("✅ SL placed")


def test_change_tp_picks_an_r_level_then_pin(tmp_path):
    pr, views, calls, placed = world(tmp_path, mode="live", setup={"target": "4120.00"})
    pr.tick(views)
    pid = next(iter(core.load(pr.path)["proposals"]))
    tap(pr, f"tpc|{pid}")
    menu = json.loads([p for m, p in calls if m == "editMessageText"][-1]["reply_markup"])["inline_keyboard"]
    labels = [b["text"] for row in menu for b in row]
    assert labels == ["1R → 4099.54", "1.5R → 4109.43", "2R → 4119.31", "3R → 4139.08", "rule target → 4120.00", "‹ Back"]
    tap(pr, f"tpv|{pid}|4119.31")
    for d in PIN:
        tap(pr, f"pin|{pid}|{d}")
    assert pr.targets == [("pos1", "4119.31")] and "TP 4119.31" in said(calls)[-1]
    tap(pr, f"tpv|{pid}|9999")  # a price not offered is ignored
    assert len(pr.targets) == 1


def test_a_refused_or_failed_tp_keeps_the_sl(tmp_path):
    pr, views, calls, placed = world(tmp_path, mode="live", setup={"target": "4120.00"}, last="4121")
    pr.tick(views)
    pid = next(iter(core.load(pr.path)["proposals"]))
    pin_in(pr, pid, "slt")
    assert placed == [("pos1", "4060.00")] and pr.targets == []
    assert said(calls)[-1].startswith("✅ SL placed") and "⚠️ TP 4120.00 NOT placed: 4120.00 is at or past the price 4121" in said(calls)[-1]
    pr2, views2, calls2, placed2 = world(tmp_path / "b", mode="live", setup={"target": "4120.00"}, tp_fails=True)
    pr2.tick(views2)
    pid2 = next(iter(core.load(pr2.path)["proposals"]))
    pin_in(pr2, pid2, "slt")
    assert placed2 == [("pos1", "4060.00")] and "⚠️ TP 4120.00 NOT placed: CoinDCX refused: HTTP 400 tp" in said(calls2)[-1]


def test_an_existing_tp_is_not_doubled(tmp_path):
    pr, views, calls, placed = world(tmp_path, mode="live", setup={"target": "4120.00"},
                                     orders_=[{"pair": "B-XAU_USDT", "order_type": "take_profit_market", "stop_price": "4130"}])
    pr.tick(views)
    pin_in(pr, next(iter(core.load(pr.path)["proposals"])), "slt")
    assert placed and pr.targets == [] and "a TP order is already open at 4130" in said(calls)[-1]


def test_a_trailing_rule_has_no_fixed_target_but_a_tp_can_be_added(tmp_path):
    pr, views, calls, _ = world(tmp_path, mode="live", setup={"target": "4120.00", "trail": True})
    pr.tick(views)
    assert "🎯 No fixed target (the rule trails)" in said(calls)[0]
    assert keys_of(calls) == ["sl", "tpc", "slno"]


def test_dry_run_with_tp_sends_nothing(tmp_path):
    pr, views, calls, placed = world(tmp_path, setup={"target": "4120.00"})
    pr.tick(views)
    pin_in(pr, next(iter(core.load(pr.path)["proposals"])), "slt")
    assert not placed and pr.targets == [] and "Would place LONG GOLD ₹ INR 0.4, SL 4060.00 + TP 4120.00" in said(calls)[-1]


def test_no_place_sl_offer_on_a_lot_sentinel_placed(monkeypatch):
    """Owner 1 Dec 2026: after ▶ Place the auto job already put SL + TP on CoinDCX; Place SL must not offer again."""
    from bots.tradegenome_sentinel.protect import core
    monkeypatch.setattr(core, "placed_by_sentinel", lambda market, w, lot: True)
    st = {"mode": "live", "close_mode": "live", "locked": False, "proposals": {}, "closes": {}}
    lot = {"key": "dcx:B-XAU_USDT:x1", "side": "short", "qty": "0.034", "entry": "3630.64", "opened_ms": 1_000_000}
    views = {"B-XAU_USDT": {"lots": [lot]}}
    monkeypatch.setattr(core, "setups", lambda market, root=None: [{"engine": "ema5", "key": "k", "side": "short", "entry": "3629.26",
                                                                     "stop": "3661.11", "target": "3597.41", "at_ms": 990_000}])
    assert core.propose(st, views, 1_060_000) == []


def test_a_waiting_trade_is_offered_with_the_cards_own_levels_at_once(tmp_path):
    """Owner 4 Dec 2026: the ▶ Place came ~70 s after the Setup-ready card (the alert loop fills the real entry only
    after the entry minute settles). setups() now gives the card's own numbers at once."""
    import json

    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.protect import core
    m = store.MARKETS["xag"]
    d = tmp_path / m.key
    d.mkdir(parents=True)
    ema5_tr = {"key": "short|1", "side": "short", "ret_ms": 1, "conf_ms": 2, "entry_ms": 3, "stop_pts": "0.4", "target_pts": "0.4",
               "stop_level": None, "target_r": "1", "overlap": False, "status": "waiting", "entry": None}
    buy_tr = {"key": "long|9", "side": "long", "ret_ms": 1, "conf_ms": 2, "entry_ms": 3, "stop_level": "45.00", "atr": "0.30",
              "atr_skip": "4", "trail": True, "overlap": False, "status": "waiting", "entry": None}
    wide = {**buy_tr, "key": "long|10", "stop_level": "43.00"}  # 2.33 below the price > 4 × 0.30: the strategy skips it
    store.save_state(m, {"ema5": {"trades": [ema5_tr]}, "emabuy": {"trades": [buy_tr, wide]}}, tmp_path)
    rows = [{"kind": "ema5", "event": "ready", "ema5_key": "short|1", "at_utc": "2026-12-04T14:51:30+00:00", "levels": ["45.33"]},
            {"kind": "emabuy", "event": "ready", "emabuy_key": "long|9", "at_utc": "2026-12-04T14:51:30+00:00", "levels": ["45.33"]},
            {"kind": "emabuy", "event": "ready", "emabuy_key": "long|10", "at_utc": "2026-12-04T14:51:30+00:00", "levels": ["45.33"]}]
    (d / "fired.jsonl").write_text("".join(json.dumps(r) + "\n" for r in rows))
    got = {s["key"]: s for s in core.setups("xag", tmp_path)}
    assert got["short|1"]["entry"] == "45.33" and got["short|1"]["stop"] == "45.73" and got["short|1"]["target"] == "44.93"
    assert got["short|1"]["approx"] is True, "the card's ≈ numbers, as shown on the card"
    assert got["long|9"]["entry"] == "45.33" and got["long|9"]["stop"] == "45.00" and got["long|9"]["trail"] is True
    assert "long|10" not in got, "a setup the strategy would skip at the entry is never offered"
