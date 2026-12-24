"""Fixed-timeframe EMA fema-0.1 (viewer/fixed_ema.py, indicators.js FEMA, app.js ⚙ Chart menu). Display only."""
from __future__ import annotations

import json
import shutil
import subprocess
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.data.bars import Timeframe
from bots.tradegenome_sentinel.viewer import fixed_ema as fe

STATIC = Path(__file__).resolve().parents[1] / "viewer/static"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")


def rows(n, step=900, t0=1_780_000_200 - 1_780_000_200 % 900):
    return [(t0 + i * step, t0 + (i + 1) * step, 10.0 + i, 11.0 + i, 9.0 + i, 10.5 + i) for i in range(n)]


def test_ema_seeds_with_the_mean_then_smooths_and_matches_the_chart_ema():
    r = rows(5)
    got = fe.ema(r, 3, "close")
    assert [ct for ct, _ in got] == [r[2][1], r[3][1], r[4][1]]
    assert got[0][1] == pytest.approx((10.5 + 11.5 + 12.5) / 3)
    assert got[1][1] == pytest.approx(0.5 * 13.5 + 0.5 * got[0][1])
    assert fe.ema(r, 6, "close") == []
    assert fe.ema(r, 2, "hl2")[0][1] == pytest.approx((10 + 11) / 2)


def test_merge_builds_epoch_buckets_and_drops_an_unfinished_one():
    r = rows(10, step=900)  # 2.5 hours of 15M from an hour boundary? align to the hour first
    t0 = r[0][0] - r[0][0] % 3600
    r = [(t0 + i * 900, t0 + (i + 1) * 900, 1.0 + i, 2.0 + i, 0.5 + i, 1.5 + i) for i in range(10)]
    m = fe.merge(r, 3600)
    assert len(m) == 2  # the third hour has only two 15M candles: not closed
    assert m[0] == (t0, t0 + 3600, 1.0, 5.0, 0.5, 4.5)


def test_window_keeps_the_value_before_the_first_candle():
    pts = [(100, 1.0), (200, 2.0), (300, 3.0), (400, 4.0)]
    assert fe.window(pts, 250, 300) == [(200, 2.0), (300, 3.0)]
    assert fe.window(pts, 50, 150) == [(100, 1.0)]
    assert fe.window(pts, 500, 600) == [(400, 4.0)]


def test_parse_and_source_timeframes():
    q = lambda **k: {a: [str(b)] for a, b in k.items()}  # noqa: E731
    assert fe.parse(q(tf="15M", n=200, src="close", **{"from": 1, "to": 2})) == (900, 200, "close", 1, 2)
    assert isinstance(fe.parse(q(tf="7X", n=200, **{"from": 1, "to": 2})), str)
    assert isinstance(fe.parse(q(tf="15M", n=1, **{"from": 1, "to": 2})), str)
    assert isinstance(fe.parse(q(tf="15M", n=20, src="vwap", **{"from": 1, "to": 2})), str)
    assert fe.source_step(1800) == 900 and fe.source_step(7200) == 3600 and fe.source_step(86400) == 14400
    assert fe.NATIVE[900] is Timeframe.M15


def test_cache_recomputes_only_when_the_data_version_changes():
    calls = []
    def rows_for(tf):
        calls.append(tf)
        return rows(30)
    c = fe.FixedEma()
    a = c.get(rows_for, "v1", 900, 5, "close")
    assert c.get(rows_for, "v1", 900, 5, "close") is a and len(calls) == 1
    c.get(rows_for, "v2", 900, 5, "close")
    assert len(calls) == 2


@need_node
def test_page_draws_a_staircase_without_early_values():
    script = ('const Ind = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return Ind;")();\n'
              'const pts = [[900, 1], [1800, 2], [2700, 3]];\n'
              'const bars = [0, 300, 600, 900, 1200, 1500, 1800, 2100].map((t) => ({ time: t + 10 }));\n'
              'process.stdout.write(JSON.stringify([Ind.femaLine(pts, bars, 300, 1900, 10),\n'
              '  Ind.femaLoad([Ind.FEMA.DEFAULT, { ...Ind.FEMA.DEFAULT, tf: "7M" }, { ...Ind.FEMA.DEFAULT, color: "red" }])]));')
    out = json.loads(subprocess.run(["node", "-e", script, str(STATIC / "indicators.js")], capture_output=True, text=True,
                                    encoding="utf-8", check=True).stdout)
    line, loaded = out
    # 5M bars: bar 0 closes 300 (no 15M value yet); bar at 600 closes 900 -> 1; replay time 1900 caps the last bars
    assert [(p["time"] - 10, p["value"]) for p in line] == [(600, 1), (900, 1), (1200, 1), (1500, 2), (1800, 2), (2100, 2)]
    assert loaded == [Ind_default()]


def Ind_default():  # the colour is the chart-orange design token (dark theme: the palette's default under node)
    tok = json.loads((Path(__file__).resolve().parents[3] / "design/tokens.json").read_text(encoding="utf-8"))
    orange = next(v["chart-orange"] for v in _token_sets(tok))
    return {"tf": "15M", "period": 200, "src": "close", "color": orange, "width": 2, "on": True}


def _token_sets(node):
    if isinstance(node, dict):
        if "chart-orange" in node:
            yield node
        for v in node.values():
            yield from _token_sets(v)


def test_menu_sits_under_the_ema_rows_and_the_server_serves_it():
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    srv = (Path(__file__).resolve().parents[1] / "viewer/server.py").read_text(encoding="utf-8")
    assert "Display only.</div>' +\n    femaMenu() + lvMenu() + tlMenu();" in app
    assert '"/api/fema"' in srv and "fixed_ema.parse(" in srv
