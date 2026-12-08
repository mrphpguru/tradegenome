"""Crash safety (99_AUTO_TRADE_EXECUTION.md §4–5): the single-runner lease and the reconciler that finishes what a
crash left half done, from what CoinDCX shows. Every exchange call is a fake."""
from decimal import Decimal

from bots.tradegenome_sentinel.auto.execute import Executor
from bots.tradegenome_sentinel.auto.lease import Lease
from bots.tradegenome_sentinel.auto.log import Log
from bots.tradegenome_sentinel.tests.test_sentinel_auto_dry import NOW, Fixed, doc, facts
from bots.tradegenome_sentinel.tests.test_sentinel_auto_place import ORDER, PAIR, SIG, Ex, offer

LIMIT = {**ORDER, "order_type": "limit_order", "price": "3578.91", "time_in_force": "good_till_cancel"}


def ex_(tmp_path, ex, held=True):
    return Executor(Fixed(doc()), ex.table(), lambda *a, **k: facts(price=Decimal("3579.10")), intents=Log(tmp_path / "i.jsonl"),
                    kill_path=tmp_path / "STOP", locks=tmp_path / "locks", sleep=lambda s: None,
                    lease=lambda: (held, None if held else "this machine (home) does not hold the auto trade lease (held by t40)"))


def crash_after(e, o, *states, at=NOW, **kw):
    """The intent lines a crashed pass left behind."""
    for s in states:
        e.intents.write({"id": o["id"], "state": s, "market": o["market"], "wallet": o["wallet"], "strategy": o["strategy"],
                         "at_ms": at, **kw})


# ---- the lease ----------------------------------------------------------------------------------------------------------

def test_the_lease_holds_only_with_a_fresh_yes_from_tradegenome():
    t, answers = [0.0], []
    lease = Lease(ticket=lambda m, p, b: answers.pop(0), host="t40", clock=lambda: t[0])
    answers.append((200, {"held": True, "holder": "t40"}))
    lease.beat()
    assert lease.held() == (True, None)
    t[0] = 5
    lease.beat()  # not asked again before 10 s
    assert answers == [] and lease.held()[0]
    t[0] = 31
    assert lease.held()[0] is False, "no fresh yes for 30 s: not held"
    answers.append((200, {"held": False, "holder": "t40"}))
    lease.host = "home"
    lease.beat()
    assert lease.held() == (False, "this machine (home) does not hold the auto trade lease (held by t40)")
    t[0] = 50
    answers.append((200, {"held": False, "holder": None}))
    lease.beat()
    assert "php artisan auto-trade:lease home" in lease.held()[1]
    t[0] = 70
    answers.append((502, {"message": "journal not reachable"}))
    lease.beat()
    assert lease.held() == (False, "the lease could not be checked (journal not reachable)")


def test_without_the_lease_nothing_is_sent_and_nothing_is_repaired(tmp_path):
    ex = Ex()
    e = ex_(tmp_path, ex, held=False)
    out = e.place(offer(), NOW)
    assert out["state"] == "refused" and "does not hold the auto trade lease" in out["note"] and ex.calls == []
    crash_after(e, offer(), "sending")
    ex.filled = True
    assert e.repair(offer(), NOW + 90_000) == offer() and ex.calls == []


# ---- the reconciler -------------------------------------------------------------------------------------------------------

def test_a_crash_after_the_send_with_a_fill_gets_its_sl_now(tmp_path):
    ex = Ex()
    e = ex_(tmp_path, ex)
    crash_after(e, offer(), "sending", "sent", order_id="ord1")
    ex.filled = True  # the market entry filled while the job was down
    out = e.repair(offer(), NOW + 5000)
    assert out["state"] == "placed" and out["sl_seen"] == "3570.84" and ("stop", "p1", "3570.84") in ex.calls
    assert not [c for c in ex.calls if c[0] == "send"], "never sent again"


def test_a_crash_after_the_send_with_nothing_on_coindcx_is_lost_after_60_s(tmp_path):
    ex = Ex()
    e = ex_(tmp_path, ex)
    crash_after(e, offer(), "sending")
    assert e.repair(offer(), NOW + 30_000) == offer(), "an answer can still come"
    out = e.repair(offer(), NOW + 61_000)
    assert out["state"] == "failed" and "no position or order" in out["note"] and ex.calls == []
    assert e.states(offer()["id"])[-1]["state"] == "lost"
    assert e.place(offer(), NOW + 62_000)["state"] == "refused", "never sent again"


def test_a_crash_while_a_limit_was_sent_finds_it_resting(tmp_path):
    ex = Ex()
    ex.orders = lambda: [{"id": "ord7", "pair": PAIR, "margin_currency_short_name": "USDT", "order_type": "limit_order", "side": "buy"}]
    lim = offer(order=LIMIT, signal={**SIG, "entry_type": "limit"})
    e = ex_(tmp_path, ex)
    crash_after(e, lim, "sending")
    out = e.repair(lim, NOW + 2000)
    assert out["state"] == "resting" and out["order_id"] == "ord7" and e.states(lim["id"])[-1]["state"] == "sent"


def test_a_fill_without_an_sl_gets_it_or_is_exited(tmp_path):
    ex = Ex()
    e = ex_(tmp_path, ex)
    crash_after(e, offer(), "sending", "sent", "filled", order_id="ord1")
    ex.filled = True
    assert e.repair(offer(), NOW)["state"] == "placed"
    ex2 = Ex(sl_ok=False)
    e2 = ex_(tmp_path / "b", ex2)
    crash_after(e2, offer(), "sending", "sent", "filled")
    ex2.filled = True
    out = e2.repair(offer(), NOW)
    assert out["state"] == "failed" and "EXITED" in out["note"] and ("exit", "p1") in ex2.calls


def test_a_placed_trade_is_watched_its_sl_put_back_and_closed_when_gone(tmp_path):
    ex = Ex()
    e = ex_(tmp_path, ex)
    placed = offer(state="placed", note="SL 3570.84 on CoinDCX")
    crash_after(e, placed, "sending", "sent", "filled", "protected", sl="3570.84")
    ex.filled, ex.sl = True, 3570.84
    assert e.repair(placed, NOW) == placed and ex.calls == [], "SL there: nothing to do"
    ex.sl = None  # someone removed the SL in the app
    out = e.repair(placed, NOW)
    assert "SL 3570.84 put back" in out["note"] and ("stop", "p1", "3570.84") in ex.calls
    ex.filled = False  # SL or target hit
    gone = e.repair(out, NOW + 60_000)
    assert gone["state"] == "closed" and e.states(placed["id"])[-1]["state"] == "closed"
    assert e.repair(gone, NOW + 90_000) == gone, "a closed trade is done"


def test_approvals_wait_until_a_clean_reconcile(tmp_path):
    from bots.tradegenome_sentinel.auto import offers
    from bots.tradegenome_sentinel.auto.run import Runner
    from bots.tradegenome_sentinel.tests.test_sentinel_auto_dry import REGISTRY, Src
    ex = Ex()
    e = ex_(tmp_path, ex)
    r = Runner(Fixed(doc()), Log(tmp_path / "log.jsonl"), Src([]), REGISTRY, status_path=tmp_path / "s.json",
               kill_path=tmp_path / "STOP", executor=e, offers_path=tmp_path / "offers.json", approvals_path=tmp_path / "appr")
    offers.save({"abc123": offer()}, tmp_path / "offers.json")
    offers.approve("abc123", NOW, tmp_path / "appr")
    crash_after(e, offer(id="zz"), "sending")
    offers.save({"abc123": offer(), "zz": offer(id="zz")}, tmp_path / "offers.json")
    e.ex["orders"] = lambda: (_ for _ in ()).throw(RuntimeError("down"))  # CoinDCX unreadable: the reconcile cannot finish
    e.states = lambda k: (_ for _ in ()).throw(RuntimeError("down")) if k == "zz" else []
    r.step(NOW)
    assert not r.reconciled and len(offers.approvals(tmp_path / "appr")) == 1 and ex.calls == [], "the approval waits"


def test_a_clock_exit_closes_the_placed_trade_at_its_time(tmp_path):
    """Asia box breakout (doc 105 §4): the signal's exit_at_ms closes the position (full exit) once, as tested."""
    ex = Ex()
    e = ex_(tmp_path, ex)
    at = NOW + 3_600_000
    placed = offer(state="placed", note="SL 3570.84 on CoinDCX", signal={**SIG, "exit_at_ms": at})
    crash_after(e, placed, "sending", "sent", "filled", "protected", sl="3570.84")
    ex.filled, ex.sl = True, 3570.84
    assert e.repair(placed, at - 15_000) == placed and ex.calls == [], "before the time: nothing"
    out = e.repair(placed, at + 5_000)
    assert out["state"] == "closed" and "time exit" in out["note"] and ("exit", "p1") in ex.calls
    assert e.states(placed["id"])[-1]["state"] == "time_exit"
    assert e.repair(out, at + 30_000) == out, "done: never twice"


def test_a_clock_exit_is_left_to_you_while_stopped_and_retried_on_failure(tmp_path):
    from bots.tradegenome_sentinel.auto import kill
    ex = Ex()
    e = ex_(tmp_path, ex)
    at = NOW
    placed = offer(state="placed", note="SL 3570.84 on CoinDCX", signal={**SIG, "exit_at_ms": at})
    crash_after(e, placed, "sending", "sent", "filled", "protected", sl="3570.84")
    ex.filled, ex.sl = True, 3570.84
    kill.stop("test", path=tmp_path / "STOP")
    out = e.repair(placed, at + 1_000)
    assert out["state"] == "placed" and "STOPPED" in out["note"] and not any(c[0] == "exit" for c in ex.calls)
    kill.start(tmp_path / "STOP")
    e.ex["exit"] = lambda pid: (_ for _ in ()).throw(RuntimeError("502"))
    for _ in range(3):
        out = e.repair(out, at + 20_000)
    assert out["state"] == "placed" and "time exit FAILED 3×" in out["note"]
