"""Viewer execution panel (viewer/static/execsel.js, execsel-0.1) and the mtf.js data states (24_EXECUTION_REFINEMENT
_DESIGN.md §D, §E; D-3): selector defaults and validation against the server's own config (execution_selector.py),
causal event filtering, relation to the unchanged 4H + 1H + 15M context, viewer labels and timestamps equal to the
backend classifier's, the five data states, and page wiring (display only — no order path). Runs in Node."""
from __future__ import annotations

import json
import shutil
import subprocess
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import execution_selector as xs
from bots.tradegenome_sentinel.state import structure_events as se
from bots.tradegenome_sentinel.tests.test_sentinel_structure_spec import WORKED_PIVOTS, zig

pytestmark = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")

STATIC = Path(__file__).resolve().parents[1] / "viewer/static"
META = xs.meta()


def node(body: str, data: dict | None = None):
    script = ('const load = (f, n) => new Function(require("fs").readFileSync(f, "utf8") + "; return " + n + ";")();\n'
              'const ExecSel = load(process.argv[1], "ExecSel"), MTF = load(process.argv[2], "MTF");\n'
              f"ExecSel.init({json.dumps(META)});\n"
              f"const D = {json.dumps(data or {})};\n" + body)
    out = subprocess.run(["node", "-e", script, str(STATIC / "execsel.js"), str(STATIC / "mtf.js")],
                         capture_output=True, text=True, encoding="utf-8", check=True).stdout
    return json.loads(out)


def worked_events():
    return [e.to_json() for e in se.classify(zig(WORKED_PIVOTS))]


# ---- selector -----------------------------------------------------------------------------------------------------

def test_style_defaults_are_the_approved_d3_values_from_the_server_config():
    out = node('process.stdout.write(JSON.stringify(["scalping","intraday","swing","nonsense"].map((s) => ExecSel.defaults(s))));')
    assert [(o["style"], o["entry"], o["exit"]) for o in out] == [
        ("scalping", "1M", "1M"), ("intraday", "3M", "5M"), ("swing", "5M", "15M"), ("intraday", "3M", "5M")]
    assert out[0]["confirmations"] == ["MSS", "BOS"] and out[0]["context"] is True


def test_invalid_selections_fall_back_and_never_reach_disallowed_timeframes():
    out = node('process.stdout.write(JSON.stringify([ExecSel.validate({ style: "swing", entry: "30M", exit: "4H", confirmations: ["XX"] }),'
               ' ExecSel.validate({ style: "scalping", entry: "5M", exit: "1M", confirmations: ["CHoCH"], context: false }),'
               ' ExecSel.validate(null)]));')
    assert (out[0]["entry"], out[0]["exit"], out[0]["confirmations"]) == ("5M", "15M", ["MSS", "BOS"])
    assert (out[1]["entry"], out[1]["exit"], out[1]["confirmations"], out[1]["context"]) == ("5M", "1M", ["CHoCH"], False)
    assert out[2]["style"] == "intraday"
    warn = node('process.stdout.write(JSON.stringify(ExecSel.warnings({ entry: "5M", exit: "1M" })));')
    assert warn == ["exit timeframe finer than entry timeframe"]
    with pytest.raises(ValueError):
        xs.Selection(entry="5M", exit="4H", style="swing")  # the backend refuses the same
    assert xs.Selection(entry="5M", exit="1M", style="scalping").warnings == ("exit timeframe finer than entry timeframe",)


def test_storage_round_trip_and_unusable_storage():
    out = node('const mem = {}; const st = { getItem: (k) => mem[k] ?? null, setItem: (k, v) => { mem[k] = v; } };\n'
               'ExecSel.save(st, { style: "swing", entry: "3M", exit: "15M", confirmations: ["CHoCH"], context: false });\n'
               'const bad = { getItem: () => { throw new Error("blocked"); }, setItem: () => { throw new Error("blocked"); } };\n'
               'ExecSel.save(bad, {});\n'
               'process.stdout.write(JSON.stringify([ExecSel.load(st), ExecSel.load(bad)]));')
    assert (out[0]["style"], out[0]["entry"], out[0]["exit"], out[0]["confirmations"]) == ("swing", "3M", "15M", ["CHoCH"])
    assert out[1]["style"] == "intraday"


# ---- events: causal, filtered, equal to the backend ------------------------------------------------------------------

def test_viewer_events_equal_the_backend_classifier_labels_and_timestamps():
    ev = worked_events()
    mtf = {"status": "ready", "events": {"1M": ev}}
    out = node('const sel = { ...ExecSel.defaults("scalping"), confirmations: ["BOS","CHoCH","MSS"], context: false };\n'
               'process.stdout.write(JSON.stringify(ExecSel.events(D.mtf, "1M", 1e12, sel)));', {"mtf": mtf})
    backend = [e for e in ev if e["label"] in ("BOS", "CHoCH", "MSS")][::-1]
    assert [(e["label"], e["direction"], e["qualifier"], e["at_ms"], e["ref_price"]) for e in out] == \
        [(e["label"], e["direction"], e["qualifier"], e["at_ms"], e["ref_price"]) for e in backend]
    assert [e["label"] for e in backend][::-1] == ["BOS", "BOS", "CHoCH", "MSS", "CHoCH", "BOS"]


def test_events_are_causal_and_follow_the_confirmation_filter():
    ev = worked_events()
    mtf = {"status": "ready", "events": {"1M": ev}}
    cut = next(e["at_ms"] for e in ev if e["label"] == "MSS") // 1000  # the replay instant = the MSS bar close
    out = node(f'const s = ExecSel.defaults("scalping");\n'
               f'process.stdout.write(JSON.stringify([ExecSel.events(D.mtf, "1M", {cut} - 1, s), ExecSel.events(D.mtf, "1M", {cut}, s),'
               f' ExecSel.events({{ status: "pending" }}, "1M", {cut}, s), ExecSel.events(D.mtf, "3M", {cut}, s)]));', {"mtf": mtf})
    before, at, pending, other = out
    assert all(e["at_ms"] <= (cut - 1) * 1000 for e in before) and "MSS" not in [e["label"] for e in before]
    assert at[0]["label"] == "MSS" and all(e["label"] in ("MSS", "BOS", "attempt", "close_at_level", "break_failed") for e in at)
    assert pending == [] and other == []


def test_relation_to_the_unchanged_primary_context():
    out = node('const up = { label: "BOS", direction: "up" }, dn = { label: "CHoCH", direction: "down" }, f = { label: "break_failed", direction: "up" };\n'
               'process.stdout.write(JSON.stringify([ExecSel.relation(up, "aligned_bullish"), ExecSel.relation(dn, "aligned_bullish"),'
               ' ExecSel.relation(dn, "context_down_intraday_pausing"), ExecSel.relation(up, "mixed"), ExecSel.relation(up, "insufficient"),'
               ' ExecSel.relation(f, "aligned_bullish"), ExecSel.relation(up, "context_ranging"), ExecSel.relation(up, undefined)]));')
    # Gate 7B D-1: neutral (ranging) and conflicting (mixed) context are told apart from unavailable data
    assert out == ["agrees", "opposes", "agrees", "mixed", "unavailable", None, "ranging", "unavailable"]


def test_latest_break_for_the_1m_3m_rows():
    ev = worked_events()
    out = node('process.stdout.write(JSON.stringify([ExecSel.latestBreak(D.m, "1M", 1e12), ExecSel.latestBreak(D.m, "1M", 0),'
               ' ExecSel.latestBreak({ status: "pending" }, "1M", 1e12)]));', {"m": {"status": "ready", "events": {"1M": ev}}})
    assert (out[0]["label"], out[0]["direction"], out[0]["qualifier"]) == ("BOS", "down", "failed_choch")
    assert out[1] is None and out[2] is None


# ---- mtf.js data states and coverage --------------------------------------------------------------------------------

def test_five_data_states_and_served_coverage_keep_the_primary_alignment():
    t = 1772438400
    reg = lambda label, sec: [{"opened_at": _iso(t - sec), "at": _iso(t), "label": label, "structure": "x",
                               "volatility": "normal", "atr": "1"}]
    day = {"regime": {"4H": reg("trending_up", 14400), "1H": reg("trending_up", 3600), "15M": reg("trending_up", 900),
                      "5M": reg("trending_down", 300), "30M": reg("unknown", 1800)},
           "bars": {"4H": [{"t": t - 14400, "ct": t}], "1H": [{"t": t - 3600, "ct": t}], "15M": [{"t": t - 900, "ct": t}],
                    "5M": [{"t": t - 300, "ct": t}], "30M": [{"t": t - 1800, "ct": t}], "3M": [{"t": t - 180, "ct": t}],
                    "1M": [{"t": t - 60, "ct": t}]}}
    out = node(f'MTF.setCoverage(["4H","1H","30M","15M","5M","bogus"]);\n'
               f'const rows = MTF.rows(D.day, {t});\n'
               f'const pend = MTF.rows({{ ...D.day, regime: {{ "4H": D.day.regime["4H"], "1H": D.day.regime["1H"], "15M": D.day.regime["15M"] }} }}, {t}, {{ pendingTfs: ["30M","5M"] }});\n'
               f'process.stdout.write(JSON.stringify({{ covered: MTF.COVERED, required: MTF.REQUIRED,'
               f' states: Object.fromEntries(rows.map((r) => [r.tf, MTF.dataState(r, D.day)])), al: MTF.alignment(rows),'
               f' pend: Object.fromEntries(pend.map((r) => [r.tf, MTF.dataState(r, D.day)])), palign: MTF.alignment(pend) }}));',
               {"day": day})
    assert out["covered"] == ["4H", "1H", "30M", "15M", "5M"] and out["required"] == ["4H", "1H", "15M"]
    assert out["states"] == {"1D": "chart_unavailable", "4H": "validated", "1H": "validated", "30M": "invalid_source",
                             "15M": "validated", "5M": "validated", "3M": "not_implemented", "1M": "not_implemented"}
    assert out["al"]["state"] == "aligned_bullish" and out["al"]["used"] == ["4H", "1H", "15M"]  # 5M down, 30M unknown: ignored
    assert out["al"]["notCovered"] == ["1D", "3M", "1M"]
    assert out["pend"]["30M"] == "pending" and out["pend"]["5M"] == "pending" and out["palign"]["state"] == "aligned_bullish"


def _iso(sec: int) -> str:
    from datetime import datetime, timezone
    return datetime.fromtimestamp(sec, timezone.utc).isoformat()


# ---- page wiring --------------------------------------------------------------------------------------------------

def test_page_wiring_is_display_only():
    html = (STATIC / "index.html").read_text(encoding="utf-8")
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    server = (STATIC.parent / "server.py").read_text(encoding="utf-8")
    assert html.index('src="mtf.js"') < html.index('src="execsel.js"') < html.index('src="app.js"')
    assert 'id="execsel"' in html and 'id="execlist"' in html and '"/execsel.js"' in server
    assert app.count("candles.setMarkers(") == 1 and "marks.push(...execMarkers(barAt));" in app
    assert "MTF.setCoverage([...m.mtf.regime_tfs, ...(m.mtf.regime_x_tfs || [])])" in app and "initExec();" in app and "renderExec(rd);" in app
    assert '"selector": execution_selector.meta()' in (STATIC.parent / "state.py").read_text(encoding="utf-8")  # doc 92 step 3a
    block = app[app.index("// ---- Execution refinement"):app.index("// ---- Chart type and indicators")]
    assert "fetch(" not in block and "method" not in block  # nothing is sent anywhere from the panel
    text = (block + (STATIC / "execsel.js").read_text(encoding="utf-8")).lower()
    for phrase in ("buy now", "sell now", "enter now", "take the trade", "probab", "likely", "guarantee", "will reach",
                   "should enter", "should exit", "signal to"):
        assert phrase not in text, phrase


def test_r1_server_error_text_is_escaped_in_the_panels():
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    assert "${esc(rd.error)}" in app and '"unavailable: " + esc(m.error)' in app
    assert "${rd.error}" not in app and '"unavailable: " + m.error' not in app


def test_r4_stale_30m_is_detected_without_a_30m_chart_tab():
    import re
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    grab = lambda pat: re.search(pat, app, re.S | re.M).group(0)
    parts = [grab(r"^const NATIVE = .*?;$"), grab(r"^function mergeBars\(.*?^\}$"),
             grab(r"^const sourceTf = .*?;$"), grab(r"^function deriveTf\(.*?^\}$"), grab(r"^function regimeDay\(\) \{.*?^\}$")]
    t = 1772438400  # 15M bars to t; the last 30M regime row closes 30 minutes earlier
    bars15 = [{"t": t - 900 * k, "ct": t - 900 * (k - 1), "o": "1", "h": "2", "l": "0", "c": "1", "v": "1"} for k in range(8, 0, -1)]
    reg = lambda tf, sec, at: [{"opened_at": _iso(at - sec), "at": _iso(at), "label": "trending_up", "structure": "x",
                                "volatility": "normal", "atr": "1"}]
    day = {"bars": {"15M": bars15, "1H": [], "4H": [], "5M": []},
           "regime": {"15M": reg("15M", 900, t), "1H": reg("1H", 3600, t), "4H": reg("4H", 14400, t)},
           "mtf": {"status": "ready", "regime": {"30M": reg("30M", 1800, t - 1800), "5M": reg("5M", 300, t)}, "events": {}}}
    body = ("const S = { day: D.day };\n" + "\n".join(parts) + "\n"
            'MTF.setCoverage(["4H","1H","30M","15M","5M"]);\n'
            f'const rd = regimeDay(); const r = MTF.row("30M", rd.day, {t});\n'
            'process.stdout.write(JSON.stringify({ derived: (rd.day.bars["30M"] || []).length, tab: "30M" in D.day.bars,'
            ' status: r.status, why: r.staleReason }));')
    out = node(body, {"day": day})
    assert out["derived"] == 4 and out["tab"] is False  # derived for the panel only; no tab added
    assert (out["status"], out["why"]) == ("stale", "unlabelled_bar")


def test_viewer_marks_resumable_rows_newer_than_the_last_check_as_unverified():
    ev = worked_events()
    mid = ev[len(ev) // 2]["at_ms"]
    res = {"status": "ready", "events": {"1M": ev}, "verification": {"mode": "resumable", "healthy": True, "parts": {
        "struct:1M": {"state": "resumable_unverified", "verified_asof_ms": mid, "verified_at": "x", "rebuilds_ago": 3},
        "struct:3M": {"state": "never_verified", "verified_asof_ms": None, "verified_at": None, "rebuilds_ago": None}}}}
    full = {"status": "ready", "events": {"1M": ev}, "verification": {"mode": "full", "healthy": None, "parts": {}}}
    out = node('process.stdout.write(JSON.stringify({'
               ' res: D.ev.map((e) => ExecSel.verified(D.res, "struct:1M", e)),'
               ' full: D.ev.map((e) => ExecSel.verified(D.full, "struct:1M", e)),'
               ' never: ExecSel.verified(D.res, "struct:3M", D.ev[0]),'
               ' st: [ExecSel.partStatus(D.res, "struct:1M"), ExecSel.partStatus(D.res, "struct:3M"), ExecSel.partStatus(D.full, "struct:1M")] }));',
               {"ev": ev, "res": res, "full": full})
    assert out["res"] == [e["at_ms"] <= mid for e in ev] and all(out["full"]) and out["never"] is False
    assert out["st"][0]["text"] == "resumable · checked 3 rebuilds ago" and out["st"][0]["asof"] == mid
    assert out["st"][1]["text"] == "resumable · not yet checked" and out["st"][2]["full"] is True


def test_every_resumable_surface_in_the_page_carries_its_verification():
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    assert 'ExecSel.verified(m, "struct:" + tf, e)' in app  # evidence lists
    assert 'ExecSel.verified(S.day.mtf, "struct:" + S.tf, e)' in app  # chart markers
    assert 'ExecSel.verified(S.day.mtf, "regime:" + r.tf' in app  # 5M / 30M regime rows
    assert 'ExecSel.verified(S.day.mtf, "struct:" + r.tf, lb)' in app  # 1M / 3M structure lines
    assert "partLine(tf)" in app and 'class="badge unv"' in app


# ---- Gate 7B: context at the event's own time (D-1), unverified label changes (D-2), marker legend (D-4) -------------

def _ctx_day(t1: int, t2: int) -> dict:
    """4H / 1H / 15M all trending down at t1 (aligned bearish); at t2 the 4H row turns ranging (context ranging)."""
    def rows(tf, sec, labels):
        return [{"opened_at": _iso(at - sec), "at": _iso(at), "label": lab, "structure": "x", "volatility": "normal",
                 "atr": "1"} for at, lab in labels]
    return {"bars": {}, "regime": {
        "4H": rows("4H", 14400, [(t1, "trending_down"), (t2, "ranging")]),
        "1H": rows("1H", 3600, [(t1, "trending_down"), (t2, "trending_down")]),
        "15M": rows("15M", 900, [(t1, "trending_down"), (t2, "trending_down")])}}


def test_d1_relation_uses_the_context_known_at_the_events_own_close():
    t1 = 1772438400
    t2 = t1 + 14400
    ev = [{"label": "BOS", "direction": "down", "at_ms": (t1 + 300) * 1000},   # inside the bearish context
          {"label": "BOS", "direction": "up", "at_ms": (t1 + 600) * 1000},
          {"label": "BOS", "direction": "down", "at_ms": (t2 + 300) * 1000},   # after the 4H turned ranging
          {"label": "CHoCH", "direction": "up", "at_ms": (t1 - 600) * 1000}]   # before any context row
    out = node('const at = (e) => ExecSel.relation(e, MTF.alignmentAt(D.day, e.at_ms / 1000).state);\n'
               f'const now = MTF.alignment(MTF.rows(D.day, {t2 + 600})).state;\n'
               'process.stdout.write(JSON.stringify({ own: D.ev.map(at), viewing: D.ev.map((e) => ExecSel.relation(e, now)),'
               ' text: D.ev.map((e) => ExecSel.RELATION_TEXT[at(e)]) }));', {"day": _ctx_day(t1, t2), "ev": ev})
    assert out["own"] == ["agrees", "opposes", "ranging", "unavailable"]
    assert out["viewing"] == ["ranging", "ranging", "ranging", "ranging"]  # the old (viewing-instant) behaviour
    assert out["text"] == ["with context", "against context", "context ranging", "context unavailable"]
    assert "context unset" not in (STATIC / "app.js").read_text(encoding="utf-8")


def test_d1_page_computes_each_events_relation_at_its_own_close():
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    block = app[app.index("function renderExec(rd)"):app.index("// Chart markers for the selected")]
    assert "ExecSel.relation(e, MTF.alignmentAt(rd.day, e.at_ms / 1000, { pendingTfs: rd.pendingTfs }).state)" in block
    assert "al.state" not in block and "ExecSel.RELATION_TEXT[rel]" in block
    html = (STATIC / "index.html").read_text(encoding="utf-8")
    for cls in (".rel.agrees", ".rel.opposes", ".rel.ranging", ".rel.mixed", ".rel.unavailable"):
        assert cls in html, cls


def test_d2_label_changes_from_unchecked_regime_rows_are_marked_unverified():
    mtf = {"status": "ready", "verification": {"mode": "resumable", "parts": {
        "regime:5M": {"state": "resumable_unverified", "verified_asof_ms": 1_000_000, "rebuilds_ago": 4},
        "regime:30M": {"state": "never_verified", "verified_asof_ms": None, "rebuilds_ago": None}}}}
    full = {"status": "ready", "verification": {"mode": "full", "parts": {}}}
    fullTfs = ["4H", "1H", "15M"]
    out = node('process.stdout.write(JSON.stringify([ExecSel.regimeVerified(D.m, "5M", 1000, D.f),'
               ' ExecSel.regimeVerified(D.m, "5M", 1001, D.f), ExecSel.regimeVerified(D.m, "30M", 1, D.f),'
               ' ExecSel.regimeVerified(D.m, "15M", 9e9, D.f), ExecSel.regimeVerified(D.full, "5M", 9e9, D.f)]));',
               {"m": mtf, "full": full, "f": fullTfs})
    assert out == [True, False, False, True, True]
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    block = app[app.index("Label changes, last 4 h"):app.index("renderExec(rd);")]
    assert "ExecSel.regimeVerified(S.day.mtf, f.tf, f.at, Object.keys(S.day.regime))" in block
    assert 'class="badge unv"' in block and "regime:${f.tf}" in block


def test_d4_marker_legend_covers_every_marker_text_with_the_struct_definitions():
    labels = [("BOS", "up"), ("BOS", "down"), ("CHoCH", "up"), ("MSS", "down"), ("break_failed", "up")]
    out = node('process.stdout.write(JSON.stringify({ t: D.l.flatMap(([label, direction]) => [true, false].map((ok) =>'
               ' ExecSel.markerText({ label, direction }, ok))), legend: ExecSel.MARKER_LEGEND }));', {"l": labels})
    assert out["t"] == ["BOS", "BOS?", "BOS", "BOS?", "CH", "CH?", "MSS", "MSS?", "✕", "✕?"]
    keys = [k for k, _ in out["legend"]]
    assert keys == ["BOS", "CH", "MSS", "✕", "?"]
    assert {t.rstrip("?") for t in out["t"]} <= set(keys) and any(t.endswith("?") for t in out["t"])
    legend = dict(out["legend"])
    assert f"within the next {se.FAIL_WINDOW} completed bars" in legend["✕"] and "state is unchanged" in legend["✕"]
    assert "CHoCH" in legend["CH"] and "transition" in legend["MSS"] and "unverified" in legend["?"]
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    assert "text: ExecSel.markerText(e, ok) });" in app and "ExecSel.MARKER_LEGEND.map(" in app


def test_15m_is_an_allowed_entry_timeframe_d3a():
    out = node('process.stdout.write(JSON.stringify(ExecSel.validate({ style: "swing", entry: "15M", exit: "15M" })));')
    assert (out["entry"], out["exit"]) == ("15M", "15M")
