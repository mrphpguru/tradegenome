"""The coach's position size (coach/size.py; 79 §4.5–4.6, 82 §5): parity with the 📏 Size tool (TV.size), each limit
deciding in turn, round-down to the lot step, the smallest order never reached by raising risk, halves, brakes."""
import json
import shutil
import subprocess
from decimal import Decimal as D
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.coach import rules as cr
from bots.tradegenome_sentinel.coach import size as cs

TV_JS = Path(__file__).resolve().parents[1] / "viewer/static/tradeview.js"
LIVE = {"xau": ["ema5", "emabuy", "trend200"], "xag": ["ema5"], "natgas": ["ngfvg"], "cl": ["ngfvg"]}
RULES = cr.defaults(LIVE)
GOLD = cr.for_market(RULES, "xau")  # INR wallet, 0.75 %
RATE = D("102")
GOLD_EX = {"quantity_increment": 0.001, "min_quantity": 0.001, "min_notional": 6.0}
WALLETS = {"INR": {"balance": "50000", "available": "50000"}, "USDT": {"balance": "600", "available": "600"}}


def gold(**kw):
    args = dict(market="xau", side="short", entry="3861.20", stop="3874.60", rules=GOLD, wallets=WALLETS, rate=RATE,
                exchange=GOLD_EX, positions=[], groups=RULES["groups"])
    return cs.size(**(args | kw))


@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
@pytest.mark.parametrize("entry,stop,risk_inr,ex", [
    ("3861.20", "3874.60", "375", GOLD_EX), ("3861.20", "3874.60", "40", GOLD_EX), ("47.20", "47.43", "250", {"quantity_increment": 0.01, "min_quantity": 0.01, "min_notional": 6.0}),
    ("3.073", "3.051", "250", {"quantity_increment": 0.1, "min_quantity": 0.1, "min_notional": 6.0}), ("91000", "90500", "500", {"quantity_increment": 0.001, "min_quantity": 0.001, "min_notional": 60.0})])
def test_risk_per_trade_and_exchange_rules_match_the_size_tool(entry, stop, risk_inr, ex):
    js = (f"const TV = new Function(require('fs').readFileSync({json.dumps(str(TV_JS))}, 'utf8') + '; return TV;')();"
          f"process.stdout.write(JSON.stringify(TV.size({{ entry: {entry}, stop: {stop}, risk: {risk_inr}, riskCur: 'INR', rate: {RATE}, "
          f"step: {ex['quantity_increment']}, minQty: {ex['min_quantity']}, minNotional: {ex['min_notional']} }})));")
    tv = json.loads(subprocess.run(["node", "-e", js], capture_output=True, text=True, check=True).stdout)
    side = "long" if D(stop) < D(entry) else "short"
    rules = GOLD | {"risk_pct": str(D(risk_inr) / D("50000") * 100)}  # the same money at risk from the 50,000 INR wallet
    r = cs.size(market="xau", side=side, entry=entry, stop=stop, rules=rules, wallets=WALLETS, rate=RATE, exchange=ex)
    assert float(r.min_qty) == pytest.approx(tv["minQty"])
    if tv["ok"]:
        assert r.blocked is None and float(r.qty) == pytest.approx(tv["qty"])
    else:
        assert r.blocked and "smallest order" in r.blocked and r.qty == 0


def test_risk_per_trade_decides_and_is_rounded_down():
    r = gold()  # 0.75 % of ₹50,000 = ₹375 = 3.6765 USDT; ÷ 13.40 = 0.27436 → 0.274
    assert (r.qty, r.decided_by, r.blocked) == (D("0.274"), "risk per trade", None)
    assert r.risk_wallet < D("375") and r.notional_usdt == D("0.274") * D("3861.20")
    assert [s["limit"] for s in r.steps] == ["risk per trade", "total open risk", "metals group risk", "margin", "exchange rules"]
    assert [s["decides"] for s in r.steps].count(True) == 1


def test_below_the_smallest_order_never_raises_risk():
    tiny = gold(rules=GOLD | {"risk_pct": "0.01"}, stop="3961.20")  # ₹5 over a 100-point stop: 0.0004 → 0 lots
    assert tiny.blocked and "smallest order" in tiny.blocked and tiny.qty == 0
    # the smallest order (0.002: ₹612 at 102 ÷ 3861.2) over a 100-point stop needs about ₹20 of risk, never taken silently
    assert tiny.needs_risk == round(D("0.002") * D("100") * RATE, 2) and tiny.risk_wallet == 0


def test_open_risk_and_group_limits_decide_and_only_the_same_direction_counts():
    # an open silver short risking ₹600 (metals) and a natural gas long risking ₹400: account = 50,000 + 600 × 102
    silver = cs.Position("xag", "USDT", "short", D("10"), D("47.20"), D("47.20") + D("600") / RATE / 10)
    gas = cs.Position("natgas", "INR", "long", D("100"), D("3.073"), D("3.073") - D("400") / RATE / 100)
    account = D("50000") + D("600") * RATE
    tight = GOLD | {"limits": {**GOLD["limits"], "group_risk_pct": {"on": True, "hard": True, "value": "0.8"}}}
    r = gold(rules=tight, positions=[silver, gas])
    room = account * D("0.008") - D("600")  # the metals cap minus the silver short (the gas long is another group)
    assert r.decided_by == "metals group risk"
    assert r.qty == cs._floor(room / RATE / D("13.40"), D("0.001"))
    long_silver = cs.Position("xag", "USDT", "long", silver.qty, silver.entry, silver.entry - (silver.stop - silver.entry))
    assert gold(rules=tight, positions=[long_silver, gas]).decided_by == "risk per trade"  # opposite side: not one bet
    full = GOLD | {"limits": {**GOLD["limits"], "open_risk_pct": {"on": True, "hard": True, "value": "1.2"}}}
    o = gold(rules=full, positions=[silver, gas])  # cap ₹1,334 − ₹1,000 open = ₹334 of room, under the ₹375 per trade
    assert o.decided_by == "total open risk" and o.qty == cs._floor((account * D("0.012") - D("1000")) / RATE / D("13.40"), D("0.001"))
    none_left = gold(rules=GOLD | {"limits": {**GOLD["limits"], "open_risk_pct": {"on": True, "hard": True, "value": "0.1"}}},
                     positions=[silver, gas])
    assert none_left.blocked and none_left.blocked.startswith("no room left: total open risk")


def test_a_soft_limit_warns_and_a_trade_without_sl_is_reported():
    soft = GOLD | {"limits": {**GOLD["limits"], "open_risk_pct": {"on": True, "hard": False, "value": "0.1"}}}
    big = cs.Position("natgas", "INR", "long", D("100"), D("3.073"), D("2.9"))
    r = gold(rules=soft, positions=[big, cs.Position("cl", "INR", "short", D("1"), D("90"), None)])
    assert r.blocked is None and r.decided_by == "risk per trade"
    assert any("soft limit" in w for w in r.warnings) and any("without an SL (cl)" in w for w in r.warnings)


def test_margin_decides_on_a_small_available_balance():
    thin = {"INR": {"balance": "50000", "available": "300"}, "USDT": WALLETS["USDT"]}
    r = gold(wallets=thin)  # 10 × ₹300 / 102 / 3861.2 = 0.0076 → 0.007
    assert r.decided_by == "margin" and r.qty == D("0.007")


def test_halves_and_full_only_and_the_half_risk_brake():
    p = gold(plan_kind="partial_trail")
    assert p.halves == (D("0.137"), D("0.137")) and not p.full_only
    small = gold(plan_kind="partial_trail", rules=GOLD | {"risk_pct": "0.05"}, stop="3867.20")  # ₹25 over 6 pts → 0.040
    assert small.qty > 0 and (small.halves is not None or small.full_only)
    h = gold(half_risk=True)
    assert h.half_risk and h.qty == D("0.137") and "half: a brake is on" in h.steps[0]["note"]


def test_nothing_is_sized_without_its_inputs():
    assert "not beyond the entry" in gold(stop="3850").blocked  # a short's stop below the entry
    assert "no USDT → INR rate" in gold(rate=None).blocked
    assert "no INR wallet balance" in gold(wallets={}).blocked
    assert "lot rules" in gold(exchange={}).blocked
    assert json.dumps(gold().to_json())  # the API can send it as it is
