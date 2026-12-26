"""The margin library (config/margin_rules.json, owner 26 Dec 2026): one calculator for every page and engine."""
import json
import shutil
import subprocess

import pytest

from bots.tradegenome_sentinel import perp_rules
from bots.tradegenome_sentinel.options import catalog, margin, pricing

REPO = catalog.CONFIG.parent


def leg(side, kind, strike, spot=25502.2, lots=1, per=65, days=5.0, iv=0.12, expiry="2026-12-29"):
    px = spot if kind == "FUT" else pricing.b76(spot, strike, days / 365, iv, kind == "CE")
    return {"side": side, "kind": kind, "strike": strike, "expiry": expiry, "lots": lots, "qty": lots * per, "entry": px, "iv": iv, "days": days}


@pytest.fixture(autouse=True)
def clean(monkeypatch):
    monkeypatch.setattr(margin, "_kept", {})
    monkeypatch.setattr(margin, "_down_until", 0.0)


@pytest.fixture
def on(monkeypatch):
    r = json.loads(json.dumps(margin.rules()))
    r["broker"]["enabled"] = True
    monkeypatch.setattr(margin, "rules", lambda: r)


# Zerodha's overnight margin per lot, its page dated 24 Dec 2026
@pytest.mark.parametrize("und,spot,want", [("nifty", 25502.2, 188272), ("banknifty", 62973.4, 214455), ("mcx_crude", 7569, 236561),
                                           ("mcx_natgas", 295.7, 64620), ("mcx_gold", 124272, 1149540), ("mcx_silver", 147671, 805976)])
def test_one_future_gives_zerodhas_margin(und, spot, want):
    per = catalog.per_point(catalog.underlying(und))
    for side in ("buy", "sell"):
        got = margin.estimate([leg(side, "FUT", 0, spot, per=per)], spot, und)
        assert got["margin_inr"] == pytest.approx(want, rel=0.005)
        assert got["kind"] == "estimate" and got["premium_inr"] == 0


def test_every_built_underlying_has_a_rate():
    for u in catalog.underlyings()["underlyings"]:
        if u["status"] == "built":
            assert u["id"] in margin.rules()["rates"] and u["venue"] in margin.rules()["venues"]


def test_a_hedge_lowers_the_margin_and_two_lots_double_it():
    s = 25500
    naked = [leg("sell", "CE", s, s), leg("sell", "PE", s, s)]
    fly = naked + [leg("buy", "CE", s + 500, s), leg("buy", "PE", s - 500, s)]
    a, b = margin.estimate(naked, s, "nifty"), margin.estimate(fly, s, "nifty")
    assert b["margin_inr"] < a["margin_inr"] * 0.6
    one = margin.estimate([naked[0]], s, "nifty")["margin_inr"]
    assert one < a["margin_inr"] < 2 * one
    two = margin.estimate([leg("sell", "CE", s, s, lots=2), leg("sell", "PE", s, s, lots=2)], s, "nifty")
    assert two["margin_inr"] == pytest.approx(2 * a["margin_inr"], abs=0.05)


def test_a_sold_index_option_needs_more_on_its_expiry_day():
    s = 25500
    day = margin.estimate([leg("sell", "CE", s, s, days=0.3)], s, "nifty")
    before = margin.estimate([leg("sell", "CE", s, s, days=1.3)], s, "nifty")
    assert day["exposure_inr"] == pytest.approx(2 * before["exposure_inr"])


def test_bought_options_need_only_their_premium():
    lg = leg("buy", "CE", 25500)
    got = margin.estimate([lg], 25502.2, "nifty")
    assert got["margin_inr"] == 0 and got["needed_inr"] == pytest.approx(lg["entry"] * 65, abs=0.01)


class Conn:
    def __init__(self, missing=False):
        self.missing, self.asked = missing, []

    def cursor(self):
        me = self

        class C:
            def __enter__(self):
                return self

            def __exit__(self, *a):
                return False

            def execute(self, sql, args):
                me.asked.append((sql, args))

            def fetchone(self):
                return None if me.missing else (f"X{len(me.asked)}",)
        return C()


OK = {"s": "ok", "code": 200, "data": {"span": 90000, "expo": 30000, "total": 120000, "benefit": 5000}}


def test_the_broker_is_off_until_the_owner_says_yes():
    assert json.loads((catalog.CONFIG / "margin_rules.json").read_text())["broker"]["enabled"] is False
    got = margin.of([leg("sell", "CE", 25500)], 25500, "nifty", conn=Conn(), post=lambda b: pytest.fail("asked"))
    assert got["kind"] == "estimate"


def test_the_broker_gets_all_legs_in_one_basket_buys_first_and_is_asked_once(on):
    sent = []
    legs = [leg("sell", "CE", 25500), leg("buy", "CE", 26000)]
    for _ in range(2):
        got = margin.of(legs, 25500, "nifty", conn=Conn(), post=lambda b: sent.append(b) or OK)
    assert len(sent) == 1 and [o["side"] for o in sent[0]] == [1, -1] and [o["qty"] for o in sent[0]] == [65, 65]
    assert got["kind"] == "broker" and got["margin_inr"] == 120000 and got["hedge_saving_inr"] == 5000


def test_mcx_asks_in_lots_of_the_main_contract_and_a_mini_is_its_share(on):
    sent = []
    got = margin.of([leg("sell", "FUT", 0, 7569, lots=2, per=10)], 7569, "mcx_crude", "CRUDEOILM", Conn(), lambda b: sent.append(b) or OK)
    assert sent[0][0]["qty"] == 2 and got["margin_inr"] == 12000


def test_an_expired_login_shows_the_last_answer_with_its_own_time(on):
    legs, und = [leg("sell", "CE", 25500)], catalog.underlying("nifty")
    bad = {"s": "error", "code": -8, "message": "Your token has expired"}
    assert margin.broker(Conn(), legs, und, post=lambda b: OK, now=1000)["at_ms"] == 1_000_000
    late = margin.broker(Conn(), legs, und, post=lambda b: bad, now=5000)
    assert late["margin_inr"] == 120000 and late["at_ms"] == 1_000_000
    assert margin.broker(Conn(), legs, und, post=lambda b: bad, now=1000 + 4 * 86400) is None


def test_the_estimate_is_close_to_fyers_own_answers():
    """Fyers span_margin on 26 Dec 2026, NIFTY 29 Dec expiry, one lot: our figure is a little higher, never lower."""
    s = 25309.8
    ce, pe = leg("sell", "CE", 25300, s, days=3), leg("sell", "PE", 25300, s, days=3)
    wings = [leg("buy", "CE", 25800, s, days=3), leg("buy", "PE", 24800, s, days=3)]
    for legs, want in (([ce, pe], 212465.24), (wings + [ce, pe], 94854.24), ([ce], 178464.52), ([pe], 179600.72)):
        assert want <= margin.estimate(legs, s, "nifty")["margin_inr"] <= want * 1.06


def test_a_missing_contract_or_a_failing_broker_falls_back_to_the_estimate(on):
    legs = [leg("sell", "CE", 25500)]
    assert margin.of(legs, 25500, "nifty", conn=Conn(missing=True), post=lambda b: OK)["kind"] == "estimate"
    calls = []

    def refuse(b):
        calls.append(b)
        return {"s": "error", "code": -50, "message": "invalid"}
    for _ in range(3):
        assert margin.of(legs, 25500, "nifty", conn=Conn(), post=refuse)["kind"] == "estimate"
    assert len(calls) == 1  # left alone for a minute after a failure


@pytest.mark.skipif(shutil.which("php") is None, reason="no php here")
def test_php_crypto_margin_matches_python():
    cases = [[1000, 1], [1000, 5], [2500.5, 20], [100, 0.5]]
    code = ("require 'vendor/autoload.php'; echo json_encode(array_map(fn ($c) => "
            "App\\Domain\\StrategyCompiler\\Blocks\\PerpRules::marginOf($c[0], $c[1]), json_decode($argv[1], true)));")
    got = json.loads(subprocess.run(["php", "-r", code, json.dumps(cases)], cwd=REPO, capture_output=True, text=True, check=True).stdout)
    assert got == pytest.approx([perp_rules.margin_of(*c) for c in cases])


def test_a_tested_trade_carries_the_margin_it_needed_and_an_old_test_gets_the_same_from_the_builder_job():
    from bots.tradegenome_sentinel.options import position
    from bots.tradegenome_sentinel.publiclab import builder
    from bots.tradegenome_sentinel.tests.test_sentinel_options_position import Fake, chart_trade, ms, straddle
    p = position.run(straddle(), chart_trade(ms(9, 20), ms(15, 15)), Fake(lambda t: 25500.0))
    need = margin.at_entry(p["legs"], "nifty")
    assert 200_000 < need < 250_000
    assert margin.at_entry([], "nifty") is None and margin.at_entry(p["legs"], "nope") is None

    class R(dict):
        def set(self, k, v, ex=None):
            self[k] = json.loads(v)
    r = R()
    builder.handle(r, "p-", {"id": "a", "kind": "margins", "underlying": "nifty", "trades": [p["legs"], []], "keep": "builder:margins:1:x"})
    assert r["p-builder:margins:1:x"] == r["p-builder:result:a"] == {"ok": True, "margins": [need, None]}
