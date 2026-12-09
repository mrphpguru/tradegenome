"""One-click Place (owner 30 Nov 2026: "one click and the trade is executed", the PIN is the approval, EMA5 + FVG):
the order body, the executor (intent before send, fresh read, SL or exit, never twice, STOP, expiry), resting limits
(filled → SL, cancelled at 05:30 IST or when price reaches the SL side), the PIN in the trade bot, and the runner's
offer → approval → place loop. No test can reach CoinDCX: every exchange call is a fake."""
import json
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel.auto import approve, offers
from bots.tradegenome_sentinel.auto import gates as G
from bots.tradegenome_sentinel.auto import orders as entry
from bots.tradegenome_sentinel.auto.execute import Executor, next_cancel_ms
from bots.tradegenome_sentinel.auto.log import Log
from bots.tradegenome_sentinel.protect import core as protect_core
from bots.tradegenome_sentinel.protect.orders import OrderError
from bots.tradegenome_sentinel.tests.test_sentinel_auto_dry import ACCOUNT, NOW, RULES, Fixed, doc, facts

PAIR = "B-XAU_USDT"
SIG = {"engine": "emabuy", "key": "long|1", "at_ms": NOW - 30_000, "side": "long", "entry": "3578.91", "stop": "3570.84",
       "target": "3595", "trail": False, "entry_type": "market"}
ORDER = {"side": "buy", "pair": PAIR, "total_quantity": "0.01", "order_type": "market_order", "margin_currency_short_name": "USDT",
         "notification": "no_notification", "leverage": "the pair's own (read before sending)"}


def offer(**kw):
    return {"id": "abc123", "key": "k", "market": "xau", "wallet": "USDT", "strategy": "ema-buy-15m", "signal": SIG,
            "order": ORDER, "max_qty": "0.05", "label": "USDT · BUY 0.01", "created_ms": NOW, "expires_ms": NOW + 120_000,
            "state": "offered", **kw}


class Ex:
    """A fake CoinDCX: positions appear after the entry; every call recorded."""
    def __init__(self, sl_ok=True, fill=True, busy=False, open_order=False):
        self.calls, self.filled, self.sl = [], False, None
        self.sl_ok, self.fill, self.busy, self.open_order = sl_ok, fill, busy, open_order

    def positions(self, pair):
        rows = [{"id": "p1", "pair": PAIR, "margin_currency_short_name": "USDT", "leverage": 5,
                 "active_pos": 0.01 if (self.filled or self.busy) else 0, "avg_price": 3579.2, "stop_loss_trigger": self.sl}]
        return rows

    def orders(self):
        return [{"pair": PAIR, "margin_currency_short_name": "USDT", "id": "o9"}] if self.open_order else []

    def send(self, order, max_qty, lev):
        self.calls.append(("send", entry.entry_body(order, max_qty, lev)))
        self.filled = self.fill and order["order_type"] == "market_order"
        return [{"id": "ord1"}]

    def cancel(self, oid):
        self.calls.append(("cancel", oid))

    def stop(self, pid, price):
        self.calls.append(("stop", pid, price))
        if not self.sl_ok:
            raise OrderError("CoinDCX refused: HTTP 422 bad stop")
        self.sl = float(price)

    def target(self, pid, price):
        self.calls.append(("target", pid, price))

    def exit(self, pid):
        self.calls.append(("exit", pid))

    def trail(self, o, pos, sl):
        self.calls.append(("trail", o["signal"]["key"], str(pos.get("id")), sl))

    def table(self):
        return {k: getattr(self, k) for k in ("positions", "orders", "send", "cancel", "stop", "target", "exit", "trail")}


def executor(tmp_path, ex, d=None, kill_path=None):
    f = lambda m, p, w, now, **k: facts(price=Decimal("3579.10"))  # noqa: E731
    return Executor(Fixed(d or doc()), ex.table(), f, intents=Log(tmp_path / "intents.jsonl"),
                    kill_path=kill_path or tmp_path / "STOP", locks=tmp_path / "locks", sleep=lambda s: None)


def test_the_entry_body_is_checked_again_before_signing():
    b = entry.entry_body(ORDER, "0.05", 5)["order"]
    assert b == {"side": "buy", "pair": PAIR, "order_type": "market_order", "total_quantity": 0.01, "leverage": 5.0,
                 "notification": "no_notification", "margin_currency_short_name": "USDT"}
    for bad, why in (({**ORDER, "total_quantity": "0.06"}, "above the max"), ({**ORDER, "side": "x"}, "unknown side"),
                     ({**ORDER, "order_type": "stop_market"}, "unknown side"), ({**ORDER, "total_quantity": "0"}, "above 0")):
        with pytest.raises(OrderError, match=why):
            entry.entry_body(bad, "0.05", 5)
    with pytest.raises(OrderError, match="leverage"):
        entry.entry_body(ORDER, "0.05", None)
    lim = entry.entry_body({**ORDER, "order_type": "limit_order", "price": "3578.91", "time_in_force": "good_till_cancel"}, "0.05", 5)
    assert lim["order"]["price"] == 3578.91 and lim["order"]["time_in_force"] == "good_till_cancel"


def test_place_market_entry_then_sl_seen_then_target(tmp_path):
    ex = Ex()
    out = executor(tmp_path, ex).place(offer(), NOW + 30_000)
    assert out["state"] == "placed" and out["sl_seen"] == "3570.84" and "target 3595" in out["note"]
    assert [c[0] for c in ex.calls] == ["send", "stop", "target"]
    states = [r["state"] for r in Log(tmp_path / "intents.jsonl").rows]
    assert states == ["sending", "sent", "filled", "protected", "target"], "the intent is written before the send"


def test_refused_sl_exits_at_once(tmp_path):
    ex = Ex(sl_ok=False)
    out = executor(tmp_path, ex).place(offer(), NOW + 30_000)
    assert out["state"] == "failed" and "EXITED" in out["note"]
    assert [c[0] for c in ex.calls] == ["send", "stop", "exit"]


def test_nothing_is_sent_when_the_book_is_busy_stopped_off_expired_or_sent_before(tmp_path):
    for ex, why in ((Ex(busy=True), "position is already open"), (Ex(open_order=True), "order is already open")):
        out = executor(tmp_path, ex).place(offer(), NOW + 30_000)
        assert out["state"] == "refused" and why in out["note"] and ex.calls == []
    ex = Ex()
    assert "OFF" in executor(tmp_path, ex, d=doc(master="off")).place(offer(), NOW)["note"]
    assert "no longer One-click" in executor(tmp_path, ex, d=doc(usdt="off")).place(offer(), NOW)["note"]
    assert executor(tmp_path, ex).place(offer(), NOW + 121_000)["state"] == "expired"
    (tmp_path / "STOP").write_text(json.dumps({"by": "telegram"}))
    assert "STOPPED" in executor(tmp_path, ex).place(offer(), NOW)["note"]
    (tmp_path / "STOP").unlink()
    assert ex.calls == []
    e = executor(tmp_path, ex)
    assert e.place(offer(), NOW)["state"] == "placed"
    again = e.place(offer(), NOW)
    assert again["state"] == "refused" and "never sent twice" in again["note"]
    assert [c[0] for c in ex.calls].count("send") == 1


def test_checks_run_again_at_the_live_price(tmp_path):
    ex = Ex()
    late = lambda m, p, w, now, **k: facts(price=Decimal("3570"))  # noqa: E731  - below the SL: the stop side fails
    e = Executor(Fixed(doc()), ex.table(), late, intents=Log(tmp_path / "i.jsonl"), kill_path=tmp_path / "STOP",
                 locks=tmp_path / "locks", sleep=lambda s: None)
    out = e.place(offer(), NOW)
    assert out["state"] == "refused" and "stop side" in out["note"] and ex.calls == []
    assert "stop side (price 3570" in out["note"], "the card says the numbers, not only the check's name (owner 9 Dec 2026)"


def test_a_resting_limit_is_protected_when_filled_and_cancelled_at_0530_or_past_the_sl(tmp_path):
    lim = offer(order={**ORDER, "order_type": "limit_order", "price": "3578.91", "time_in_force": "good_till_cancel"},
                signal={**SIG, "entry_type": "limit"})
    ex = Ex()
    e = executor(tmp_path, ex)
    out = e.place(lim, NOW)
    assert out["state"] == "resting" and out["order_id"] == "ord1" and out["cancel_ms"] == next_cancel_ms(NOW)
    assert e.reconcile(out, NOW + 60_000, Decimal("3580")) == out, "not filled, price fine: keep resting"
    ex.filled = True
    done = e.reconcile(out, NOW + 120_000, Decimal("3578"))
    assert done["state"] == "placed" and ("stop", "p1", "3570.84") in ex.calls
    ex2 = Ex()
    e2 = executor(tmp_path / "b", ex2)
    r2 = e2.place({**lim, "id": "x2"}, NOW)
    gone = e2.reconcile(r2, r2["cancel_ms"], Decimal("3580"))
    assert gone["state"] == "cancelled" and "05:30" in gone["note"] and ("cancel", "ord1") in ex2.calls
    ex3 = Ex()
    e3 = executor(tmp_path / "c", ex3)
    r3 = e3.place({**lim, "id": "x3"}, NOW)
    assert e3.reconcile(r3, NOW + 1000, Decimal("3570"))["state"] == "cancelled"


def test_the_pin_in_the_trade_bot_only_approves(tmp_path):
    st = protect_core.load(tmp_path / "protect.json")
    protect_core.set_pin(st, "583917")
    protect_core.save(st, tmp_path / "protect.json")
    offers.save({"abc123": {**offer(), "markup": {"inline_keyboard": [[{"text": "Left", "callback_data": "left|r"}]]}}},
                tmp_path / "offers.json")
    calls = []
    a = approve.Approver(lambda tok, m, p: calls.append((m, p)) or {}, "t", "42", offers_path=tmp_path / "offers.json",
                         approvals=tmp_path / "appr", protect_path=tmp_path / "protect.json", now_ms=lambda: NOW)
    cb = lambda data: {"id": "c", "data": data, "message": {"message_id": 7, "chat": {"id": 42}}}  # noqa: E731
    a.press(cb("ap|abc123"))
    assert any(m == "editMessageReplyMarkup" and "apk|abc123|1" in p["reply_markup"] for m, p in calls)
    for k in "583910":
        a.press(cb(f"apk|abc123|{k}"))
    assert offers.approvals(tmp_path / "appr") == [] and protect_core.load(tmp_path / "protect.json")["wrong"] == 1
    for k in "583917":
        a.press(cb(f"apk|abc123|{k}"))
    got = offers.approvals(tmp_path / "appr")
    assert [x["id"] for x in got] == ["abc123"] and protect_core.load(tmp_path / "protect.json")["wrong"] == 0
    assert "Left" in calls[-1][1]["reply_markup"], "the card's buttons come back"
    other = {"id": "c", "data": "ap|abc123", "message": {"message_id": 7, "chat": {"id": 99}}}
    n = len(calls)
    a.press(other)
    assert len(calls) == n, "another chat is ignored"


def test_runner_offers_a_place_button_and_places_after_the_approval(tmp_path):
    from bots.tradegenome_sentinel.auto.run import Runner, oid
    from bots.tradegenome_sentinel.tests.test_sentinel_auto_dry import REGISTRY, SIG as DSIG, Src
    ex = Ex()
    src = Src([DSIG])
    f = lambda m, p, w, now, **k: facts(price=Decimal("3579.10"))  # noqa: E731
    e = Executor(Fixed(doc()), ex.table(), f, intents=Log(tmp_path / "intents.jsonl"), kill_path=tmp_path / "STOP",
                 locks=tmp_path / "locks", sleep=lambda s: None)
    r = Runner(Fixed(doc()), Log(tmp_path / "log.jsonl"), src, REGISTRY, status_path=tmp_path / "s.json",
               kill_path=tmp_path / "STOP", executor=e, offers_path=tmp_path / "offers.json", approvals_path=tmp_path / "appr")
    rows = r.step(NOW)
    o = offers.load(tmp_path / "offers.json")[oid(rows[0])]
    assert o["state"] == "offered" and o["label"] == "USDT · BUY 0.01" and o["expires_ms"] == NOW + 300_000
    assert ex.calls == [], "nothing is sent without your PIN"
    offers.approve(o["id"], NOW + 5000, tmp_path / "appr")
    r.step(NOW + 5000)
    assert offers.load(tmp_path / "offers.json")[o["id"]]["state"] == "placed"
    assert [c[0] for c in ex.calls] == ["send", "stop", "trail"] and offers.approvals(tmp_path / "appr") == [], "EMA buy trails: its own rule"
    assert src.told[-1] == ("xau", ["USDT"]), "the card is told what happened"


def test_an_offer_nobody_approves_expires(tmp_path):
    from bots.tradegenome_sentinel.auto.run import Runner, oid
    from bots.tradegenome_sentinel.tests.test_sentinel_auto_dry import REGISTRY, SIG as DSIG, Src
    ex = Ex()
    e = Executor(Fixed(doc()), ex.table(), lambda *a, **k: facts(), intents=Log(tmp_path / "i.jsonl"),
                 kill_path=tmp_path / "STOP", locks=tmp_path / "locks")
    r = Runner(Fixed(doc()), Log(tmp_path / "log.jsonl"), Src([DSIG]), REGISTRY, status_path=tmp_path / "s.json",
               kill_path=tmp_path / "STOP", executor=e, offers_path=tmp_path / "offers.json", approvals_path=tmp_path / "appr")
    k = oid(r.step(NOW)[0])
    r.step(NOW + 121_000)  # owner 8 Dec 2026: 5 min, not 2 (two cards at once need two PINs)
    assert offers.load(tmp_path / "offers.json")[k]["state"] == "offered"
    r.step(NOW + 301_000)
    assert offers.load(tmp_path / "offers.json")[k]["state"] == "expired" and ex.calls == []


def test_a_limit_offer_skips_chasing_at_the_pin_even_when_its_signal_lost_the_entry_type(tmp_path):
    """30 Nov live bug: crude FVG Place refused "chasing" — the offer's signal had no entry_type, so the resting limit
    was checked like a market entry. The type now comes from the order itself."""
    sig = {k: v for k, v in SIG.items() if k != "entry_type"}  # as the log stored it before the fix
    lim = offer(order={**ORDER, "order_type": "limit_order", "price": "3600", "time_in_force": "good_till_cancel"},
                signal={**sig, "entry": "3600", "stop": "3590", "target": "3615"})
    ex = Ex()
    far = lambda m, p, w, now, **k: facts(price=Decimal("3640"))  # noqa: E731 - 4R past the entry: a market entry would be chasing
    e = Executor(Fixed(doc()), ex.table(), far, intents=Log(tmp_path / "i.jsonl"), kill_path=tmp_path / "STOP",
                 locks=tmp_path / "locks", sleep=lambda s: None)
    out = e.place(lim, NOW)
    assert out["state"] == "resting", out.get("note")
    assert ex.calls[0][1]["order"]["order_type"] == "limit_order"


def test_a_trailing_strategy_is_followed_by_its_own_trail_not_a_target(tmp_path):
    """Owner 30 Nov: automated = as tested. EMA buy 15M trails (no fixed target): after the SL, the trail job follows
    the strategy's own trail stop (style A · rule) for this setup key."""
    ex = Ex()
    trailing = offer(signal={**SIG, "target": None, "trail": True})
    out = executor(tmp_path, ex).place(trailing, NOW)
    assert out["state"] == "placed" and "own trail" in out["note"]
    assert [c[0] for c in ex.calls] == ["send", "stop", "trail"] and ex.calls[-1] == ("trail", "long|1", "p1", "3570.84")
    assert [r["state"] for r in Log(tmp_path / "intents.jsonl").rows][-1] == "trail"


def test_the_trail_request_carries_style_rule_and_the_setup_key(tmp_path):
    from bots.tradegenome_sentinel.auto.execute import arm_rule_trail
    arm_rule_trail(offer(signal={**SIG, "trail": True}), {"id": "p1", "active_pos": -0.068, "avg_price": 3579.2}, "3570.84",
                   requests=tmp_path / "req.jsonl")
    r = json.loads((tmp_path / "req.jsonl").read_text())
    assert {k: r[k] for k in ("kind", "style", "rule_key", "position", "qty", "sl", "wallet", "market")} == \
        {"kind": "arm", "style": "rule", "rule_key": "long|1", "position": "p1", "qty": "0.068", "sl": "3570.84",
         "wallet": "USDT", "market": "xau"}


def test_trades_today_counts_only_entries_really_sent_not_dry_decisions(tmp_path):
    """Owner 3 Dec 2026: the daily limit counted "would send" lines and blocked later setups ("trades today, all")."""
    from bots.tradegenome_sentinel.auto.run import Runner
    from bots.tradegenome_sentinel.tests.test_sentinel_auto_dry import REGISTRY, Src
    e = executor(tmp_path, Ex())
    r = Runner(Fixed(doc()), Log(tmp_path / "log.jsonl"), Src([]), REGISTRY, status_path=tmp_path / "s.json",
               kill_path=tmp_path / "STOP", executor=e, offers_path=tmp_path / "offers.json", approvals_path=tmp_path / "appr")
    for i in range(7):
        r.log.write({"key": f"k{i}", "at_ms": NOW, "strategy": "ema-buy-15m", "outcome": "would_send"})
    assert r._counts("ema-buy-15m", NOW) == (0, 0), "dry decisions are not trades"
    e.place(offer(), NOW)
    assert r._counts("ema-buy-15m", NOW) == (1, 1)


def test_the_card_worker_tells_cards_off_the_decision_path(tmp_path):
    import time as _t

    from bots.tradegenome_sentinel.auto.run import Runner
    from bots.tradegenome_sentinel.tests.test_sentinel_auto_dry import REGISTRY, SIG as DSIG, Src

    class Slow(Src):
        def tell(self, market, rows, offers=None):
            _t.sleep(0.3)  # Telegram being slow
            return super().tell(market, rows, offers)
    src = Slow([DSIG])
    r = Runner(Fixed(doc()), Log(tmp_path / "log.jsonl"), src, REGISTRY, status_path=tmp_path / "s.json", kill_path=tmp_path / "STOP")
    r.start_card_worker()
    t0 = _t.monotonic()
    rows = r.step(NOW)
    assert rows and _t.monotonic() - t0 < 0.25, "the decision does not wait for Telegram"
    for _ in range(40):
        if getattr(src, "told", None):
            break
        _t.sleep(0.05)
    assert src.told == [("xau", ["USDT"])]


def _pin_setup(tmp_path, api):
    st = protect_core.load(tmp_path / "protect.json")
    protect_core.set_pin(st, "583917")
    protect_core.save(st, tmp_path / "protect.json")
    offers.save({"abc123": {**offer(), "markup": {"inline_keyboard": [[{"text": "Left", "callback_data": "left|r"}]]}}},
                tmp_path / "offers.json")
    return approve.Approver(api, "t", "42", offers_path=tmp_path / "offers.json", approvals=tmp_path / "appr",
                            protect_path=tmp_path / "protect.json", now_ms=lambda: NOW)


def test_a_failed_note_never_loses_a_pin_key(tmp_path):
    """7 Dec 2026: Telegram answered 'connection reset' / 400 to some PIN keys; the keys must still count."""
    calls = []

    def api(tok, m, p):
        calls.append(m)
        if m == "answerCallbackQuery":
            raise OSError("connection reset")
        return {}
    a = _pin_setup(tmp_path, api)
    cb = lambda data: {"id": "c", "data": data, "message": {"message_id": 7, "chat": {"id": 42}}}  # noqa: E731
    a.press(cb("ap|abc123"))
    assert "editMessageReplyMarkup" in calls, "the keypad shows even when the note failed"
    for k in "583917":
        a.press(cb(f"apk|abc123|{k}"))
    assert [x["id"] for x in offers.approvals(tmp_path / "appr")] == ["abc123"]


def test_keys_after_a_listener_restart_still_count(tmp_path):
    a = _pin_setup(tmp_path, lambda *x: {})
    cb = lambda data: {"id": "c", "data": data, "message": {"message_id": 7, "chat": {"id": 42}}}  # noqa: E731
    for k in "583917":  # the keypad was opened by the listener before it restarted
        a.press(cb(f"apk|abc123|{k}"))
    assert [x["id"] for x in offers.approvals(tmp_path / "appr")] == ["abc123"]


def test_the_pin_as_one_message_approves_and_is_deleted(tmp_path):
    calls = []
    a = _pin_setup(tmp_path, lambda tok, m, p: calls.append((m, p)) or {})
    msg = lambda text, mid=50: {"message_id": mid, "text": text, "chat": {"id": 42}}  # noqa: E731
    assert a.typed_pin(msg("583917")) is False, "no keypad open: not for the Place flow"
    a.press({"id": "c", "data": "ap|abc123", "message": {"message_id": 7, "chat": {"id": 42}}})
    assert a.typed_pin(msg("hello")) is False
    assert a.typed_pin(msg("583910")) is True
    assert offers.approvals(tmp_path / "appr") == [] and protect_core.load(tmp_path / "protect.json")["wrong"] == 1
    assert a.typed_pin(msg("583917", 51)) is True
    assert [x["id"] for x in offers.approvals(tmp_path / "appr")] == ["abc123"]
    assert protect_core.load(tmp_path / "protect.json")["wrong"] == 0
    assert ("deleteMessage", {"chat_id": "42", "message_id": "51"}) in calls
    assert any(m == "editMessageReplyMarkup" and p["message_id"] == "7" and "Left" in p["reply_markup"] for m, p in calls)


def test_an_expired_limit_offer_names_its_own_window():
    from bots.tradegenome_sentinel.auto import card
    row = {"wallet": "INR", "signal": {"side": "long"}, "order": {"order": {}}}
    o = {"state": "expired", "created_ms": NOW, "expires_ms": NOW + 30 * 60_000}
    assert "30 min" in card.line(row, o)


def test_after_a_right_pin_other_cards_need_place_and_confirm_for_5_min(tmp_path):
    """Owner 8 Dec 2026 ("A"): two cards at once; one PIN, then ▶ Place + ✅ Confirm (two buttons: no stray-tap trade)."""
    now = [NOW]
    calls = []
    a = _pin_setup(tmp_path, lambda tok, m, p: calls.append((m, p)) or {})
    a.now_ms = lambda: now[0]
    allo = offers.load(tmp_path / "offers.json")
    allo["def456"] = {**allo["abc123"], "id": "def456"}
    allo["ghi789"] = {**allo["abc123"], "id": "ghi789", "expires_ms": NOW + 20 * 60_000}
    offers.save(allo, tmp_path / "offers.json")
    cb = lambda data: {"id": "c", "data": data, "message": {"message_id": 7, "chat": {"id": 42}}}  # noqa: E731
    ids = lambda: [x["id"] for x in offers.approvals(tmp_path / "appr")]  # noqa: E731
    a.press(cb("ap|def456"))
    assert "apk|def456|1" in calls[-1][1]["reply_markup"], "no PIN given yet: the keypad"
    a.press(cb("apx|def456"))
    for k in "583917":
        a.press(cb(f"apk|abc123|{k}"))
    assert ids() == ["abc123"]
    a.press(cb("ap|def456"))
    assert ids() == ["abc123"], "one tap never places"
    assert "apc|def456" in calls[-1][1]["reply_markup"] and "Cancel" in calls[-1][1]["reply_markup"]
    a.press(cb("apc|def456"))
    assert ids() == ["abc123", "def456"]
    a.press(cb("apc|ghi789"))
    assert ids() == ["abc123", "def456"], "a Confirm without its own ▶ Place does nothing"
    a.press(cb("ap|ghi789"))
    now[0] = NOW + 5 * 60_000 + 1
    a.press(cb("apc|ghi789"))
    assert ids() == ["abc123", "def456"] and "apk|ghi789|1" in calls[-1][1]["reply_markup"], "5 min over: the PIN again"


def test_a_wrong_pin_ends_the_5_min(tmp_path):
    a = _pin_setup(tmp_path, lambda *x: {})
    cb = lambda data: {"id": "c", "data": data, "message": {"message_id": 7, "chat": {"id": 42}}}  # noqa: E731
    allo = offers.load(tmp_path / "offers.json")
    allo["def456"] = {**allo["abc123"], "id": "def456"}
    offers.save(allo, tmp_path / "offers.json")
    for k in "583917":
        a.press(cb(f"apk|abc123|{k}"))
    for k in "111111":
        a.press(cb(f"apk|def456|{k}"))
    a.press(cb("ap|def456"))
    a.press(cb("apc|def456"))
    assert [x["id"] for x in offers.approvals(tmp_path / "appr")] == ["abc123"]


def test_explain_gives_every_failed_check_its_numbers():
    from bots.tradegenome_sentinel.auto import gates as G
    gl = [G.Gate("chasing", False, "hard", "price 3800.93 is +6.46 past the entry (limit 4.467)"),
          G.Gate("spread", True, "hard", "0.01"), G.Gate("news", False, "hard", "")]
    assert G.explain(gl, ["chasing", "news"]) == "chasing (price 3800.93 is +6.46 past the entry (limit 4.467)), news"
    v = G.verdict(gl, "one_click")
    assert v["failed"] == ["chasing", "news"] and v["failed_why"].startswith("chasing (price 3800.93")
