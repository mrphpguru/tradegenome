"""EMA buy 15M live signals (alerts/emabuy.py, 50_EMA_BUY_15M.md): the rule on fake 15M candles, the ATR skip, void,
the trail after 1R and the 1R-target option, the alert loop's messages (each once, nothing on the first pass), past
setups, the settings checks, and the registry / baseline files. No network, no popups."""
from dataclasses import replace
from datetime import UTC, datetime, timedelta
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel.tests import alert_capture
from bots.tradegenome_sentinel.alerts import __main__ as loop
from bots.tradegenome_sentinel.alerts import emabuy, store

T0 = datetime(2026, 10, 26, 1, 0, tzinfo=UTC)  # Monday, inside the gold session
MS = int(T0.timestamp() * 1000)
STEP = emabuy.STEP
D = Decimal

FLAT = ("100", "101", "99", "100")  # touches the EMA, range 2
GAP = ("98.5", "98.8", "98", "98.2")  # high 98.8 more than 1 below the EMA ~100: arms a buy
RET = ("99", "101.2", "98.9", "101")  # green, 55 % of its body above the EMA ~99.9
CONF = ("101", "101.6", "100.9", "101.5")  # 0.5 above the return close (needs 0.35)


def minutes_of(rows, start=MS):
    """15M candles (o, h, l, c) → fifteen recorded minutes each that build exactly that candle; the first minute holds
    the candle's high and low (so a level inside the range is touched at the candle's first minute)"""
    out = {}
    for i, (o, h, lo, c) in enumerate(rows):
        o, h, lo, c = (D(x) for x in (o, h, lo, c))
        t = start + i * STEP
        out[t] = (o, h, lo, o)
        for k in range(1, 14):
            out[t + k * 60_000] = (o, o, o, o)
        out[t + 14 * 60_000] = (o, max(o, c), min(o, c), c)
    return out


def setup_rows():
    return [FLAT] * 40 + [GAP, RET, CONF]


def test_buy_setup_is_ready_with_its_atr_and_sells_are_never_reported():
    bars = emabuy.candles(minutes_of(setup_rows()))
    assert len(bars) == 43 and bars[1][0] - bars[0][0] == STEP
    ready, pending, status = emabuy.scan(bars, emabuy.ema(bars), emabuy.DEFAULTS)
    assert len(ready) == 1 and pending is None
    r = ready[0]
    assert r["side"] == "long" and r["entry_ms"] == MS + 43 * STEP and r["setup_extreme"] == D("98")
    assert round(r["atr"], 4) == D("1.8429")  # (11 × 2 + 0.8 + 2.3 + 0.7) / 14
    sell = [FLAT] * 40 + [("101.5", "102", "101.2", "101.8")]  # low 101.2 more than 1 above the EMA: a sell gap
    bars = emabuy.candles(minutes_of(sell))
    ready, pending, status = emabuy.scan(bars, emabuy.ema(bars), emabuy.DEFAULTS)
    assert not ready and pending is None and status["state"] == "watching"


def trade(atr="1.8429", trail=True, level="97", atr_skip="4"):
    return emabuy.open_trade({"ret_ms": MS, "conf_ms": MS + STEP, "entry_ms": MS + 2 * STEP, "setup_extreme": D(level) + 1,
                              "atr": D(atr)}, {**emabuy.DEFAULTS, "trail": trail, "atr_skip": atr_skip}, False)


def test_entry_void_and_atr_skip():
    e0 = MS + 2 * STEP
    void = emabuy.step_trade(trade(level="101.6"), {e0: (D("101.5"), D("102"), D("101"), D("101.8"))}, {})
    assert void["status"] == "void"
    skip = emabuy.step_trade(trade(atr="1"), {e0: (D("101.5"), D("102"), D("101"), D("101.8"))}, {})
    assert skip["status"] == "skip" and skip["risk"] == "4.50" and skip["ratio"] == "4.50"  # 4.5 pts = 4.5 × ATR 1 > 4
    off = emabuy.step_trade(trade(atr="1", atr_skip="0"), {e0: (D("101.5"), D("102"), D("101"), D("101.8"))}, {})
    assert off["status"] == "open" and off["target"] == "106.0"  # atr_skip 0: never skip


def test_trail_after_1r_and_the_1r_target_option():
    rows = [FLAT] * 40 + [GAP, RET, CONF,
                          ("101.5", "103", "101", "102.8"),       # entry 101.50, stop 97, 1R 106
                          ("102.8", "106.5", "102.5", "106.2"),   # 1R reached → stop to the entry 101.50
                          ("106.2", "108", "105.5", "107.8"),     # 3-candle low 101 < 101.5: no raise
                          ("107.8", "109", "107", "108.5"),       # low of the last 3 = 102.5: raise
                          ("108.5", "108.6", "104", "104.5"),     # last 3: 105.5 / 107 / 104 → 104
                          ("104.5", "104.6", "103", "103.2")]     # 103 ≤ 104: out at the trail stop
    mins = minutes_of(rows)
    bars = emabuy.candles(mins)
    r = emabuy.scan(bars, emabuy.ema(bars), emabuy.DEFAULTS)[0][0]
    tr = emabuy.step_trade(emabuy.open_trade(r, emabuy.DEFAULTS, False), mins)
    assert tr["entry"] == "101.5" and tr["stop"] == "97" and tr["armed_ms"] == MS + 44 * STEP
    assert [v for _, v in tr["steps"]] == ["101.5", "102.5", "104"]
    assert tr["status"] == "win" and tr["exit"] == "104" and tr["exit_kind"] == "trail" and tr["net_pts"] == "2.48"
    fixed = emabuy.step_trade(emabuy.open_trade(r, {**emabuy.DEFAULTS, "trail": False}, False), mins)
    assert fixed["exit"] == "106.0" and fixed["exit_kind"] == "target" and fixed["exit_ms"] == MS + 44 * STEP
    stop_first = minutes_of([FLAT] * 40 + [GAP, RET, CONF, ("101.5", "106.5", "96.5", "100")])
    lost = emabuy.step_trade(emabuy.open_trade(r, emabuy.DEFAULTS, False), stop_first)
    assert lost["status"] == "loss" and lost["exit"] == "97" and lost["exit_kind"] == "stop"  # both in one minute: the stop


def test_loop_heads_up_ready_armed_result_each_once(tmp_path, monkeypatch):
    sent = alert_capture.capture(monkeypatch, loop.notify)
    m = replace(store.MARKETS["xau"], live_dir=tmp_path / "live")
    root = tmp_path / "alerts"
    s = store.load(m, root)["settings"]
    end = lambda n: datetime.fromtimestamp((MS + n * STEP) / 1000, UTC) + timedelta(seconds=30)
    rows = [FLAT] * 40 + [GAP]
    st = {}
    loop.pass_emabuy(m, st, s, end(len(rows)), root, minutes_of(rows))
    assert st["emabuy"]["status"]["state"] == "armed" and not sent  # first pass: silent
    rows.append(RET)
    loop.pass_emabuy(m, st, s, end(len(rows)), root, minutes_of(rows))
    assert len(sent) == 1 and "EMA buy 15M forming" in sent[0] and "🟢 BUY " in sent[0] and "≥ 101.35" in sent[0]
    loop.pass_emabuy(m, st, s, end(len(rows)) + timedelta(seconds=10), root, minutes_of(rows))
    assert len(sent) == 1
    rows.append(CONF)
    loop.pass_emabuy(m, st, s, end(len(rows)), root, minutes_of(rows))
    assert len(sent) == 2 and "🟢 BUY GOLD · EMA buy 15M · Grade: not set yet" in sent[1] and "🛑 SL       97.00  · 4.50 pts away" in sent[1] and "🎯 TP       none · the SL trails from +1R" in sent[1]
    rows += [("101.5", "103", "101", "102.8"), ("102.8", "106.5", "102.5", "106.2")]
    loop.pass_emabuy(m, st, s, end(len(rows)), root, minutes_of(rows))
    assert len(sent) == 3 and "1R 106.0" in sent[2] and st["emabuy"]["trades"][0]["status"] == "open"
    rows += [("106.2", "108", "105.5", "107.8"), ("107.8", "109", "107", "108.5"), ("108.5", "108.6", "104", "104.5"),
             ("104.5", "104.6", "103", "103.2")]
    loop.pass_emabuy(m, st, s, end(len(rows)), root, minutes_of(rows))
    assert len(sent) == 4 and "Trailing SL reached" in sent[3] and "Exit 104.00" in sent[3] and "Live score 1/1 wins" in sent[3]
    store.save_state(m, st, root)
    view = store.view(m, root)["emabuy"]
    assert view["score"]["wins"] == 1 and "steps" not in view["trades"][0]
    assert [r["event"] for r in store.fired(m, root)] == ["heads_up", "ready", "armed", "result"]
    off = {**s, "emabuy": {**s["emabuy"], "on": False}}
    loop.pass_emabuy(m, st, off, end(len(rows)), root, minutes_of(rows))
    assert st["emabuy"]["status"] == {"state": "off"}


def test_past_lists_buys_that_failed_to_confirm_and_one_still_forming():
    no_conf = ("101", "101.6", "100.9", "101.1")
    out = emabuy.past(minutes_of([FLAT] * 20 + [GAP, RET, no_conf]), emabuy.DEFAULTS, 1)
    assert [(x["state"], x["ret_ms"]) for x in out["watch"]] == [("failed", MS + 21 * STEP)] and not out["setups"]
    assert out["watch"][0]["conf"]["c"] == "101.1"
    out = emabuy.past(minutes_of([FLAT] * 20 + [GAP, RET]), emabuy.DEFAULTS, 1)
    assert [x["state"] for x in out["watch"]] == ["forming"]


def test_past_counts_taken_trades_and_atr_skips_do_not_block():
    rows = setup_rows() + [("101.5", "103", "101", "102.8"), ("102.8", "106.5", "102.5", "106.2"),
                           ("106.2", "108", "105.5", "107.8"), ("107.8", "109", "107", "108.5"),
                           ("108.5", "108.6", "104", "104.5"), ("104.5", "104.6", "103", "103.2")]
    out = emabuy.past(minutes_of(rows), emabuy.DEFAULTS, 5)
    assert out["summary"]["trades"] == 1 and out["summary"]["net_pts"] == "2.48" and out["setups"][0]["exit_kind"] == "trail"
    tight = emabuy.past(minutes_of(rows), {**emabuy.DEFAULTS, "atr_skip": "2"}, 5)  # 2.44 × ATR > 2: skipped
    assert tight["summary"]["trades"] == 0 and tight["summary"]["atr_skipped"] == 1 and tight["setups"][0]["status"] == "skip"


def test_settings_checks_and_store(tmp_path):
    s = emabuy.clean({"atr_skip": "3.5", "trail": False}, None)
    assert s["atr_skip"] == "3.5" and s["trail"] is False and not emabuy.is_rule(s) and emabuy.is_rule(emabuy.DEFAULTS)
    for bad in ({"atr_skip": "-1"}, {"body_pct": "120"}, {"confirm": "x"}):
        with pytest.raises(ValueError):
            emabuy.clean(bad, None)
    m = replace(store.MARKETS["xau"], live_dir=tmp_path / "live")
    root = tmp_path / "alerts"
    assert store.load(m, root)["settings"]["emabuy"] == emabuy.DEFAULTS
    saved = store.set_settings(m, {"emabuy": {"atr_skip": "5"}}, root)
    assert saved["emabuy"]["atr_skip"] == "5" and saved["ema5"] == store.load(m, root)["settings"]["ema5"]
    with pytest.raises(ValueError):
        store.set_settings(m, {"emabuy": {"min_gap": "-2"}}, root)
    natgas = replace(store.MARKETS["natgas"], live_dir=None)
    assert "emabuy" not in store.load(natgas, root)["settings"]


def test_registry_and_baseline_agree():
    from bots.tradegenome_sentinel.strategies import tracker
    st = tracker.find("ema-buy-15m")
    assert st["engine"] == "emabuy" and st["markets"]["xau"]["status"] == "live" and st["settings"] == emabuy.RULE_10
    b = tracker.baseline(st, "xau")
    assert b["version"] == st["version"] == emabuy.VERSION and b["stats"]["trades"] == len(b["trades"])
    assert all(t["side"] == "long" for t in b["trades"])


def test_the_library_comparison_runs_own_and_library_maths_and_leaves_the_live_module_as_it_was():
    """Plan step 4 (owner 24 Dec 2026): EMA buy moves onto the library only after a trade-for-trade comparison and the
    owner's yes. The read-only harness runs the strategy as it is, with the library EMA, and with library EMA + ATR."""
    from bots.tradegenome_sentinel.strategies import live_diff
    m = minutes_of(setup_rows() + [("101.5", "103", "101", "102.8"), ("102.8", "106.5", "102.5", "106.2"), ("106.2", "108", "105.5", "107.8"),
                                    ("107.8", "109", "107", "108.5"), ("108.5", "108.6", "104", "104.5"), ("104.5", "104.6", "103", "103.2")])
    own_ema, own_scan = emabuy.ema, emabuy.scan
    runs = {n: live_diff._run(emabuy, p, m, emabuy.DEFAULTS, 5) for n, p in live_diff._variants(emabuy, emabuy.LENGTH, emabuy.ATR_N)}
    assert emabuy.ema is own_ema and emabuy.scan is own_scan  # patched only inside each run
    own = [x for x in emabuy.past(m, emabuy.DEFAULTS, 5)["setups"] if not x["skipped"] and x["status"] in ("win", "loss")]
    assert runs["own"] == own and len(own) == 1
    c = live_diff.compare(runs["own"], runs["own"])
    assert c["same"] == len(own) and c["only_own"] == [] and c["only_this"] == []
    assert set(runs) == {"own", "lib_ema", "lib_all"}
