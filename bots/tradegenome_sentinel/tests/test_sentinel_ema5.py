"""EMA5 live signals (alerts/ema5.py, 47_EMA5_SNAPBACK_SPEC.md §10.14 / §11): the rule on fake 3M candles, the
heads-up / ready / result messages through the alert loop (each once, nothing on the first pass, late = not pushed),
the paper trade (both levels in one minute = the stop), the settings checks, and the owner's agreed chart entries on
the 28–29 Oct recordings. No network, no popups."""
from dataclasses import replace
from datetime import UTC, datetime, timedelta
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel.tests import alert_capture
from bots.tradegenome_sentinel.alerts import __main__ as loop
from bots.tradegenome_sentinel.alerts import ema5, store
from bots.tradegenome_sentinel.live.feed import LIVE_DIR

T0 = datetime(2026, 10, 26, 10, 0, tzinfo=UTC)  # Monday, market open
MS = int(T0.timestamp() * 1000)
D = Decimal


def m3(rows, ema="100"):
    """fake 3M candles (o, h, l, c) from T0, every one against a flat EMA"""
    return [(MS + i * ema5.STEP, tuple(D(x) for x in r)) for i, r in enumerate(rows)], [D(ema)] * len(rows)


TOUCH = ("100", "100.5", "99.5", "100.2")
GAP = ("100.6", "102", "100.6", "101.5")  # low 100.6 above the EMA 100: arms a sell, last gap high 102


def test_sell_gap_return_confirm_is_ready_at_the_next_open():
    c, e = m3([TOUCH, GAP, ("101.5", "101.6", "99.9", "100.1"), ("100.6", "100.7", "98.9", "99"), ("99", "99.2", "98.4", "98.6")])
    ready, pending, status = ema5.scan(c, e, ema5.DEFAULTS)
    assert len(ready) == 1 and pending is None
    r = ready[0]
    assert r["side"] == "short" and r["ret_ms"] == MS + 3 * ema5.STEP and r["entry_ms"] == MS + 5 * ema5.STEP
    assert r["share"] == D("0.625") and r["need"] == D("98.65") and r["margin"] == D("0.4")
    assert r["waits"] == 1  # 100.1 closed above the EMA: a waiting candle, no cancel (needs ≥ 102.25)


def test_return_candle_waiting_for_its_confirm_is_the_heads_up():
    c, e = m3([TOUCH, GAP, ("100.6", "100.7", "98.9", "99")])
    ready, pending, status = ema5.scan(c, e, ema5.DEFAULTS)
    assert not ready and pending["need"] == D("98.65") and status["state"] == "confirm"


def test_confirm_too_small_ends_the_setup_and_a_later_candle_never_counts():
    c, e = m3([TOUCH, GAP, ("100.6", "100.7", "98.9", "99"), ("99", "99.2", "98.6", "98.7"), ("98.7", "98.8", "97", "97.2")])
    ready, _, status = ema5.scan(c, e, ema5.DEFAULTS)
    assert not ready  # 98.70 is only 0.30 below 99 (needs 0.35)


def test_cancel_and_colour_and_body_share():
    cancel, e = m3([TOUCH, GAP, ("101.5", "102.4", "99.9", "102.3"), ("100.6", "100.7", "98.9", "99"), ("99", "99", "98", "98.2")])
    assert not ema5.scan(cancel, e, ema5.DEFAULTS)[0]  # 102.30 ≥ last gap high 102 + 0.25: back to watching
    green, e = m3([TOUCH, GAP, ("99", "100.7", "98.9", "100.6"), ("99.5", "99.6", "98", "98.1")])
    assert not ema5.scan(green, e, ema5.DEFAULTS)[0]  # a green candle is never a sell's return candle
    thin, e = m3([TOUCH, GAP, ("101", "101.1", "99.4", "99.5"), ("99.5", "99.6", "98", "98.1")])
    assert not ema5.scan(thin, e, ema5.DEFAULTS)[0]  # 101 → 99.5: 33 % below the EMA (needs 45 %)
    assert ema5.scan(thin, e, {**ema5.DEFAULTS, "body_pct": "30"})[0]


def test_buy_is_the_mirror_and_sides_switch():
    c, e = m3([TOUCH, ("99.4", "99.4", "98", "98.5"), ("99.4", "101.1", "99.3", "101"), ("101", "101.6", "100.8", "101.5")])
    ready, _, _ = ema5.scan(c, e, ema5.DEFAULTS)
    assert [r["side"] for r in ready] == ["long"]
    assert not ema5.side_on({**ema5.DEFAULTS, "buys": False}, "long")


def test_paper_trade_fills_at_the_entry_open_and_both_levels_in_one_minute_is_the_stop():
    tr = ema5.open_trade({"side": "short", "ret_ms": MS, "conf_ms": MS + ema5.STEP, "entry_ms": MS + 2 * ema5.STEP},
                         ema5.DEFAULTS, False)
    e0 = MS + 2 * ema5.STEP
    tr = ema5.step_trade(tr, {})
    assert tr["status"] == "waiting"
    mins = {e0: (D("100"), D("101"), D("99"), D("100.5")), e0 + 60_000: (D("100.5"), D("110"), D("90"), D("95"))}
    tr = ema5.step_trade(tr, mins)
    assert tr["entry"] == "100" and tr["stop"] == "110" and tr["status"] == "loss" and tr["exit_ms"] == e0 + 60_000
    assert tr["net_pts"] == "-10.02"  # 10 points + 0.01 % on 100 and on 110
    win = ema5.step_trade(ema5.open_trade({"side": "long", "ret_ms": MS, "conf_ms": MS, "entry_ms": e0}, ema5.DEFAULTS, False),
                          {e0: (D("100"), D("100.5"), D("99"), D("100")), e0 + 60_000: (D("100"), D("110.2"), D("99.5"), D("110"))})
    assert win["status"] == "win" and win["exit"] == "110"
    assert ema5.score([win, {**tr, "overlap": True}]) == {"trades": 1, "wins": 1, "net_pts": "9.98", "net_usd": "3.99", "open": 0}


def minutes_of(rows, start=MS):
    """3M candles (o, h, l, c) → three recorded minutes each that build exactly that candle"""
    out = {}
    for i, (o, h, lo, c) in enumerate(rows):
        o, h, lo, c = (D(x) for x in (o, h, lo, c))
        t = start + i * ema5.STEP
        out[t], out[t + 60_000], out[t + 120_000] = (o, h, lo, o), (o, o, o, o), (o, max(o, c), min(o, c), c)
    return out


def test_loop_heads_up_ready_result_each_once(tmp_path, monkeypatch):
    sent = alert_capture.capture(monkeypatch, loop.notify)
    m = replace(store.MARKETS["xau"], live_dir=tmp_path / "live")
    root = tmp_path / "alerts"
    s = store.load(m, root)["settings"]
    flat = [("100", "100.2", "99.8", "100")] * 12
    rows = flat + [("100.6", "101.5", "100.6", "101")]  # gap: low 100.6 above EMA 100.33
    st = {}
    end = lambda n: datetime.fromtimestamp((MS + n * ema5.STEP) / 1000, UTC) + timedelta(seconds=30)
    loop.pass_ema5(m, st, s, end(len(rows)), root, minutes_of(rows))
    assert st["ema5"]["status"]["state"] == "armed" and st["ema5"]["status"]["side"] == "short" and not sent  # first pass: silent
    rows.append(("101", "101", "98.7", "98.8"))  # return: 46 % of the body below the EMA 99.82
    loop.pass_ema5(m, st, s, end(len(rows)), root, minutes_of(rows))
    assert len(sent) == 1 and "EMA5 forming" in sent[0] and "🔴 SELL " in sent[0] and "≤ 98.45" in sent[0]
    loop.pass_ema5(m, st, s, end(len(rows)) + timedelta(seconds=10), root, minutes_of(rows))
    assert len(sent) == 1  # nothing new: never twice
    rows.append(("98.8", "98.9", "98.2", "98.3"))  # confirm 0.50 below
    loop.pass_ema5(m, st, s, end(len(rows)), root, minutes_of(rows))
    assert len(sent) == 2 and "🔴 SELL GOLD · EMA5 · ⚪ Grade C" in sent[1] and "🛑 SL       108.30  · 10.00 pts away" in sent[1] and "🎯 TP       88.30  · 10.00 pts away (1.0R)" in sent[1]  # the short card (9 Dec)
    assert st["ema5"]["trades"][0]["status"] == "waiting"
    rows += [("98.3", "98.4", "93", "93.5"), ("93.5", "93.6", "88", "88.4")]  # entry 98.30, target 88.30
    loop.pass_ema5(m, st, s, end(len(rows)), root, minutes_of(rows))
    assert len(sent) == 3 and "Target 88.30" in sent[2] and "Live score 1/1 wins" in sent[2]
    assert st["ema5"]["trades"][0]["status"] == "win"
    store.save_state(m, st, root)
    view = store.view(m, root)["ema5"]
    assert view["score"]["wins"] == 1 and [r["event"] for r in store.fired(m, root)] == ["heads_up", "ready", "result"]


def test_late_setup_is_recorded_not_pushed_and_off_stops_signals(tmp_path, monkeypatch):
    sent = alert_capture.capture(monkeypatch, loop.notify)
    m = replace(store.MARKETS["xau"], live_dir=tmp_path / "live")
    root = tmp_path / "alerts"
    s = store.load(m, root)["settings"]
    rows = [("100", "100.2", "99.8", "100")] * 12 + [("100.6", "101.5", "100.6", "101")]
    st = {}
    loop.pass_ema5(m, st, s, T0 + timedelta(hours=1), root, minutes_of(rows))
    rows += [("101", "101", "98.7", "98.8"), ("98.8", "98.9", "98.2", "98.3")]
    loop.pass_ema5(m, st, s, T0 + timedelta(hours=2), root, minutes_of(rows))
    assert not sent and store.fired(m, root)[-1]["notified"]["skipped"] == "late" and not st["ema5"]["trades"]
    off = {**s, "ema5": {**s["ema5"], "on": False}}
    loop.pass_ema5(m, st, off, T0 + timedelta(hours=2), root, minutes_of(rows))
    assert st["ema5"]["status"] == {"state": "off"}


def test_settings_defaults_and_checks(tmp_path):
    xau, gas = store.MARKETS["xau"], store.MARKETS["natgas"]
    assert store.load(xau, tmp_path)["settings"]["ema5"] == ema5.DEFAULTS and "ema5" not in store.load(gas, tmp_path)["settings"]
    s = store.set_settings(xau, {"ema5": {"min_gap": "1", "body_pct": "40", "buys": False}}, tmp_path)
    assert s["ema5"]["min_gap"] == "1" and s["ema5"]["body_pct"] == "40" and s["ema5"]["buys"] is False
    assert store.load(xau, tmp_path)["settings"]["ema5"]["confirm"] == "0.35"
    for bad in ({"stop": "0"}, {"body_pct": "120"}, {"min_gap": "-1"}, {"target": "x"}):
        with pytest.raises(ValueError):
            store.set_settings(xau, {"ema5": bad}, tmp_path)


@pytest.mark.skipif(not (LIVE_DIR / "2026-10-29.jsonl").exists(), reason="the 28–29 Oct live recordings are not on this machine")
def test_owner_charts_28_29_oct():
    """The nine charts' agreed entries (doc 47 §10.14): the backtest's 26 minus 02:33, whose confirm candle (02:30 IST)
    lies in the daily break and is never built (the backtest's session series drops it too)."""
    mins = ema5.recent_minutes(datetime(2026, 10, 29, 12, 30, tzinfo=UTC), days=3)
    c = ema5.m3_candles(mins)
    ready, _, _ = ema5.scan(c, ema5.ema(c), ema5.DEFAULTS)
    lo, hi = int(datetime(2026, 10, 27, 23, 0, tzinfo=UTC).timestamp() * 1000), int(datetime(2026, 10, 29, 12, 30, tzinfo=UTC).timestamp() * 1000)
    got = [f"{r['side'][0].upper()}{ema5.hm(r['entry_ms'])}" for r in ready if lo <= r["entry_ms"] < hi]
    assert got == ["L05:21", "S05:51", "L08:45", "L14:51", "L15:12", "L17:39", "S18:06", "L20:21", "S00:27", "S01:48",
                   "L02:12", "S05:36", "S07:09", "S07:42", "L08:24", "S08:36", "L09:09", "S09:27", "L10:15", "S10:30",
                   "S11:03", "S12:48", "L13:36", "S14:09", "S14:51"]


RED = ("100.4", "100.5", "98.9", "99")  # 71 % of its body below the EMA 100: a return candle, confirm needs ≤ 98.65


def test_scan_reports_a_setup_whose_next_candle_did_not_confirm():
    bars, em = m3([GAP, RED, ("99", "99.2", "98.5", "98.8")])
    failed = []
    ready, pending, _ = ema5.scan(bars, em, ema5.DEFAULTS, failed=failed)
    assert not ready and pending is None
    assert [(x["ret_ms"], x["conf_ms"], x["conf_close"]) for x in failed] == [(MS + ema5.STEP, MS + 2 * ema5.STEP, D("98.8"))]
    bars, em = m3([GAP, RED, ("99", "99.2", "98.5", "98.6")])
    failed.clear()
    assert ema5.scan(bars, em, ema5.DEFAULTS, failed=failed)[0] and not failed


def test_watch_rows_cover_forming_and_failed_and_leave_out_a_side_that_is_off():
    bars, em = m3([GAP, RED, ("99", "99.2", "98.5", "98.8")])
    at = {t: (b, em[i]) for i, (t, b) in enumerate(bars)}
    failed = []
    ema5.scan(bars, em, ema5.DEFAULTS, failed=failed)
    row = ema5.watch_rows(failed, None, at, 0, lambda side: True)[0]
    assert row["state"] == "failed" and row["need"] == "98.65"
    assert row["gap"]["ms"] == MS and row["ret"]["ms"] == MS + ema5.STEP and row["conf"]["c"] == "98.8"
    assert ema5.watch_rows(failed, None, at, 0, lambda side: False) == []
    assert ema5.watch_rows(failed, None, at, MS + 9 * ema5.STEP, lambda side: True) == []
    bars, em = m3([GAP, RED])
    at = {t: (b, em[i]) for i, (t, b) in enumerate(bars)}
    _, pending, _ = ema5.scan(bars, em, ema5.DEFAULTS)
    row = ema5.watch_rows([], pending, at, 0, lambda side: True)[0]
    assert row["state"] == "forming" and "conf" not in row


def test_past_setups_one_trade_at_a_time_with_candle_facts_and_summary():
    """Past setups (the page overlay): the same scan, each setup followed to its result; a setup whose entry comes
    while the previous trade is open is skipped and not counted; a switched-off side is left out."""
    flat = [("100", "100.2", "99.8", "100")] * 12
    sell = [("100.6", "101.5", "100.6", "101"), ("101", "101", "98.7", "98.8"), ("98.8", "98.9", "98.2", "98.3")]
    rows = flat + sell + [("98.3", "98.4", "93", "93.5"), ("93.5", "93.6", "88", "88.4")]  # entry 98.30 → target 88.30
    p = ema5.past(minutes_of(rows), ema5.DEFAULTS, 2)
    assert p["since_ms"] <= MS and len(p["setups"]) == 1
    x = p["setups"][0]
    assert x["side"] == "short" and x["status"] == "win" and x["entry"] == "98.3" and x["exit"] == "88.3" and not x["skipped"]
    assert x["gap"]["ms"] == MS + 12 * ema5.STEP and x["gap_level"] == "101.5" and x["ret"]["c"] == "98.8" and x["share"] == "46"
    sm = p["summary"]
    assert sm["trades"] == 1 and sm["wins"] == 1 and sm["sells"]["trades"] == 1 and sm["buys"]["trades"] == 0
    assert sm["net_pts"] == x["net_pts"] and sm["net_usd"] == str(round(D(x["net_pts"]) * ema5.LOTS, 2))
    assert not ema5.past(minutes_of(rows), {**ema5.DEFAULTS, "sells": False}, 2)["setups"]
    # a second sell while the first is still open (wide target): skipped, followed for reference, not counted
    twice = flat + sell + [("98.3", "99.5", "97.5", "97.6")] + flat + sell  # touches the EMA, closes under the buy armed by
    # the confirm candle: cancels it, so the second gap arms a new sell
    q = ema5.past(minutes_of(twice), {**ema5.DEFAULTS, "target": "50"}, 2)
    assert [s["skipped"] for s in q["setups"]] == [False, True] and q["summary"]["skipped"] == 1 and q["summary"]["open"] == 1


def test_since_days_counts_dates_with_candles():
    fri = int(datetime(2026, 10, 30, 6, 0, tzinfo=UTC).timestamp() * 1000)
    mon = int(datetime(2026, 11, 2, 6, 0, tzinfo=UTC).timestamp() * 1000)
    c = [(fri, None), (mon, None)]
    assert ema5.since_days(c, 1) == int(datetime(2026, 11, 1, 18, 30, tzinfo=UTC).timestamp() * 1000)  # Mon 00:00 IST
    assert ema5.since_days(c, 2) == int(datetime(2026, 10, 29, 18, 30, tzinfo=UTC).timestamp() * 1000)  # Fri 00:00 IST


def test_rule_06_setup_stop_one_r_target_and_void():
    c, e = m3([TOUCH, GAP, ("101.5", "101.6", "99.9", "100.1"), ("100.6", "100.7", "98.9", "99"), ("99", "99.2", "98.4", "98.6")])
    r = ema5.scan(c, e, ema5.DEFAULTS)[0][0]
    assert r["setup_extreme"] == D("102")  # highest high from the first gap candle to the confirm candle
    s = ema5.settings_of(ema5.RULE_06)
    e0 = r["entry_ms"]
    tr = ema5.step_trade(ema5.open_trade(r, s, False), {e0: (D("100"), D("100.2"), D("99.5"), D("99.6")),
                                                        e0 + 60_000: (D("99.6"), D("99.7"), D("96.9"), D("97"))})
    assert tr["stop"] == "103" and tr["target"] == "97" and tr["status"] == "win"  # risk 3 → target 3 below
    void = ema5.step_trade(ema5.open_trade(r, s, False), {e0: (D("103.5"), D("104"), D("103"), D("103.2"))})
    assert void["status"] == "void" and ema5.score([void])["trades"] == 0
    assert "void" in ema5.void_text("GOLD", void) and "SL ≈ 103.00\nTarget ≈ 94.20" in ema5.ready_text("GOLD", r, s, False)


def test_rule_06_settings_checks():
    s = ema5.clean({"stop_mode": "setup", "target_mode": "risk", "target_r": "1.5", "stop_buffer": "0"}, ema5.DEFAULTS)
    assert s["stop_mode"] == "setup" and s["target_r"] == "1.5" and s["stop_buffer"] == "0"
    with pytest.raises(ValueError):
        ema5.clean({"stop_mode": "trailing"}, ema5.DEFAULTS)
    with pytest.raises(ValueError):
        ema5.clean({"target_r": "0"}, ema5.DEFAULTS)


# ---- near misses: messages only, never the rule ----------------------------------------------------------------------

def near_case(tmp_path, monkeypatch, patch=None):
    sent = alert_capture.capture(monkeypatch, loop.notify)
    m = replace(store.MARKETS["xau"], live_dir=tmp_path / "live")
    root = tmp_path / "alerts"
    s = store.set_settings(m, {"ema5": {"min_gap": "1", "buys": False, "stop_mode": "setup", "target_mode": "risk", **(patch or {})}}, root)
    return sent, m, root, s


NEAR_FLAT = [("100", "100.2", "99.8", "100")] * 12
NEAR_GAP = ("101.1", "101.5", "101.1", "101.2")  # low 101.10, EMA 100.40: a gap of 0.70, under the filter of 1
NEAR_RET = ("101.2", "101.2", "98.5", "98.7")  # 45 % of the body below the EMA
NEAR_CONF = ("98.7", "98.8", "98", "98.2")


def near_end(n):
    return datetime.fromtimestamp((MS + n * ema5.STEP) / 1000, UTC) + timedelta(seconds=30)


def test_near_miss_messages_a_small_gap_and_the_setup_and_records_the_result_outside_the_live_test(tmp_path, monkeypatch):
    sent, m, root, s = near_case(tmp_path, monkeypatch)
    st = {}
    rows = list(NEAR_FLAT)
    loop.pass_ema5(m, st, s, near_end(len(rows)), root, minutes_of(rows))  # first pass: silent
    assert not sent
    rows.append(NEAR_GAP)
    loop.pass_ema5(m, st, s, near_end(len(rows)), root, minutes_of(rows))
    assert len(sent) == 1 and "EMA5 small gap" in sent[0] and "low 0.70 above EMA 100.40" in sent[0] and "Small gap: 0.70, the rule needs more than 1.00" in sent[0] and "\nNext: " in sent[0] and "NOT A SETUP" in sent[0]
    assert st["ema5"]["status"]["state"] == "watching"  # the rule did not arm
    loop.pass_ema5(m, st, s, near_end(len(rows)) + timedelta(seconds=10), root, minutes_of(rows))
    assert len(sent) == 1  # never twice
    rows.append(NEAR_RET)
    loop.pass_ema5(m, st, s, near_end(len(rows)), root, minutes_of(rows))
    # card rule (86_ALERT_CARDS.md): step 2 is a silent one-line reply under the card; the card carries the details
    assert len(sent) == 2 and sent[1].startswith("↪ Step 2 of 3") and "near miss forming" in sent[1] and alert_capture.capture.posts[1]["silent"]
    assert alert_capture.capture.posts[1]["reply_to"] == 1000  # under the card the small gap created
    card = alert_capture.capture.edits[-1]["text"]
    assert "✓" in card and "Step 1 of 3 · small gap" in card and "● " in card and "SELL return candle" in card and "Small gap: 0.70 at 16:06, the rule needs more than 1.00" in card and "closes ≤ 98.35" in card
    assert not st["ema5"]["near"]  # no trade until it would be ready
    rows.append(NEAR_CONF)
    loop.pass_ema5(m, st, s, near_end(len(rows)), root, minutes_of(rows))
    near = [x for x in sent if "would be ready" in x and "forming" not in x]
    assert len(near) == 1 and "SELL would be ready" in near[0] and "small gap: 0.70" in near[0] and "SL ≈ 102.50" in near[0] and "Next: followed to its SL or target, recorded only" in near[0]
    assert not alert_capture.capture.posts[-1]["silent"]  # step 3 rings
    assert not st["ema5"]["trades"] and not [x for x in sent if "setup ready" in x or "EMA5 forming" in x]  # nothing in the live test
    assert st["ema5"]["near"][0]["status"] == "waiting"
    count = len(sent)
    rows += [("98.2", "98.3", "93", "93.5"), ("93.5", "93.6", "90", "90.4")]  # entry 98.20, risk 4.30, target 93.90
    loop.pass_ema5(m, st, s, near_end(len(rows)), root, minutes_of(rows))
    assert st["ema5"]["near"][0]["status"] == "win" and len(sent) == count + 1  # the result goes on the card (owner 19 Nov)
    assert "near miss Target reached" in sent[-1] and "recorded only" in sent[-1] and not alert_capture.capture.posts[-1]["silent"]
    store.save_state(m, st, root)
    view = store.view(m, root)["ema5"]
    assert view["near_score"]["wins"] == 1 and view["score"]["trades"] == 0
    kinds = {(r["kind"], r["event"]) for r in store.fired(m, root)}
    assert kinds == {("ema5_near", "near_gap"), ("ema5_near", "near_forming"), ("ema5_near", "near_ready"), ("ema5_near", "near_result")}
    assert len({r.get("card") for r in store.fired(m, root)}) == 1  # every step on one card


def test_near_miss_settings_switch_it_off_and_a_real_setup_is_not_a_near_miss(tmp_path, monkeypatch):
    for patch, expect in (({"near_miss": False}, 0), ({"near_gaps": False}, 2), ({"near_min": "0.8"}, 0), ({"near_min": "1"}, 0)):
        d = tmp_path / str(patch).replace(":", "").replace("'", "").replace("{", "").replace("}", "").replace(" ", "")
        sent, m, root, s = near_case(d, monkeypatch, patch)
        st = {}
        rows = list(NEAR_FLAT)
        loop.pass_ema5(m, st, s, near_end(len(rows)), root, minutes_of(rows))
        rows += [NEAR_GAP, NEAR_RET, NEAR_CONF]
        for n in (13, 14, 15):
            loop.pass_ema5(m, st, s, near_end(n), root, minutes_of(rows[:n]))
        assert len(sent) == expect, (patch, sent)
    # a gap the rule itself accepts: the real messages only
    sent, m, root, s = near_case(tmp_path / "real", monkeypatch)
    st = {}
    rows = list(NEAR_FLAT)
    loop.pass_ema5(m, st, s, near_end(len(rows)), root, minutes_of(rows))
    rows += [("102", "102.5", "102", "102.2"), ("102.2", "102.2", "97", "97"), ("97", "97.1", "96", "96.2")]  # gap 1.27
    for n in (13, 14, 15):
        loop.pass_ema5(m, st, s, near_end(n), root, minutes_of(rows[:n]))
    assert sent and not [x for x in sent if "small gap" in x or "near miss" in x] and st["ema5"]["trades"]


def test_near_miss_settings_are_checked_and_defaults_keep_the_rule(tmp_path):
    m = replace(store.MARKETS["xau"], live_dir=tmp_path / "live")
    with pytest.raises(ValueError):
        store.set_settings(m, {"ema5": {"near_min": "-1"}}, tmp_path / "alerts")
    s = store.set_settings(m, {"ema5": {"near_min": "0.25", "near_gaps": False}}, tmp_path / "alerts")["ema5"]
    assert s["near_min"] == "0.25" and s["near_gaps"] is False and s["near_miss"] is True
    assert ema5.DEFAULTS["near_min"] == "0.5" and all(k not in ema5.RULE_06 for k in ("near_miss", "near_gaps", "near_min"))


def test_ema200_tag_is_the_research_label_on_15m_candles_and_needs_216_closed():
    """15M of fifteen recorded minutes, EMA 200 from the first close, side of the newest 15M closed by the time asked
    (research_ema5_sell_ema200_2026-11-09 scripts/split.py context); recorded on the setup, never a filter."""
    minutes = {MS + i * 60_000: (D("100"), D("100.5"), D("99.5"), D("100")) for i in range(15 * 230)}
    up = MS + 15 * 225 * 60_000
    for i in range(15 * 5):  # the last five 15M candles close at 103
        minutes[up + i * 60_000] = (D("103"), D("103.5"), D("102.5"), D("103"))
    end = MS + 15 * 230 * 60_000
    tag = ema5.ema200_side(minutes, end)
    assert tag["side"] == "above" and tag["close"] == 103.0 and tag["bar_ms"] == end - ema5.M15
    assert 100 < tag["ema200"] < 100.2 and tag["dist_atr"] > 0
    assert ema5.ema200_side(minutes, up) == {**ema5.ema200_side(minutes, up), "side": "below"}  # 100 not above 100
    assert ema5.ema200_side(minutes, MS + 15 * 216 * 60_000) is None  # 216 candles closed: index 215, too few
    assert "ABOVE" in ema5.ema200_line(tag) and "not enough" in ema5.ema200_line(None)
    trades = [{"status": "win", "overlap": False, "net_pts": "5", "ema200": {"side": "below"}},
              {"status": "loss", "overlap": False, "net_pts": "-5", "ema200": {"side": "above"}},
              {"status": "win", "overlap": True, "net_pts": "5", "ema200": {"side": "above"}},
              {"status": "win", "overlap": False, "net_pts": "4"}]
    sp = ema5.ema200_split(trades)
    assert sp["below"]["wins"] == 1 and sp["above"]["trades"] == 1 and sp["all"]["trades"] == 3 and sp["untagged"] == 1


def test_loop_records_the_ema200_tag_on_the_setup_trade_and_result(tmp_path, monkeypatch):
    sent = alert_capture.capture(monkeypatch, loop.notify)
    fake = {"side": "below", "close": 98.0, "ema200": 99.5, "dist_atr": -1.2, "bar_ms": MS}
    monkeypatch.setattr(loop, "ema200_tag", lambda m, now, ms: fake)
    m = replace(store.MARKETS["xau"], live_dir=tmp_path / "live")
    root = tmp_path / "alerts"
    s = store.load(m, root)["settings"]
    rows = [("100", "100.2", "99.8", "100")] * 12 + [("100.6", "101.5", "100.6", "101")]
    st = {}
    end = lambda n: datetime.fromtimestamp((MS + n * ema5.STEP) / 1000, UTC) + timedelta(seconds=30)
    loop.pass_ema5(m, st, s, end(len(rows)), root, minutes_of(rows))
    rows += [("101", "101", "98.7", "98.8"), ("98.8", "98.9", "98.2", "98.3")]
    loop.pass_ema5(m, st, s, end(len(rows)), root, minutes_of(rows))
    ready = next(r for r in store.fired(m, root) if r.get("event") == "ready")
    assert "15M EMA200: BELOW (15M close 98.00, EMA200 99.50, 1.20 ATR below)" in ready["detail"]  # the long text stays on the record
    assert st["ema5"]["trades"][0]["ema200"] == fake
    rows += [("98.3", "98.4", "93", "93.5"), ("93.5", "93.6", "88", "88.4")]
    loop.pass_ema5(m, st, s, end(len(rows)), root, minutes_of(rows))
    assert "15M EMA200 at setup: BELOW" in sent[-1] and "Below EMA200: 1/1 wins" in sent[-1]
    fired = {r["event"]: r for r in store.fired(m, root)}
    assert fired["ready"]["ema200"] == fake and fired["result"]["ema200"] == fake


# ---- "show" a near miss (owner 18 Nov): the chain's gaps on the chart, the true reason in words, a Telegram link

def test_a_near_miss_names_the_gaps_the_filter_refused_and_carries_its_story(tmp_path, monkeypatch):
    sent = alert_capture.capture(monkeypatch, loop.notify)
    monkeypatch.setattr("bots.tradegenome_sentinel.appmap.public_url", lambda: "https://t40.example.ts.net")
    m = replace(store.MARKETS["xau"], live_dir=tmp_path / "live")
    root = tmp_path / "alerts"
    s = store.set_settings(m, {"ema5": {"min_gap": "1", "buys": False, "stop_mode": "setup", "target_mode": "risk"}}, root)
    st, rows = {}, list(NEAR_FLAT)
    loop.pass_ema5(m, st, s, near_end(len(rows)), root, minutes_of(rows))
    # a first gap that passes the filter (1.33), then one under it (0.59) closing above the first's high + cancel: the
    # real rule cancels, the near-miss scan (0.5) keeps the chain; then a red return candle
    rows += [("102.0", "102.2", "102.0", "102.0"), ("102.0", "102.7", "101.9", "102.6")]
    loop.pass_ema5(m, st, s, near_end(len(rows)), root, minutes_of(rows))
    rows.append(("102.6", "102.6", "98.4", "98.5"))
    loop.pass_ema5(m, st, s, near_end(len(rows)), root, minutes_of(rows))
    forming = [x for x in sent if "near miss forming" in x]
    assert len(forming) == 1, sent
    assert "(2); the rule needs more than 1.00:" in forming[0] and "16:09 0.59" in forming[0], forming[0]
    fired = [r for r in store.view(m, root)["fired"] if r.get("event") == "near_forming"]
    story = fired[0]["story"]
    assert [g["under"] for g in story["gaps"]] == [False, True] and story["cancel"] == "102.70" and story["need"]
    kb = alert_capture.capture.posts[-1]["buttons"]  # the card's own button: Show on chart at its newest step
    assert kb["inline_keyboard"][-1][0]["text"] == "📈 Show on chart"
    assert kb["inline_keyboard"][-1][0]["web_app"]["url"].startswith("https://t40.example.ts.net/s/gold/?mode=live&story=ema5_near%7Cshort%7C")  # its story (doc 89)


def test_phone_links():
    from bots.tradegenome_sentinel.alerts import notify
    assert notify.phone_url("http://127.0.0.1:8766/?mode=live&tf=3M", "https://h.ts.net") == "https://h.ts.net/s/gold/?mode=live&tf=3M"
    assert notify.phone_url(None, "https://h") is None and notify.phone_url("https://x/", "https://h") is None
    assert notify.with_show(None, None) is None
    kb = {"inline_keyboard": [[{"text": "Left", "callback_data": "left|1"}]]}
    assert notify.with_show(kb, "https://u")["inline_keyboard"] == [kb["inline_keyboard"][0], [{"text": "📈 Show on chart", "web_app": {"url": "https://u"}}, {"text": "↗ Open in TradeGenome", "url": "https://u"}]]


def test_the_library_comparison_runs_ema5_on_its_own_and_the_library_ema_and_leaves_the_module_as_it_was():
    """Plan step 4 (24 Dec 2026): EMA5 moves onto the library EMA only after strategies/live_diff.py and the owner's yes."""
    from bots.tradegenome_sentinel.strategies import live_diff
    flat = [("100", "100.2", "99.8", "100")] * 12
    sell = [("100.6", "101.5", "100.6", "101"), ("101", "101", "98.7", "98.8"), ("98.8", "98.9", "98.2", "98.3")]
    m = minutes_of(flat + sell + [("98.3", "98.4", "93", "93.5"), ("93.5", "93.6", "88", "88.4")])
    _, markets, variants, _, past = live_diff.STRATEGIES["ema5"]
    assert markets == ["xau", "xag", "cl"]
    own_ema = ema5.ema
    runs = {n: live_diff._run(ema5, p, m, ema5.DEFAULTS, 2, "xau", past) for n, p in variants(ema5)}
    assert ema5.ema is own_ema and set(runs) == {"own", "lib_ema"}
    assert runs["own"] == [x for x in ema5.past(m, ema5.DEFAULTS, 2)["setups"] if not x["skipped"] and x["status"] in ("win", "loss")]
    assert len(runs["own"]) == 1 and live_diff.compare(runs["own"], runs["own"])["same"] == 1
    from bots.tradegenome_sentinel.alerts import emabuy  # the EMA 34 of EMA buy reads ema5.ema too: never swapped here
    p = dict(variants(ema5))["lib_ema"]["ema"]
    bars = ema5.m3_candles(m)
    assert p(bars, emabuy.ALPHA) == own_ema(bars, emabuy.ALPHA)
    from bots.tradegenome_sentinel.marks import indicators  # live = the library EMA 5 once warm (owner's yes 24 Dec)
    bars = [(MS + i * ema5.STEP, (D(100 + i % 7), D(101 + i % 7), D(99 + i % 7), D(100 + i % 5))) for i in range(40)]
    lib = indicators.ema_warmed([float(b[1][3]) for b in bars], 5)
    assert lib[24] is not None and all(abs(float(x) - y) < 1e-6 for x, y in zip(ema5.ema(bars), lib) if y is not None)
    assert ema5.ema(bars)[:24] == ema5.first_close_ema(bars)[:24]
