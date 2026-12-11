"""My trading rules for the decision coach (82_DECISION_COACH_C1_PLAN.md §4, §8): defaults, live-only strategies,
measured-only exit plans, range checks that save nothing, versions with their changes, Default for new instruments."""
import copy

import pytest

from bots.tradegenome_sentinel.coach import rules as cr

MARKETS = ["xau", "natgas", "xag", "cl", "btc", "eth"]
LIVE = {"xau": ["ema5", "emabuy", "trend200", "asiabo", "newsbr", "asiafvg"], "xag": ["ema5", "newsbr"], "natgas": ["ngfvg"], "cl": ["ngfvg"]}
REPLAY = {"rules": {"xau:ema5": {"results": {
    "fixed": {"all": {"n": 640, "avg_r": -0.016}}, "rsteps_notarget": {"all": {"n": 640, "avg_r": -0.002}},
    "book50_rsteps": {"all": {"n": 640, "avg_r": -0.009}}, "book50_candle": {"all": {"n": 640, "avg_r": -0.039}}}}}}
MEAS = cr.measured(REPLAY)


def test_defaults_follow_the_registry_and_the_owner_decisions():
    d = cr.defaults(LIVE)
    assert d["allowed"] == LIVE and d["wallets"]["default"] == {"wallet": "INR", "risk_pct": "0.5"}
    assert d["wallets"]["xau"]["risk_pct"] == "0.75" and d["counter_trend"] == "never" and d["day_start_ist"] == "05:30"
    assert d["limits"]["rr_min"] == {"on": True, "hard": True, "value": "1.5"} and d["limits"]["news_min"]["value"] == "15"
    assert d["limits"]["stop_wide_atr"]["hard"] is False and d["limits"]["chase_r"]["on"] is False
    assert d["default_plan"] == {"kind": "partial_trail", "style": "rsteps"} and d["atr_band"] == {"low": "0.6", "high": "2"}
    assert cr.clean(d, MARKETS, LIVE, MEAS) == d  # the defaults pass their own checks
    live = cr.live_engines()  # the real registry
    assert live["xau"] == ["ema5", "emabuy", "trend200", "asiabo", "newsbr", "asiafvg"] and live["xag"] == ["ema5", "newsbr"] and "btc" not in live


def test_only_live_strategies_and_measured_exit_plans():
    d = cr.defaults(LIVE)
    with pytest.raises(cr.RulesError, match="not live there"):
        cr.clean(d | {"allowed": {"xag": ["emabuy"]}}, MARKETS, LIVE, MEAS)
    ok = cr.clean(d | {"exit_plan": {"ema5|xau": {"kind": "trail", "style": "rsteps"}}}, MARKETS, LIVE, MEAS)
    assert ok["exit_plan"]["ema5|xau"] == {"kind": "trail", "style": "rsteps"}
    with pytest.raises(cr.RulesError, match="not a measured exit plan"):  # distance trail never replayed for it
        cr.clean(d | {"exit_plan": {"ema5|xau": {"kind": "trail", "style": "distance"}}}, MARKETS, LIVE, MEAS)
    with pytest.raises(cr.RulesError, match="not a measured exit plan"):  # silver EMA5 has no replay yet: tested plan only
        cr.clean(d | {"exit_plan": {"ema5|xag": {"kind": "trail", "style": "rsteps"}}}, MARKETS, LIVE, MEAS)
    opts = cr.options("ema5", "xau", MEAS)
    assert opts["full"]["tested"] and opts["full"]["n"] == 640 and opts["partial_trail:rsteps"]["avg_r"] == -0.009
    assert list(cr.options("emabuy", "xau", {})) == ["trail:rule"]


def test_out_of_range_values_are_refused_with_the_reason():
    d = cr.defaults(LIVE)
    for bad, msg in [({"wallets": {"default": {"wallet": "INR", "risk_pct": "9"}}}, "risk %"),
                     ({"wallets": {"xau": {"wallet": "INR", "risk_pct": "1"}}}, "Default wallet row"),
                     ({"wallets": {"default": {"wallet": "EUR", "risk_pct": "1"}}}, "INR or USDT"),
                     ({"limits": {**d["limits"], "news_min": {"on": True, "hard": True, "value": "abc"}}}, "must be a number"),
                     ({"groups": {"metals": ["xau"], "more": ["xau"]}}, "two groups"),
                     ({"counter_trend": "always"}, "never or warn"),
                     ({"default_plan": {"kind": "partial_trail", "style": "distance"}}, "B or C")]:
        with pytest.raises(cr.RulesError, match=msg):
            cr.clean(copy.deepcopy(d) | bad, MARKETS, LIVE, MEAS)


def test_every_save_is_a_version_with_its_changes_and_a_refused_one_saves_nothing(tmp_path):
    p = tmp_path / "rules.json"
    assert cr.load(p, LIVE)["version"] == 0
    d = cr.defaults(LIVE)
    s1 = cr.save(d, MARKETS, LIVE, MEAS, p, now=0)
    assert s1["version"] == 1
    assert cr.save(d, MARKETS, LIVE, MEAS, p, now=1)["version"] == 1  # unchanged: no new version
    d2 = copy.deepcopy(d)
    d2["wallets"]["xag"] = {"wallet": "USDT", "risk_pct": "0.5"}
    s2 = cr.save(d2, MARKETS, LIVE, MEAS, p, now=2)
    assert s2["version"] == 2 and any("wallets.xag.wallet" in c for c in s2["changes"])
    with pytest.raises(cr.RulesError):
        cr.save(d2 | {"counter_trend": "x"}, MARKETS, LIVE, MEAS, p, now=3)
    assert cr.load(p, LIVE)["version"] == 2 and cr.load(p, LIVE)["rules"]["wallets"]["xag"]["wallet"] == "USDT"


def test_a_new_instrument_uses_the_default_row():
    d = cr.defaults(LIVE)
    btc = cr.for_market(d, "btc")
    assert (btc["wallet"], btc["risk_pct"], btc["allowed"], btc["group"]) == ("INR", "0.5", [], "crypto")
    gold = cr.for_market(d, "xau")
    assert gold["risk_pct"] == "0.75" and gold["group"] == "metals" and gold["allowed"] == ["ema5", "emabuy", "trend200", "asiabo", "newsbr", "asiafvg"]
    assert cr.for_market(d, "newmarket")["group"] is None


def test_the_home_page_serves_and_saves_the_rules(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.account import balances
    from bots.tradegenome_sentinel.home import server
    monkeypatch.setattr(cr, "RULES", tmp_path / "rules.json")
    monkeypatch.setattr(cr.load, "__defaults__", (tmp_path / "rules.json", None))
    monkeypatch.setattr(cr.save, "__defaults__", (tmp_path / "rules.json", None))
    monkeypatch.setattr(balances, "BALANCES", tmp_path / "w.json")
    monkeypatch.setattr(balances.load, "__defaults__", (tmp_path / "w.json", None))
    v = server.coach_rules_view()
    assert v["version"] == 0 and v["live"]["xau"] == ["ema5", "emabuy", "trend200", "asiabo", "newsbr", "asiafvg"] and "ema5|xau" in v["options"]
    assert {m["key"] for m in v["markets"]} == {*MARKETS, "nifty"} and v["balances"]["stale"] and v["strategy_names"]["ema5"] == "EMA5 snap-back"
    rules = copy.deepcopy(v["rules"])
    rules["wallets"]["xag"] = {"wallet": "USDT", "risk_pct": "0.5"}
    code, out = server.coach_rules_save({"base_version": 0, "rules": rules})
    assert code == 200 and out["version"] == 1
    code, out = server.coach_rules_save({"base_version": 0, "rules": rules})  # the page was loaded before that save
    assert code == 409 and "changed meanwhile" in out["error"]
    rules["wallets"]["xag"]["risk_pct"] = "50"
    code, out = server.coach_rules_save({"base_version": 1, "rules": rules})
    assert code == 400 and "risk %" in out["error"] and cr.load(tmp_path / "rules.json")["version"] == 1
    page = (server.STATIC / "rules.html").read_text(encoding="utf-8")
    assert "/api/coach/rules" in page and "base_version" in page and "never places an order" in page
