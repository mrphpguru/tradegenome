"""Chart navigation controls − / + / ⟳ / ≫ (viewer/static/chartnav.js, wired in app.js; CoinDCX chart layout).

Viewport only: the helpers map a visible logical range and the number of drawn bars to a new range. They never see
candle data or the replay clock, and ≫ stops at the last drawn bar (which is never after the replay clock). The page
wiring is checked statically here; the live behaviour (data and clock unchanged, rapid clicks, Live mode) by the
browser acceptance driver.
"""
from __future__ import annotations

import json
import re
import shutil
import subprocess
from pathlib import Path

import pytest

STATIC = Path(__file__).resolve().parents[1] / "viewer/static"
NAV_JS, APP_JS, INDEX = STATIC / "chartnav.js", STATIC / "app.js", STATIC / "index.html"
SERVER = Path(__file__).resolve().parents[1] / "viewer/server.py"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")


def node(body: str, payload=None):
    script = ('const ChartNav = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return ChartNav;")();\n'
              'const P = JSON.parse(require("fs").readFileSync(0, "utf8"));\n' + body)
    out = subprocess.run(["node", "-e", script, str(NAV_JS)], input=json.dumps(payload), capture_output=True, text=True,
                         encoding="utf-8", check=True).stdout
    return json.loads(out)


def run(expr: str, payload=None):
    return node(f"process.stdout.write(JSON.stringify({expr}));", payload)


# ---- zoom ----------------------------------------------------------------------------------------------------------

@need_node
def test_zoom_in_narrows_and_zoom_out_widens_by_the_step_around_the_centre_when_the_latest_bar_is_off_screen():
    r = {"from": 100, "to": 150}
    zin, zout = run("[ChartNav.zoom(P, 400, 1), ChartNav.zoom(P, 400, -1)]", r)
    assert zin["to"] - zin["from"] == pytest.approx(40) and (zin["from"] + zin["to"]) / 2 == pytest.approx(125)
    assert zout["to"] - zout["from"] == pytest.approx(62.5) and (zout["from"] + zout["to"]) / 2 == pytest.approx(125)


@need_node
def test_zoom_keeps_the_right_edge_when_the_latest_bar_is_in_view():
    r = {"from": 350, "to": 402}  # n = 400: the latest bar (399) is on screen
    zin, zout = run("[ChartNav.zoom(P, 400, 1), ChartNav.zoom(P, 400, -1)]", r)
    assert zin["to"] == 402 and zout["to"] == 402
    assert zin["to"] - zin["from"] == pytest.approx(41.6) and zout["to"] - zout["from"] == pytest.approx(65)


@need_node
def test_zoom_is_clamped_between_min_bars_and_all_drawn_bars_and_repeated_clicks_settle_without_drift():
    got = node("""
      let a = { from: 100, to: 150 }, b = { from: 100, to: 150 };
      for (let i = 0; i < 60; i++) { a = ChartNav.zoom(a, 400, 1); b = ChartNav.zoom(b, 400, -1); }
      const a2 = ChartNav.zoom(a, 400, 1), b2 = ChartNav.zoom(b, 400, -1);
      process.stdout.write(JSON.stringify({ a, b, a2, b2, min: ChartNav.MIN_BARS, pad: ChartNav.RIGHT_PAD }));""")
    assert got["a"]["to"] - got["a"]["from"] == pytest.approx(got["min"])
    assert got["b"]["to"] - got["b"]["from"] == pytest.approx(400 + 2 * got["pad"])
    assert got["a2"] == got["a"] and got["b2"] == got["b"]  # at a limit a click changes nothing
    assert all(abs(x) < 1e6 for r in (got["a"], got["b"]) for x in r.values())


@need_node
def test_zoom_in_then_out_returns_to_the_same_window():
    back = run("ChartNav.zoom(ChartNav.zoom(P, 400, 1), 400, -1)", {"from": 100, "to": 150})
    assert back["from"] == pytest.approx(100) and back["to"] == pytest.approx(150)


# ---- ≫ latest --------------------------------------------------------------------------------------------------------

@need_node
def test_latest_keeps_the_width_and_ends_at_the_last_drawn_bar_plus_padding_never_further():
    got = node("""process.stdout.write(JSON.stringify([ChartNav.latest({ from: 10, to: 60 }, 400),
      ChartNav.latest({ from: 380, to: 405 }, 400), ChartNav.RIGHT_PAD]));""")
    first, again, pad = got
    assert first == {"from": 399 + pad - 50, "to": 399 + pad}
    assert again["to"] == 399 + pad  # already there: no further scroll into bars that do not exist


# ---- safety ----------------------------------------------------------------------------------------------------------

@need_node
def test_no_range_no_bars_or_a_bad_direction_returns_null_so_the_chart_is_left_as_it_is():
    got = run("""[ChartNav.zoom(null, 400, 1), ChartNav.zoom({ from: 1, to: 9 }, 0, 1), ChartNav.latest(null, 5),
      ChartNav.latest({ from: 1, to: 9 }, 0), ChartNav.zoom({ from: 1, to: 9 }, 5, 2),
      ChartNav.zoom({ from: NaN, to: 9 }, 5, 1), ChartNav.zoom({ from: 9, to: 9 }, 5, 1)]""")
    assert got == [None] * 7


@need_node
def test_the_helpers_are_pure_and_deterministic():
    got = node("""
      const r = { from: 100, to: 150 }, copy = JSON.stringify(r);
      const out = [ChartNav.zoom(r, 400, 1), ChartNav.zoom(r, 400, 1), ChartNav.latest(r, 400), ChartNav.latest(r, 400)];
      process.stdout.write(JSON.stringify({ same: JSON.stringify(out[0]) === JSON.stringify(out[1])
        && JSON.stringify(out[2]) === JSON.stringify(out[3]), untouched: JSON.stringify(r) === copy }));""")
    assert got == {"same": True, "untouched": True}


# ---- page wiring ----------------------------------------------------------------------------------------------------

def test_the_four_controls_are_on_the_chart_with_accessible_labels_and_served():
    html = INDEX.read_text(encoding="utf-8")
    wrap = html[html.index('<div id="chartwrap">'):html.index('<div class="ctl">')]
    for bid, label in (("navout", "Zoom out"), ("navin", "Zoom in"), ("navreset", "Reset chart view"),
                       ("navlatest", "Scroll to the most recent bar")):
        tag = re.search(rf'<button id="{bid}"[^>]*>', wrap).group(0)
        assert f'aria-label="{label}"' in tag and 'title="' in tag and 'type="button"' in tag
    assert [wrap.index(f'id="{b}"') for b in ("navout", "navin", "navreset", "navlatest")] == sorted(
        wrap.index(f'id="{b}"') for b in ("navout", "navin", "navreset", "navlatest"))
    assert html.index('src="chartnav.js"') < html.index('src="app.js"')  # relative since the one app (/s/<market>/)
    assert '"/chartnav.js"' in SERVER.read_text(encoding="utf-8")


def test_the_handlers_change_the_viewport_only():
    app = APP_JS.read_text(encoding="utf-8")
    body = app[app.index("function initChartNav() {"):app.index("// ---- ez-0.1 entry / exit zones")]
    for bid in ("navout", "navin", "navreset", "navlatest"):
        assert f'$("{bid}").onclick' in body
    assert "ChartNav.zoom(r, n, -1)" in body and "ChartNav.zoom(r, n, 1)" in body and "ChartNav.latest" in body
    assert "recentView();" in body and "function recentView(" in body and "ChartNav.recent(" in body  # ⟳ = recent bars, as the first Live tick
    for forbidden in ("fetch(", "setAsOf", "S.asOf =", ".setData(", "S.day =", "S.sel =", "S.tf =", "loadDay("):
        assert forbidden not in body
    assert "initChartNav();" in app[app.index("async function init() {"):]


def test_reset_and_latest_put_the_price_axis_back_on_automatic():
    # owner 16 Nov 2026: after a drag / pinch on the price axis, ⟳ and ≫ left the candles squashed in a fixed range
    app = APP_JS.read_text(encoding="utf-8")
    body = app[app.index("function initChartNav() {"):app.index("// ---- ez-0.1 entry / exit zones")]
    reset = body[body.index('$("navreset").onclick'):body.index("function autoPrice()")]
    latest = body[body.index('$("navlatest").onclick'):body.index('$("navreset").onclick')]
    assert "autoPrice();" in reset and "autoPrice();" in latest
    auto = body[body.index("function autoPrice()"):]
    assert "candles.priceScale().applyOptions({ autoScale: true })" in auto and 'priceScale("vol")' in auto


@need_node
def test_recent_shows_a_readable_window_ending_at_the_latest_bar():
    # phone pane ~288 px → 16 bars; desktop 1200 px → 67 bars; both end at the last drawn bar plus the right padding
    assert run("ChartNav.recent(480, 288)") == {"from": 466, "to": 482}
    assert run("ChartNav.recent(480, 1200)") == {"from": 415, "to": 482}
    assert run("ChartNav.recent(480, 60)") == {"from": 472, "to": 482}  # never fewer than MIN_BARS
    assert run("ChartNav.recent(12, 1200)") == {"from": -3, "to": 14}  # a short day: all of it from the left edge
    assert run("[ChartNav.recent(0, 348), ChartNav.recent(10, 0)]") == [None, None]
