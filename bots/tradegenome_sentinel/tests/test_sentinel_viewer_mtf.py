"""Viewer multi-timeframe regime panel (viewer/static/mtf.js, mtf-0.1): the eight rows and their availability states,
the deterministic 4H/1H/15M alignment rules (ranging is neutral, never bearish; missing, stale or unknown data is never
inferred), closed-bar causality, Live/Replay separation, source-timeframe fact labels, and the page wiring that keeps
the replay instant when a row switches the chart timeframe. mtf.js runs in Node. Display only — no regime definition,
ledger or simulator is read or changed."""
from __future__ import annotations

import json
import re
import shutil
import subprocess
from datetime import datetime, timedelta, timezone
from pathlib import Path

import pytest

pytestmark = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")

STATIC = Path(__file__).resolve().parents[1] / "viewer/static"
MTF_JS = STATIC / "mtf.js"
APP_JS = STATIC / "app.js"
UTC = timezone.utc
T0 = datetime(2026, 3, 2, 8, 0, tzinfo=UTC)  # Monday, aligned to 15M / 1H / 4H
SEC = {"4H": 14400, "1H": 3600, "15M": 900}


def node(body: str, extra: str = ""):
    script = ('const MTF = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return MTF;")();\n' +
              extra + "\n" + body)
    out = subprocess.run(["node", "-e", script, str(MTF_JS)], capture_output=True, text=True, encoding="utf-8",
                         check=True).stdout
    return json.loads(out)


def iso(t: datetime) -> str:
    return t.isoformat()


def epoch(t: datetime) -> int:
    return int(t.timestamp())


def series(tf: str, labels: list[str], end: datetime = T0) -> list[dict]:
    """Regime rows of `tf` whose last bar closes at `end`, oldest first (the server's row shape)."""
    step = timedelta(seconds=SEC[tf])
    out = []
    for i, label in enumerate(labels):
        close = end - step * (len(labels) - 1 - i)
        out.append({"opened_at": iso(close - step), "at": iso(close), "at_ms": epoch(close) * 1000, "label": label,
                    "structure": "x", "volatility": "normal", "atr": "1.5"})
    return out


def bars_for(rows: list[dict], tf: str) -> list[dict]:
    return [{"t": epoch(datetime.fromisoformat(r["opened_at"])), "ct": epoch(datetime.fromisoformat(r["at"]))} for r in rows]


def day(h4, h1, m15, extra_bars: dict | None = None) -> dict:
    regime = {"4H": series("4H", h4), "1H": series("1H", h1), "15M": series("15M", m15)}
    bars = {tf: bars_for(rows, tf) for tf, rows in regime.items()}
    for tf, extra in (extra_bars or {}).items():
        bars[tf] = bars[tf] + extra
    return {"regime": regime, "bars": bars}


def run(d: dict, as_of: int, opts: dict | None = None):
    return node(f"const d = {json.dumps(d)};\nconst rows = MTF.rows(d, {as_of}, {json.dumps(opts or {})});\n"
                "process.stdout.write(JSON.stringify({ rows, al: MTF.alignment(rows) }));")


# ---- the eight rows -------------------------------------------------------------------------------------------------

def test_eight_rows_in_three_groups_and_only_covered_timeframes_carry_a_regime():
    out = run(day(["trending_up"], ["trending_up"], ["trending_up"]), epoch(T0))
    rows = out["rows"]
    assert [r["tf"] for r in rows] == ["1D", "4H", "1H", "30M", "15M", "5M", "3M", "1M"]
    assert [r["group"] for r in rows] == ["context"] * 3 + ["intraday"] * 2 + ["entry"] * 3
    by = {r["tf"]: r for r in rows}
    for tf in ("1D", "30M", "5M", "3M", "1M"):
        assert by[tf]["status"] == "unavailable" and by[tf]["dir"] == "na" and "label" not in by[tf], tf
    for tf in ("4H", "1H", "15M"):
        assert by[tf]["status"] == "closed" and by[tf]["label"] == "trending_up", tf
    assert out["al"]["used"] == ["4H", "1H", "15M"]
    assert out["al"]["notCovered"] == ["1D", "30M", "5M", "3M", "1M"]


def test_unsupported_timeframes_stay_unavailable_even_if_rows_were_present():
    d = day(["trending_up"], ["trending_up"], ["trending_up"])
    d["regime"]["5M"] = [{**d["regime"]["15M"][0]}]  # never shown: regime-0.2 does not label 5M
    rows = {r["tf"]: r for r in run(d, epoch(T0))["rows"]}
    assert rows["5M"]["status"] == "unavailable"


# ---- alignment rules ------------------------------------------------------------------------------------------------

@pytest.mark.parametrize("h4,h1,m15,state", [
    ("trending_up", "trending_up", "trending_up", "aligned_bullish"),
    ("trending_down", "trending_down", "trending_down", "aligned_bearish"),
    ("trending_up", "trending_up", "ranging", "context_up_intraday_pausing"),
    ("trending_up", "trending_up", "transition_down", "context_up_intraday_pausing"),
    ("trending_down", "trending_down", "ranging", "context_down_intraday_pausing"),
    ("trending_down", "trending_down", "transition_up", "context_down_intraday_pausing"),
    ("ranging", "trending_down", "trending_down", "context_ranging"),
    ("ranging", "ranging", "ranging", "context_ranging"),
    ("trending_up", "trending_down", "trending_up", "mixed"),
    ("trending_up", "ranging", "trending_up", "mixed"),
    ("trending_up", "trending_up", "trending_down", "mixed"),
    ("transition_up", "trending_up", "trending_up", "mixed"),
    ("trending_down", "ranging", "ranging", "mixed"),
    ("unknown", "trending_up", "trending_up", "insufficient"),
    ("trending_up", "trending_up", "unknown", "insufficient"),
])
def test_alignment_rules(h4, h1, m15, state):
    al = run(day([h4], [h1], [m15]), epoch(T0))["al"]
    assert al["state"] == state
    assert al["used"] == ["4H", "1H", "15M"]


def test_ranging_is_never_read_as_bearish():
    for labels in (("trending_down", "trending_down", "ranging"), ("ranging", "ranging", "ranging"),
                   ("trending_down", "ranging", "trending_down")):
        assert run(day([labels[0]], [labels[1]], [labels[2]]), epoch(T0))["al"]["state"] != "aligned_bearish"
    dirs = node('process.stdout.write(JSON.stringify(["ranging","trending_down","transition_down","unknown","x"].map(MTF.direction)));')
    assert dirs == ["neutral", "down", "turning_down", "na", "na"]


def test_a_missing_required_timeframe_is_insufficient_and_named():
    d = day(["trending_up"], ["trending_up"], ["trending_up"])
    d["regime"]["1H"] = []
    out = run(d, epoch(T0))
    by = {r["tf"]: r for r in out["rows"]}
    assert by["1H"]["status"] == "missing"
    assert out["al"]["state"] == "insufficient" and "1H no closed bar" in out["al"]["detail"]


# ---- closed bars, look-ahead, stale ---------------------------------------------------------------------------------

def test_only_closed_bars_count_and_a_later_label_is_never_read_early():
    # 15M flips to trending_down at the bar closing T0 + 15m.
    d = day(["trending_up"], ["trending_up"], ["trending_up", "trending_up"])
    later = series("15M", ["trending_down"], end=T0 + timedelta(minutes=15))
    d["regime"]["15M"] += later
    d["bars"]["15M"] += bars_for(later, "15M")
    before = run(d, epoch(T0 + timedelta(minutes=14, seconds=59)))
    at = run(d, epoch(T0 + timedelta(minutes=15)))
    b15 = {r["tf"]: r for r in before["rows"]}["15M"]
    a15 = {r["tf"]: r for r in at["rows"]}["15M"]
    assert b15["label"] == "trending_up" and b15["status"] == "closed" and before["al"]["state"] == "aligned_bullish"
    assert a15["label"] == "trending_down" and a15["flipped"] and a15["prev"] == "trending_up"
    assert at["al"]["state"] == "mixed"
    flips_before = node(f"process.stdout.write(JSON.stringify(MTF.flips({json.dumps(d['regime'])}, {epoch(T0 + timedelta(minutes=14))})));")
    assert flips_before == []


def test_no_closed_bar_yet_is_missing_not_inferred():
    d = day(["trending_up"], ["trending_up"], ["trending_up"])
    out = run(d, epoch(T0) - 1)
    by = {r["tf"]: r for r in out["rows"]}
    assert all(by[tf]["status"] == "missing" for tf in ("4H", "1H", "15M"))
    assert out["al"]["state"] == "insufficient"


def test_a_closed_bar_without_a_label_makes_the_row_stale():
    after = T0 + timedelta(minutes=15)
    extra = {"15M": [{"t": epoch(T0), "ct": epoch(after)}]}
    out = run(day(["trending_up"], ["trending_up"], ["trending_up"], extra), epoch(after))
    r = {x["tf"]: x for x in out["rows"]}["15M"]
    assert r["status"] == "stale" and r["staleReason"] == "unlabelled_bar" and r["nextClose"] is None
    assert out["al"]["state"] == "insufficient" and "15M stale" in out["al"]["detail"]


@pytest.mark.parametrize("feed,stale", [("LIVE", False), ("MARKET_CLOSED", False), ("STALE", True), ("DISCONNECTED", True)])
def test_live_feed_state_marks_rows_stale(feed, stale):
    out = run(day(["trending_up"], ["trending_up"], ["trending_up"]), epoch(T0), {"mode": "live", "feedState": feed})
    rows = [r for r in out["rows"] if r["covered"]]
    assert all((r["status"] == "stale") is stale for r in rows)
    assert (out["al"]["state"] == "insufficient") is stale


def test_replay_ignores_the_live_feed_state():
    out = run(day(["trending_up"], ["trending_up"], ["trending_up"]), epoch(T0), {"mode": "replay", "feedState": "DISCONNECTED"})
    assert out["al"]["state"] == "aligned_bullish"
    assert all(r["status"] == "closed" for r in out["rows"] if r["covered"])


def test_next_close_is_the_current_bucket_end_and_only_when_reliable():
    t = epoch(T0 + timedelta(minutes=7))
    d = day(["trending_up"], ["trending_up"], ["trending_up"])
    replay = {r["tf"]: r for r in run(d, t)["rows"]}
    assert replay["15M"]["nextClose"] == epoch(T0 + timedelta(minutes=15))
    assert replay["1H"]["nextClose"] == epoch(T0 + timedelta(hours=1))
    assert replay["4H"]["nextClose"] == epoch(T0 + timedelta(hours=4))
    live = {r["tf"]: r for r in run(d, t, {"mode": "live", "feedState": "LIVE"})["rows"]}
    assert live["15M"]["nextClose"] == replay["15M"]["nextClose"]
    closed = {r["tf"]: r for r in run(d, t, {"mode": "live", "feedState": "MARKET_CLOSED"})["rows"]}
    assert closed["15M"]["nextClose"] is None


def test_run_length_previous_label_and_truncation():
    d = day(["trending_up"] * 3, ["ranging", "trending_up", "trending_up"], ["trending_up", "ranging"])
    by = {r["tf"]: r for r in run(d, epoch(T0))["rows"]}
    assert (by["4H"]["runBars"], by["4H"]["runTruncated"], by["4H"]["prev"]) == (3, True, None)
    assert (by["1H"]["runBars"], by["1H"]["runTruncated"], by["1H"]["prev"], by["1H"]["flipped"]) == (2, False, "ranging", False)
    assert (by["15M"]["runBars"], by["15M"]["prev"], by["15M"]["flipped"]) == (1, "trending_up", True)


def test_flips_are_newest_first_within_the_lookback():
    d = day(["trending_up", "ranging"], ["ranging", "ranging", "trending_up"], ["trending_up"] * 20 + ["ranging"])
    flips = node(f"process.stdout.write(JSON.stringify(MTF.flips({json.dumps(d['regime'])}, {epoch(T0)})));")
    assert [(f["tf"], f["from"], f["to"]) for f in flips] == [
        ("4H", "trending_up", "ranging"), ("1H", "ranging", "trending_up"), ("15M", "trending_up", "ranging")]
    short = node(f"process.stdout.write(JSON.stringify(MTF.flips({json.dumps(d['regime'])}, {epoch(T0)}, MTF.COVERED, 60)));")
    assert len(short) == 3  # all three flipped at the bar closing T0
    none = node(f"process.stdout.write(JSON.stringify(MTF.flips({json.dumps(d['regime'])}, {epoch(T0) + 7200}, MTF.COVERED, 60)));")
    assert none == []


# ---- source-timeframe labels ----------------------------------------------------------------------------------------

def test_fact_labels_always_carry_the_fact_timeframe():
    facts = [{"kind": "fvg", "tf": "4H", "side": "bull"}, {"kind": "ob", "tf": "1H", "side": "bear"},
             {"kind": "liq.pdh", "tf": "1D"}, {"kind": "liq.pdl", "tf": "1D"},
             {"kind": "liq.pool", "tf": "1H", "side": "buy_side"}, {"kind": "liq.level", "tf": "4H", "side": "sell_side"}]
    tags = node(f"process.stdout.write(JSON.stringify({json.dumps(facts)}.map(MTF.factTag)));")
    assert tags == ["4H FVG ▲", "1H OB ▼", "1D PDH", "1D PDL", "1H EQ", "4H level"]
    app = APP_JS.read_text(encoding="utf-8")
    assert app.count("MTF.factTag(f)") == 5  # level lines, facts table, marker tips, zone boxes, the trade deck's levels (doc 73); SBR's liquidity targets removed 18 Nov 2026


# ---- chart synchronisation ------------------------------------------------------------------------------------------

def test_chart_target_reuses_an_existing_tab_or_adds_a_derived_one():
    tfs = [["1M", 60], ["3M", 180], ["5M", 300], ["15M", 900], ["24H", 86400], ["1H", 3600], ["4H", 14400]]
    out = node(f"const T = {json.dumps(tfs)};\n"
               'process.stdout.write(JSON.stringify(["4H", "1D", "30M", "1M"].map((tf) => MTF.chartTarget(tf, T))));')
    assert out == [{"label": "4H", "sec": 14400, "add": False}, {"label": "24H", "sec": 86400, "add": False},
                   {"label": "30M", "sec": 1800, "add": True}, {"label": "1M", "sec": 60, "add": False}]


def test_keep_range_keeps_centre_and_width_and_widens_to_twenty_bars():
    out = node('process.stdout.write(JSON.stringify([MTF.keepRange({ from: 1000, to: 5000 }, 60), '
               'MTF.keepRange({ from: 1000, to: 5000 }, 3600), MTF.keepRange(null, 60), MTF.keepRange({ from: 5, to: 5 }, 60)]));')
    assert out[0] == {"from": 1000, "to": 5000}
    assert out[1] == {"from": 3000 - 36000, "to": 3000 + 36000}
    assert out[2] is None and out[3] is None


def test_keep_range_stays_on_the_latest_bar_when_the_view_showed_it():
    # A 1D view (bar opens) ending on its latest bar, switched to 15M: the 15M view ends on the 15M latest bar, not at
    # the 1D view's centre days earlier (the defect seen in the browser smoke test).
    day, m15 = 86400, 900
    out = node(f'process.stdout.write(JSON.stringify(['
               f'MTF.keepRange({{ from: 0, to: 8 * {day} }}, {m15}, 20, {{ prevLast: 8 * {day}, newLast: 9 * {day} - {m15} }}),'
               f'MTF.keepRange({{ from: 0, to: 4 * {day} }}, {m15}, 20, {{ prevLast: 8 * {day}, newLast: 9 * {day} - {m15} }}),'
               f'MTF.keepRange({{ from: 0, to: 8 * {day} }}, {m15}, 20, {{ prevLast: null, newLast: 5 }})]));')
    assert out[0] == {"from": 9 * day - m15 - 8 * day, "to": 9 * day - m15}
    assert out[1] == {"from": 0, "to": 4 * day}  # scrolled back: the centre is kept
    assert out[2] == {"from": 0, "to": 8 * day}


def page_harness(body: str):
    """app.js's own selectTf / selectTfFromPanel / addTf with the chart and DOM stubbed out."""
    app = APP_JS.read_text(encoding="utf-8")
    grab = lambda pat: re.search(pat, app, re.S | re.M).group(0)
    parts = [grab(r"^const tfSeconds = .*?;$"), grab(r"^const tfLabel = .*?;$"), grab(r"^function addTf\(label\) \{.*?^\}$"),
             grab(r"^function selectTf\(label\) \{.*?^\}$"), grab(r"^function selectTfFromPanel\(tf\) \{.*?^\}$")]
    stubs = """
const MT = true;
const IST = 19800;
const TFS = [["1M", 60], ["3M", 180], ["5M", 300], ["15M", 900], ["1H", 3600], ["4H", 14400]];
const S = { day: { bars: {} }, tf: "15M", asOf: 1772442000 };
const calls = [];
let visible = { from: 1772430000, to: 1772442000 };
const chart = { timeScale: () => ({ getVisibleRange: () => visible, fitContent: () => calls.push(["fit"]),
  setVisibleRange: (r) => { calls.push(["set", r]); visible = r; } }) };
function tabs() { calls.push(["tabs", S.tf]); }
function deriveAll() { calls.push(["derive"]); }
function render() { calls.push(["render", S.tf, S.asOf]); }
function saveTfs() { calls.push(["save"]); }
function bigCandles(to) { calls.push(["big", to]); }  // the default candle size (owner 19 Nov), applied after the range
function recentView() { calls.push(["recent"]); }
function autoPrice() { calls.push(["autoPrice"]); }  // db9a1bd8: a new timeframe puts the price axis back on auto
const requestAnimationFrame = (f) => f();
"""
    return node(body, stubs + "\n".join(parts))


def test_a_row_click_switches_the_chart_timeframe_and_keeps_the_replay_instant():
    out = page_harness("""
const asOf = S.asOf;
selectTfFromPanel("4H");
const a = { tf: S.tf, asOf: S.asOf, calls: calls.splice(0) };
selectTfFromPanel("30M");
const b = { tf: S.tf, asOf: S.asOf, tfs: TFS.map(([n]) => n), calls: calls.splice(0) };
selectTfFromPanel("1D");
const c = { tf: S.tf, asOf: S.asOf, tfs: TFS.map(([n]) => n) };
process.stdout.write(JSON.stringify({ asOf, a, b, c }));""")
    assert out["a"]["tf"] == "4H" and out["a"]["asOf"] == out["asOf"]
    assert ["render", "4H", out["asOf"]] in out["a"]["calls"]
    assert ["fit"] not in out["a"]["calls"]  # the visible window is kept, not refitted
    assert out["b"]["tf"] == "30M" and "30M" in out["b"]["tfs"] and ["save"] in out["b"]["calls"]
    assert out["c"]["tf"] == "1D" and out["c"]["tfs"][-1] == "1D" and out["c"]["asOf"] == out["asOf"]


def test_a_timeframe_switch_keeps_the_visible_window_centre():
    out = page_harness("""
selectTf("1M");
const r1 = calls.filter((c) => c[0] === "set").pop()[1];
selectTf("4H");
const r2 = calls.filter((c) => c[0] === "set").pop()[1];
process.stdout.write(JSON.stringify({ r1, r2 }));""")
    centre = (1772430000 + 1772442000) / 2
    assert out["r1"] == {"from": 1772430000, "to": 1772442000}
    assert (out["r2"]["from"] + out["r2"]["to"]) / 2 == centre and out["r2"]["to"] - out["r2"]["from"] >= 20 * 14400


def test_a_coarse_to_fine_switch_stays_at_the_replay_instant():
    # render() stub draws closed bars of the selected timeframe up to S.asOf (as app.js does), so S.drawn's last bar
    # is the latest closed one; the view showing it must stay on it after 1D -> 15M.
    out = page_harness("""

const sec = (tf) => TFS.find(([n]) => n === tf)[1];
render = function () { const s = sec(S.tf), last = Math.floor(S.asOf / s) * s - s;
  S.drawn = Array.from({ length: 30 }, (_, i) => ({ t: last - (29 - i) * s })); calls.push(["render", S.tf, S.asOf]); };
selectTfFromPanel("1D");
const d = S.drawn; visible = { from: d[0].t + IST, to: d[d.length - 1].t + IST };  // whole 1D view, latest bar shown
selectTf("15M");
const r = calls.filter((c) => c[0] === "set").pop()[1];
process.stdout.write(JSON.stringify({ r, last: S.drawn[S.drawn.length - 1].t + IST, asOf: S.asOf }));""")
    assert out["r"]["to"] == out["last"] and out["asOf"] == 1772442000


# ---- page wiring ----------------------------------------------------------------------------------------------------

def test_the_page_loads_mtf_js_and_renders_the_panel_from_the_replay_instant():
    html = (STATIC / "index.html").read_text(encoding="utf-8")
    app = APP_JS.read_text(encoding="utf-8")
    server = (STATIC.parent / "server.py").read_text(encoding="utf-8")
    assert html.index('src="mtf.js"') < html.index('src="app.js"')
    assert '"/mtf.js"' in server and 'id="regime"' in html
    block = app[app.index("// ---- Multi-timeframe regime panel"):app.index("// ---- Chart type and indicators")]
    # Gate 5 (24_…): rows come from regime-0.2 (frozen 4H/1H/15M) merged with regime-0.3 (5M/30M), still at S.asOf
    assert "MTF.rows(rd.day, S.asOf, { mode: S.mode, feedState: S.feedState, pendingTfs: rd.pendingTfs })" in block
    # regime-0.2 rows win; regime-0.4 extras (1M / 3M / 1D, doc 72) sit beside regime-0.3, never over it
    assert "const regime = { ...(ready ? { ...m.regime, ...(m.regime_x || {}) } : {}), ...S.day.regime };" in block
    assert "MTF.flips(rd.day.regime, S.asOf, MTF.COVERED)" in block and "selectTfFromPanel(r.dataset.tf)" in block
    # the panel and the trader view read the replay instant only; the command bar after them (doc 73) is the live clock
    panel = app[app.index("// ---- Multi-timeframe regime panel"):app.index("// ---- Command bar (doc 73)")]
    assert "Date.now" not in panel and "Date.now" not in MTF_JS.read_text(encoding="utf-8")
    assert "S.cands" not in block and "S.p6" not in block  # replay-only overlays stay out of the panel
    assert "renderRegime();" in app[app.index("function render()"):app.index("function renderRegime()")]


def test_panel_copy_is_descriptive():
    app = APP_JS.read_text(encoding="utf-8")
    block = app[app.index("const REG_LABEL"):app.index("// ---- Chart type and indicators")]
    js = MTF_JS.read_text(encoding="utf-8")
    titles = " ".join(re.findall(r'title: "([^"]+)"', js))
    text = (block + " " + titles).lower()
    for word in ("probab", "likely", "chance", "favorab", "should", "go long", "go short", " buy", " sell", "expect"):
        assert word not in text, word


def test_gate7b_label_help_explains_every_label_with_the_regime_rules_and_is_not_a_forecast():
    from bots.tradegenome_sentinel.facts import regime as R
    help_ = node("process.stdout.write(JSON.stringify(MTF.LABEL_HELP));")
    app = APP_JS.read_text(encoding="utf-8")
    reg_labels = re.search(r"const REG_LABEL = \{(.*?)\};", app, re.S).group(1)
    assert set(re.findall(r"(\w+):", reg_labels)) == set(help_)  # every displayed label has an explanation
    assert set(R.LABEL.values()) | {"ranging", "unknown"} == set(help_)
    assert f"last {R.RANGE_BARS} bars" in help_["ranging"] and f"{R.TWO_WAY_ATR} × ATR" in help_["ranging"]
    assert "CHoCH out of a bearish state" in help_["transition_up"] and "swing low" in help_["transition_up"]
    assert "CHoCH out of a bullish state" in help_["transition_down"] and "swing high" in help_["transition_down"]
    for k in ("trending_up", "trending_down", "transition_up", "transition_down", "ranging"):
        assert "not a forecast of the next candle" in help_[k], k
    text = " ".join(help_.values()).lower()
    for word in ("probab", "likely", "chance", "favorab", "should", "go long", "go short", " buy", " sell", "expect", "guarantee"):
        assert word not in text, word
    assert 'title="${MTF.LABEL_HELP[r.label] || ""}"' in app and 'title="${MTF.LABEL_HELP[f.to] || \"\"}"' in app
    assert "they are not forecasts of the next candle" in app
