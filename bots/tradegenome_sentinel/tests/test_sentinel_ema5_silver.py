"""EMA5 on silver (78_EMA5_SILVER.md): silver's values (gold's / 32.4), size, fee and decimals; silver runs EMA5 only;
the loop's messages and score in silver's units; gold unchanged; the tracker's per-market settings and baseline."""
from dataclasses import replace
from datetime import UTC, datetime, timedelta
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel.tests import alert_capture
from bots.tradegenome_sentinel.alerts import __main__ as loop
from bots.tradegenome_sentinel.alerts import ema5, store
from bots.tradegenome_sentinel.strategies import tracker

T0 = datetime(2026, 10, 26, 10, 0, tzinfo=UTC)  # Monday, market open
MS = int(T0.timestamp() * 1000)
D = Decimal


def minutes_of(rows):
    """three 1M candles per 3M candle (o, h, l, c): open, flat, close"""
    out = {}
    for i, (o, h, lo, c) in enumerate(rows):
        t = MS + i * ema5.STEP
        o, h, lo, c = D(o), D(h), D(lo), D(c)
        out[t], out[t + 60_000], out[t + 120_000] = (o, h, lo, o), (o, o, o, o), (o, max(o, c), min(o, c), c)
    return out


def test_silver_values_are_golds_over_32_4_and_gold_is_unchanged():
    r = ema5.rule_06("xag")
    assert r | {} == {**ema5.RULE_06, "min_gap": "0.03", "cancel": "0.01", "confirm": "0.01", "stop_buffer": "0.03"}
    assert ema5.rule_06() == ema5.rule_06("xau") == ema5.RULE_06
    assert ema5.defaults("xau") == ema5.DEFAULTS  # gold keeps its first defaults (its saved settings are 0.6)
    d = ema5.defaults("xag")
    assert {k: d[k] for k in r} == r and d["near_min"] == "0.02" and d["sells"] and not d["buys"]
    u = ema5.units("xag")
    assert (u["lots"], u["fee"], u["dp"]) == (D("13"), D("0.000118"), 4)
    mk = ema5.for_market("xag")
    assert (mk.LOTS, mk.PTS_DP, mk.FEE_RATE) == (D("13"), 4, D("0.000118")) and mk.UNITS["fee"] == "0.0118 %"
    assert ema5.for_market("xau").UNITS == {"dp": 2, "size": "0.40 lots", "fee": "0.01 %"}


def test_silver_settings_check_and_saved_settings():
    s = ema5.clean({"min_gap": "0.05"}, None, "xag")
    assert s["min_gap"] == "0.05" and s["cancel"] == "0.01"  # the rest stays silver's
    assert ema5.settings_of({"min_gap": "0.02", "junk": 1}, "xag")["min_gap"] == "0.02"


def test_silver_paper_trade_fee_size_and_four_decimals():
    r = {"side": "short", "ret_ms": MS, "conf_ms": MS + ema5.STEP, "entry_ms": MS + 2 * ema5.STEP, "setup_extreme": D("47.40")}
    tr = ema5.open_trade(r, ema5.defaults("xag"), False, "xag")
    assert tr["market"] == "xag" and tr["stop_level"] == "47.43"
    e = MS + 2 * ema5.STEP
    mins = {e: (D("47.20"), D("47.21"), D("47.19"), D("47.20")), e + 60_000: (D("47.20"), D("47.20"), D("46.90"), D("46.95"))}
    tr = ema5.step_trade(tr, mins)
    assert (tr["status"], tr["stop"], tr["target"], tr["exit"]) == ("win", "47.43", "46.97", "46.97")
    net = D("0.23") - (D("47.20") + D("46.97")) * D("0.000118")  # 0.2188874…
    assert tr["net_pts"] == str(round(net, 4)) == "0.2189" and tr["net_usd"] == str(round(net * 13, 2)) == "2.85"
    sc = ema5.score([tr], "xag")
    assert sc["net_pts"] == "0.2189" and sc["net_usd"] == "2.85"
    gold = ema5.open_trade({**r, "setup_extreme": D("4000")}, ema5.settings_of(ema5.rule_06()), False, "xau")
    assert "market" not in gold  # gold's trades are stored as before


def test_gold_silver_and_crude_run_ema5_and_silver_runs_nothing_else(tmp_path):
    assert store.MARKETS["xag"].live_dir is not None and store.on_market(store.MARKETS["xag"]) == ("ema5", "newsbr")
    assert store.on_market(store.MARKETS["cl"]) == ("ema5",)  # 85_EMA5_CRUDE.md
    assert store.on_market(store.MARKETS["xau"]) == ("ema5", "emabuy", "trend200", "asiabo", "newsbr", "asiafvg")
    assert all(not store.on_market(store.MARKETS[k]) for k in ("natgas", "btc", "eth", "nifty"))
    m = replace(store.MARKETS["xag"], live_dir=tmp_path / "live")
    s = store.load(m, tmp_path / "alerts")["settings"]
    assert s["ema5"] == ema5.defaults("xag") and "emabuy" not in s and "trend200" not in s
    v = store.view(m, tmp_path / "alerts")
    assert v["ema5"]["rule06"] == ema5.rule_06("xag") and v["ema5"]["lots"] == "13" and v["ema5"]["label"] == "SILVER"
    assert "emabuy" not in v and "trend200" not in v
    with pytest.raises(ValueError):
        ema5.clean({"min_gap": "-1"}, s["ema5"], "xag")


def test_loop_silver_ready_and_result_in_silver_units(tmp_path, monkeypatch):
    sent = alert_capture.capture(monkeypatch, loop.notify)
    monkeypatch.setattr(loop, "ema200_tag", lambda m, now, ms: None)
    m = replace(store.MARKETS["xag"], live_dir=tmp_path / "live")
    root = tmp_path / "alerts"
    s = store.load(m, root)["settings"]
    flat = [("47.00", "47.01", "46.99", "47.00")] * 12
    rows = flat + [("47.10", "47.20", "47.10", "47.15")]  # gap: low 47.10 more than 0.03 above the EMA 47.05
    st = {}
    end = lambda n: datetime.fromtimestamp((MS + n * ema5.STEP) / 1000, UTC) + timedelta(seconds=30)
    loop.pass_ema5(m, st, s, end(len(rows)), root, minutes_of(rows))
    assert st["ema5"]["status"]["state"] == "armed" and not sent  # first pass: silent
    rows.append(("47.10", "47.10", "46.80", "46.82"))  # return candle: red, 55 % of its body below the EMA 46.97
    loop.pass_ema5(m, st, s, end(len(rows)), root, minutes_of(rows))
    rows.append(("46.82", "46.83", "46.70", "46.72"))  # confirm: 0.10 below the return close (needs 0.01)
    loop.pass_ema5(m, st, s, end(len(rows)), root, minutes_of(rows))
    ready = [t for t in sent if "🔴 SELL SILVER · EMA5" in t]  # the short card (owner 9 Dec 2026)
    assert ready and "Grade" in ready[0] and "🛑 SL       47.23" in ready[0]  # setup high 47.20 + 0.03; no silver recipe
    assert st["ema5"]["trades"][0]["market"] == "xag"
    rows += [("46.72", "46.72", "46.10", "46.15")]  # entry 46.72, risk 0.51, target 46.21
    loop.pass_ema5(m, st, s, end(len(rows)), root, minutes_of(rows))
    res = [t for t in sent if "EMA5 Target reached" in t]
    tr = st["ema5"]["trades"][0]
    assert res and tr["status"] == "win" and len(tr["net_pts"].split(".")[1]) == 4
    assert f"Live score 1/1 wins, {tr['net_pts']} pts" in res[0] and f"(${tr['net_usd']})" in res[0]


def test_tracker_market_settings_and_silver_baseline_agree():
    st = tracker.find("ema5-snapback")
    xag = st["markets"]["xag"]
    assert xag["status"] == "live" and xag["since"] == "2026-11-17" and xag["backtest_to"] == "2026-11-03"
    assert tracker.settings_for(st, "xag") == ema5.rule_06("xag") and tracker.settings_for(st, "xau") == st["settings"]
    assert isinstance(tracker.engine_for(st, "xag"), ema5.Market)
    b = tracker.baseline(st, "xag")
    assert b["market"] == "xag" and b["version"] == st["version"] and b["stats"]["trades"] == len(b["trades"]) == 536
    assert {k: b["settings"][k] for k in xag["settings"]} == xag["settings"]
    assert b["data"]["to_ms"] == int(datetime(2026, 11, 3, tzinfo=UTC).timestamp() * 1000)
    assert set(b["periods"]) == {"development", "sealed"}


def test_crude_values_are_golds_over_20_2_size_8_and_four_decimals():
    """85_EMA5_CRUDE.md: gold's values / 20.2 on the 0.01 tick, the near-miss study's own values."""
    r = ema5.rule_06("cl")
    assert r == {**ema5.RULE_06, "min_gap": "0.05", "cancel": "0.01", "confirm": "0.02", "stop_buffer": "0.05"}
    d = ema5.defaults("cl")
    assert (d["near_min"], d["stop"], d["target"]) == ("0.02", "0.50", "0.50") and d["sells"] and not d["buys"]
    mk = ema5.for_market("cl")
    assert (mk.LOTS, mk.PTS_DP, mk.FEE_RATE) == (D("8"), 4, D("0.000118")) and mk.UNITS["size"] == "8 quantity"
    tr = ema5.open_trade({"side": "short", "ret_ms": MS, "conf_ms": MS + ema5.STEP, "entry_ms": MS + 2 * ema5.STEP,
                          "setup_extreme": D("58.40")}, d | r, False, "cl")
    assert tr["market"] == "cl" and tr["stop_level"] == "58.45"
    e = MS + 2 * ema5.STEP
    tr = ema5.step_trade(tr, {e: (D("58.20"), D("58.21"), D("58.19"), D("58.20")), e + 60_000: (D("58.20"), D("58.20"), D("57.90"), D("57.95"))})
    net = D("0.25") - (D("58.20") + D("57.95")) * D("0.000118")
    assert (tr["status"], tr["target"]) == ("win", "57.95") and tr["net_pts"] == str(round(net, 4)) and tr["net_usd"] == str(round(net * 8, 2))


def test_crude_is_in_the_registry_live_with_its_own_settings():
    st = tracker.find("ema5-snapback")
    cl = st["markets"]["cl"]
    assert cl["status"] == "live" and cl["backtest_to"] == "2026-08-01"  # the sealed period is never read
    assert tracker.settings_for(st, "cl") == cl["settings"] == ema5.rule_06("cl")  # the registry lists exactly the engine's crude values
