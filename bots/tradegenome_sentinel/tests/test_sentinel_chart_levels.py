"""Levels on the charts (TODO LV-6): the stored rows are the Mark Library's answers, a day added live equals one first fill,
and a chart at a replay time draws only what was known then."""
from __future__ import annotations

import json
import random
import shutil
import subprocess
from datetime import UTC, datetime
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel import marks, markets
from bots.tradegenome_sentinel.marks import chart_levels, indicators, lines_job
from bots.tradegenome_sentinel.strategies import levels

MIN, DAY = 60_000, 86_400_000
START = int(datetime(2026, 11, 2, tzinfo=UTC).timestamp() * 1000)  # a Monday
JS = lines_job.REPO / "bots/tradegenome_sentinel/viewer/static/chartlevels.js"


@pytest.fixture(scope="module")
def minutes() -> dict:
    rnd, out, px = random.Random(5), {}, 4000.0
    for t in range(START, START + 37 * DAY, MIN):
        o, px = px, px + rnd.gauss(0, 0.6)
        out[t] = tuple(Decimal(f"{x:.2f}") for x in (o, max(o, px) + 0.2, min(o, px) - 0.2, px))  # as MySQL gives them
    return out


@pytest.fixture
def job(minutes, monkeypatch, tmp_path):
    monkeypatch.setattr(lines_job, "OUT", tmp_path)
    monkeypatch.setattr(markets, "keys", lambda: ("xau",))
    asked = []

    def run(now, done):
        def load(m, lo, hi):
            asked.append((lo, hi))
            return {t: v for t in range(lo, min(hi, now), MIN) if (v := minutes.get(t))}
        return chart_levels.run_due(now, done, load, log=lambda s: None)
    run.asked = asked
    return run


def test_the_rows_are_the_librarys_levels(job, minutes):
    now = START + 36 * DAY + 12 * 60 * MIN
    assert job(now, {}) == 1
    body = chart_levels.read("xau")
    assert body["rounds"] == marks.entry("round")["param"]["suggest"]["xau"] and len(body["days"]) > 20
    for r in body["days"][-8:]:
        noon = r["from_ms"] + 14 * 60 * MIN
        v = levels.value("lvl:prev_week", minutes, "xau", "Europe/London", noon)
        assert r["week"] == [float(v["high"]), float(v["low"])]
        for p in ("day", "week", "month"):
            o = marks.value(f"open:{p}", minutes, "xau", "Europe/London", noon)
            assert r[f"open_{p}"] == [float(o["high"]), o["from_ms"]] and o["from_ms"] <= noon
    assert max(hi - lo for lo, hi in job.asked) <= DAY  # never more than a day read at once


def test_a_day_added_live_equals_one_fill_and_each_day_runs_once(job):
    done, now = {}, START + 33 * DAY
    for t in range(now, now + 3 * DAY + 1, 60 * MIN):
        job(t, done)
    live = chart_levels.read("xau")
    assert job(now + 3 * DAY + 5 * MIN, done) == 0
    chart_levels.path_of("xau").unlink()
    job(now + 3 * DAY, {})
    assert live["days"] == chart_levels.read("xau")["days"]


def test_a_day_without_its_first_minute_waits_and_a_missing_file_is_said(job, minutes):
    assert "error" in chart_levels.read("xau")
    done, first = {}, START + 60 * DAY  # no candles there at all
    assert job(first, done) == 1 and job(first + MIN, done) == 0  # looked at again in five minutes, not every round
    assert chart_levels.read("xau")["days"][-1]["to_ms"] < START + 40 * DAY


def test_a_market_that_fails_never_holds_up_the_others(minutes, monkeypatch, tmp_path):
    monkeypatch.setattr(lines_job, "OUT", tmp_path)
    monkeypatch.setattr(markets, "keys", lambda: ("xau", "xag"))

    def load(m, lo, hi):
        if m == "xau":
            raise RuntimeError("database restart")
        return {t: v for t in range(lo, hi, MIN) if (v := minutes.get(t))}
    done, said, now = {}, [], START + 33 * DAY + 12 * 60 * MIN
    assert [chart_levels.run_due(now + i * 10_000, done, load, said.append) for i in range(3)] == [1, 1, 0]  # one market a round
    assert "xau levels failed: RuntimeError" in said[0] and "error" in chart_levels.read("xau") and chart_levels.read("xag")["days"]
    assert chart_levels.run_due(now + chart_levels.RETRY_MS, done, load, said.append) == 1  # five minutes later, again


def test_every_chart_market_has_a_zone_and_a_step():
    for m in markets.keys():
        assert chart_levels.zone(m) in ("Europe/London", "Asia/Kolkata")
    assert indicators.settings("trendline")["chart"]["keep_days"] >= 30


@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
def test_replay_draws_only_what_was_known_then_each_in_its_own_colour():
    days = [{"from_ms": 0, "to_ms": 90, "week": [9, 5], "open_day": [7, 1], "open_week": [7, 1], "open_month": None},
            {"from_ms": 100, "to_ms": 190, "week": [9, 5], "open_day": [8, 101], "open_week": [7, 1], "open_month": [6, 1]}]
    code = f"""const L = new Function(require("fs").readFileSync({json.dumps(str(JS))}, "utf8") + "; return ChartLevels;")(), d = {json.dumps(days)};
    const all = L.load({{ week: true, open_day: true, open_week: true, open_month: true, round: true, step: 25 }});
    console.log(JSON.stringify([L.at(d, 100, all).map((x) => x.name), L.at(d, 150, all).map((x) => [x.name, x.price]), L.at(d, 95, all)[2].price,
      new Set(L.at(d, 150, all).map((x) => x.token)).size, L.at(d, -1, all), L.any(L.load(null)), L.step(all, [10, 25, 50]), L.step(all, [0.25, 0.5, 1]),
      L.rounds(0.5, 48.9, 50.6), L.rounds(1, 0, 1000)]))"""
    r = json.loads(subprocess.run(["node", "-e", code], check=True, capture_output=True, text=True).stdout)
    assert r[0] == ["Prev week high", "Prev week low", "Week open", "Month open"]  # the day's first minute has not closed yet
    assert r[1] == [["Prev week high", 9], ["Prev week low", 5], ["Day open", 8], ["Week open", 7], ["Month open", 6]]
    assert r[2] == 7 and r[3] == 5 and r[4] == [] and r[5] is False  # everything is off until ticked
    assert r[6] == 25 and r[7] == 0.5 and r[8] == [49, 49.5, 50, 50.5] and r[9] == []
