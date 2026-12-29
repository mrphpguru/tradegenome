"""The Mark Library (SB-4 §7d, THUMB RULE SC-1 R18, owner 19 Dec 2026): one catalog (config/marks.json), one calculator
per mark (bots/tradegenome_sentinel/marks/), the same names everywhere. First marks: open lines and round numbers."""
from __future__ import annotations

import json

from datetime import date, datetime
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel import marks
from bots.tradegenome_sentinel.marks import clock, structure
from bots.tradegenome_sentinel.strategies import ir_eval

NY = "America/New_York"
MIN = 60_000


def ms(y, mo, d, h, mi=0, tz=NY):
    return int(datetime(y, mo, d, h, mi, tzinfo=ZoneInfo(tz)).timestamp() * 1000)


def test_the_catalog_names_every_mark_once_and_built_items_parse():
    ids = [m["id"] for m in marks.catalog()["marks"]]
    assert len(ids) == len(set(ids))
    assert {m["family"] for m in marks.catalog()["marks"]} <= set(marks.catalog()["families"])
    for item, ok in (("open:day", True), ("open:week", True), ("open:month", True), ("open:year", False), ("round:50", True),
                     ("round:0.25", True), ("round:-5", False), ("round:x", False), ("session:tokyo_ib", True),
                     ("session:nse_ib", False), ("lvl:prev_day", True), ("vwap:session", False), ("nope:1", False)):
        assert marks.valid(item, "xau") is ok, item
    assert marks.valid("session:nse_ib", "nifty")
    assert marks.name("open:week") == "this week's open" and marks.name("round:50") == "round numbers (every 50)"
    assert marks.name("session:pre_tokyo") == "Pre-Tokyo range (Globex range)"


def test_round_numbers_around_a_price():
    assert structure.round_around(50, 3712.4) == (3750, 3700)
    assert structure.round_around(50, 3700) == (3700, 3700)
    assert structure.round_around(0.25, 31.1) == (31.25, 31.0)
    assert structure.round_around(0.05, 3.333) == (3.35, 3.3)


def test_open_lines_of_the_cme_day_week_and_month():
    """Gold's trading day is the CME day (18:00 New York the evening before → 17:00): Tue 13 Jan 2026 opens Mon 12 Jan
    18:00 NY; the week's first day opened Sun 11 Jan 18:00; the month's first trading day that traded opened Thu 1 Jan 18:00 (the instance ending 1 Jan, New Year, has no candles)."""
    f = {}
    for day, o in ((date(2026, 1, 1), 90.0), (date(2026, 1, 11), 100.0), (date(2026, 1, 12), 110.0)):
        t = ms(day.year, day.month, day.day, 18)
        f[t] = (o, o + 1, o - 1, o)
        f[t + MIN] = (o + 0.5, o + 1, o - 1, o)
    at = ms(2026, 1, 13, 3)
    d = clock.open_price("day", f, "xau", NY, at)
    assert (d["high"], d["from_ms"], d["name"]) == (110.0, ms(2026, 1, 12, 18, 1), "today's open")
    assert clock.open_price("week", f, "xau", NY, at)["high"] == 100.0
    assert clock.open_price("month", f, "xau", NY, at)["high"] == 90.0
    assert clock.open_price("day", f, "xau", NY, ms(2026, 1, 12, 18)) is None  # its first minute has not closed yet


def _sweep_rule(items, target="m.far"):
    return {"ir_version": 1, "vocabulary_version": 1, "key": "marks", "name": "Mark library sweep", "market": "xau", "tf": "1m",
            "tz": NY, "days": ["wed"], "max_trades_per_day": 1, "side": "both", "direction_from": "s",
            "setup": [{"id": "m", "block": "marks", "params": {"items": items}},
                      {"id": "s", "block": "sweep", "window": {"session": "asia"}, "params": {"tf": "1m", "level": "m"}}],
            "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "signal_candle"}},
            "target": {"block": "target", "params": {"kind": "level", "level": target}}}


def test_a_sweep_of_a_round_number_targets_the_next_one():
    """Tue 13 Jan 2026, Asian session (19:00 NY on): price 3712 pokes 3750 and closes back under → sell, target 3700."""
    f, t0 = {}, ms(2026, 1, 13, 19)
    for k in range(240):
        f[t0 + k * MIN] = (3712.0, 3713.0, 3711.0, 3712.0)
    f[t0 + 30 * MIN] = (3745.0, 3751.0, 3744.0, 3746.0)
    f[t0 + 120 * MIN] = (3701.0, 3702.0, 3690.0, 3695.0)  # the target is reached later
    rows = ir_eval.past_ir(_sweep_rule(["round:50"]), f, since_ms=t0 - 3_600_000)["setups"]
    assert len(rows) == 1 and rows[0]["side"] == "short" and float(rows[0]["target"]) == 3700.0 and rows[0]["status"] == "win"
    st = ir_eval.story(_sweep_rule(["round:50"]), f, rows[0]["conf_ms"])
    assert any(ln["label"] == "round number 3750" for ln in st["lines"])


def test_a_sweep_of_todays_open_line():
    f, open_t = {}, ms(2026, 1, 13, 18)  # the CME day of Wed 14 Jan opens Tue 18:00 New York
    f[open_t] = (3720.0, 3721.0, 3719.0, 3720.0)
    t0 = ms(2026, 1, 13, 19)
    for k in range(240):
        f[t0 + k * MIN] = (3712.0, 3713.0, 3711.0, 3712.0)
    f[t0 + 40 * MIN] = (3716.0, 3722.0, 3715.0, 3717.0)  # pokes the open 3720, closes back under
    rows = ir_eval.past_ir(_sweep_rule(["open:day"], target="m.far"), f, since_ms=t0 - 3_600_000)["setups"]
    assert len(rows) == 0  # an open line has no far side: no level target, no trade
    rule = _sweep_rule(["open:day"])
    rule["target"] = {"block": "target", "params": {"kind": "r", "r": 2}}
    rows = ir_eval.past_ir(rule, f, since_ms=t0 - 3_600_000)["setups"]
    assert len(rows) == 1 and rows[0]["side"] == "short" and rows[0]["conf_ms"] == t0 + 41 * MIN
    st = ir_eval.story(rule, f, rows[0]["conf_ms"])
    assert any(ln["label"] == "today's open 3720" for ln in st["lines"])
    assert any("at today's open" in x["text"] for x in st["steps"])


def test_fidelity_places_a_video_example_and_scores_each_reading():
    """SB-4 P4 (owner 19 Dec 2026 "go P4"): the video's example (XAUUSD, a date and time on its chart, a sell with its
    prices) is placed on our gold data and every reading is replayed there; an example on a market or day we have no
    data for is skipped with the reason, never guessed."""
    from bots.tradegenome_sentinel.publiclab import fidelity
    f, t0 = {}, ms(2026, 1, 13, 19)
    for k in range(240):
        f[t0 + k * MIN] = (3712.0, 3713.0, 3711.0, 3712.0)
    f[t0 + 30 * MIN] = (3745.0, 3751.0, 3744.0, 3746.0)  # 19:30 NY: pokes 3750, closes under
    f[t0 + 31 * MIN] = (3746.0, 3747.0, 3745.0, 3746.0)  # the fill: the next minute opens at the close
    f[t0 + 120 * MIN] = (3701.0, 3702.0, 3690.0, 3695.0)
    good = _sweep_rule(["round:50"])
    wrong = _sweep_rule(["round:100"])  # its grid (3700 / 3800) never swept that evening
    readings = [{"key": "A", "ir": good}, {"key": "B", "ir": wrong}]
    examples = [{"at": "6:24", "symbol": "GC", "date": "2026-01-13", "time": "19:31", "tz": NY, "side": "short",
                 "entry": 3756.0, "stop": 3761.0, "target": 3710.0, "result": "win"},  # futures: +10 basis
                {"at": "9:41", "symbol": "NQ", "date": "2026-01-13", "time": "20:06", "tz": NY, "side": "long"},
                {"at": "11:00", "symbol": "XAUUSD", "date": "2023-09-28", "time": "20:01", "tz": NY, "side": "short"},
                {"at": "12:00", "symbol": "XAUUSD", "date": None, "side": "short"}]
    got = fidelity.check(readings, examples, minutes_of=lambda mk, lo, hi: {t: v for t, v in f.items() if lo <= t <= hi})
    a, b = got["A"], got["B"]
    assert a["placed"] == 1 and a["fidelity"] >= 90 and a["examples"][0]["parts"]["offset"] == 10.0
    assert b["placed"] == 1 and b["fidelity"] == 0 and b["examples"][0]["why"] == "our reading took no trade that day"
    why = [e.get("why") for e in a["examples"][1:]]
    assert why == ["NQ is not a market we have data for", "no xau candles on 2023-09-28 (before our data or a closed day)",
                   "no date readable on the chart"]
    assert fidelity.question(examples, b) == "At 6:24 the video sells at 3756 on 2026-01-13; our reading took no trade there. What is different?"
    assert fidelity.question(examples, a) is None


def test_asian_range_then_london_uses_the_next_london_session():
    """Owner 19 Dec 2026 (5 videos): mark the Asian range (19:00–04:00 New York in winter), then trade a sweep of it in
    London. London of the same calendar date (03:00–12:00 New York) comes BEFORE that evening's Asia; the step after
    must use the next London, the one that opens while Asia ends."""
    f, a0 = {}, ms(2026, 1, 13, 19)
    for k in range(17 * 60):  # Tue 19:00 → Wed 12:00 New York
        f[a0 + k * MIN] = (100.0, 100.5, 99.5, 100.0)
    f[a0 + 60 * MIN] = (100.0, 102.0, 99.5, 100.0)  # Asia high 102
    sweep_t = ms(2026, 1, 14, 5)
    f[sweep_t] = (101.0, 102.5, 100.8, 101.0)  # London: pokes 102, closes back
    rule = _sweep_rule(["session:asia"])
    rule["setup"] = [{"id": "b", "block": "box", "params": {"tf": "1m"}, "window": {"session": "asia"}},
                     {"id": "s", "block": "sweep", "params": {"tf": "1m", "level": "b"}, "window": {"session": "london"}}]
    rule["target"] = {"block": "target", "params": {"kind": "r", "r": 1}}
    rows = ir_eval.past_ir(rule, f, since_ms=a0 - 3_600_000)["setups"]
    assert [r["conf_ms"] for r in rows] == [sweep_t + MIN] and rows[0]["side"] == "short"


def test_opening_gaps_of_the_day_and_the_week():
    """gap-1 (owner 28 Dec 2026, NDOG / NWOG): the band between the last close before the trading day (or week) opened and
    its first open, in the library for the whole project (builder, level start, charts)."""
    f = {}
    fri_close, sun_open = ms(2026, 1, 9, 16, 59), ms(2026, 1, 11, 18)  # last minute Friday, the week opens Sunday 18:00
    mon_close, mon_open = ms(2026, 1, 12, 16, 59), ms(2026, 1, 12, 18)  # Tuesday's CME day opens Monday 18:00
    f[fri_close] = (100.0, 100.5, 99.5, 100.0)
    f[sun_open] = (103.0, 103.5, 102.5, 103.0)
    f[mon_close] = (110.0, 110.5, 109.5, 108.0)
    f[mon_open] = (106.5, 107.0, 106.0, 106.5)
    at = ms(2026, 1, 12, 19)
    d = clock.opening_gap("day", f, "xau", NY, at)
    assert (d["low"], d["high"], d["name"], d["from_ms"]) == (106.5, 108.0, "today's opening gap", mon_open + MIN)
    w = clock.opening_gap("week", f, "xau", NY, at)
    assert (w["low"], w["high"], w["name"]) == (100.0, 103.0, "this week's opening gap")
    assert marks.valid("gap:day", "xau") and marks.valid("gap:week", "nifty") and not marks.valid("gap:month", "xau")
    assert marks.value("gap:day", f, "xau", NY, at)["high"] == 108.0
    assert clock.opening_gap("day", f, "xau", NY, mon_open) is None  # its first minute has not closed yet


def test_range_size_skips_a_too_wide_or_too_small_asian_range():
    """range-size-1 (owner 28 Dec 2026, videos 12 and 16): "only if the Asian range is not too small and not too wide",
    measured by the library in ATRs of the range's end; the same rule with a narrower allowance takes no trade."""
    from bots.tradegenome_sentinel.marks import structure
    assert structure.range_size(102.0, 99.5, 1.25) == 2.0 and structure.range_size(1, 0, None) is None
    f, a0 = {}, ms(2026, 1, 13, 19)
    for k in range(-2 * 1440, 17 * 60):  # two days before for the ATR's warm-up
        f[a0 + k * MIN] = (100.0, 100.5, 99.5, 100.0)
    f[a0 + 60 * MIN] = (100.0, 102.0, 99.5, 100.0)
    sweep_t = ms(2026, 1, 14, 5)
    f[sweep_t] = (101.0, 102.5, 100.8, 101.0)
    rule = _sweep_rule(["session:asia"])
    rule["setup"] = [{"id": "b", "block": "box", "params": {"tf": "1m"}, "window": {"session": "asia"}},
                     {"id": "s", "block": "sweep", "params": {"tf": "1m", "level": "b"}, "window": {"session": "london"}}]
    rule["target"] = {"block": "target", "params": {"kind": "r", "r": 1}}
    ok = {**rule, "ways": [{"side": "any", "all": [{"block": "range_size", "params": {"range": ["session:asia"], "tf": "15m", "period": 14, "min_atr": 0.5, "max_atr": 6}}]}]}
    tight = {**rule, "ways": [{"side": "any", "all": [{"block": "range_size", "params": {"range": ["session:asia"], "tf": "15m", "period": 14, "min_atr": 0.5, "max_atr": 1}}]}]}
    assert len(ir_eval.past_ir(ok, f, since_ms=a0 - 3_600_000)["setups"]) == 1
    assert ir_eval.past_ir(tight, f, since_ms=a0 - 3_600_000)["setups"] == []


def test_zones_made_inside_a_session_only():
    """zone-window-1 (owner 28 Dec 2026, videos 13 and 14): a zone start may use only the order blocks / FVGs made inside a
    session of the trading day; the library answers from the zone's making candle."""
    from bots.tradegenome_sentinel.marks import zones
    t0 = ms(2026, 1, 13, 15, 30)
    times = [t0 + k * 5 * MIN for k in range(60)]
    z = {"known": 10}  # made by the candle 16:20–16:25
    assert zones.formed_within(z, times, 5 * MIN, t0, ms(2026, 1, 13, 20))
    assert not zones.formed_within(z, times, 5 * MIN, ms(2026, 1, 13, 19), ms(2026, 1, 14, 4))
    D = ir_eval.Day({}, date(2026, 1, 14), {"tz": NY, "market": "xau", "setup": []})
    of = {"zones": [{"known": 10}], "times": times}
    e = {"zone": 0}
    assert not ir_eval._formed_in(D, {"formed_in": ["session:asia"]}, of, e, 5)  # 16:25 is before Asia (19:00)
    # the 18:00 candle (index 30) closes 18:05, inside the pre-Tokyo (Globex) range 18:00–19:00 of Wednesday's trading day
    assert ir_eval._formed_in(D, {"formed_in": ["session:pre_tokyo"]}, {"zones": [{"known": 30}], "times": times}, e, 5)


def test_the_self_check_fixes_a_rule_that_never_trades_and_uses_pieces_the_ai_left_out(tmp_path):
    """Automation step 1 (owner 28 Dec 2026): before testing, a rule that took no trade on 60 days, or video rules the AI
    called "not fitting" though a block says them, get ONE short AI call; the answer is kept only when our checker finds
    no error and it still trades (a skip check rightly takes fewer trades)."""
    from bots.tradegenome_sentinel.publiclab import draft
    body = {"ir": {"market": "xau", "setup": [{"id": "b", "block": "box"}]}, "not_fitting": ["Avoid Thursdays and Fridays."],
            "transcript": [{"at": "4:53", "text": "Do not trade when the Asian range is excessively wide."}, {"at": "7:14", "text": "Look for a sweep."}]}
    fixed = {"market": "xau", "days": ["mon", "tue", "wed"], "setup": [{"id": "b", "block": "box"}]}
    asked = []
    notes = draft.self_check(body, tmp_path, "k", "m", checker=lambda p: [{"ir": json.loads(open(p).read()), "errors": []}],
                             fixer=lambda t: asked.append(t) or {"ir": fixed, "not_fitting": []},
                             tester=lambda ir: (12, 0) if ir.get("days") else (0, 0))
    assert len(asked) == 1 and "took no trade" in asked[0] and "Avoid Thursdays" in asked[0]
    assert "4:53 Do not trade when the Asian range is excessively wide." in asked[0] and "Look for a sweep" not in asked[0]
    assert body["ir"] == fixed and body["not_fitting"] == []
    assert notes[0].startswith("The self-check made the rule able to trade (12 setups") and "Avoid Thursdays" in notes[1]
    # an answer our checker refuses is never kept
    body2 = {"ir": {"market": "xau", "setup": [{"id": "b"}]}, "not_fitting": ["x"]}
    assert draft.self_check(body2, tmp_path, "k", "m", checker=lambda p: [{"errors": ["bad"]}], fixer=lambda t: {"ir": fixed},
                            tester=lambda ir: (5, 0)) == [] and body2["not_fitting"] == ["x"]
    # checks added but the "not fitting" list came back whole: one more call asks which sentences are still left out
    body3 = {"ir": {"market": "xau", "setup": [{"id": "b"}], "ways": []}, "not_fitting": ["Avoid a wide Asian range.", "Avoid news days."]}
    checked = {"market": "xau", "setup": [{"id": "b"}], "ways": [{"all": [{"block": "range_size"}]}]}
    calls = []
    def fix(t):
        calls.append(t)
        return ({"ir": checked, "not_fitting": body3["not_fitting"], "marks": {"ways[0].all[0]": "2:27", "x": "soon"}} if len(calls) == 1
                else {"not_fitting": ["Avoid news days."]})
    notes3 = draft.self_check(body3, tmp_path, "k", "m", checker=lambda p: [{"ir": json.loads(open(p).read()), "errors": []}],
                              fixer=fix, tester=lambda ir: (9, 0))
    assert len(calls) == 2 and "still does NOT express" in calls[1] and body3["not_fitting"] == ["Avoid news days."]
    assert any("wide Asian range" in n for n in notes3)
    assert body3["marks"] == {"ways[0].all[0]": "2:27"}  # the added check keeps its video time; a non-time is dropped
    # a candle that confirms the entry, in a rule with no candle check, is asked about too
    body4 = {"ir": {"market": "xau", "setup": [{"id": "b", "block": "level"}]}, "not_fitting": [],
             "transcript": [{"at": "4:18", "text": "In London look for a rejection candle or bullish engulfing at the level."}]}
    asked4 = []
    draft.self_check(body4, tmp_path, "k", "m", checker=lambda p: [{"errors": ["x"]}], fixer=lambda t: asked4.append(t) or {}, tester=lambda ir: (5, 0))
    assert len(asked4) == 1 and "4:18 In London look for a rejection candle" in asked4[0]
    body4["ir"]["ways"] = [{"side": "any", "all": [{"block": "candle_side", "params": {"what": "turn"}}]}]
    asked4.clear()
    draft.self_check(body4, tmp_path, "k", "m", checker=lambda p: [{"errors": ["x"]}], fixer=lambda t: asked4.append(t) or {}, tester=lambda ir: (5, 0))
    assert asked4 == []  # the rule already has a candle check: nothing to ask


def test_paper_loads_the_history_its_marks_need():
    """Owner 28 Dec 2026 ("3 days problem must fix"): paper's window holds 3 days; a rule using this month's open, the weekly
    gap or last week's high / low asks for the days those marks need, so paper sees what the backtest sees."""
    from bots.tradegenome_sentinel.alerts import irpaper
    base = _sweep_rule(["session:pre_tokyo"])
    assert marks.lookback_days(base) <= irpaper.WINDOW_DAYS
    assert marks.lookback_days(_sweep_rule(["open:month"])) == 33 and ir_eval.warm_days(_sweep_rule(["open:month"])) >= 33
    assert marks.lookback_days(_sweep_rule(["gap:week", "lvl:prev:ny_cash"])) == 10
    week = _sweep_rule(["session:asia"])
    week["target"] = {"block": "target", "params": {"kind": "level", "level": "lvl:prev_week.high"}}
    assert ir_eval.warm_days(week) >= 16 > irpaper.WINDOW_DAYS


def test_a_range_between_two_times_when_no_session_fits():
    """time-range-1 (owner 28 Dec 2026: "if there is no session defined we can choose time"): the high / low between two clock
    times of the rule's trading day, known at its end; a sweep of it starts a trade like a session's."""
    from bots.tradegenome_sentinel.marks import clock
    assert marks.valid("range:10:00-11:30") and not marks.valid("range:25:00-11:00") and marks.name("range:10:00-11:30") == "the 10:00–11:30 range"
    f, a0 = {}, ms(2026, 1, 13, 10)
    for k in range(6 * 60):  # 10:00–16:00 New York
        f[a0 + k * MIN] = (100.0, 100.5, 99.5, 100.0)
    f[a0 + 30 * MIN] = (100.0, 103.0, 99.5, 100.0)  # the range's high 103
    f[a0 + 150 * MIN] = (102.0, 103.6, 101.8, 102.2)  # 12:30 pokes past 103, closes back
    day0 = ir_eval.Day(f, date(2026, 1, 13), {"tz": NY, "market": "xau", "setup": []}).day_start()
    v = clock.time_range("10:00-11:30", f, NY, a0 + 4 * 3_600_000, day_start=day0)
    assert (v["high"], v["low"], v["from_ms"]) == (103.0, 99.5, a0 + 90 * MIN)
    rule = _sweep_rule(["range:10:00-11:30"])
    rule["days"] = ["tue"]
    rule["setup"] = [{"id": "s", "block": "level", "params": {"tf": "1m", "what": "sweep", "items": ["range:10:00-11:30"], "confirm": "first"},
                      "window": {"from": "11:30", "to": "16:00"}}]
    rule["target"] = {"block": "target", "params": {"kind": "r", "r": 1}}
    rows = ir_eval.past_ir(rule, f, since_ms=a0 - 3_600_000)["setups"]
    assert [r["side"] for r in rows] == ["short"] and rows[0]["conf_ms"] == a0 + 151 * MIN


def test_the_bias_check_reads_sentinels_bias_as_known_at_the_start():
    """Owner 28 Dec 2026 ("we have bias engine … we will use that here to decide"): Only if the stored bias-0.1 (4H, 1H, 30M,
    15M majority) says the trade's way at the start; a label known only later never counts; WAIT = no trade."""
    from bots.tradegenome_sentinel.marks import bias
    f, t0 = {}, ms(2026, 1, 13, 19)
    for k in range(240):
        f[t0 + k * MIN] = (3712.0, 3713.0, 3711.0, 3712.0)
    f[t0 + 30 * MIN] = (3745.0, 3751.0, 3744.0, 3746.0)  # 19:30 NY: the sweep of 3750 → sell
    f[t0 + 31 * MIN] = (3746.0, 3747.0, 3745.0, 3746.0)
    sweep_close = t0 + 31 * MIN

    def runs(labels_at):
        return {tf: [(k, lab, "normal", k)] for tf, (k, lab) in labels_at.items()}

    rule = _sweep_rule(["round:50"])
    rule["target"] = {"block": "target", "params": {"kind": "r", "r": 2}}
    rule["ways"] = [{"side": "any", "all": [{"block": "bias_side", "params": {"side": "with_direction"}}]}]
    try:
        bias._CACHE.clear()
        bias.LOAD = lambda mk: runs({tf: (t0 - 3_600_000, "trending_down") for tf in ("4H", "1H", "30M", "15M")})
        assert bias.bias_at("xau", sweep_close) == "short"
        assert [r["side"] for r in ir_eval.past_ir(rule, f, since_ms=t0 - 3_600_000)["setups"]] == ["short"]
        bias._CACHE.clear()  # the labels that say "down" are known only after the sweep: no trade
        bias.LOAD = lambda mk: runs({tf: (sweep_close + 60_000, "trending_down") for tf in ("4H", "1H", "30M", "15M")})
        assert ir_eval.past_ir(rule, f, since_ms=t0 - 3_600_000)["setups"] == []
        bias._CACHE.clear()  # 2 of 4 down: no strict majority = WAIT
        bias.LOAD = lambda mk: runs({"4H": (t0, "trending_down"), "1H": (t0, "trending_down"), "30M": (t0, "ranging"), "15M": (t0, "trending_up")})
        assert bias.bias_at("xau", sweep_close) == "WAIT" and ir_eval.past_ir(rule, f, since_ms=t0 - 3_600_000)["setups"] == []
    finally:
        bias.LOAD = None
        bias._CACHE.clear()


def test_volume_checks_read_the_stored_minute_volume():
    """volume-1 (owner 29 Dec 2026, "but we have volume so why not"): Only if the last closed candle traded at least N times the
    average of the candles before it, from marks/volume.py (the minutes the loader read, their stored volume); the day's VWAP
    from the same volume. No stored volume (an index) = never true. The minutes themselves stay OHLC: no rule's trades move."""
    from bots.tradegenome_sentinel.marks import volume
    f, t0 = {}, ms(2026, 1, 13, 19)
    for k in range(240):
        f[t0 + k * MIN] = (3712.0, 3713.0, 3711.0, 3712.0)
    f[t0 + 30 * MIN] = (3745.0, 3751.0, 3744.0, 3746.0)  # the sweep of 3750 → sell
    rule = _sweep_rule(["round:50"])
    rule["target"] = {"block": "target", "params": {"kind": "r", "r": 2}}
    plain = ir_eval.past_ir(rule, f, since_ms=t0 - 3_600_000)["setups"]
    assert [r["side"] for r in plain] == ["short"]

    def run(check, vols):
        volume.forget()
        if vols is not None:
            volume.remember("xau", vols)
        r = {**rule, "ways": [{"side": "any", "all": [check]}]}
        return ir_eval.past_ir(r, f, since_ms=t0 - 3_600_000)["setups"]

    spike = {t: (30 if t == t0 + 30 * MIN else 10) for t in f}
    loud = {"block": "volume_level", "params": {"tf": "1m", "side": "above", "mult": 1.5, "period": 5}}
    try:
        assert [r["conf_ms"] for r in run(loud, spike)] == [r["conf_ms"] for r in plain]  # 30 = 3 × the average 10
        assert run(loud, {t: 12 if t == t0 + 30 * MIN else 10 for t in f}) == []  # 1.2 ×
        assert run(loud, None) == [] and run(loud, {**spike, t0 + 28 * MIN: None}) == []  # unknown volume: not true
        assert run({"block": "volume_level", "params": {"tf": "1m", "side": "below", "mult": 1, "period": 5}}, spike) == []
        assert volume.candle("xau", t0 + 25 * MIN, 5) == 50.0 and volume.ratio("xau", [t0 + k * MIN for k in range(31)], 30, 1, 5) == 3.0
        # VWAP: the day's minutes sat near 3712, the sweep candle closed 3746 above it: "above" passes, "the trade's side" (a sell) not
        assert len(run({"block": "price_vs_vwap", "params": {"tf": "1m", "side": "above"}}, spike)) == 1
        assert run({"block": "price_vs_vwap", "params": {"tf": "1m", "side": "with_direction"}}, spike) == []
        assert run({"block": "price_vs_vwap", "params": {"tf": "1m", "side": "above"}}, None) == []
        volume.remember("xau", spike)
        st = ir_eval.story({**rule, "ways": [{"side": "any", "all": [loud]}]}, f, plain[0]["conf_ms"])
        assert "volume 3.00× the average of the 5" in json.dumps(st, ensure_ascii=False)
    finally:
        volume.forget()


def test_an_index_reads_its_front_futures_volume(monkeypatch):
    """Owner 29 Dec 2026 ("NIFTY, BANKNIFTY will have volume of future"): the index chart stays the index; each minute's volume
    is the front-month future's of the same minute (config/option_underlyings.json volume_from_future), a week's roll before
    expiry; a crypto market keeps its own stored volume."""
    from bots.tradegenome_sentinel.options import catalog, series
    from bots.tradegenome_sentinel.strategies import bench
    u = catalog.underlying_of_market("nifty")
    assert u["volume_from_future"] == "NSE:NIFTY:FUT:" and u["volume_roll_days"] == 7 and bench.front_future("nifty") is None
    asked = {}

    def fake(conn, und, lo, hi, volumes=None):
        asked.update(und)
        volumes.update({1: 500, 2: None})
        return {}
    monkeypatch.setattr(series, "front_minutes", fake)
    rows = [(1, 0, 0, 0, 0, 0), (2, 0, 0, 0, 0, 0), (3, 0, 0, 0, 0, 0)]  # the index's own volume (0) is never used
    assert bench._volumes(None, "nifty", 0, 9, rows) == {1: 500, 2: None, 3: None}
    assert asked == {"future_prefix": "NSE:NIFTY:FUT:", "roll_days_before_expiry": 7}
    assert bench._volumes(None, "xau", 0, 9, [(1, 0, 0, 0, 0, 42)]) == {1: 42}


def test_rsi_inside_a_band_turned_over_for_sells(monkeypatch):
    """Owner 29 Dec 2026 (video 84: "RSI 30 to 35 for buys, about 70 for sells"): Only if the last closed RSI is inside a band;
    with mirror a sell needs 100 - high to 100 - low."""
    D = ir_eval.Day({}, date(2026, 1, 13), _sweep_rule(["round:50"]))
    D.t = 10 * 3_600_000
    def at(rsi):
        monkeypatch.setattr(ir_eval, "_rsi_day", lambda D_, tf, n: ([(0, (1, 1, 1, 1), rsi)], {0: 0}))
    p = {"tf": "1h", "period": 14, "low": 30, "high": 35, "mirror": True}
    for rsi, buy, sell in ((32, True, False), (36, False, False), (67, False, True), (None, False, False)):
        at(rsi)
        D.dir = 1
        assert ir_eval.c_rsi_band(D, p) is buy, rsi
        D.dir = -1
        assert ir_eval.c_rsi_band(D, p) is sell, rsi
    at(32)
    assert ir_eval.c_rsi_band(D, {**p, "mirror": False}) is True  # one band for both sides


def test_room_to_the_next_level_before_the_target():
    """room-1 (owner 29 Dec 2026, video 85 "skip if 2R can't be reached before a higher-timeframe level"; "Sentinel's liquidity
    levels can be added the same way"): at the fill, the nearest ticked level in the trade's way must be at least the target's R
    (or min_r) from the entry; Sentinel's active liquidity levels (marks/liquidity.py) count like any Mark Library level."""
    from bots.tradegenome_sentinel.marks import liquidity
    f, t0 = {}, ms(2026, 1, 13, 19)
    for k in range(240):
        f[t0 + k * MIN] = (3712.0, 3713.0, 3711.0, 3712.0)
    f[t0 + 30 * MIN] = (3745.0, 3751.0, 3744.0, 3746.0)  # the sweep of 3750 → sell; entry 3712 next minute, stop 3751: 1R = 39
    rule = _sweep_rule(["round:50"])
    rule["target"] = {"block": "target", "params": {"kind": "r", "r": 2}}

    class Lv:
        def __init__(self, price, side="sell_side", kind="liq.level", tf="1H"):
            self.price, self.side, self.kind, self.tf = price, side, kind, tf

        def state_at(self, t):
            return "active"

    def run(levels, **p):
        liquidity.LOAD = lambda m, f_: levels
        r = {**rule, "ways": [{"side": "any", "all": [{"block": "room_to_level", "params": {"items": ["liq:all"], "of": "target", **p}}]}]}
        try:
            return ir_eval.past_ir(r, f, since_ms=t0 - 3_600_000)["setups"]
        finally:
            liquidity.LOAD = None

    assert len(run([])) == 1  # nothing in the way: room
    assert run([Lv(3650.0)]) == []  # 62 below = 1.6R < the 2R target
    assert len(run([Lv(3600.0), Lv(3800.0, "buy_side")])) == 1  # 2.9R below; a level above does not block a sell
    assert len(run([Lv(3650.0)], of="fixed", min_r=1.5)) == 1 and run([Lv(3650.0)], of="fixed", min_r=1.8) == []
    liquidity.LOAD = lambda m, f_: [Lv(3600.0)]
    try:
        r = {**rule, "ways": [{"side": "any", "all": [{"block": "room_to_level", "params": {"items": ["liq:all"], "of": "target"}}]}]}
        st = ir_eval.story(r, f, ir_eval.past_ir(r, f, since_ms=t0 - 3_600_000)["setups"][0]["conf_ms"])
        assert "room 2.9R to Sentinel 1H low at 3,600.00, needed 2.0R" in json.dumps(st, ensure_ascii=False) or \
            "room 2.9R to Sentinel 1H low at 3600.00, needed 2.0R" in json.dumps(st, ensure_ascii=False)
    finally:
        liquidity.LOAD = None
    # a round number counts too: the next 50 below 3712 is 3700, 0.3R away
    r = {**rule, "ways": [{"side": "any", "all": [{"block": "room_to_level", "params": {"items": ["round:50"], "of": "target"}}]}]}
    assert ir_eval.past_ir(r, f, since_ms=t0 - 3_600_000)["setups"] == []
    assert marks.valid("liq:4h", "xau") and marks.valid("liq:all", "ng") and not marks.valid("liq:all", "mcx_gold") and marks.lookback_days(r) == 0
    assert marks.lookback_days({"ways": [{"all": [{"params": {"items": ["liq:1h"]}}]}]}) == 30


def test_the_bias_check_chooses_its_timeframes_and_can_be_not_against():
    """bias-tfs-1 (owner 29 Dec 2026: "let's video decide or need person"): the voting timeframes come from the rule (Sentinel's
    usual four, the ones above the chart, or a named set such as a video's "Daily bias"); not_against lets WAIT through and
    stops only the opposite bias. The usual four with a majority stay Sentinel's own bias exactly."""
    from bots.tradegenome_sentinel.marks import bias
    f, t0 = {}, ms(2026, 1, 13, 19)
    for k in range(240):
        f[t0 + k * MIN] = (3712.0, 3713.0, 3711.0, 3712.0)
    f[t0 + 30 * MIN] = (3745.0, 3751.0, 3744.0, 3746.0)  # the sweep of 3750 → sell
    rule = _sweep_rule(["round:50"])
    rule["target"] = {"block": "target", "params": {"kind": "r", "r": 2}}
    # today's gold at 15:02 IST: 4H down, Daily flat, 1H / 30M / 15M up → Sentinel's bias long
    labels = {"1D": "ranging", "4H": "trending_down", "1H": "trending_up", "30M": "trending_up", "15M": "trending_up", "5M": "ranging"}

    def run(**p):
        r = {**rule, "ways": [{"side": "any", "all": [{"block": "bias_side", "params": {"side": "with_direction", **p}}]}]}
        return [x["side"] for x in ir_eval.past_ir(r, f, since_ms=t0 - 3_600_000)["setups"]]
    try:
        bias._CACHE.clear()
        bias.LOAD = lambda mk: {tf: [(t0 - 3_600_000, lab, "normal", t0 - 3_600_000)] for tf, lab in labels.items()}
        assert bias.frames("usual") == ("4H", "1H", "30M", "15M") and bias.frames("above", "5m") == ("4H", "1H", "30M")
        assert bias.frames("above", "1h") == ("1D", "4H") and bias.frames("4h_1d") == ("1D", "4H") and bias.frames("1d") == ("1D",)
        assert bias.decide_at("xau", t0, bias.frames("usual"))["bias"] == bias.bias_at("xau", t0) == "long"
        assert run() == [] and run(mode="not_against") == []  # the sell is against Sentinel's long bias either way
        assert run(frames="4h") == ["short"]  # the 4H alone says down: with a sell
        assert run(frames="1d") == [] and run(frames="1d", mode="not_against") == ["short"]  # Daily flat = WAIT: only not_against
        assert run(frames="above") == []  # 5M chart... this rule's chart is 1M: 4H down, 1H + 30M up → long
        assert run(frames="4h_1d", agree="all") == [] and run(frames="4h_1d", agree="all", mode="not_against") == ["short"]
        r = {**rule, "ways": [{"side": "any", "all": [{"block": "bias_side", "params": {"side": "with_direction", "frames": "4h"}}]}]}
        st = ir_eval.story(r, f, ir_eval.past_ir(r, f, since_ms=t0 - 3_600_000)["setups"][0]["conf_ms"])
        assert "bias short (4H down), with a sell" in json.dumps(st, ensure_ascii=False)
    finally:
        bias.LOAD = None
        bias._CACHE.clear()


def test_the_entry_waits_for_a_smaller_timeframe_to_confirm():
    """mtf-entry-1 (owner 29 Dec 2026: "signal in one time frame, entry exit on another … it might be any time frame"): after the
    start the entry watches its own smaller timeframe for within_min minutes; the first candle that confirms the trade's way becomes
    the signal candle (entry, stop at the signal candle); none in time = no trade; the trade keeps the start's time as its key."""
    f, t0 = {}, ms(2026, 1, 13, 19)
    for k in range(240):
        f[t0 + k * MIN] = (3712.0, 3713.0, 3711.0, 3712.0)
    f[t0 + 30 * MIN] = (3745.0, 3751.0, 3744.0, 3746.0)  # the sweep of 3750 → sell, start at 19:31
    rule = _sweep_rule(["round:50"])
    rule["target"] = {"block": "target", "params": {"kind": "r", "r": 2}}
    plain = ir_eval.past_ir(rule, f, since_ms=t0 - 3_600_000)["setups"]
    assert len(plain) == 1 and float(plain[0]["stop"]) == 3751.0

    def run(f_, **p):
        r = {**rule, "entry": {"block": "order", "params": {"type": "close", "wait_tf": "1m", "within_min": 5, **p}}}
        return ir_eval.past_ir(r, f_, since_ms=t0 - 3_600_000)["setups"]
    # flat 1M candles never close the trade's way: no trade
    assert run(f) == []
    g = dict(f)
    g[t0 + 33 * MIN] = (3712.0, 3714.0, 3709.0, 3710.0)  # 19:33 a red 1M candle: closes the sell's way
    got = run(g)
    assert len(got) == 1 and got[0]["conf_ms"] == plain[0]["conf_ms"] and got[0]["side"] == "short"
    assert got[0]["entry_ms"] == t0 + 34 * MIN and float(got[0]["stop"]) == 3714.0  # entered after it, stop above that 1M candle
    h = dict(f)
    h[t0 + 40 * MIN] = (3712.0, 3714.0, 3709.0, 3710.0)  # 9 minutes after the start: too late for within 5
    assert run(h) == [] and len(run(h, within_min=15)) == 1
    st = ir_eval.story({**rule, "entry": {"block": "order", "params": {"type": "close", "wait_tf": "1m", "within_min": 5}}}, g, got[0]["conf_ms"])
    assert any(s["step"] == "Entry on 1M" and "a candle closed the trade's way on 1M" in s["text"] for s in st["steps"])


def test_exits_read_their_own_timeframe():
    """mtf-exit-1 (owner 29 Dec 2026: "entry exit on another … it might be any time frame"): candle_exit closes the trade when a
    candle of its own timeframe closes against it past the library EMA; a refined 1M entry keeps the rule's timeframe for following
    the trade (trails, exits)."""
    f, t0 = {}, ms(2026, 1, 13, 19)
    for k in range(-360, 600):  # from 13:00: the EMA (warm-up 5 × period candles) is ready before the trade
        f[t0 + k * MIN] = (3712.0, 3713.0, 3711.0, 3712.0)
    f[t0 + 30 * MIN] = (3745.0, 3751.0, 3744.0, 3746.0)  # the sweep of 3750 → sell, entry 3712 at 19:31, stop 3751
    for k in range(60, 120):  # from 20:00 price climbs (against the sell) but stays under the 3751 stop
        f[t0 + k * MIN] = (3712.0 + (k - 60) * 0.5, 3713.0 + (k - 60) * 0.5, 3711.5 + (k - 60) * 0.5, 3712.5 + (k - 60) * 0.5)
    rule = _sweep_rule(["round:50"])
    rule["target"] = {"block": "target", "params": {"kind": "r", "r": 5}}
    base = ir_eval.past_ir(rule, f, since_ms=t0 - 3_600_000)["setups"]
    assert len(base) == 1 and base[0]["exit_kind"] != "candle close"
    r15 = {**rule, "exit": [{"block": "candle_exit", "params": {"tf": "15m", "line": "ema", "period": 3}}]}
    got = ir_eval.past_ir(r15, f, since_ms=t0 - 3_600_000)["setups"]
    assert len(got) == 1 and got[0]["exit_kind"] == "candle close" and got[0]["exit_ms"] < base[0]["exit_ms"]
    assert (got[0]["exit_ms"] - MIN - ms(2026, 1, 13, 0)) % (15 * MIN) == 0  # out at a 15M candle's close (+ one minute)
    r5 = {**rule, "exit": [{"block": "candle_exit", "params": {"tf": "5m", "line": "ema", "period": 3}}]}
    got5 = ir_eval.past_ir(r5, f, since_ms=t0 - 3_600_000)["setups"]
    assert got5[0]["exit_kind"] == "candle close" and got5[0]["exit_ms"] <= got[0]["exit_ms"]  # the 5M sees it no later
    assert "candle_exit" in ir_eval.EXITS and ir_eval.coverage(r15) == []
