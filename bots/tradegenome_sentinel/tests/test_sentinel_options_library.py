"""The option libraries (SC-1 R19 library first, owner 20 Dec 2026; multi-leg plan, mockup 119): catalogs, pricing,
strike and expiry rules, payoff, and Laravel's OptionCatalog giving the same answers as Python."""
from __future__ import annotations

import json
import math
import shutil
import subprocess
from datetime import date
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.options import catalog, expiries, pricing, strikes

REPO = Path(__file__).resolve().parents[3]
BOOT = ("require 'vendor/autoload.php'; $app = require 'bootstrap/app.php';"
        "$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();")


def _chain(f: float = 24500.0, days: float = 4, iv: float = 0.14) -> dict:
    t = days / 365
    return {float(k): {"CE": {"ltp": pricing.b76(f, k, t, iv, True)}, "PE": {"ltp": pricing.b76(f, k, t, iv, False)}}
            for k in range(23500, 25550, 50)}


def test_put_call_parity_and_implied_round_trip():
    f, k, t, v = 24500.0, 24700.0, 10 / 365, 0.15
    c, p = pricing.b76(f, k, t, v, True), pricing.b76(f, k, t, v, False)
    assert math.isclose(c - p, (f - k) * math.exp(-pricing.R * t), abs_tol=1e-6)
    assert math.isclose(pricing.implied(f, k, t, c, True), v, abs_tol=1e-6)


def test_greeks_match_finite_differences():
    f, k, t, v = 24500.0, 24600.0, 20 / 365, 0.16
    g = pricing.greeks(f, k, t, v, True)
    h = 0.5
    up, dn = pricing.b76(f + h, k, t, v, True), pricing.b76(f - h, k, t, v, True)
    assert math.isclose(g["delta"], (up - dn) / (2 * h), abs_tol=1e-4)
    assert math.isclose(g["vega"], (pricing.b76(f, k, t, v + 0.0005, True) - pricing.b76(f, k, t, v - 0.0005, True)) / 0.1, rel_tol=1e-3)
    assert g["theta"] < 0


def test_rsi5232_uses_the_one_copy():
    from bots.tradegenome_sentinel.alerts import rsi5232
    assert rsi5232.b76 is pricing.b76 and rsi5232.forward is pricing.forward and rsi5232.R == pricing.R
    assert rsi5232.quarterly_after is expiries.quarterly_after


def test_test_fill_crosses_the_spread_else_last_plus_slip():
    assert pricing.test_fill({"bid": 99.0, "ask": 101.0, "ltp": 100.0}, sell=True) == (99.0, "bid")
    assert pricing.test_fill({"bid": 99.0, "ask": 101.0, "ltp": 100.0}, sell=False) == (101.0, "ask")
    assert pricing.test_fill({"ltp": 100.0}, sell=True, underlying="nifty") == (98.0, "last+slip")
    assert pricing.test_fill({"ltp": 100.0}, sell=False, underlying="nifty") == (100.5, "last+slip")
    # a ₹10 natural gas option: a round trip may not cost 13 % of the premium (runs 81 / 82, 27 Dec 2026)
    sold, bought = (pricing.test_fill({"ltp": 10.0}, sell=s, underlying="mcx_natgas")[0] for s in (True, False))
    assert round(bought - sold, 2) == 0.2
    assert pricing.test_fill(None, sell=True) == (None, "none")


def _legs_iron_condor():
    return [dict(side="buy", kind="PE", strike=24100, entry=28.0, qty=65, iv=0.15),
            dict(side="sell", kind="PE", strike=24300, entry=64.0, qty=65, iv=0.145),
            dict(side="sell", kind="CE", strike=24700, entry=75.0, qty=65, iv=0.145),
            dict(side="buy", kind="CE", strike=24900, entry=35.0, qty=65, iv=0.15)]


def test_iron_condor_payoff_limits_and_breakevens():
    r = pricing.payoff(_legs_iron_condor(), 24500, 4)
    credit = (64 + 75 - 28 - 35) * 65
    assert r["max_profit"] == credit
    assert r["max_loss"] == credit - 200 * 65
    assert r["breakevens"] == [24224.0, 24776.0]


def test_unlimited_sides():
    sell_call = [dict(side="sell", kind="CE", strike=24500, entry=200, qty=65, iv=0.14)]
    assert pricing.limits(sell_call, 24500) == {"max_profit": 13000.0, "max_loss": None}
    buy_call = [dict(side="buy", kind="CE", strike=24500, entry=200, qty=65, iv=0.14)]
    assert pricing.limits(buy_call, 24500) == {"max_profit": None, "max_loss": -13000.0}
    short_fut = [dict(side="sell", kind="FUT", strike=0, entry=24500, qty=65)]
    assert pricing.limits(short_fut, 24500)["max_loss"] is None


def test_expiry_rules():
    xs = [date(2026, 12, 22), date(2026, 12, 29), date(2027, 1, 5), date(2027, 1, 12), date(2027, 1, 27),
          date(2027, 2, 24), date(2027, 3, 30), date(2027, 6, 29)]
    d = date(2026, 12, 20)
    got = [expiries.resolve({"rule": r, "n": n}, xs, d) for r, n in
           (("week", 0), ("week", 1), ("month", 0), ("month", 1), ("quarter", 0), ("quarter", 1))]
    assert got == [date(2026, 12, 22), date(2026, 12, 29), date(2026, 12, 29), date(2027, 1, 27), date(2027, 3, 30),
                   date(2027, 6, 29)]
    assert expiries.resolve({"rule": "month", "n": 0}, xs, date(2026, 12, 30)) == date(2027, 1, 27)


def test_strike_rules():
    ch, t = _chain(), 4 / 365
    assert strikes.resolve({"rule": "atm", "n": 4}, ch, 24510, 50, t, "CE") == 24700.0
    assert strikes.resolve({"rule": "atm", "n": 4}, ch, 24510, 50, t, "PE", follow=True) == 24300.0
    assert strikes.resolve({"rule": "pct", "pct": -2}, ch, 24500, 50, t, "PE") == 24000.0
    k = strikes.resolve({"rule": "premium", "inr": 50}, ch, 24500, 50, t, "PE")
    assert all(abs(pricing.mid(ch[k]["PE"]) - 50) <= abs(pricing.mid(ch[x]["PE"]) - 50) for x in ch)
    old = {405.0: {"CE": {"bid": 0, "ask": 0, "ltp": 8.0}}, 400.0: {"CE": {"bid": 7.4, "ask": 7.6, "ltp": 7.5}}, 415.0: {"CE": {"bid": 0, "ask": 0, "ltp": 0.05}}}
    pick = lambda c: strikes.resolve({"rule": "premium", "inr": 8}, c, 320, 5, t, "CE")  # noqa: E731
    assert pick(old) == 400.0, "a strike nobody quotes keeps an old last price"
    assert pick({k: {"CE": {"ltp": q["CE"]["ltp"]}} for k, q in old.items()}) == 405.0, "a chain stored without bid and ask goes by its last prices"
    kd = strikes.resolve({"rule": "delta", "delta": 0.3}, ch, 24500, 50, t, "CE")
    assert kd > 24500 and kd % 50 == 0
    assert strikes.resolve({"rule": "delta", "delta": 0.3, "multiple": 500}, ch, 24500, 50, t, "CE") == 25000.0
    assert strikes.resolve({"rule": "from_leg", "leg": 1, "points": 200}, ch, 24500, 50, t, "PE",
                           done=[24300.0], kinds=["PE"]) == 24100.0
    assert strikes.resolve({"rule": "atm", "n": 40}, ch, 24500, 50, t, "CE") is None  # no price, no strike


def test_every_template_is_valid_and_built_from_library_rules():
    for tpl in catalog.positions()["templates"]:
        pos = {"instrument": "options", "underlying": "nifty", "legs": tpl["legs"]}
        assert catalog.errors(pos, "nifty") == [], tpl["id"]
        assert catalog.words(pos).startswith("Trade NIFTY 50 options (")


def test_chart_rules_need_no_position():
    assert catalog.errors(None) == [] and catalog.errors({"instrument": "chart"}) == [] and catalog.words(None) == ""


POSITIONS = [
    {"instrument": "options", "underlying": "nifty", "legs": catalog.template("iron_condor")["legs"]},
    {"instrument": "options", "underlying": "nifty", "legs": catalog.template("sell_with_hedge")["legs"]},
    {"instrument": "options", "underlying": "nifty", "legs": catalog.template("covered_call")["legs"]},
    {"instrument": "options", "underlying": "nifty", "legs": [{"side": "sell", "kind": "CE", "lots": 2, "strike": {"rule": "pct", "pct": -1.5}, "expiry": {"rule": "week", "n": 1}},
                                                              {"side": "buy", "kind": "PE", "lots": 1, "strike": {"rule": "premium", "inr": 12.5}, "expiry": {"rule": "quarter", "n": 0}}]},
    {"instrument": "options", "underlying": "banknifty", "legs": [{"side": "sell", "kind": "CE", "lots": 1, "strike": {"rule": "atm", "n": 0}, "expiry": {"rule": "week", "n": 0}}]},
    {"instrument": "options", "underlying": "nifty", "legs": [{"side": "hold", "kind": "XX", "lots": 0, "strike": {"rule": "atm", "n": 99}, "expiry": {"rule": "year", "n": 0}}]},
    {"instrument": "options", "underlying": "nifty", "legs": [{"side": "buy", "kind": "CE", "lots": 1, "strike": {"rule": "from_leg", "leg": 1, "points": 100}, "expiry": {"rule": "week", "n": 0}}]},
    {"instrument": "options", "underlying": "nifty", "roll": {"rule": "on_day", "day": 18}, "legs": catalog.template("buy_one")["legs"]},
    {"instrument": "options", "underlying": "nifty", "legs": catalog.template("short_strangle")["legs"],
     "exits": [{"kind": "loss_inr", "value": 3000}, {"kind": "profit_pct_of_premium", "value": 50.5}]},
    {"instrument": "options", "underlying": "nifty", "legs": catalog.template("buy_one")["legs"],
     "exits": [{"kind": "loss_dollars", "value": 5}, {"kind": "profit_inr", "value": 0}]},
    {"instrument": "options", "underlying": "nifty", "legs": catalog.template("short_straddle")["legs"],  # Step 4 (21 Dec 2026)
     "exits": [{"kind": "profit_inr", "value": 3000}, {"kind": "lock_inr", "value": 1500, "keep": 500},
               {"kind": "before_expiry_days", "value": 1}], "leg_stop": {"pct": 30, "others_to_cost": True}},
    {"instrument": "options", "underlying": "nifty", "legs": catalog.template("short_straddle")["legs"],
     "exits": [{"kind": "lock_pct_of_premium", "value": 40, "keep": 50}, {"kind": "half_inr", "value": 1000},
               {"kind": "before_expiry_days", "value": 1.5}, {"kind": "half_inr", "value": 2000}], "leg_stop": {"pct": 0}},
    {"instrument": "options", "underlying": "nifty", "legs": [{**lg, "lots": 2} for lg in catalog.template("short_straddle")["legs"]],
     "exits": [{"kind": "half_pct_of_premium", "value": 30}, {"kind": "loss_pct_of_premium", "value": 25}], "leg_stop": {"pct": 25.5}},
    {"instrument": "options", "underlying": "nifty", "legs": [{"side": "buy", "kind": "FUT", "lots": 1, "expiry": {"rule": "month", "n": 0}}],
     "leg_stop": {"pct": 30, "others_to_cost": "yes"}},
    {"instrument": "options", "underlying": "nifty", "legs": []},
    *[{"instrument": "options", "underlying": "nifty", "leg_rules": lr, "legs": [{**catalog.template("iron_condor")["legs"][0], **({"exit": own} if own is not None else {})},
                                                                                *catalog.template("iron_condor")["legs"][1:]], **more}  # 26 Dec 2026
      for lr, own, more in (
          ({"all": {"stop": {"unit": "pct", "value": 50}, "then": "stay"}}, None, {}),
          ({"sold": {"stop": {"unit": "pts", "value": 22.5}, "trail": {"unit": "inr", "value": 900}, "then": "to_cost",
                     "again": {"how": "new_strike", "minutes": 5, "times": 2, "until": "14:00"}}, "bought": {"then": "stay"}},
           {"target": {"unit": "pct", "value": 60}, "at": "14:30", "then": "stay"}, {}),
          ({"sold": {"stop": {"unit": "pct", "value": 50}, "then": "stay", "again": {"how": "first_price", "times": 1, "until": "14:00"}}}, None, {}),
          ({"sold": {"target": {"unit": "pct", "value": 100}, "then": "stay"}, "bought": {"stop": {"unit": "pct", "value": 100}, "then": "close"}},
           {"stop": {"unit": "eur", "value": 5}, "target": {"unit": "pct", "value": True}, "at": "9:30", "then": "stay"}, {}),
          ({"all": {"stop": {"unit": "pct", "value": 50}, "then": "close", "again": {"how": "first_price", "times": 1, "until": "14:00"}}},
           {"then": "stay", "again": {"how": "first_price", "times": 9, "until": "14:00"}}, {}),
          ({"all": {"then": "stay"}, "sold": {"then": "stay"}}, {"then": "stay", "again": {"how": "first_price", "times": 1, "until": "14:00"}}, {}),
          ({"all": {"then": "stay"}}, {"then": "maybe"}, {"leg_stop": {"pct": 30}}))],
    {"instrument": "options", "underlying": "nifty", "prices": "daily_close", "legs": catalog.template("buy_one")["legs"]},
    {"instrument": "options", "underlying": "nifty", "prices": "eod", "legs": catalog.template("buy_one")["legs"]},
    {"instrument": "futures"},
    {"instrument": "chart"},
]


@pytest.mark.skipif(shutil.which("php") is None or not (REPO / "vendor" / "autoload.php").exists(), reason="php / vendor missing")
def test_php_option_catalog_matches_python():
    code = (BOOT + "$xs = json_decode(stream_get_contents(STDIN), true); use App\\Domain\\StrategyCompiler\\Blocks\\OptionCatalog as O;"
            "echo json_encode(array_map(fn($p) => [O::errors($p, 'nifty'), O::words($p), O::exitWords($p), O::fixedLegs($p)], $xs), JSON_UNESCAPED_UNICODE);")
    got = json.loads(subprocess.run(["php", "-r", code], input=json.dumps(POSITIONS), capture_output=True, text=True,
                                    check=True, cwd=REPO).stdout)
    assert got == [[catalog.errors(p, "nifty"), catalog.words(p), catalog.exit_words(p), catalog.fixed_legs(p)] for p in POSITIONS]


def _straddle_at_920() -> dict:
    """The first v2 sample (contracts/samples, shared with Laravel's RuleBlocksTest)."""
    return json.loads((REPO / "contracts" / "samples" / "strategy_ir_v2_straddle_920.json").read_text(encoding="utf-8"))


def test_at_a_time_opens_a_fixed_leg_position_with_no_chart_stop():
    """Mon 14 Dec 2026, NSE: the 09:15–09:20 candle closes at 09:20 IST, the straddle opens then and the time exit closes
    the chart trade at 15:15; no direction is needed because neither leg follows the signal."""
    from datetime import datetime
    from zoneinfo import ZoneInfo
    from bots.tradegenome_sentinel.strategies import ir_eval
    MIN = 60_000
    z = ZoneInfo("Asia/Kolkata")
    t0 = int(datetime(2026, 12, 14, 9, 15, tzinfo=z).timestamp() * 1000)
    f = {t0 + k * MIN: (26000.0 + k, 26001.0 + k, 25999.0 + k, 26000.5 + k) for k in range(375)}
    ir = _straddle_at_920()
    assert ir_eval.fixed_legs(ir)
    assert any("position" in x for x in ir_eval.coverage(ir))  # priced by options/position.py (M3), not yet here
    rows = ir_eval.run_day(f, date(2026, 12, 14), ir)
    assert len(rows) == 1
    x = rows[0]
    assert x["conf_ms"] == t0 + 5 * MIN and x["entry_ms"] == t0 + 5 * MIN and x["stop"] is None and x["target"] is None
    assert x["exit_kind"] == "time" and x["exit_ms"] == int(datetime(2026, 12, 14, 15, 16, tzinfo=z).timestamp() * 1000)
    assert ir_eval.net_r_after_fees(x, ir) == 0.0
    sig = dict(ir, position={**ir["position"], "legs": catalog.template("buy_one")["legs"]})
    assert not ir_eval.fixed_legs(sig) and ir_eval.run_day(f, date(2026, 12, 14), sig) == []  # a signal leg needs a direction
    chart = {k: v for k, v in ir.items() if k != "position"}
    assert "stop 'none' without option legs" in ir_eval.coverage(chart)


# the owner's ₹4 call and put, as his page showed it on 28 Dec 2026
NATGAS = [{"side": "sell", "kind": "CE", "strike": 430, "entry": 3.35, "qty": 500, "iv": 0.95},
          {"side": "sell", "kind": "PE", "strike": 240, "entry": 3.5, "qty": 500, "iv": 0.85}]


def test_both_breakevens_of_a_strangle_are_named():
    """28 Dec 2026: his page said 436.85 only; the put side's 233.15 lay just left of the picture."""
    p = pricing.payoff(NATGAS, 291.6, 27.0)
    assert p["breakevens"] == [233.15, 436.85] and p["xs"][0] < 233 and p["xs"][-1] > 437


@pytest.mark.skipif(shutil.which("node") is None, reason="node missing")
def test_js_payoff_matches_python():
    """The builder page's what-if sliders (resources/js/option-payoff.js) give Sentinel's numbers."""
    legs = [{"side": "buy", "kind": "PE", "strike": 24000, "entry": 21.5, "qty": 65, "iv": 0.16},
            {"side": "sell", "kind": "PE", "strike": 24200, "entry": 48.0, "qty": 65, "iv": 0.145},
            {"side": "sell", "kind": "CE", "strike": 24800, "entry": 52.0, "qty": 65, "iv": 0.13},
            {"side": "buy", "kind": "CE", "strike": 25000, "entry": 19.0, "qty": 65, "iv": 0.125, "on": True},
            {"side": "buy", "kind": "FUT", "strike": 0, "entry": 24520.0, "qty": 65, "on": False}]
    cases = [(legs, 24500.0, 3.5, 0.0), (legs, 24500.0, 0.4, 25.0), (legs[:3], 24500.0, 6.0, -20.0),
             ([dict(legs[4], on=True), legs[2]], 24500.0, 10.0, 0.0), (NATGAS, 291.6, 27.0, 0.0)]
    js = ("import * as P from './resources/js/option-payoff.js';"
          "const xs = JSON.parse(require('fs').readFileSync(0, 'utf8'));"
          "console.log(JSON.stringify(xs.map(([l, s, d, iv]) => [P.payoff(l, s, d, iv), P.positionGreeks(l, s, d),"
          " P.b76(24500, 24600, 0.02, 0.15, true), P.greeks(24500, 24400, 0.05, 0.2, false), P.probProfit(l, s, d, 0.14)])));")
    js = js.replace("require('fs')", "(await import('node:fs'))")
    got = json.loads(subprocess.run(["node", "--input-type=module", "-e", js], input=json.dumps(cases), capture_output=True,
                                    text=True, check=True, cwd=REPO).stdout)
    for (l, s, d, iv), (pay, gk, px, g1, pop) in zip(cases, got):
        want_pop = pricing.prob_profit(l, s, d, 0.14)
        assert pop == pytest.approx(want_pop, abs=2e-6) and 0 < want_pop <= 1
        want = pricing.payoff(l, s, d, iv)
        for key in ("xs", "at_expiry", "today"):
            assert all(math.isclose(a, b, rel_tol=1e-9, abs_tol=1e-6) for a, b in zip(pay[key], want[key])), key
        assert pay["breakevens"] == want["breakevens"]
        assert pay["max_profit"] == want["max_profit"] and pay["max_loss"] == want["max_loss"]
        wg = pricing.position_greeks(l, s, d)
        assert all(math.isclose(gk[k], wg[k], rel_tol=1e-9, abs_tol=1e-9) for k in wg)
        assert math.isclose(px, pricing.b76(24500, 24600, 0.02, 0.15, True), rel_tol=1e-12)
        g2 = pricing.greeks(24500, 24400, 0.05, 0.2, False)
        assert all(math.isclose(g1[k], g2[k], rel_tol=1e-9, abs_tol=1e-12) for k in g2)


GRID = [(f, k, t, v, c) for f in (24500.0, 4200.0) for k in (0.9, 1.0, 1.07) for t in (0.002, 0.05, 0.6)
        for v in (0.08, 0.2, 0.9) for c in (True, False)]


@pytest.mark.skipif(shutil.which("php") is None or not (REPO / "vendor" / "autoload.php").exists(), reason="php / vendor missing")
def test_one_greek_calculator_php_equals_python():
    """Owner 20 Dec 2026: "greek calculator must be universal". Laravel's Black76 (chain pages, structure read model)
    gives Sentinel's numbers: price, implied volatility, delta, display Greeks, with the library's rate."""
    xs = [[f, f * k, t, v, c] for f, k, t, v, c in GRID]
    code = (BOOT + "use App\\Domain\\MarketData\\Greeks\\Black76 as B; $xs = json_decode(stream_get_contents(STDIN), true);"
            "echo json_encode(['rate' => B::rate(), 'rows' => array_map(function ($x) { [$f, $k, $t, $v, $c] = $x; $p = B::price($f, $k, $t, $v, $c);"
            " return [$p, B::impliedVol($p, $f, $k, $t, $c), B::delta($f, $k, $t, $v, $c), B::greeks($f, $k, $t, $v, $c)]; }, $xs)]);")
    got = json.loads(subprocess.run(["php", "-r", code], input=json.dumps(xs), capture_output=True, text=True, check=True, cwd=REPO).stdout)
    assert got["rate"] == pricing.R
    for (f, k, t, v, c), (p, iv, d, g) in zip(xs, got["rows"]):
        want = pricing.b76(f, k, t, v, c)
        assert math.isclose(p, want, rel_tol=1e-11, abs_tol=1e-9)
        wiv = pricing.implied(f, k, t, want, c)
        assert (iv is None) == (wiv is None) and (iv is None or math.isclose(iv, wiv, rel_tol=1e-9, abs_tol=1e-9)), (f, k, t, v, c)
        assert math.isclose(d, pricing.delta(f, k, t, v, c), rel_tol=1e-11, abs_tol=1e-12)
        wg = pricing.greeks(f, k, t, v, c)
        assert all(math.isclose(g[x], wg[x], rel_tol=1e-9, abs_tol=1e-9) for x in wg)


@pytest.mark.skipif(shutil.which("node") is None, reason="node missing")
def test_one_greek_calculator_js_equals_python_and_uses_the_library_rate():
    xs = [[f, f * k, t, v, c] for f, k, t, v, c in GRID]
    js = ("import * as P from './resources/js/option-payoff.js'; const fs = await import('node:fs');"
          "const xs = JSON.parse(fs.readFileSync(0, 'utf8'));"
          "console.log(JSON.stringify({rate: P.R, rows: xs.map(([f, k, t, v, c]) => [P.b76(f, k, t, v, c), P.greeks(f, k, t, v, c)])}));")
    got = json.loads(subprocess.run(["node", "--input-type=module", "-e", js], input=json.dumps(xs), capture_output=True, text=True,
                                    check=True, cwd=REPO).stdout)
    assert got["rate"] == pricing.R
    for (f, k, t, v, c), (p, g) in zip(xs, got["rows"]):
        assert math.isclose(p, pricing.b76(f, k, t, v, c), rel_tol=1e-11, abs_tol=1e-9)
        wg = pricing.greeks(f, k, t, v, c)
        assert all(math.isclose(g[x], wg[x], rel_tol=1e-9, abs_tol=1e-9) for x in wg)
