"""Trader decision view tv-0.1 (viewer/static/tradeview.js; app.js wiring; 32_TRADER_DECISION_VIEW.md).

The page module in Node: stored view (Trading by default), ATR and the near-price filter, a zone's drawn life (FVG box
from candle 1, OB from its candle, ended at the first terminal event), the next-liquidity target, marker merging and
hover hits. The wiring: the page serves and loads the module, Trading view hides the analysis panels, SBR (Stage A) is
gone (owner, 18 Nov 2026), and everything stays display only.
"""
from __future__ import annotations

import json
import shutil
import subprocess
from pathlib import Path

import pytest

STATIC = Path(__file__).resolve().parents[1] / "viewer/static"
TV_JS, APP_JS, INDEX = STATIC / "tradeview.js", STATIC / "app.js", STATIC / "index.html"
SERVER = Path(__file__).resolve().parents[1] / "viewer/server.py"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")


def node(body: str):
    script = ('const TV = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return TV;")();\n'
              f"process.stdout.write(JSON.stringify((() => {{ {body} }})()));")
    return json.loads(subprocess.run(["node", "-e", script, str(TV_JS)], capture_output=True, text=True, encoding="utf-8",
                                     check=True).stdout)


@need_node
def test_analysis_view_is_the_default_and_an_unknown_view_falls_back():
    assert node('return [TV.view(null), TV.view("analysis"), TV.view("trading"), TV.view("x")];') == \
        ["analysis", "analysis", "trading", "analysis"]


@need_node
def test_atr_and_the_near_price_filter():
    got = node('''const b = Array.from({ length: 15 }, (_, i) => ({ h: 102 + i, l: 100 + i, c: 101 + i }));
      return [TV.atr(b), TV.atr(b.slice(0, 10)), TV.near(110, 110, 100, 2), TV.near(106, 106, 100, 2), TV.near(98, 101, 100, 1),
              TV.near(110, 112, 100, null)];''')
    assert got == [2, None, False, True, True, True]


@need_node
def test_zone_life_starts_at_the_candle_that_made_it_and_ends_at_the_first_terminal_event():
    got = node('''const fvg = { kind: "fvg", formed_ms: 600000, confirmed_ms: 900000 }, ob = { kind: "ob", formed_ms: 600000, confirmed_ms: 1200000 };
      return [TV.life(fvg, [["z_touch", 1e6, 1e6], ["z_mit_full", 2e6, 2e6]], 180), TV.life(ob, [["z_touch", 1e6, 1e6]], 180)];''')
    assert got[0] == {"start": 420000, "end": 2000000, "origin": 600000, "valid_ms": 900000}  # candle 1 = middle − 1 candle
    assert got[1] == {"start": 600000, "end": None, "origin": 600000, "valid_ms": 1200000}


@need_node
def test_target_and_label():
    got = node('''const z = { side: "bull", top: "100.5", bottom: "99.5", tf: "3M", kind: "fvg", formed_ms: 0 };
      const levels = [{ price: "103", side: "buy_side", label: "1H level" }, { price: "101.2", side: "buy_side", label: "1H EQ" },
        { price: "99", side: "buy_side", label: "below" }, { price: "98", side: "sell_side", label: "1H level" }, { price: "96", side: "sell_side", label: "PDL" }];
      return [TV.target("long", "100.6", levels), TV.target("short", "100", levels), TV.target("long", "200", levels),
              TV.zoneLabel(z, 2, () => "23:30"), [typeof TV.probe, typeof TV.isEntryZone, typeof TV.decision]];''')
    assert got[0]["label"] == "1H EQ" and got[1]["price"] == "98" and got[2] is None
    assert got[3] == "3M FVG ▲ 99.50–100.50 · 23:30" and got[4] == ["undefined", "undefined", "undefined"]  # SBR helpers removed


@need_node
def test_markers_on_one_candle_merge_into_one_chip_and_hover_hits():
    got = node('''const m = TV.mergeMarkers([{ time: 2, position: "aboveBar", text: "Taken", tip: "a" }, { time: 1, position: "aboveBar", text: "R1" },
        { time: 2, position: "aboveBar", text: "Touched", tip: "b" }, { time: 2, position: "aboveBar", text: "Taken", tip: "a" },
        { time: 2, position: "belowBar", text: "Swept", tip: "c" }]);
      const boxes = [{ x: 0, y: 0, w: 10, h: 10, tip: "box1" }, { x: 5, y: 5, w: 10, h: 10, tip: "box2" }];
      return [m.map((x) => [x.time, x.position, x.text, x.tips]), TV.hit(boxes, [{ y: 8, tip: "line" }], 7, 7), TV.hit(boxes, [], 50, 50)];''')
    assert got[0] == [[1, "aboveBar", "R1", ["R1"]], [2, "aboveBar", "Taken · Touched", ["a", "b"]], [2, "belowBar", "Swept", ["c"]]]
    assert got[1] == ["box2", "box1", "line"] and got[2] == []


def test_the_page_serves_and_wires_the_trading_view():
    html, app, srv = (p.read_text(encoding="utf-8") for p in (INDEX, APP_JS, SERVER))
    assert '"/tradeview.js"' in srv and html.index('src="tradeview.js"') < html.index('src="app.js"')
    assert 'id="viewsw"' in html and 'data-view="trading"' in html and 'id="tvtip"' in html
    assert html.index('id="tvpanel"') < html.index('id="liqpanel"')  # "On this chart" comes first in the side panel
    # SBR (Stage A) removed from the page (owner, 18 Nov 2026)
    for gone in ('id="tvout"', 'id="chainpanel"', 'src="/chain.js"', "Stage A"):
        assert gone not in html, gone
    for gone in ("SBR", "Stage A", "Chain.", "tvState", "tvMarkers", "TV.decision", "setup_tfs"):
        assert gone not in app, gone
    assert '"/chain.js"' not in srv
    # Analysis-only panels are hidden in Trading view
    for h in ("Facts near price", "Fact inspector", "Opportunity candidates", "Your review of this day",
              "Execution refinement"):
        i = html.index(h)
        assert "an-only" in html[html.rindex('<div class="panel', 0, i):i], h
    assert "body.trading .an-only { display: none !important; }" in html
    # every page opens in Analysis view (?view=trading opens Trading); the switch is not remembered
    assert 'S.view = TVOK ? TV.view(new URLSearchParams(location.search).get("view"))' in app and "VIEW_KEY" not in app
    # Analysis view keeps the structure markers and the rejection marks (worded by EZ.qualityReason)
    assert "if (!trading) marks.push(...execMarkers(barAt));" in app
    assert 'text: valid ? "✓ Rejection" : `R${n}`' in app and "EZ.qualityReason(q)" in app
    assert "createPriceLine({ price: +f.attributes.top" not in app  # zones are boxes now, never two bare lines
    assert "TV.mergeMarkers(marks)" in app and app.count("candles.setMarkers(") == 1


def test_the_trading_view_block_is_display_only():
    app = APP_JS.read_text(encoding="utf-8")
    block = app[app.index("// ---- Trading / Analysis view (tradeview.js"):app.index("// ---- The trader's journal trades")]
    for forbidden in ("fetch(", "setAsOf", "S.asOf =", ".setData(", "S.day =", "S.bias =", "S.liq =", "XMLHttpRequest"):
        assert forbidden not in block, forbidden


@need_node
def test_trading_view_liquidity_keeps_the_nearest_levels_both_sides_and_the_window_takes():
    got = node('''const r = (id, price, st, taken_at = null) => ({ id, price, st, taken_at });
      const rows = [r("a", 110, "active"), r("b", 104, "active"), r("c", 102, "active"), r("d", 101, "run"), r("e", 99, "active"),
        r("f", 90, "active"), r("g", 80, "active"), r("h", 98, "taken", 9000), r("i", 97, "taken", 1000)];
      return TV.liquidity(rows, 100, 1, 20000, 4 * 3600, 2).map((x) => x.id);''')
    # two nearest active above (c, b) and below (e, f), active within 3 ATR (c, e), taken inside the 4 h window (h)
    assert got == ["b", "c", "e", "f", "h"]


def test_the_page_opens_live_and_the_phone_shows_fewer_labels_and_a_pen_button():
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    html = (STATIC / "index.html").read_text(encoding="utf-8")
    assert 'else if (q.get("mode") !== "replay" && !q.get("date") && !q.get("at") && !q.get("zone")) enterLive();' in app
    assert "phoneLabels(shownFacts" in app and 'title: labelled ? "" : label' in app
    assert 'data-dtool="@pen"' in app and "#drawbar:not(.open) > :not(.dpen) { display: none; }" in html
    assert "html, body { overflow-x: clip; max-width: 100%; }" in html


@need_node
def test_phone_labels_keep_the_three_nearest_distinct_levels_each_side():
    src = (STATIC / "app.js").read_text(encoding="utf-8")
    fn = src[src.index("function phoneLabels"):src.index("function drawBar")]
    out = node(f"const PHONE = () => true, PHONE_LABELS = 3; {fn} return [...phoneLabels([1, 2, 3, 3, 4, 6, 7, 8, 9], 5)].sort();")
    assert out == [2, 3, 4, 6, 7, 8]


@need_node
def test_trading_view_draws_only_setups_that_can_still_happen():
    """Owner 2026-11-11: failed and finished EMA5 / EMA buy setups leave Trading view (Analysis keeps them); a setup
    still forming or a signal trade still waiting / open stays; a picked setup (🔔 alert shown, or clicked) always draws."""
    app = APP_JS.read_text(encoding="utf-8")
    fn = app[app.index("function setupOnChart("):app.index("function watchMarks(")]
    for call in ("rows.filter((r) => setupOnChart(r, null))", "e5Shown().filter((r) => setupOnChart(r, S.e5p.sel))",
                 "ebShown().filter((r) => setupOnChart(r, S.ebp.sel))"):
        assert call in app, call
    assert app.count("e5Shown().filter((r) => setupOnChart(") == 2 and app.count("ebShown().filter((r) => setupOnChart(") == 2
    script = (f"const S = {{ view: 'trading', al: {{}} }}; let TVOK = true;\n{fn}\n"
              "const g = 1e12, w = (state) => ({ state, gap: { ms: g }, ret: { ms: g + 6e5 }, conf: { ms: g + 9e5 } });\n"
              "const t = (status, extra = {}) => ({ status, entry_ms: g + 9e5, gap: { ms: g }, ret: { ms: g + 6e5 }, ...extra });\n"
              "const r = { failed: setupOnChart(w('failed'), null), forming: setupOnChart(w('forming'), null),\n"
              "  win: setupOnChart(t('win', { exit_ms: g + 2e6 }), null), open: setupOnChart(t('open'), null),\n"
              "  waiting: setupOnChart(t('waiting'), null), skipped: setupOnChart(t('open', { skipped: true }), null),\n"
              "  selected: setupOnChart(t('loss', { exit_ms: g + 2e6 }), g + 9e5) };\n"
              "S.al.mark = { at: (g + 9e5) / 1000 }; r.alerted = setupOnChart(w('failed'), null);\n"
              "S.al.mark = { at: (g + 9e6) / 1000 }; r.otherAlert = setupOnChart(w('failed'), null);\n"
              "S.al.mark = null; S.view = 'analysis'; r.analysis = setupOnChart(w('failed'), null) && setupOnChart(t('win'), null);\n"
              "process.stdout.write(JSON.stringify(r));")
    r = json.loads(subprocess.run(["node", "-e", script], capture_output=True, text=True, encoding="utf-8", check=True).stdout)
    assert r == {"failed": False, "forming": True, "win": False, "open": True, "waiting": True, "skipped": False,
                 "selected": True, "alerted": True, "otherAlert": False, "analysis": True}


def test_position_size_rounds_down_to_the_lot_and_checks_coindcx_minimums():
    """doc 73 step 4 (tradeview.js TV.size): qty = risk / stop distance, rounded DOWN to the step; minimums flagged."""
    import json as _j, subprocess as _s
    from pathlib import Path as _P
    js = _P(__file__).resolve().parents[1] / "viewer/static/tradeview.js"
    cases = [
        {"entry": 3920, "stop": 3935, "risk": 500, "riskCur": "INR", "rate": 88, "step": 0.001, "minQty": 0.001, "minNotional": 6, "minInr": 612},
        {"entry": 3920, "stop": 3900, "risk": 2, "riskCur": "USDT", "rate": 88, "step": 0.001, "minQty": 0.001, "minNotional": 6, "minInr": 612},
        {"entry": 3.66, "stop": 3.60, "risk": 10, "riskCur": "USDT", "rate": None, "step": 0.1, "minQty": 0.1, "minNotional": 6, "minInr": 612},
        {"entry": 3920, "stop": 3920, "risk": 500, "riskCur": "INR", "rate": 88, "step": 0.001},
    ]
    script = ('const TV = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return TV;")();'
              'const D = JSON.parse(require("fs").readFileSync(0, "utf8"));'
              'process.stdout.write(JSON.stringify(D.map((c) => TV.size(c))));')
    got = _j.loads(_s.run(["node", "-e", script, str(js)], input=_j.dumps(cases), capture_output=True, text=True, check=True).stdout)
    a, b, c, d = got
    # 500 INR / 88 = 5.68 USDT over 15 pts -> 0.3787 -> 0.378 (down), short (stop above)
    assert a["side"] == "short" and a["qty"] == 0.378 and a["ok"] and abs(a["riskUsdt"] - 5.67) < 1e-9
    assert [round(x, 2) for x in a["targets"]] == [3905, 3890, 3875]
    # 2 USDT / 20 pts = 0.1 / 20 ... = 0.1 -> long 0.1 ok; min by 612 INR at 88 and 3920 = 0.00178 -> 0.002
    assert b["side"] == "long" and b["qty"] == 0.1 and b["minQty"] == 0.002
    # natgas: 10 / 0.06 = 166.6 -> 166.6 (step 0.1); no INR rate: INR minimum skipped, 6 USDT -> 1.7
    assert c["qty"] == 166.6 and c["minQty"] == 1.7 and c["notionalInr"] is None
    assert not d["ok"] and d["warn"] == ["the stop equals the entry"]
    small = _j.loads(_s.run(["node", "-e", script, str(js)], input=_j.dumps([{**cases[1], "risk": 0.01}]), capture_output=True, text=True,
                            check=True).stdout)[0]
    assert small["qty"] == 0 and not small["ok"] and small["warn"][0].startswith("below CoinDCX's minimum: the smallest order is 0.002")


@need_node
def test_the_chart_page_follows_the_light_theme():
    """Doc 83: TH.c gives a near-grey drawn on the chart its light twin; real colours and the dark theme are unchanged."""
    src = APP_JS.read_text(encoding="utf-8")
    th = src[src.index("const TH = {"):src.index("const chart = LightweightCharts")]
    script = ("global.document = {documentElement: {dataset: {theme: 'light'}}};\n"
              f"const TH = new Function({json.dumps(th)} + '; return TH;')();\n"
              "const out = [TH.c('#c9d6e8'), TH.c('#22c55e'), TH.c('rgba(230,237,247,0.92)'), TH.chart().layout.textColor];\n"
              "document.documentElement.dataset.theme = 'dark'; out.push(TH.c('#c9d6e8'), TH.chart().layout.textColor);\n"
              "process.stdout.write(JSON.stringify(out));")
    out = json.loads(subprocess.run(["node", "-e", script], capture_output=True, text=True, encoding="utf-8", check=True).stdout)
    # the library's colours come from the tokens of the theme in use (palette.js reads them in the browser; under node it
    # gives the dark values, docs/DESIGN_SYSTEM.md F27)
    assert out == ["#172436", "#22c55e", "rgba(8,15,25,0.92)", "#a1a9b8", "#c9d6e8", "#a1a9b8"]
    assert 'PAL.k("ink-2")' in th and 'PAL.k("grid")' in th and "#505663" not in th
    html = INDEX.read_text(encoding="utf-8")
    assert '[data-theme="light"]' in html and "TG.rail(" in html and 'localStorage.getItem("tg.theme")' in html
