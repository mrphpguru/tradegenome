"""Trend lines on the charts (TODO PA-8): what the chart-lines job stores is the Mark Library's answer, a live run candle by
candle gives the same file as one run over everything, and a chart at a replay time draws only what was known then."""
from __future__ import annotations

import json
import random
import shutil
import subprocess
from datetime import UTC, datetime

import pytest

from bots.tradegenome_sentinel import markets
from bots.tradegenome_sentinel.marks import indicators, lines_job, structure

MIN, DAY = 60_000, 86_400_000
START = int(datetime(2026, 11, 2, tzinfo=UTC).timestamp() * 1000)
JS = lines_job.REPO / "bots/tradegenome_sentinel/viewer/static/trendlines.js"


@pytest.fixture(scope="module")
def minutes() -> dict:
    rnd, out, px = random.Random(5), {}, 4000.0
    for t in range(START, START + 32 * DAY, MIN):
        o, px = px, px + rnd.gauss(0, 0.6)
        out[t] = (o, max(o, px) + 0.2, min(o, px) - 0.2, px)
    return out


@pytest.fixture
def job(minutes, monkeypatch, tmp_path):
    monkeypatch.setattr(lines_job, "OUT", tmp_path)
    monkeypatch.setattr(markets, "keys", lambda: ("xau",))
    st = indicators.settings("trendline")
    small = {**st, "max_age": 48, "chart": {"tfs_by_venue": {"coindcx": ["15m", "1h"]}, "keep_days": 20}}  # a short look-back: a quick test
    real = indicators.settings
    monkeypatch.setattr(indicators, "settings", lambda mark: small if mark == "trendline" else real(mark))
    return lambda now, done: lines_job.run_due(now, done, lambda m, lo, hi: {t: v for t, v in minutes.items() if lo <= t < hi}, log=lambda s: None)


def stored(tf):
    return json.loads(lines_job.path_of("xau", tf).read_text(encoding="utf-8"))


def test_live_runs_give_the_file_of_one_run_and_each_close_runs_once(job):
    end, done = START + 32 * DAY, {}
    assert job(end - DAY + 30_000, done) == 2 and job(end - DAY + 40_000, done) == 0  # nothing closed in between
    assert job(end - DAY + 15 * MIN + 30_000, done) == 1  # only the 15M candle
    for now in range(end - DAY + 30 * MIN + 30_000, end + 31_000, 15 * MIN):
        job(now, done)
    live = {tf: stored(tf) for tf in ("15m", "1h")}
    for tf in live:
        lines_job.path_of("xau", tf).unlink()
    job(end + 30_000, {})
    for tf in live:
        assert live[tf] == stored(tf) and len(live[tf]["lines"]) > 5


def test_the_stored_lines_are_the_librarys_and_carry_when_they_were_known(minutes):
    rows = lines_job.candles({t: v for t, v in minutes.items() if t < START + 12 * DAY}, 15)
    st, got = indicators.settings("trendline"), lines_job.lines_of(rows, 15)
    lib = structure.trend_lines(rows, swing=st["swing"])["lines"]
    assert len(got) == len(lib) > 5
    t = [r[0] for r in rows]
    for a, b in zip(got, lib):
        assert a["known_ms"] == t[b["known"]] + 15 * MIN and a["path"][0][0] == t[b["p1"]]
        assert all(p == round(structure.line_at(b, t.index(ms)), 4) for ms, p in a["path"])
        assert all(k - ms >= (st["swing"] + 1) * 15 * MIN for ms, _, k in a["touches"])  # a swing counts only once confirmed


def test_minutes_read_in_pieces_give_the_candles_of_the_whole_span(minutes, monkeypatch):
    """The first fill reads most of a year: a few days in memory at a time, and not one candle or line differs."""
    holes = {t: v for t, v in minutes.items() if not START + 9 * DAY < t < START + 12 * DAY and t % 7_200_000 > 3 * MIN}  # days and minutes missing
    spans = {5: (START + 3 * DAY + 7 * MIN, START + 31 * DAY + 5 * MIN), 60: (START - DAY, START + 30 * DAY + 60 * MIN), 240: (START + DAY + 90 * MIN, START + 40 * DAY)}
    asked = []

    def load(market, lo, hi):
        asked.append((lo, hi))
        return {t: v for t, v in holes.items() if lo <= t < hi}
    monkeypatch.setattr(lines_job, "CHUNK_DAYS", 4)
    got = lines_job.candles_of(load, "xau", spans)
    for tf_min, (lo, hi) in spans.items():
        assert got[tf_min] == lines_job.candles({t: v for t, v in holes.items() if lo <= t < hi}, tf_min) and len(got[tf_min]) > 100
    assert max(hi - lo for lo, hi in asked) == 4 * DAY and all(a[1] == b[0] for a, b in zip(asked, asked[1:]))
    assert lines_job.candles_of(lambda *a: {}, "xau", spans) == {5: [], 60: [], 240: []}


def test_a_chart_only_reads_the_file(job):
    assert "error" in lines_job.read("xau", "15m", 0, 1)
    job(START + 32 * DAY + 30_000, {})
    whole = lines_job.read("xau", "15m", 0, START + 40 * DAY)["lines"]
    some = lines_job.read("xau", "15m", START + 30 * DAY, START + 31 * DAY)["lines"]
    assert whole and some and len(some) < len(whole)


@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
def test_every_line_shown_has_its_own_colour():
    code = f"""const T = new Function(require("fs").readFileSync({json.dumps(str(JS))}, "utf8") + "; return TrendLines;")();
    const on = T.TFS.flatMap((tf) => [1, -1].map((side) => ({{ tf, side, on: true }}))), gone = {{ tf: "15m", side: 1, on: false }};
    console.log(JSON.stringify([T.colors(on), T.colors([gone, gone, on[2], gone, on[3], gone]), T.colors(Array(12).fill(gone))]))"""
    every, mixed, many = json.loads(subprocess.run(["node", "-e", code], check=True, capture_output=True, text=True).stdout)
    assert len(set(every)) == 8 and len(set(mixed)) == 6 and mixed[2:5:2] == ["dn", "up"]  # a line in force keeps its colour
    assert len(many) == 12 and len(set(many)) == 8


@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
def test_replay_draws_only_what_was_known_then():
    ln = {"side": -1, "known_ms": 600, "end_ms": 1000, "ended": "broken", "touches": [[100, 10, 200], [500, 14, 600], [700, 16, 800]],
          "path": [[100, 10], [500, 14], [700, 16], [900, 18]]}
    code = f"""const T = new Function(require("fs").readFileSync({json.dumps(str(JS))}, "utf8") + "; return TrendLines;")(), l = {json.dumps(ln)};
    console.log(JSON.stringify([T.at(l, 599, true), T.at(l, 600, false), T.at(l, 850, false), T.at(l, 1000, false), T.at(l, 1000, true),
      T.at({{...l, ended: "replaced"}}, 1000, true), T.at(l, 1000 + 6 * 86400000, true), T.load({{tfs: ["2m", "1h"], on: true}}), T.load(null),
      T.yAt([[0, 0], [10, 10]], 5), T.yAt([[0, 0], [10, 10]], 20)]))"""
    r = json.loads(subprocess.run(["node", "-e", code], check=True, capture_output=True, text=True).stdout)
    assert r[0] is None  # its second touch is not confirmed yet
    assert r[1] == {"side": -1, "on": True, "path": [[100, 10], [500, 14], [600, 15]], "touches": [[100, 10], [500, 14]]}
    assert r[2]["path"][-1] == [850, 17.5] and len(r[2]["touches"]) == 3 and r[2]["on"]
    assert r[3] is None and r[4]["on"] is False and r[5] is None and r[6] is None  # broken: only when asked, for a few days
    assert r[7] == {"on": True, "broken": False, "tfs": ["1h"]} and r[8] == {"on": False, "broken": False, "tfs": ["15m"]}
    assert r[9] == 5 and r[10] == 20
