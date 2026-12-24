"""Chart type, indicators and drawing tools (viewer/static/indicators.js ind-0.1, drawings.js draw-0.1; app.js).

Display only. Drawings are the trader's markup anchored in (time, price) and placed with the session layer's
time -> x rule; EMA is computed from the closed candles the chart shows; the Line type keeps the candles (transparent).
"""
from __future__ import annotations

import json
import re
import shutil
import subprocess
from pathlib import Path

import pytest
CATALOG_PRELUDE = ('globalThis.SESSION_CATALOG = JSON.parse(require("fs").readFileSync(%r, "utf8"));\n'
                   % str(__import__("pathlib").Path(__file__).resolve().parents[3] / "config" / "sessions.json"))  # doc 75


STATIC = Path(__file__).resolve().parents[1] / "viewer/static"
DRAW_JS, IND_JS, SESS_JS, APP_JS, INDEX = (STATIC / "drawings.js", STATIC / "indicators.js", STATIC / "sessions.js",
                                           STATIC / "app.js", STATIC / "index.html")
SERVER = Path(__file__).resolve().parents[1] / "viewer/server.py"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")


def node(body: str, payload=None):
    script = ('const load = (i, name) => new Function(require("fs").readFileSync(process.argv[i], "utf8") + `; return ${name};`)();\n'
              'const Draw = load(1, "Draw"), Ind = load(2, "Ind"), Sessions = load(3, "Sessions");\n'
              'const P = JSON.parse(require("fs").readFileSync(0, "utf8"));\n' + body)
    out = subprocess.run(["node", "-e", CATALOG_PRELUDE + script, str(DRAW_JS), str(IND_JS), str(SESS_JS)], input=json.dumps(payload),
                         capture_output=True, text=True, encoding="utf-8", check=True).stdout
    return json.loads(out)


def run(expr: str, payload=None):
    return node(f"process.stdout.write(JSON.stringify({expr}));", payload)


# 5M bars with a closure gap after the 4th bar
T0 = 1_781_000_000 - 1_781_000_000 % 300
BARS = [{"t": T0 + i * 300} for i in range(4)] + [{"t": T0 + 3600 + i * 300} for i in range(4)]
MAP = """const M = { X: (t) => { const l = Draw.timeToLogical(t, P.bars, 300); return l === null ? null : 100 + l * 10; },
  T: (x) => Draw.logicalToTime((x - 100) / 10, P.bars, 300), Y: (p) => 1000 - p, P: (y) => 1000 - y, W: 600, H: 400,
  bars: P.bars, tfSec: 300, px: (p) => (+p).toFixed(2) };\n"""


# ---- EMA -----------------------------------------------------------------------------------------------------------

def ema_ref(closes, n):
    out = [None] * len(closes)
    if len(closes) < n:
        return out
    v = sum(closes[:n]) / n
    out[n - 1] = v
    a = 2 / (n + 1)
    for i in range(n, len(closes)):
        v = a * closes[i] + (1 - a) * v
        out[i] = v
    return out


@need_node
def test_ema_seeds_with_the_mean_of_the_first_n_closes_then_smooths():
    closes = [4000 + (i * 37 % 23) - 11 + i * 0.5 for i in range(60)]
    for n in (2, 5, 9, 20):
        got = run("Ind.ema(P.c, P.n)", {"c": closes, "n": n})
        want = ema_ref(closes, n)
        assert [g is None for g in got] == [w is None for w in want]
        assert all(abs(g - w) < 1e-9 for g, w in zip(got, want) if w is not None)
    assert run("[Ind.ema([1, 2, 3], 5), Ind.ema([1, 2, 3], 0), Ind.ema([1, 2, 3], 2.5)]") == [[None] * 3] * 3
    assert run("Ind.ema([2, 4, 6, 8], 3)") == [None, None, 4, 6]  # mean 4, then 0.5*8 + 0.5*4


@need_node
def test_indicator_series_settings_and_defaults():
    got = run("""[Ind.series({ kind: "ema", period: 2, on: true }, [{ time: 1, close: 1 }, { time: 2, close: 3 }, { time: 3, close: 5 }]),
      Ind.DEFAULT, Ind.load(null), Ind.load([{ kind: "ema", period: 1, on: true }, { kind: "ema", period: 20, on: false }, { kind: "sma", period: 9, on: true }]),
      Ind.label({ kind: "ema", period: 5, on: true })]""")
    assert [x["time"] for x in got[0]] == [2, 3] and got[0][0]["value"] == 2 and got[0][1]["value"] == pytest.approx(2 / 3 * 5 + 1 / 3 * 2)
    assert got[1] == got[2] == [{"kind": "ema", "period": 5, "on": True}]
    assert got[3] == [{"kind": "ema", "period": 20, "on": False}]  # period 1 and unknown kinds dropped
    assert got[4] == "EMA 5"


# ---- time <-> position ---------------------------------------------------------------------------------------------

@need_node
def test_time_to_x_is_the_session_layers_rule_and_round_trips_inside_candles():
    ts = [T0 - 900, T0, T0 + 150, T0 + 299, T0 + 1000, T0 + 1199, T0 + 2000, T0 + 3600, T0 + 3750, T0 + 4800, T0 + 9000]
    got = node("""const coord = (i) => 100 + i * 10;
      process.stdout.write(JSON.stringify(P.ts.map((t) => [100 + Draw.timeToLogical(t, P.bars, 300) * 10,
        Sessions.timeToX(t, P.bars, 300, coord), Draw.logicalToTime(Draw.timeToLogical(t, P.bars, 300), P.bars, 300)])));""",
               {"ts": ts, "bars": BARS})
    for t, (x, xs, back) in zip(ts, got):
        assert abs(x - xs) < 1e-9, t
        in_gap = T0 + 1200 <= t < T0 + 3600
        assert back == (T0 + 3600 if in_gap else t), t  # a closure shares its x with the next candle's open
    assert run("[Draw.timeToLogical(5, [], 300), Draw.logicalToTime(1, [], 300)]") == [None, None]


# ---- tools ---------------------------------------------------------------------------------------------------------

@need_node
def test_every_tool_is_created_with_its_anchors_and_validated_on_load():
    got = node(MAP + """const a = { t: P.bars[1].t, p: 100 }, b = { t: P.bars[6].t, p: 110 };
      const made = Draw.TOOLS.map((x) => Draw.create(x.id, a, b, "id_" + x.id));
      made.find((d) => d.tool === "text").text = "note";
      const bad = [{ id: "x", tool: "laser", pts: [a] }, { id: "y", tool: "trend", pts: [a] }, { id: "z", tool: "hline", pts: [{ t: NaN, p: 1 }] },
        { id: "w", tool: "long", pts: [a, b] }];
      process.stdout.write(JSON.stringify({ made, ok: made.map(Draw.valid), loaded: Draw.load({ version: Draw.VERSION, items: [...made, ...bad] }).length,
        wrongVersion: Draw.load({ version: "draw-0.0", items: made }).length }));""", {"bars": BARS})
    tools = [d["tool"] for d in got["made"]]
    assert tools == ["trend", "ray", "hline", "hray", "vline", "rect", "prange", "drange", "fib", "long", "short", "text"]
    assert all(got["ok"]) and got["loaded"] == 12 and got["wrongVersion"] == 0
    assert {d["tool"]: len(d["pts"]) for d in got["made"]}["hline"] == 1
    long, short = (next(d for d in got["made"] if d["tool"] == k) for k in ("long", "short"))
    assert long["stop"] == 95 and short["stop"] == 105  # opposite the target at half its distance: a 2 R default


@need_node
def test_geometry_of_each_tool():
    got = node(MAP + """const a = { t: P.bars[1].t, p: 100 }, b = { t: P.bars[2].t, p: 110 };
      const g = (tool) => Draw.geometry(Draw.create(tool, a, b, tool), M);
      process.stdout.write(JSON.stringify(Object.fromEntries(Draw.TOOLS.map((x) => [x.id, g(x.id)]))));""", {"bars": BARS})
    x1, x2 = 100 + 0.5 * 10, 100 + 1.5 * 10  # bars 1 and 2 at their opens: logical 0.5 and 1.5
    assert got["trend"]["lines"][0] == {"x1": x1, "y1": 900, "x2": x2, "y2": 890, "color": "#8b9cff", "dash": None, "width": 1.5}  # the accent token (F27)
    ray = got["ray"]["lines"][0]
    assert ray["x2"] == 600 and abs(ray["y2"] - (900 - (600 - x1))) < 1e-9  # slope -1 px/px extended to the right edge
    assert got["hline"]["lines"][0]["x1"] == 0 and got["hline"]["lines"][0]["x2"] == 600 and got["hline"]["texts"][0]["s"] == "100.00"
    assert got["hray"]["lines"][0]["x1"] == x1 and got["hray"]["lines"][0]["x2"] == 600
    assert got["vline"]["lines"][0] == {"x1": x1, "y1": 0, "x2": x1, "y2": 400, "color": "#8b9cff", "dash": None, "width": 1.5}  # the accent token (F27)
    assert got["rect"]["rects"][0] == {"x": x1, "y": 890, "w": 10, "h": 10, "fill": "rgba(139,156,255,0.12)", "stroke": "#8b9cff"}  # the accent token (F27)
    assert got["prange"]["texts"][0]["s"] == "+10.00 (+10.00%)"
    assert got["drange"]["texts"][0]["s"] == "1 bar · 5m"
    fib = [t["s"] for t in got["fib"]["texts"]]
    assert fib == ["0 (110.00)", "0.236 (107.64)", "0.382 (106.18)", "0.5 (105.00)", "0.618 (103.82)", "0.786 (102.14)", "1 (100.00)"]
    longs = [t["s"] for t in got["long"]["texts"]]
    assert longs == ["Target 110.00 · +10.00 pts (10.00%)", "Stop 95.00 · −5.00 pts (5.00%)", "Long 100.00 · R:R 2.00 · risk 5.00 pts"]
    shorts = [t["s"] for t in got["short"]["texts"]]
    assert shorts[2] == "Short 100.00 · stop / target on the wrong side"  # a short with the target above entry
    assert got["text"]["texts"][0]["s"] == "(empty note)"


@need_node
def test_measurements():
    got = run("""[Draw.priceRangeText(4000, 3980), Draw.duration(3 * 86400 + 7200), Draw.duration(5400), Draw.duration(59),
      Draw.dateRangeText(P.bars[0].t, P.bars[6].t, P.bars), Draw.position({ tool: "short", pts: [{ t: 0, p: 100 }, { t: 1, p: 91 }], stop: 103 })]""",
              {"bars": BARS})
    assert got[0] == "−20.00 (−0.50%)" and got[1] == "3d 2h" and got[2] == "1h 30m" and got[3] == "0m"
    assert got[4] == "6 bars · 1h 10m"  # bars inside the range, closure excluded; wall-clock duration
    assert got[5] == {"entry": 100, "target": 91, "stop": 103, "reward": 9, "risk": 3, "rr": 3, "ok": True, "side": "short"}


@need_node
def test_hit_testing_and_dragging():
    got = node(MAP + """const a = { t: P.bars[1].t, p: 100 }, b = { t: P.bars[2].t, p: 110 };
      const tr = Draw.create("trend", a, b, "t"), hl = Draw.create("hline", a, null, "h"), lg = Draw.create("long", a, b, "l");
      const x1 = M.X(a.t);
      const res = {
        onLine: Draw.hit(tr, M, (x1 + M.X(b.t)) / 2, 895), off: Draw.hit(tr, M, x1, 850),
        handle: Draw.hit(tr, M, x1, 900, true), handleUnselected: Draw.hit(tr, M, x1, 900, false),
        hline: Draw.hit(hl, M, 590, 902), stopHandle: Draw.hit(lg, M, x1, 905, true),
      };
      const start = { x: x1, p: 100 }, now = { x: x1 + 20, t: M.T(x1 + 20), p: 104 };
      res.body = Draw.moved(tr, { part: "body" }, start, now, M);
      res.end = Draw.moved(tr, { part: "handle", i: 1 }, start, now, M);
      res.hlineMove = Draw.moved(hl, { part: "handle", i: 0 }, start, now, M);
      res.stop = Draw.moved(lg, { part: "handle", i: "stop" }, start, { ...now, p: 97 }, M);
      res.entry = Draw.moved(lg, { part: "handle", i: 0 }, start, now, M);
      res.orig = tr;
      process.stdout.write(JSON.stringify(res));""", {"bars": BARS})
    assert got["onLine"] == {"part": "body"} and got["off"] is None
    assert got["handle"] == {"part": "handle", "i": 0} and got["handleUnselected"] == {"part": "body"}
    assert got["hline"] == {"part": "body"} and got["stopHandle"] == {"part": "handle", "i": "stop"}
    b = got["body"]["pts"]
    assert b[0]["t"] == BARS[3]["t"] and b[0]["p"] == 104 and b[1]["p"] == 114  # 20 px = 2 bars later, +4 in price
    assert got["end"]["pts"][0] == got["orig"]["pts"][0] and got["end"]["pts"][1]["p"] == 104
    assert got["hlineMove"]["pts"][0]["t"] == got["orig"]["pts"][0]["t"] and got["hlineMove"]["pts"][0]["p"] == 104
    assert got["stop"]["stop"] == 97 and got["stop"]["pts"] == [{"t": BARS[1]["t"], "p": 100}, {"t": BARS[2]["t"], "p": 110}]
    assert got["entry"]["pts"][0]["p"] == 104 and got["entry"]["stop"] == 99  # the stop keeps its distance from the entry


# ---- page wiring ---------------------------------------------------------------------------------------------------

def test_controls_are_on_the_chart_and_served():
    html, srv = INDEX.read_text(encoding="utf-8"), SERVER.read_text(encoding="utf-8")
    wrap = html[html.index('<div id="chartwrap">'):html.index('<div class="ctl">')]
    assert '<canvas id="drawfg"></canvas>' in wrap and 'id="drawbar" role="toolbar" aria-label="Drawing tools"' in wrap
    assert wrap.index('id="sessfg"') < wrap.index('id="drawfg"')
    head = html[html.index('<div class="charthead">'):html.index('<div id="chartwrap">')]
    assert 'id="ctype" role="group" aria-label="Chart type"' in head and 'data-ctype="candles"' in head and 'data-ctype="line"' in head
    # one ⚙ Chart menu holds chart type, volume, indicators and the session overlay (one control to reach on a phone)
    menu = head[head.index('id="cfgpop"'):]
    for el in ('id="ctype"', 'id="vol-on"', 'id="indpop"', 'id="sess-on"'):
        assert el in menu, el
    assert html.index('src="drawings.js"') < html.index('src="app.js"') and html.index('src="indicators.js"') < html.index('src="app.js"')
    assert '"/drawings.js"' in srv and '"/indicators.js"' in srv


def test_page_wiring_is_display_only():
    app = APP_JS.read_text(encoding="utf-8")
    block = app[app.index("// ---- Chart type and indicators (indicators.js)"):app.index("// ---- chart navigation (chartnav.js)")]
    assert block.count("fetch(") == 3 and all(f"/api/{p}" in block for p in ("fema?", "trendlines?", "chartlevels"))  # read-only GETs
    for forbidden in ("setAsOf", "S.asOf =", "S.day =", "S.tf =", "S.sel ="):
        assert forbidden not in block
    assert ".setData(" not in block.replace("lineSeries.setData(", "").replace("indSeries[i].setData(", "").replace(
        "femaSeries[i].setData(", "")  # only its own series
    assert "Ind.series(cfg, closed)" in block and "const closed = shown.map(" in block  # indicators from closed candles only
    assert 'localStorage.setItem(DRAW_KEY, JSON.stringify({ version: Draw.VERSION, items: S.draw.items }))' in block
    assert "chart.subscribeCrosshairMove(() => scheduleDraw());" in block
    render = app[app.index("function render() {"):app.index("function renderRegime() {")]
    assert re.search(r"candles\.setData\(asLine \? data\.map\(.*color: clear, wickColor: clear, borderColor: clear", render, re.S)
    assert "renderStyle(data, shown);" in render
    assert "drawDrawings(); }); }" in app  # redrawn with the session and zone layers
    init = app[app.index("async function init() {"):]
    assert "initStyle();" in init and "initDrawings();" in init


def test_one_drawing_can_be_deleted_four_ways():
    """Click it (or right-click it), then the floating 🗑 Delete, the toolbar 🗑 or the Delete / Backspace key; selecting
    takes the keyboard focus off any dropdown so the key reaches the page. ⊠ removes all."""
    html, app = INDEX.read_text(encoding="utf-8"), APP_JS.read_text(encoding="utf-8")
    wrap = html[html.index('<div id="chartwrap">'):html.index('<div class="ctl">')]
    assert 'id="drawsel" role="toolbar" aria-label="Selected drawing"' in wrap and 'data-dsel="del"' in wrap
    block = app[app.index("// ---- Drawing tools (drawings.js)"):app.index("// ---- chart navigation (chartnav.js)")]
    assert 'b("@del", "🗑"' in block and 'b("@clear", "⊠", "Remove ALL drawings (asks first)")' in block
    assert '"<button disabled"' in block  # the toolbar delete is greyed out until a drawing is selected
    assert 'wrap.addEventListener("contextmenu"' in block and "e.preventDefault(); e.stopPropagation();" in block
    assert block.count("document.activeElement.blur()") == 2  # on click-select and on right-click-select
    assert 'e.target.closest("#drawbar, #drawsel, #chartnav, #navlatest")' in block
    assert "placeSelBar(M);" in block and 'drawAction("@del")' in block
