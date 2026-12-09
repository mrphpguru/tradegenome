"""Auto trade build step 1, DRY only (99_AUTO_TRADE_EXECUTION.md): settings read fail closed, the hash-chained log, every
gate, the coach's sizing with the panel's numbers, the exact order body, and one log line per signal × One-click cell.
Nothing here can send an order: no test needs or sees a key."""
import hashlib
import json
from decimal import Decimal

from bots.tradegenome_sentinel.auto import gates as G
from bots.tradegenome_sentinel.auto import settings as S
from bots.tradegenome_sentinel.auto.log import Log, check, read
from bots.tradegenome_sentinel.auto.run import Runner, day_start_ms
from bots.tradegenome_sentinel.coach.size import Position

NOW = 1795725036000  # 27 Nov 2026 20:30:36 UTC
RULES = {"risk_pct": "0.5", "max_trades_day": "3", "chase_r": "0.3", "chase_level": "hard", "min_rr": "1.5",
         "rr_level": "hard", "news_min": "30", "news_level": "hard", "sessions": ["asia", "london", "new_york"],
         "slippage_r": "0.1", "entry_order": "market", "book_half": "no", "target_r": "0", "stop_atr_level": "soft",
         "bias_level": "soft", "size_method": "risk", "size_qty": "0", "risk_by": "pct", "risk_money": "0",
         "spread_r": "0.1", "open_skip_min": "15", "close_skip_min": "30", "daily_loss_r": "-3", "loss_streak": "hard",
         "weekly_brake_r": "-6", "stop_atr_max": "3"}
ACCOUNT = {"master": "dry", "change_wait": "next_0600", "max_risk_pct": "1", "max_open_risk_pct": "2", "max_leverage": "5",
           "max_open_trades": "3", "max_trades_day": "6", "daily_loss_floor_r": "-5", "max_qty_xau_INR": "0.25",
           "max_qty_xau_USDT": "0.01"}
CEIL = {"xau": {"INR": "0.25", "USDT": "0.05"}}
SIG = {"engine": "emabuy", "key": "long|1795723200000", "at_ms": NOW - 36_000, "side": "long", "entry": "3578.91",
       "stop": "3570.84", "target": None, "trail": True}
REGISTRY = {"strategies": [{"id": "ema-buy-15m", "engine": "emabuy", "entry": "market"},
                           {"id": "old", "engine": "x", "status": "retired", "entry": "market"},
                           {"id": "ng-fvg-choch", "engine": "ngfvg", "entry": "limit"}]}
EXCHANGE = {"quantity_increment": "0.001", "min_quantity": "0.001", "min_notional": "0", "price_increment": "0.01"}


def doc(master="dry", usdt="one_click", inr="off", account=None, cell=None):
    body = {"account": {**ACCOUNT, "master": master, **(account or {})}, "default": RULES,
            "strategies": {"ema-buy-15m": {"name": "EMA buy 15M", "timeframe": "15M", "markets": {"xau": "Gold"},
                                           "rules": RULES, "modes": {"xau": {"INR": inr, "USDT": usdt}},
                                           "cells": {"xau": {"INR": RULES, "USDT": {**RULES, **(cell or {})}}}}},
            "version": 7, "locked_modes": ["auto"], "qty_ceiling": CEIL}
    body["hash"] = hashlib.sha256(json.dumps(body, ensure_ascii=False, separators=(",", ":")).encode()).hexdigest()
    return body


def facts(**kw):
    base = dict(now_ms=NOW, price=Decimal("3579.50"), session="newyork", news=None,
                wallets={"INR": {"balance": "100000", "available": "90000"}, "USDT": {"balance": "500", "available": "450"}},
                rate=Decimal("90"), exchange=EXCHANGE, positions=[], book_busy=False,
                health={"settings_ok": True, "level": "watch"}, since_open_min=120.0, to_close_min=None,
                feed={"fresh": True, "why": None}, spread=Decimal("0.2"),
                coach={"bias": {"15M": None, "1H": "bull"}, "atr15": "6", "atr1": "1.5", "last1_range": "1.2",
                       "last1_ms": NOW - 60_000, "feed_stale": False, "day_r": "0", "losses_in_row": 0, "last_loss_ms": None,
                       "week_r": "1.5"},
                leverage=Decimal("10"), available=Decimal("50000"), open_orders=0, open_positions=0, group_busy=None)
    return G.Facts(**{**base, **kw})


# ---- settings: fail closed ------------------------------------------------------------------------------------------

def test_settings_need_their_hash_and_every_part():
    good = doc()
    assert S.verify(good) is None
    tampered = {**good, "account": {**good["account"], "max_risk_pct": "2"}}
    assert S.verify(tampered) == "the settings' hash does not match"
    assert S.verify("nope") == "not a settings document"
    assert S.mode(good, "ema-buy-15m", "xau", "USDT") == "one_click"
    locked = doc(usdt="auto")
    assert S.mode(locked, "ema-buy-15m", "xau", "USDT") == "off"


def test_only_strategies_with_a_declared_entry_are_ever_acted_on():
    from bots.tradegenome_sentinel.auto.run import engines
    assert engines(REGISTRY) == {"emabuy": ("ema-buy-15m", "market"), "ngfvg": ("ng-fvg-choch", "limit")}


def test_settings_reader_fails_closed_on_errors_and_age():
    t = [0.0]
    answers = [(200, doc()), (502, {}), (200, {**doc(), "hash": "x"})]
    st = S.Settings(ticket=lambda m, p: answers.pop(0), clock=lambda: t[0])
    assert st.get()[0] is not None
    t[0] = 31  # the panel fails: the last good read is still under a minute old
    assert st.get()[0] is not None
    t[0] = 62  # a bad hash and the last good one is now too old
    d_, why = st.get()
    assert d_ is None and why == "the settings' hash does not match"


# ---- the log ---------------------------------------------------------------------------------------------------------

def test_log_is_hash_chained_and_remembers_keys(tmp_path):
    p = tmp_path / "log.jsonl"
    lg = Log(p)
    lg.write({"key": "a", "outcome": "skip"})
    lg.write({"key": "b", "outcome": "would_send"})
    assert check(read(p)) is None and Log(p).seen("a")
    rows = read(p)
    rows[0]["outcome"] = "would_send"  # an edit breaks the chain
    p.write_text("\n".join(json.dumps(r) for r in rows) + "\n")
    assert check(read(p)) == 0


# ---- gates -----------------------------------------------------------------------------------------------------------

def gate(gl, name):
    return next(g for g in gl if g.name == name)


def test_a_clean_signal_passes_and_every_gate_is_wired():
    gl = G.evaluate(SIG, "xau", RULES, ACCOUNT, facts())
    v = G.verdict(gl, "one_click")
    assert v["pass"] and v["failed"] == []
    assert gate(gl, "reward : risk").detail.startswith("n/a")
    assert v["not_wired"] == [], "step 1b: no gate is left unwired"


def test_stale_signal_chasing_and_busy_book_fail_and_the_untested_filters_never_do():
    """Owner 30 Nov: automation runs as tested — session, news, bias, stop × ATR, R:R and open/close minutes from the
    panel never filter an automated trade (n/a); the safety checks still do."""
    f = facts(session="off", news={"name": "US CPI", "at_ms": NOW + 10 * 60_000}, price=Decimal("3582.00"), book_busy=True,
              since_open_min=5.0, coach={**facts().coach, "bias": {"15M": "bear", "1H": "bear"}, "atr15": "1"})
    gl = G.evaluate({**SIG, "at_ms": NOW - 200_000, "trail": False, "target": "3580"}, "xau", RULES, ACCOUNT, f)
    v = G.verdict(gl, "one_click")
    assert set(v["failed"]) == {"signal fresh", "chasing", "book busy", "your hand"}
    for name in ("session", "news", "open / close minutes", "bias", "stop width × ATR", "reward : risk"):
        assert gate(gl, name).ok is None and gate(gl, name).detail.startswith("n/a: automation runs as tested"), name


def test_the_strategys_own_tested_window_decides():
    inside = 1796049000000   # 30 Nov 2026 13:50 UTC = 19:20 IST
    outside = 1796031000000  # 08:50 UTC = 14:20 IST
    for at, ok in ((inside, True), (outside, False)):
        gl = G.evaluate({**SIG, "at_ms": at, "window": "ngfvg_a"}, "xau", RULES, ACCOUNT, facts(now_ms=at + 1000))
        g = gate(gl, "tested window")
        assert g.ok is ok and ("18:00-23:00 IST" in g.detail)
    assert not [x for x in G.evaluate(SIG, "xau", RULES, ACCOUNT, facts()) if x.name == "tested window"], "no window: all day"


def test_stop_side_still_checked():
    gl = G.evaluate({**SIG, "trail": False, "target": "3590.00"}, "xau", RULES, ACCOUNT, facts(price=Decimal("3570.00")))
    assert gate(gl, "stop side").ok is False


def test_soft_warns_in_one_click_but_blocks_in_auto():
    gl = [G.Gate("bias", False, "soft", "against 1H")]
    assert G.verdict(gl, "one_click") == {**G.verdict(gl, "one_click"), "pass": True, "warnings": ["bias"]}
    assert G.verdict(gl, "auto")["pass"] is False


def test_daily_counts_block():
    f = facts(trades_today_cell=3)
    assert gate(G.evaluate(SIG, "xau", RULES, ACCOUNT, f), "trades today, this strategy").ok is False


# ---- size and order --------------------------------------------------------------------------------------------------

def P(rules=None, wallet="USDT", account=None, **f):
    return G.plan(SIG, "xau", wallet, {**RULES, **(rules or {})}, {**ACCOUNT, **(account or {})}, CEIL, facts(**f))


def test_risk_based_uses_the_smaller_risk_and_your_max_quantity():
    # USDT 500 × 0.5 % = 2.5 USDT ÷ 8.07 = 0.309 → capped by your max quantity 0.01 (USDT)
    out = P()
    assert out["qty"] == "0.01" and out["decided_by"] == "your max quantity" and out["risk_pct_used"] == "0.5"
    small = P({"risk_pct": "2"}, account={"max_risk_pct": "0.05", "max_qty_xau_USDT": "1"})
    assert small["risk_pct_used"] == "0.05" and small["qty"] == "0.03"  # 0.25 USDT ÷ 8.07 = 0.0309 → 0.030 (ceiling 0.05)
    assert G.plan(SIG, "xag", "USDT", RULES, ACCOUNT, CEIL, facts())["blocked"].startswith("no max quantity for xag in the USDT")


def test_risk_as_a_fixed_amount():
    out = P({"risk_by": "money", "risk_money": "0.3"}, account={"max_qty_xau_USDT": "1"})  # $0.30 of $500 = 0.06 % → 0.3 ÷ 8.07
    assert out["risk_pct_used"] == "0.06" and out["qty"] == "0.037"


def test_fixed_reduced_when_the_sl_is_far():
    near = P({"size_method": "fixed_capped", "size_qty": "0.1", "risk_pct": "1"}, wallet="INR")
    assert near["qty"] == "0.1" and near["decided_by"] == "fixed size"  # ₹1,000 risk ÷ 90 ÷ 8.07 = 1.37 > 0.1
    far = P({"size_method": "fixed_capped", "size_qty": "0.25", "risk_by": "money", "risk_money": "100"}, wallet="INR")
    assert far["qty"] == "0.137" and far["decided_by"].startswith("reduced from 0.25: the SL is far")  # ₹100 ÷ 90 ÷ 8.07


def test_fixed_is_skipped_never_resized_when_its_risk_is_over_your_max():
    ok = P({"size_method": "fixed", "size_qty": "0.25"}, wallet="INR")  # 0.25 × 8.07 × 90 = ₹181 < 1 % of ₹100,000
    assert ok["qty"] == "0.25" and ok["decided_by"] == "fixed size" and ok["risk_wallet"] == "181.57"
    over = P({"size_method": "fixed", "size_qty": "0.25"}, wallet="INR", account={"max_risk_pct": "0.1"})  # max ₹100
    assert over["qty"] is None and "skipped, never resized" in over["blocked"]
    assert P({"size_method": "fixed", "size_qty": "0.3"}, wallet="INR", account={"max_qty_xau_INR": "0.25"})["blocked"].startswith(
        "fixed size 0.3 is above your max quantity 0.25")


def test_open_risk_from_other_trades_lowers_the_size():
    pos = [Position("xag", "INR", "long", Decimal("10"), Decimal("100"), Decimal("80"))]  # 200 USDT × 90 = 18,000 INR at risk
    out = P(account={"max_qty_xau_USDT": "1"}, positions=pos)
    assert out["qty"] is None and "no room left" in out["blocked"]


def test_order_body_market_by_default_and_ioc_capped():
    m = G.body("market", SIG, "B-XAU_USDT", "USDT", "0.01", RULES, EXCHANGE)["order"]
    assert m["order_type"] == "market_order" and "price" not in m and m["side"] == "buy"
    i = G.body("ioc_limit", SIG, "B-XAU_USDT", "USDT", "0.01", RULES, EXCHANGE)["order"]
    assert i == {**i, "order_type": "limit_order", "time_in_force": "immediate_or_cancel", "price": "3579.71"}  # +0.807 → down
    s = G.body("ioc_limit", {**SIG, "side": "short", "stop": "3587"}, "B-XAU_USDT", "USDT", "0.01", RULES, EXCHANGE)["order"]
    assert s["side"] == "sell" and s["price"] == "3578.11"  # 3578.91 − 0.809 = 3578.101 → up to the tick


# ---- the runner -------------------------------------------------------------------------------------------------------

class Src:
    def __init__(self, sigs, f=None):
        self.sigs, self.f = sigs, f or facts()

    def markets(self):
        return ["xau"]

    def pair(self, market):
        return "B-XAU_USDT"

    def setups(self, market):
        return self.sigs

    def tell(self, market, rows, offers=None):
        self.told = [*getattr(self, "told", []), (market, [r["wallet"] for r in rows])]
        return "told", None, None

    def price(self, pair):
        return None

    def facts(self, market, pair, wallet, now_ms, strategy=None):
        return G.Facts(**{**self.f.__dict__, "now_ms": now_ms})


class Fixed:
    def __init__(self, d_):
        self.d = d_

    def get(self):
        return (self.d, None) if self.d else (None, "the panel did not answer (HTTP 502)")


def test_dry_logs_one_would_send_per_one_click_cell_and_never_twice(tmp_path):
    lg = Log(tmp_path / "log.jsonl")
    r = Runner(Fixed(doc()), lg, Src([SIG]), REGISTRY, status_path=tmp_path / "status.json")
    rows = r.step(NOW)
    assert [(x["wallet"], x["outcome"]) for x in rows] == [("USDT", "would_send")], "INR is Paper: untouched"
    assert rows[0]["order"]["order"]["total_quantity"] == "0.01" and rows[0]["settings_version"] == 7
    assert rows[0]["size"]["method"] == "risk"
    assert r.src.told == [("xau", ["USDT"])], "one message per signal, on its ready card"
    assert r.step(NOW + 5000) == []
    assert r.src.told == [("xau", ["USDT"])], "nothing new, nothing told"
    assert check(read(tmp_path / "log.jsonl")) is None


def test_off_no_settings_live_and_old_signals(tmp_path):
    lg = Log(tmp_path / "log.jsonl")
    assert Runner(Fixed(doc(master="off")), lg, Src([SIG]), REGISTRY, tmp_path / "s.json").step(NOW) == []
    r = Runner(Fixed(None), lg, Src([SIG]), REGISTRY, tmp_path / "s.json")
    assert r.step(NOW) == [] and r.status["master"] == "no settings"
    old = {**SIG, "key": "long|1", "at_ms": NOW - 31 * 60_000}
    live = Runner(Fixed(doc(master="live")), lg, Src([SIG, old]), REGISTRY, tmp_path / "s.json").step(NOW)
    assert [x["outcome"] for x in live] == ["not_sent"] and live[0]["why"] == "LIVE not built yet: nothing sent"


def test_trading_day_starts_0600_ist():
    assert day_start_ms(1795737600000 + 20 * 60_000) == 1795737600000 - 86400000 + 30 * 60_000  # 00:20 UTC → yesterday
    assert day_start_ms(1795737600000 + 40 * 60_000) == 1795737600000 + 30 * 60_000


# ---- STOP (owner 27 Nov: kill auto execution at once, e.g. a stolen phone) ---------------------------------------------

def test_stop_file_blocks_everything_and_only_the_machine_clears_it(tmp_path):
    from bots.tradegenome_sentinel.auto import kill
    k = tmp_path / "STOP"
    lg = Log(tmp_path / "log.jsonl")
    r = Runner(Fixed(doc()), lg, Src([SIG]), REGISTRY, tmp_path / "s.json", kill_path=k)
    kill.stop("telegram", "/stop", path=k)
    assert r.step(NOW) == [] and r.status["master"] == "STOPPED"
    assert lg.rows == [], "nothing planned while stopped, even with master DRY on the panel"
    k.write_text("garbage")  # an unreadable STOP file still stops
    assert kill.stopped(k)["by"] == "unknown" and r.step(NOW) == []
    assert kill.start(k) is True and kill.start(k) is False
    assert [x["outcome"] for x in r.step(NOW)] == ["would_send"]


def test_telegram_stop_needs_no_pin_sets_the_file_first_and_tells_the_panel(tmp_path):
    from bots.tradegenome_sentinel.decisions.__main__ import Listener
    from bots.tradegenome_sentinel.auto import kill
    calls, posts = [], []

    def api(token, method, params):
        calls.append((method, params))
        return {"ok": True, "result": {"message_id": 1}}

    def ticket(method, path, body=None):
        posts.append(path)
        return 200, {"cancelled": 2, "master_was": "dry"}

    class PinWaiting:  # a PIN prompt is open: /stop must still go first
        def typed_pin(self, msg):
            raise AssertionError("the PIN handler must not see /stop")

    me = Listener("t", "42", api, root=tmp_path, ticket=ticket, closer=PinWaiting(), kill_path=tmp_path / "STOP")
    me.handle({"message": {"message_id": 5, "chat": {"id": 42}, "text": "/stop"}})
    assert kill.stopped(tmp_path / "STOP")["by"] == "telegram"
    assert posts == ["auto-trade/stop"]
    text = calls[-1][1]["text"]
    assert text.startswith("■ Auto trading STOPPED") and "master OFF (was DRY), 2 waiting changes cancelled" in text
    me.handle({"message": {"message_id": 6, "chat": {"id": 99}, "text": "/stop"}})  # another chat: ignored
    assert len(posts) == 1


def test_telegram_stop_holds_when_the_panel_is_down(tmp_path):
    from bots.tradegenome_sentinel.decisions.__main__ import stop_auto
    from bots.tradegenome_sentinel.auto import kill
    text = stop_auto(lambda m, p, b=None: (502, {"message": "journal not reachable"}), tmp_path / "STOP")
    assert kill.stopped(tmp_path / "STOP") and "the STOP on the T40 holds anyway" in text


def test_a_limit_entry_dry_run_rests_at_the_strategy_price_and_skips_the_chasing_check():
    sig = {**SIG, "entry_type": "limit", "trail": False, "target": "3587"}
    far = facts(price=Decimal("3600"))  # price well past a market entry: a limit still waits at its own price
    gates = {g.name: g for g in G.evaluate(sig, "xau", RULES, ACCOUNT, far)}
    assert gates["chasing"].ok is None and "waits at its own price" in gates["chasing"].detail
    o = G.body("market", sig, "B-XAU_USDT", "USDT", "0.01", RULES, EXCHANGE)
    assert o["order"]["order_type"] == "limit_order" and o["order"]["price"] == "3578.91"
    assert o["order"]["time_in_force"] == "good_till_cancel" and "05:30 IST" in o["cancel"]


# ---- step 1b: the last gates (owner 30 Nov 2026), each failing closed when its fact is not read ------------------------

def test_every_new_gate_fails_closed_when_its_fact_is_missing():
    empty = facts(health=None, since_open_min=None, feed=None, spread=None, coach=None, open_orders=None, open_positions=None)
    v = G.verdict(G.evaluate(SIG, "xau", RULES, ACCOUNT, empty), "one_click")
    for name in ("version + health", "market open", "data fresh (Feed Guard)", "spread", "spike",
                 "daily loss stop", "losses in a row", "open Sentinel trades", "open orders", "your hand"):
        assert name in v["failed"], name
    assert not v["pass"]


def test_each_new_gate_blocks_on_its_rule():
    def failed(**kw):
        return set(G.verdict(G.evaluate(SIG, "xau", RULES, ACCOUNT, facts(**kw)), "one_click")["failed"])
    c = facts().coach
    assert "version + health" in failed(health={"settings_ok": True, "level": "alert"})
    assert "version + health" in failed(health={"settings_ok": False, "level": "ok"})
    assert "market open" in failed(since_open_min=None)
    assert "data fresh (Feed Guard)" in failed(feed={"fresh": False, "why": "newest minute 400 s old"})
    assert "spread" in failed(spread=Decimal("1.5"))  # risk 8.07 × 0.1 = 0.807
    assert "spike" in failed(coach={**c, "last1_range": "9"})
    assert "daily loss stop" in failed(coach={**c, "day_r": "-3"})
    assert "daily loss stop" in failed(coach={**c, "day_r": None})
    assert "losses in a row" in failed(coach={**c, "losses_in_row": 2, "last_loss_ms": NOW - 5 * 60_000})
    assert "losses in a row" not in failed(coach={**c, "losses_in_row": 2, "last_loss_ms": NOW - 20 * 60_000})
    assert "open Sentinel trades" in failed(open_positions=3)
    assert "open orders" in failed(open_orders=1)
    assert "one idea one risk" in failed(group_busy="xag long (INR)")
    against = facts(coach={**c, "bias": {"15M": "bear", "1H": None}, "atr15": "1"})
    for mode in ("one_click", "auto"):
        v = G.verdict(G.evaluate(SIG, "xau", RULES, ACCOUNT, against), mode)
        assert v["pass"] and not v["warnings"], "bias / stop width were not in the test: never filter (owner 30 Nov)"


def test_three_losses_or_the_weekly_brake_halve_the_risk():
    c = facts().coach
    for coach in ({**c, "losses_in_row": 3, "last_loss_ms": NOW - 30 * 60_000}, {**c, "week_r": "-6.5"}):
        f = facts(coach=coach)
        G.evaluate(SIG, "xau", RULES, ACCOUNT, f)
        half = G.plan(SIG, "xau", "USDT", RULES, ACCOUNT, CEIL, f)
        assert half["half_risk"] and half["risk_pct_used"] == "0.25"
    full = facts()
    G.evaluate(SIG, "xau", RULES, ACCOUNT, full)
    assert G.plan(SIG, "xau", "USDT", RULES, ACCOUNT, CEIL, full)["risk_pct_used"] == "0.5"


def test_margin_and_liquidation_after_the_size():
    size = {"qty": "0.01"}
    assert G.margin(SIG, size, "USDT", facts(leverage=Decimal("10"), available=Decimal("500"))).ok
    assert not G.margin(SIG, size, "USDT", facts(leverage=Decimal("10"), available=Decimal("1"))).ok, "not enough free margin"
    assert not G.margin(SIG, size, "USDT", facts(leverage=Decimal("300"), available=Decimal("500"))).ok, "liquidation before the SL"
    assert not G.margin(SIG, size, "USDT", facts(leverage=None)).ok


def test_a_card_edit_telegram_refused_is_told_again_next_pass_and_the_decision_is_timed(tmp_path):
    """Owner 1 Dec: the gold trade was placed, but its card never said so (Telegram did not answer the edit)."""
    class Flaky(Src):
        def __init__(self, sigs):
            super().__init__(sigs)
            self.answers = ["edit error: URLError", "edit edited"]

        def tell(self, market, rows, offers=None):
            super().tell(market, rows, offers)
            return self.answers.pop(0) if self.answers else "edit edited", None, None
    src = Flaky([SIG])
    r = Runner(Fixed(doc()), Log(tmp_path / "log.jsonl"), src, REGISTRY, status_path=tmp_path / "s.json")
    row = r.step(NOW)[0]
    assert row["latency_ms"] == 36_000 and "facts_ms" in row and isinstance(row["timings"], dict)
    assert len(src.told) == 1 and r.card_retry
    r.step(NOW + 5000)
    assert len(src.told) == 2 and not r.card_retry, "told again, and done once it worked"


def test_the_plan_offers_a_half_size_when_coindcx_takes_it():
    """Owner 9 Dec 2026: ▶ Half beside ▶ Full: half the quantity, rounded down to the lot step, only at or above
    CoinDCX's smallest order; its risk is half the full risk or less."""
    out = P(account={"max_qty_xau_USDT": "0.05"})
    q = Decimal(out["qty"])
    assert "half_qty" in out, out
    assert Decimal(out["half_qty"]) <= q / 2 and Decimal(out["half_risk_wallet"]) <= Decimal(out["risk_wallet"]) / 2
