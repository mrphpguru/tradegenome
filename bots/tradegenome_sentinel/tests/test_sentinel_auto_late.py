"""↻ Take it late (doc 109, owner 10 Dec 2026): a missed One-click setup is offered again only while the strategy's own
trade is still open, price short of its SL and target, within the panel's chase limit; sized from the live price;
one late chance per setup and wallet; checked again at the PIN. Every exchange call is a fake."""
from decimal import Decimal

from bots.tradegenome_sentinel.auto import approve, card, offers
from bots.tradegenome_sentinel.auto import gates as G
from bots.tradegenome_sentinel.auto.execute import Executor
from bots.tradegenome_sentinel.auto.log import Log
from bots.tradegenome_sentinel.auto.run import LATE, Runner, oid
from bots.tradegenome_sentinel.protect import core as protect_core
from bots.tradegenome_sentinel.tests.test_sentinel_auto_dry import (
    NOW,
    REGISTRY,
    SIG,
    Fixed,
    Src,
    doc,
    facts,
)
from bots.tradegenome_sentinel.tests.test_sentinel_auto_place import Ex

OPEN = {**SIG, "status": "open", "stop_now": SIG["stop"]}  # entry 3578.91 · SL 3570.84 · R 8.07 · 0.3 R = 2.42


class LiveSrc(Src):
    def __init__(self, sigs, price="3580.00"):
        super().__init__(sigs, facts(price=Decimal(price)))
        self.p, self.said = Decimal(price), []

    def price(self, pair):
        return self.p

    def facts(self, market, pair, wallet, now_ms, strategy=None):
        return G.Facts(**{**self.f.__dict__, "now_ms": now_ms, "price": self.p})

    def say(self, market, engine, key, text):
        self.said.append(text)


def world(tmp_path, src):
    ex = Ex()
    e = Executor(Fixed(doc()), ex.table(), lambda m, p, w, now, **k: src.facts(m, p, w, now), intents=Log(tmp_path / "i.jsonl"),
                 kill_path=tmp_path / "STOP", locks=tmp_path / "locks", sleep=lambda s: None)
    r = Runner(Fixed(doc()), Log(tmp_path / "log.jsonl"), src, REGISTRY, status_path=tmp_path / "s.json",
               kill_path=tmp_path / "STOP", executor=e, offers_path=tmp_path / "offers.json", approvals_path=tmp_path / "appr")
    return r, ex


def missed(tmp_path, src):
    """The setup's ▶ Place was offered and expired unused."""
    r, ex = world(tmp_path, src)
    first = r.step(NOW)[0]
    r.step(NOW + 301_000)
    assert offers.load(tmp_path / "offers.json")[oid(first)]["state"] == "expired"
    return r, ex, first


def late_offer(tmp_path):
    return next((o for o in offers.load(tmp_path / "offers.json").values() if o["key"].endswith(LATE)), None)


def test_still_live_needs_the_strategys_open_trade_and_price_short_of_sl_target_and_exit():
    ok = G.still_live(OPEN, Decimal(3580), NOW)
    assert ok.ok
    assert not G.still_live({**OPEN, "status": "waiting"}, Decimal(3580), NOW).ok
    assert not G.still_live({**OPEN, "status": "win"}, Decimal(3580), NOW).ok
    assert not G.still_live(OPEN, Decimal("3570.00"), NOW).ok, "past the SL"
    assert not G.still_live({**OPEN, "target": "3586", "trail": False}, Decimal(3587), NOW).ok, "target reached"
    assert G.still_live({**OPEN, "target": "3586", "trail": True}, Decimal(3587), NOW).ok, "a trailing rule has no target"
    assert not G.still_live({**OPEN, "exit_at_ms": NOW - 1}, Decimal(3580), NOW).ok, "past its own time exit"
    assert not G.still_live(OPEN, None, NOW).ok


def test_a_missed_setup_is_offered_again_late_sized_from_the_live_price_and_placed_after_the_pin(tmp_path):
    src = LiveSrc([OPEN])
    r, ex, _ = missed(tmp_path, src)
    offers.ask_late("xau", "emabuy", OPEN["key"], NOW + 400_000, tmp_path / "late")
    rows = r.step(NOW + 400_000)
    assert rows == [], "a late decision is not a new signal"
    o = late_offer(tmp_path)
    assert o and o["state"] == "offered" and o["expires_ms"] == NOW + 400_000 + offers.MARKET_EXPIRE_MS
    row = next(x for x in r.log.rows if x["key"].endswith(LATE))
    assert row["late"]["price"] == "3580.00" and row["late"]["min"] == (400_000 + 36_000) // 60_000
    assert row["signal"]["entry"] == SIG["entry"], "the record keeps the strategy's entry; the size uses the live price"
    assert offers.late_asks(tmp_path / "late") == [], "each ask is acted on once"
    assert ex.calls == [], "nothing is sent without your PIN"
    offers.approve(o["id"], NOW + 410_000, tmp_path / "appr")
    r.step(NOW + 410_000)
    assert offers.load(tmp_path / "offers.json")[o["id"]]["state"] == "placed"
    assert [c[0] for c in ex.calls] == ["send", "stop", "trail"]
    offers.ask_late("xau", "emabuy", OPEN["key"], NOW + 420_000, tmp_path / "late")
    r.step(NOW + 420_000)
    assert "already taken" in src.said[-1] and len([x for x in r.log.rows if x["key"].endswith(LATE)]) == 1


def test_no_late_offer_once_the_strategys_trade_closed_but_no_chase_limit_for_a_late_take(tmp_path):
    src = LiveSrc([{**OPEN, "status": "loss"}])
    r, _ = world(tmp_path, src)
    offers.ask_late("xau", "emabuy", OPEN["key"], NOW, tmp_path / "late")
    r.step(NOW)
    assert late_offer(tmp_path) is None
    row = next(x for x in r.log.rows if x["key"].endswith(LATE))
    assert row["outcome"] == "skip" and "setup still live" in row["why"]
    src2 = LiveSrc([OPEN], price="3585.00")  # 0.75 R past the entry: owner 10 Dec, the trader's call
    r2, _ = world(tmp_path / "b", src2)
    offers.ask_late("xau", "emabuy", OPEN["key"], NOW, tmp_path / "b" / "late")
    r2.step(NOW)
    o = late_offer(tmp_path / "b")
    assert o and o["state"] == "offered"
    assert "+6.09 from the entry 3578.91" in o["late_note"] and "SL 3570.84 hit" in o["late_note"]


def test_one_late_chance_and_never_while_the_first_place_is_open(tmp_path):
    src = LiveSrc([OPEN])
    r, _ = world(tmp_path, src)
    r.step(NOW)  # ▶ Place still open
    offers.ask_late("xau", "emabuy", OPEN["key"], NOW + 10_000, tmp_path / "late")
    r.step(NOW + 10_000)
    assert "still open" in src.said[-1] and late_offer(tmp_path) is None
    r.step(NOW + 301_000)
    offers.ask_late("xau", "emabuy", OPEN["key"], NOW + 310_000, tmp_path / "late")
    r.step(NOW + 310_000)
    assert late_offer(tmp_path)["state"] == "offered"
    r.step(NOW + 310_000 + offers.MARKET_EXPIRE_MS + 1_000)
    offers.ask_late("xau", "emabuy", OPEN["key"], NOW + 700_000, tmp_path / "late")
    r.step(NOW + 700_000)
    assert "already had its late chance" in src.said[-1]


def test_at_the_pin_a_moved_sl_or_a_closed_trade_refuses_the_late_place(tmp_path):
    src = LiveSrc([OPEN])
    r, ex, _ = missed(tmp_path, src)
    offers.ask_late("xau", "emabuy", OPEN["key"], NOW + 400_000, tmp_path / "late")
    r.step(NOW + 400_000)
    o = late_offer(tmp_path)
    src.sigs = [{**OPEN, "stop_now": "3578.91"}]  # the strategy moved its SL to the entry meanwhile
    offers.approve(o["id"], NOW + 410_000, tmp_path / "appr")
    r.step(NOW + 410_000)
    got = offers.load(tmp_path / "offers.json")[o["id"]]
    assert got["state"] == "refused" and "moved its SL" in got["note"] and ex.calls == []


def test_the_stop_file_blocks_a_late_ask(tmp_path):
    from bots.tradegenome_sentinel.auto import kill
    src = LiveSrc([OPEN])
    r, _, _ = missed(tmp_path, src)
    kill.stop("test", path=tmp_path / "STOP")
    offers.ask_late("xau", "emabuy", OPEN["key"], NOW + 400_000, tmp_path / "late")
    r.step(NOW + 400_000)
    assert "STOPPED" in src.said[-1] and late_offer(tmp_path) is None


def test_the_card_shows_take_it_late_only_after_an_unused_market_place_expired():
    row = {"hash": "a" * 64, "wallet": "USDT", "order": {"order": {"time_in_force": None}}, "signal": SIG}
    assert card.late_button([row], {"aaaaaaaaaaaa": {"state": "offered"}}, "emabuy-1") == []
    kb = card.late_button([row], {"aaaaaaaaaaaa": {"state": "expired"}}, "emabuy-1")
    assert kb[0][0]["callback_data"] == "lt|emabuy-1"
    assert card.late_button([row, {**row, "hash": "b" * 64, "late": {"min": 7}}], {"aaaaaaaaaaaa": {"state": "expired"}}, "x") == []
    limit = {**row, "order": {"order": {"time_in_force": "good_till_cancel"}}}
    assert card.late_button([limit], {"aaaaaaaaaaaa": {"state": "expired"}}, "x") == []
    late = {**row, "late": {"min": 7, "r": "0.13", "price": "3580.00"}, "outcome": "would_send",
            "order": {"order": {"total_quantity": "0.01", "order_type": "market_order"}}, "size": {}}
    assert card.line(late).startswith("↻ LATE 7 min · price 3580.00 is +1.09 pts (0.13 R) from the entry 3578.91 · ")


def test_the_trade_bot_only_asks_from_a_tap_or_a_take_reply(tmp_path):
    calls = []
    a = approve.Approver(lambda t, m, p: calls.append((m, p)) or {"ok": True}, "t", "42", offers_path=tmp_path / "offers.json",
                         approvals=tmp_path / "appr", now_ms=lambda: NOW, late_root=tmp_path / "late")
    row = {"id": "emabuy-1", "kind": "emabuy", "emabuy_key": OPEN["key"]}
    assert "Checking" in a.ask_late("xau", row)
    assert offers.late_asks(tmp_path / "late")[0]["key"] == OPEN["key"]
    assert offers.approvals(tmp_path / "appr") == [], "an ask is never an approval"
    for t in ("take", "Take now", "take trade now", "take it late", "TAKE IT!"):
        assert approve.TAKE_RE.match(t), t
    for t in ("take profit at 3590", "I would not take it", "taken"):
        assert not approve.TAKE_RE.match(t), t


def test_a_hand_entry_more_than_the_chase_limit_late_gets_no_place_sl_match():
    c = {"side": "long", "entry": "100", "stop": "90", "at_ms": NOW - 60_000}
    lot = {"side": "long", "opened_ms": NOW}
    assert protect_core.match({**lot, "entry": "102.5"}, [c]), "0.25 R late: matched"
    assert protect_core.match({**lot, "entry": "104"}, [c]) is None, "0.4 R late: owner D4, no match"
    assert protect_core.match({**lot, "entry": "95"}, [c]), "a better entry within 1 R still matches"


def test_at_the_pin_the_size_is_cut_when_price_ran_further_from_the_sl_never_refused(tmp_path):
    from bots.tradegenome_sentinel.auto.execute import late_resize
    o = {"key": "k|late", "late": {"price": "3572.00"}, "signal": OPEN, "order": {"total_quantity": "0.08"}}
    got, why = late_resize(o, Decimal("3580.00"), {"quantity_increment": "0.001", "min_quantity": "0.001"})
    assert why is None and got["order"]["total_quantity"] == "0.01"  # 0.08 × 1.16 / 9.16 = 0.0101 → 0.010
    assert "size cut 0.08 → 0.01" in got["resized"]
    same, _ = late_resize(o, Decimal("3571.50"), {"quantity_increment": "0.001"})
    assert same["order"]["total_quantity"] == "0.08", "closer to the SL: never raised"
    _, why = late_resize({**o, "order": {"total_quantity": "0.001"}}, Decimal("3580.00"), {"quantity_increment": "0.001", "min_quantity": "0.001"})
    assert "below the minimum lot" in why
