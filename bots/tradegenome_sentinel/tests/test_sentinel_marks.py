"""The Mark Library (SB-4 §7d, THUMB RULE SC-1 R18, owner 19 Dec 2026): one catalog (config/marks.json), one calculator
per mark (bots/tradegenome_sentinel/marks/), the same names everywhere. First marks: open lines and round numbers."""
from __future__ import annotations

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
