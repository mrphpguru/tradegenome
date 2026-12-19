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
            "tz": NY, "days": ["tue"], "max_trades_per_day": 1, "side": "both", "direction_from": "s",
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
    f, open_t = {}, ms(2026, 1, 12, 18)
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
