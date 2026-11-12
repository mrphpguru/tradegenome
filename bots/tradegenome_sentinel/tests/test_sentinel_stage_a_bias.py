"""Stage A directional bias bias-0.1 (setups/stage_a_bias.py; viewer/static/bias.js; owner decision 2026-10-20).

Votes from the existing regime-0.3 labels only: trending_up bullish, trending_down bearish; every other state (ranging,
transition, unknown, stale, unverified, missing, pending, uncovered) votes nothing and stays in the denominator. ALL:
every selected timeframe agrees; MAJORITY: strictly more than half of the selected timeframes; else WAIT. Default
4H + 1H + 30M + 15M, MAJORITY; at least two timeframes.
"""
from __future__ import annotations

import copy
import json
import random
import shutil
import subprocess
from datetime import datetime, timedelta
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import observer_mtf
from bots.tradegenome_sentinel.data.bars import UTC
from bots.tradegenome_sentinel.setups import stage_a_bias as sb
from bots.tradegenome_sentinel.tests.test_sentinel_facts import noisy

STATIC = Path(__file__).resolve().parents[1] / "viewer/static"
BIAS_JS, MTF_JS, APP_JS, INDEX = (STATIC / "bias.js", STATIC / "mtf.js", STATIC / "app.js", STATIC / "index.html")
SERVER = Path(__file__).resolve().parents[1] / "viewer/server.py"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")

UP, DOWN, RANGE, T_UP, T_DOWN = "trending_up", "trending_down", "ranging", "transition_up", "transition_down"


def closed(label):
    return {"status": "closed", "label": label}


def cfg(tfs, mode="MAJORITY"):
    return sb.Config(tuple(tfs), mode)


def direction(tfs, labels, mode="MAJORITY"):
    return sb.decide(cfg(tfs, mode), {tf: closed(lb) for tf, lb in zip(tfs, labels)})


FOUR = ("4H", "1H", "30M", "15M")


# ---- configuration -----------------------------------------------------------------------------------------------

def test_default_is_4h_1h_30m_15m_majority_and_reported_with_versions():
    assert sb.DEFAULT.tfs == FOUR and sb.DEFAULT.mode == "MAJORITY"
    assert sb.DEFAULT.to_json() == {"version": "bias-0.1", "regime_version": "regime-0.3", "tfs": list(FOUR),
                                    "mode": "MAJORITY"}


@pytest.mark.parametrize("tfs,mode,msg", [
    (("4H",), "MAJORITY", "at least 2"), ((), "ALL", "at least 2"), (("4H", "2H"), "ALL", "2H"),
    (("4H", "4H"), "ALL", "twice"), (("4H", "1H"), "ANY", "mode"), (("1W", "4H"), "ALL", "1W")])
def test_invalid_configurations_are_refused(tfs, mode, msg):
    with pytest.raises(sb.ConfigError, match=msg):
        sb.Config(tfs, mode)


def test_1d_3m_1m_are_selectable_and_the_default_is_unchanged():  # doc 72, owner decision 2026-11-12
    assert cfg(("1M", "1D", "3M")).tfs == ("1D", "3M", "1M") and sb.DEFAULT.tfs == FOUR


def test_the_selection_is_kept_as_chosen_only_put_in_display_order():
    assert cfg(("15M", "4H", "5M")).tfs == ("4H", "15M", "5M")


# ---- agreement -----------------------------------------------------------------------------------------------------

@pytest.mark.parametrize("tfs,labels,want", [
    (("4H", "1H", "15M"), (UP, UP, RANGE), "long"),           # odd n: 2 of 3 is a strict majority
    (("4H", "1H", "15M"), (UP, RANGE, RANGE), "WAIT"),
    (FOUR, (UP, UP, RANGE, RANGE), "WAIT"),                    # even n: 2 of 4 is not more than half
    (FOUR, (UP, UP, UP, T_UP), "long"),                        # 3 of 4
    (FOUR, (DOWN, DOWN, DOWN, UP), "short"),                   # conflicting, but a strict bearish majority
    (FOUR, (UP, UP, DOWN, DOWN), "WAIT"),                      # tie
    (FOUR, (UP, UP, DOWN, RANGE), "WAIT"),                     # conflict without a strict majority
    (("4H", "1H"), (UP, RANGE), "WAIT"),                       # n = 2 needs both
    (("4H", "1H"), (DOWN, DOWN), "short"),
    (("4H", "1H", "30M", "15M", "5M"), (UP, UP, UP, DOWN, DOWN), "long"),
    (("4H", "1H", "30M", "15M", "5M"), (UP, UP, T_UP, T_UP, RANGE), "WAIT"),
])
def test_majority_is_strict_over_all_selected_timeframes(tfs, labels, want):
    assert direction(tfs, labels)["direction"] == want


@pytest.mark.parametrize("labels,want", [((UP,) * 4, "long"), ((DOWN,) * 4, "short"), ((UP, UP, UP, RANGE), "WAIT"),
                                         ((UP, UP, UP, T_UP), "WAIT"), ((DOWN, DOWN, DOWN, UP), "WAIT")])
def test_all_mode_needs_every_selected_timeframe(labels, want):
    assert direction(FOUR, labels, "ALL")["direction"] == want


def test_transition_ranging_and_unknown_labels_never_vote_but_stay_in_the_denominator():
    for lb in (RANGE, T_UP, T_DOWN, "unknown", "something_new"):
        r = direction(FOUR, (UP, UP, lb, lb))
        assert r["n"] == 4 and r["bull"] == 2 and r["direction"] == "WAIT"
        assert [v["vote"] for v in r["votes"]][2:] == [None, None]


@pytest.mark.parametrize("state", [{"status": "stale", "label": UP}, {"status": "missing", "label": None},
                                   {"status": "pending", "label": None}, {"status": "unavailable", "label": None},
                                   {"status": "closed", "label": UP, "unverified": True}])
def test_stale_unverified_missing_pending_and_uncovered_timeframes_do_not_vote(state):
    r = sb.decide(cfg(FOUR), {"4H": closed(UP), "1H": closed(UP), "30M": state, "15M": state})
    assert r["n"] == 4 and r["bull"] == 2 and r["direction"] == "WAIT"


def test_a_selected_timeframe_without_data_is_never_dropped():
    r = sb.decide(cfg(FOUR), {"4H": closed(UP), "1H": closed(UP), "30M": closed(UP)})  # 15M absent
    assert r["n"] == 4 and r["votes"][3] == {"tf": "15M", "status": "unavailable", "label": None,
                                             "unverified": False, "vote": None}
    assert r["direction"] == "long" and r["reason"] == "Bullish majority: 3 of 4 selected timeframes."


def test_reasons_name_the_count_and_every_timeframe_without_a_vote():
    assert direction(FOUR, (UP, UP, DOWN, RANGE))["reason"] == (
        "WAIT: no strict majority — 2 bullish, 1 bearish, 1 without a vote (15M ranging); 3 of 4 needed.")
    assert direction(FOUR, (UP, UP, UP, T_UP), "ALL")["reason"] == (
        "WAIT: not all 4 selected timeframes agree — 3 bullish, 0 bearish, 1 without a vote (15M transition up).")
    assert direction(FOUR, (DOWN,) * 4, "ALL")["reason"] == "Bearish: all 4 selected timeframes."


def test_changing_the_configuration_changes_the_bias_but_never_the_regime_labels():
    regime = {"4H": [{"at_ms": 10, "label": UP}], "1H": [{"at_ms": 10, "label": UP}],
              "30M": [{"at_ms": 10, "label": RANGE}], "15M": [{"at_ms": 10, "label": DOWN}],
              "5M": [{"at_ms": 10, "label": UP}]}
    before = copy.deepcopy(regime)
    got = [sb.at(c, regime, 20)["direction"] for c in
           (sb.DEFAULT, cfg(("4H", "1H")), cfg(("4H", "1H"), "ALL"), cfg(("15M", "30M")), cfg(("4H", "1H", "5M")))]
    assert got == ["WAIT", "long", "long", "WAIT", "long"]
    assert regime == before


# ---- known-at / no look-ahead --------------------------------------------------------------------------------------

def test_tf_state_reads_only_rows_closed_and_known_at_t():
    rows = [{"at_ms": 100, "label": DOWN}, {"at_ms": 200, "label": UP}, {"at_ms": 300, "label": RANGE, "known_at_ms": 400}]
    assert sb.tf_state(rows, 99) == {"status": "missing", "label": None}
    assert sb.tf_state(rows, 199) == {"status": "closed", "label": DOWN}
    assert sb.tf_state(rows, 200) == {"status": "closed", "label": UP}
    assert sb.tf_state(rows, 350) == {"status": "closed", "label": UP}  # the 300 row is not known until 400
    assert sb.tf_state(rows, 400) == {"status": "closed", "label": RANGE}
    assert sb.tf_state(rows, 250, last_close_ms=240) == {"status": "stale", "label": UP}  # a newer bar closed unlabelled
    assert sb.tf_state(None, 250) == {"status": "unavailable", "label": None}


@pytest.fixture(scope="module")
def replay():
    start, end = datetime(2026, 4, 13, tzinfo=UTC), datetime(2026, 4, 17, tzinfo=UTC)
    m1 = noisy(start, end)
    full = observer_mtf.compute(observer_mtf.all_series(m1, end, start))["regime"]
    return m1, start, full


@pytest.mark.parametrize("hours", [30, 55, 77])
def test_replay_bias_equals_the_bias_from_data_ending_at_t(replay, hours):
    """No look-ahead: the bias at T from the full-period rows equals the bias from rows computed on data up to T."""
    m1, start, full = replay
    T = start + timedelta(hours=hours, minutes=7)
    upto = observer_mtf.compute(observer_mtf.all_series({t: b for t, b in m1.items() if b.closes_at <= T}, T, start))["regime"]
    t_ms = int(T.timestamp() * 1000)
    for c in (sb.DEFAULT, cfg(("4H", "1H", "30M", "15M", "5M"), "ALL"), cfg(("1H", "15M", "5M"))):
        assert sb.at(c, full, t_ms) == sb.at(c, upto, t_ms)
    assert any(r["at_ms"] > t_ms for r in full["5M"])  # the full rows do reach beyond T


# ---- page (Node): parity with the Python rule ----------------------------------------------------------------------

def node(body: str, payload=None):
    script = ('const Bias = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return Bias;")();\n'
              'const MTF = new Function(require("fs").readFileSync(process.argv[2], "utf8") + "; return MTF;")();\n'
              'const P = JSON.parse(require("fs").readFileSync(0, "utf8"));\n' + body)
    out = subprocess.run(["node", "-e", script, str(BIAS_JS), str(MTF_JS)], input=json.dumps(payload),
                         capture_output=True, text=True, encoding="utf-8", check=True).stdout
    return json.loads(out)


@need_node
def test_page_and_python_give_identical_results_and_reasons():
    rng = random.Random(20261020)
    statuses = ["closed"] * 6 + ["stale", "missing", "pending", "unavailable"]
    labels = [UP, DOWN, RANGE, T_UP, T_DOWN, "unknown"]
    cases = []
    for _ in range(400):
        tfs = rng.sample(sb.BIAS_TFS, rng.randint(2, 5))
        mode = rng.choice(sb.MODES)
        states = {}
        for tf in tfs:
            if rng.random() < 0.08:
                continue  # absent: unavailable
            st = rng.choice(statuses)
            states[tf] = {"status": st, "label": rng.choice(labels) if st in ("closed", "stale") else None,
                          "unverified": st == "closed" and rng.random() < 0.1}
        cases.append({"tfs": tfs, "mode": mode, "states": states})
    got = node("process.stdout.write(JSON.stringify(P.map((c) => Bias.decide({ tfs: c.tfs, mode: c.mode }, c.states))));",
               cases)
    want = [sb.decide(sb.Config(tuple(c["tfs"]), c["mode"]), c["states"]) for c in cases]
    assert got == want
    assert {r["direction"] for r in want} == {"long", "short", "WAIT"}


@need_node
def test_page_validation_matches_python():
    bad = [{"tfs": ["4H"], "mode": "MAJORITY"}, {"tfs": ["4H", "2H"], "mode": "ALL"}, {"tfs": ["4H", "4H"], "mode": "ALL"},
           {"tfs": ["4H", "1H"], "mode": "ANY"}]
    got = node("process.stdout.write(JSON.stringify([Bias.DEFAULT, ...P.map((c) => Bias.validate(c)), Bias.validate({ tfs: ['15M', '4H'], mode: 'ALL' })]));",
               bad)
    assert got[0] == {"tfs": list(sb.DEFAULT.tfs), "mode": sb.DEFAULT.mode}
    for c, v in zip(bad, got[1:5]):
        with pytest.raises(sb.ConfigError) as e:
            sb.Config(tuple(c["tfs"]), c["mode"])
        assert v == {"ok": False, "error": str(e.value)}
    assert got[5] == {"ok": True, "config": {"tfs": ["4H", "15M"], "mode": "ALL"}}


@need_node
def test_page_states_come_from_the_panel_rows_with_the_same_status_as_python():
    """MTF.row (the regime panel) and stage_a_bias.tf_state agree on closed / stale / missing for the same rows."""
    t0 = 1_776_000_000  # epoch s, on a 4H boundary
    rows = [{"opened_at": datetime.fromtimestamp(t0 + i * 14400, UTC).isoformat(),
             "at": datetime.fromtimestamp(t0 + (i + 1) * 14400, UTC).isoformat(),
             "at_ms": (t0 + (i + 1) * 14400) * 1000, "label": lb, "volatility": "normal", "atr": "1"}
            for i, lb in enumerate((DOWN, UP, UP))]
    bars = [{"t": t0 + i * 14400, "ct": t0 + (i + 1) * 14400} for i in range(4)]  # a 4th bar closes without a label
    asofs = [t0 + 14400 - 1, t0 + 2 * 14400 + 5, t0 + 3 * 14400, t0 + 4 * 14400]
    got = node("""MTF.setCoverage(["4H", "1H", "30M", "15M", "5M"]);
      process.stdout.write(JSON.stringify(P.asofs.map((a) => { const r = MTF.row("4H", { regime: { "4H": P.rows }, bars: { "4H": P.bars } }, a);
        return { status: r.status, label: r.label === undefined ? null : r.label }; })));""",
               {"rows": rows, "bars": bars, "asofs": asofs})
    for a, g in zip(asofs, got):
        last = max((b["ct"] for b in bars if b["ct"] <= a), default=None)
        assert g == sb.tf_state(rows, a * 1000, None if last is None else last * 1000)
    assert [g["status"] for g in got] == ["missing", "closed", "closed", "stale"]


# ---- page wiring ---------------------------------------------------------------------------------------------------

def test_the_bias_panel_is_wired_display_only():
    html, app, srv = INDEX.read_text(encoding="utf-8"), APP_JS.read_text(encoding="utf-8"), SERVER.read_text(encoding="utf-8")
    assert html.index('src="/mtf.js"') < html.index('src="/bias.js"') < html.index('src="/app.js"')
    assert '"/bias.js"' in srv
    block = app[app.index("// ---- Stage A bias (bias.js)"):app.index("// ---- Execution refinement (execsel.js)")]
    assert "Bias.decide(S.bias, states)" in block and "Bias.validate(next)" in block and "rowUnverified(r)" in block
    for forbidden in ("fetch(", "setAsOf", "S.asOf =", ".setData(", "S.day ="):
        assert forbidden not in block
    assert "initBias();" in app[app.index("async function init() {"):]


def test_market_context_and_stage_a_bias_are_one_panel():
    """Option A (2026-10-20): the regime labels are listed once, in Market context; its headline is the Stage A result;
    the legacy 4H/1H/15M rule stays as one labelled secondary line for its remaining consumers."""
    html, app = INDEX.read_text(encoding="utf-8"), APP_JS.read_text(encoding="utf-8")
    assert 'id="biaspanel"' not in html and 'id="biasout"' not in html and "Stage A bias (bias-0.1" not in html
    panel = html[html.index("Bias · multi-timeframe"):html.index('id="regime"')]
    assert 'id="biasctl"' in panel  # the controls sit in the Bias panel, behind its gear (doc 37)
    regime = app[app.index("function renderRegime() {"):app.index("// ---- Stage A bias (bias.js)")]
    assert "const bias = renderBias(rows);" in regime and "const al = MTF.alignment(rows);" in regime
    assert regime.count("mtfrow") == 1  # one row per timeframe, nowhere else
    assert 'data-vote-tf="${r.tf}"' in regime and "Stage A: ${v.vote === \"bull\"" in regime
    assert "▲ BULLISH bias" in regime and "▼ BEARISH bias" in regime and '"WAIT"' in regime
    assert "Legacy context rule (fixed ${al.used.join(\"·\")}; used by Execution refinement context tags and zsu-0.1)" in regime
    assert "a different rule, not the trade direction" in regime
    fn = app[app.index("function renderBias(rows) {"):app.index("// ---- Stage A liquidity taken")]
    assert "innerHTML" not in fn and "return S.biasResult;" in fn  # no separate bias panel any more
    # the legacy rule's consumers are untouched
    assert "ExecSel.relation(e, MTF.alignmentAt(rd.day, e.at_ms / 1000, { pendingTfs: rd.pendingTfs }).state)" in app


@need_node
def test_1m_3m_allow_one_build_lag_and_match_python():
    """doc 72: 1M / 3M labels lag the chart by about one candle; within LAG_GRACE that is not stale; later it is."""
    t0 = 1_776_000_000
    for tf, sec in (("1M", 60), ("3M", 180), ("5M", 300)):
        rows = [{"opened_at": datetime.fromtimestamp(t0, UTC).isoformat(), "at": datetime.fromtimestamp(t0 + sec, UTC).isoformat(),
                 "at_ms": (t0 + sec) * 1000, "label": DOWN, "volatility": "normal", "atr": "1"}]
        bars = [{"t": t0 + i * sec, "ct": t0 + (i + 1) * sec} for i in range(4)]
        asofs = [t0 + 2 * sec, t0 + 3 * sec, t0 + 4 * sec]
        got = node(f"""MTF.setCoverage(["{tf}"]);
          process.stdout.write(JSON.stringify(P.asofs.map((a) => {{ const r = MTF.row("{tf}", {{ regime: {{ "{tf}": P.rows }}, bars: {{ "{tf}": P.bars }} }}, a);
            return {{ status: r.status, label: r.label === undefined ? null : r.label }}; }})));""",
                   {"rows": rows, "bars": bars, "asofs": asofs})
        want = [sb.tf_state(rows, a * 1000, max(b["ct"] for b in bars if b["ct"] <= a) * 1000, tf) for a in asofs]
        assert got == want, tf
        assert [g["status"] for g in got] == {"1M": ["closed", "closed", "stale"], "3M": ["closed", "stale", "stale"],
                                              "5M": ["stale", "stale", "stale"]}[tf]
