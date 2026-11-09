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


def world(tmp_path, mode="dry", lot=None, position=None, orders_=(), last="4085", setup=None):
    aroot = tmp_path / "a"
    store.save_state(GOLD, {"emabuy": {"trades": [{"key": "long|1", "side": "long", "entry": "4080.00", "stop": "4060.00", "status": "open", **(setup or {})}]}}, aroot)
    store.record(GOLD, {"id": "emabuy-1", "kind": "emabuy", "at_utc": _iso(NOW - 30 * 60_000), "title": "t", "text": "x", "emabuy_key": "long|1",
                        "event": "ready", "notified": {"telegram": "sent"}}, aroot)
    st = core.load(tmp_path / "p.json")
    st["mode"] = mode
    core.set_pin(st, PIN)
    core.save(st, tmp_path / "p.json", NOW)
    calls, placed = [], []

    def api(token, method, params):
        calls.append((method, params))
        return {"ok": True, "result": {"message_id": 5}}
    pos = position if position is not None else [{"id": "pos1", "pair": "B-XAU_USDT", "active_pos": 0.4, "stop_loss_trigger": None}]
    reads = {"positions": lambda pair: pos, "orders": lambda: list(orders_), "prices": lambda: {"B-XAU_USDT": {"last": last}}}
    pr = Protector(api, "t", CHAT, tmp_path / "p.json", tmp_path / "audit.jsonl", reads, lambda pid, stop: placed.append((pid, stop)) or {"ok": 1},
                   aroot, lambda: NOW)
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
    assert "LONG GOLD ₹ INR filled" in said(calls)[0] and "SL by the rule: 4060.00" in said(calls)[0] and "DRY RUN" in said(calls)[0]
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
