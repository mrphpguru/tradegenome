"""Stage A liquidity taken lqtaken-0.1 (setups/stage_a_liquidity.py; viewer/static/liquidity.js; owner decision
2026-10-20: opposite-side 1H liquidity, sweep or taken, within 4 h).

Long needs sell-side liquidity taken / swept within the window, short buy-side. Only liq.level / liq.pool of the
selected timeframes count (PDH / PDL are 1D); an event counts when t - window <= at <= t and its fact is confirmed.
"""
from __future__ import annotations

import copy
import json
import random
import shutil
import subprocess
from datetime import timedelta
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.facts import liquidity as lq
from bots.tradegenome_sentinel.live.source import fact_dict
from bots.tradegenome_sentinel.setups import stage_a_liquidity as sl
from bots.tradegenome_sentinel.tests.test_sentinel_facts import M, noisy, series_from, utc

STATIC = Path(__file__).resolve().parents[1] / "viewer/static"
LIQ_JS, APP_JS, INDEX = STATIC / "liquidity.js", STATIC / "app.js", STATIC / "index.html"
SERVER = Path(__file__).resolve().parents[1] / "viewer/server.py"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
H = 3_600_000
T = 1_780_000_000_000  # epoch ms


def fact(fid, side, events, kind="liq.level", tf="1H", confirmed=T - 10 * H, price="4100.50"):
    return {"id": fid, "kind": kind, "tf": tf, "side": side, "price": price, "confirmed_at_ms": confirmed,
            "events": [{"kind": k, "at_ms": at, **extra} for k, at, *rest in events for extra in [rest[0] if rest else {}]]}


def ev(facts, t=T, config=sl.DEFAULT):
    return sl.evaluate(config, sl.candidates(config, facts), t)


# ---- configuration -----------------------------------------------------------------------------------------------

def test_default_is_1h_sweep_or_taken_within_4h():
    assert sl.DEFAULT.to_json() == {"version": "lqtaken-0.1", "facts_version": "lq-0.5", "tfs": ["1H"],
                                    "events": "SWEEP_OR_TAKEN", "window_min": 240}


@pytest.mark.parametrize("tfs,events,window,msg", [
    ((), "SWEEP_OR_TAKEN", 240, "at least 1"), (("15M",), "SWEEP_OR_TAKEN", 240, "15M"),
    (("1H", "1H"), "SWEEP_OR_TAKEN", 240, "twice"), (("1H",), "RUN", 240, "event mode"),
    (("1H",), "SWEEP_ONLY", 30, "window"), (("1D",), "SWEEP_ONLY", 240, "1D")])
def test_invalid_configurations_are_refused(tfs, events, window, msg):
    with pytest.raises(sl.ConfigError, match=msg):
        sl.Config(tfs, events, window)


# ---- the rule ------------------------------------------------------------------------------------------------------

def test_sell_side_taken_supports_long_and_buy_side_supports_short():
    r = ev([fact("a", "sell_side", [("taken", T - 2 * H)])])
    assert r["long"]["ok"] and not r["short"]["ok"]
    r = ev([fact("b", "buy_side", [("taken", T - 2 * H)])])
    assert r["short"]["ok"] and not r["long"]["ok"]


@pytest.mark.parametrize("at,ok", [(T - 4 * H, True), (T - 4 * H - 1, False), (T, True), (T + 1, False), (T - 1, True)])
def test_the_window_is_inclusive_and_nothing_after_t_counts(at, ok):
    assert ev([fact("a", "sell_side", [("taken", at)])])["long"]["ok"] is ok


def test_only_levels_and_pools_of_the_selected_timeframes_count():
    old = T - H
    facts = [fact("p", "sell_side", [("taken", old)], kind="liq.pdl", tf="1D"),
             fact("z", "sell_side", [("taken", old)], kind="fvg"),
             fact("h4", "sell_side", [("taken", old)], tf="4H")]
    assert not ev(facts)["long"]["ok"]
    assert ev(facts, config=sl.Config(("1H", "4H"), "SWEEP_OR_TAKEN", 240))["long"]["latest"]["id"] == "h4"
    assert ev([fact("pool", "sell_side", [("taken", old)], kind="liq.pool")])["long"]["ok"]


def test_sweep_only_ignores_takes_and_runs():
    facts = [fact("a", "sell_side", [("taken", T - 3 * H), ("run", T - 3 * H + 45 * 60_000)]),
             fact("b", "buy_side", [("taken", T - 2 * H), ("sweep", T - 2 * H + 15 * 60_000)])]
    only = sl.Config(("1H",), "SWEEP_ONLY", 240)
    assert not ev(facts, config=only)["long"]["ok"] and ev(facts, config=only)["short"]["ok"]
    assert ev(facts)["long"]["ok"]  # the default counts the take of a level that then ran


def test_unconfirmed_facts_and_events_known_later_do_not_count():
    assert not ev([fact("a", "sell_side", [("taken", T - H)], confirmed=T + 1)])["long"]["ok"]
    assert not ev([fact("a", "sell_side", [("taken", T - H, {"known_at_ms": T + 1})])])["long"]["ok"]
    assert ev([fact("a", "sell_side", [("taken", T - H, {"known_at_ms": T})])])["long"]["ok"]


def test_the_latest_event_its_age_and_the_reasons():
    facts = [fact("a", "sell_side", [("taken", T - 3 * H - 5 * 60_000)], price="4090.00"),
             fact("b", "sell_side", [("taken", T - 70 * 60_000), ("sweep", T - 25 * 60_000)], price="4085.25", kind="liq.pool")]
    r = ev(facts)
    assert r["long"]["count"] == 3 and r["long"]["latest"] == {"id": "b", "kind": "liq.pool", "tf": "1H", "price": "4085.25",
                                                               "event": "sweep", "at_ms": T - 25 * 60_000, "age_min": 25}
    assert r["long"]["reason"] == "Sell-side 1H liquidity swept 25m ago (liq.pool @ 4085.25); 3 in the window — supports long."
    assert r["short"]["reason"] == "No buy-side 1H liquidity taken or swept in the last 4h — short not supported."
    assert ev(facts, config=sl.Config(("1H",), "SWEEP_ONLY", 60))["short"]["reason"] == (
        "No buy-side 1H liquidity swept in the last 1h — short not supported.")


def test_gate_checks_the_bias_side_only():
    r = ev([fact("a", "sell_side", [("taken", T - H)])])
    assert sl.gate(r, "long")["pass"] and not sl.gate(r, "short")["pass"]
    assert sl.gate(r, "short")["reason"].startswith("WAIT: No buy-side")
    assert sl.gate(r, "WAIT") == {"pass": False, "reason": "WAIT: no bias direction, so no liquidity side to check."}


def test_configuration_changes_never_alter_the_facts():
    facts = [fact("a", "sell_side", [("taken", T - 5 * H)]), fact("b", "buy_side", [("sweep", T - 30 * 60_000)])]
    before = copy.deepcopy(facts)
    got = [(ev(facts, config=c)["long"]["ok"], ev(facts, config=c)["short"]["ok"]) for c in
           (sl.DEFAULT, sl.Config(("1H",), "SWEEP_OR_TAKEN", 480), sl.Config(("1H",), "SWEEP_ONLY", 60))]
    assert got == [(False, True), (True, True), (False, True)]
    assert facts == before


def test_the_backtest_index_equals_the_rule():
    rng = random.Random(7)
    facts = [fact(f"f{i}", rng.choice(["sell_side", "buy_side"]),
                  [(rng.choice(["taken", "sweep", "run", "expired"]), T - rng.randint(0, 48) * H // 2)],
                  kind=rng.choice(["liq.level", "liq.pool", "liq.pdh"]), tf=rng.choice(["1H", "4H", "1D"]),
                  confirmed=T - 50 * H) for i in range(300)]
    for c in (sl.DEFAULT, sl.Config(("1H", "4H"), "SWEEP_ONLY", 120)):
        idx = sl.Index(c, facts)
        for t in range(T - 30 * H, T + H, 7 * 60_000):
            assert idx.at(t) == sl.evaluate(c, sl.candidates(c, facts), t)


@pytest.mark.parametrize("cut", [utc(2026, 4, 9, 13, 7), utc(2026, 4, 14, 2, 0), utc(2026, 4, 16, 9, 41)])
def test_replay_equals_the_result_from_facts_built_on_data_ending_at_t(cut):
    """No look-ahead: lq-0.5 facts over the whole period and facts built only from minutes closed by t agree at t."""
    start, end = utc(2026, 4, 6, 0, 0), utc(2026, 4, 17, 0, 0)
    data = noisy(start, end)
    full = [fact_dict(f) for f in lq.liquidity_facts(series_from(data, start, end))]
    short = [fact_dict(f) for f in lq.liquidity_facts(series_from({t: b for t, b in data.items() if t + M <= cut}, start, cut))]
    t_ms = int(cut.timestamp() * 1000)
    for c in (sl.DEFAULT, sl.Config(("1H", "4H"), "SWEEP_ONLY", 1440), sl.Config(("1H",), "SWEEP_OR_TAKEN", 480)):
        assert ev(full, t_ms, c) == ev(short, t_ms, c)
    assert any(e["at_ms"] > t_ms for f in full for e in f["events"])


def test_noisy_data_exercises_both_sides():
    start, end = utc(2026, 4, 6, 0, 0), utc(2026, 4, 17, 0, 0)
    facts = [fact_dict(f) for f in lq.liquidity_facts(series_from(noisy(start, end), start, end))]
    idx = sl.Index(sl.DEFAULT, facts)
    seen = {(r["long"]["ok"], r["short"]["ok"]) for r in (idx.at(int((start + timedelta(hours=h)).timestamp() * 1000))
                                                         for h in range(24, 260, 3))}
    assert {(True, False), (False, True), (False, False)} <= seen


# ---- page (Node): parity --------------------------------------------------------------------------------------------

def node(body: str, payload=None):
    script = ('const Liq = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return Liq;")();\n'
              'const P = JSON.parse(require("fs").readFileSync(0, "utf8"));\n' + body)
    out = subprocess.run(["node", "-e", script, str(LIQ_JS)], input=json.dumps(payload), capture_output=True, text=True,
                         encoding="utf-8", check=True).stdout
    return json.loads(out)


@need_node
def test_page_and_python_give_identical_results_and_reasons():
    rng = random.Random(20261020)
    cases = []
    for _ in range(300):
        facts = []
        for i in range(rng.randint(0, 12)):
            evs = [(rng.choice(["taken", "sweep", "run", "expired", "sweep_failed"]), T - rng.randint(-3, 30) * 30 * 60_000)
                   for _ in range(rng.randint(0, 3))]
            evs = [(k, at, {"known_at_ms": at + rng.randint(0, 2) * 30 * 60_000}) if rng.random() < 0.1 else (k, at) for k, at in evs]
            facts.append(fact(f"{rng.getrandbits(32):08x}", rng.choice(["sell_side", "buy_side"]), evs,
                              kind=rng.choice(["liq.level", "liq.pool", "liq.pdh", "fvg"]), tf=rng.choice(["1H", "4H", "1D"]),
                              confirmed=T - rng.randint(-2, 40) * 30 * 60_000, price=f"{4000 + rng.randint(0, 9999) / 100:.2f}"))
        tfs = rng.sample(sl.LIQ_TFS, rng.randint(1, 2))
        cases.append({"cfg": {"tfs": tfs, "events": rng.choice(list(sl.EVENT_MODES)), "window_min": rng.choice(sl.WINDOWS_MIN)},
                      "facts": facts, "t": T + rng.randint(-60, 60) * 60_000, "bias": rng.choice(["long", "short", "WAIT"])})
    got = node("process.stdout.write(JSON.stringify(P.map((c) => { const r = Liq.evaluate(c.cfg, c.facts, c.t); return [r, Liq.gate(r, c.bias)]; })));",
               cases)
    want = []
    for c in cases:
        cfg = sl.Config(tuple(c["cfg"]["tfs"]), c["cfg"]["events"], c["cfg"]["window_min"])
        r = ev(c["facts"], c["t"], cfg)
        want.append([r, sl.gate(r, c["bias"])])
    assert got == want
    assert any(w[0]["long"]["ok"] for w in want) and any(not w[0]["short"]["ok"] for w in want)


@need_node
def test_page_validation_matches_python():
    bad = [{"tfs": [], "events": "SWEEP_OR_TAKEN", "window_min": 240}, {"tfs": ["15M"], "events": "SWEEP_OR_TAKEN", "window_min": 240},
           {"tfs": ["1H", "1H"], "events": "SWEEP_ONLY", "window_min": 240}, {"tfs": ["1H"], "events": "RUN", "window_min": 240},
           {"tfs": ["1H"], "events": "SWEEP_ONLY", "window_min": 30}]
    got = node("process.stdout.write(JSON.stringify([Liq.DEFAULT, ...P.map((c) => Liq.validate(c))]));", bad)
    assert got[0] == {"tfs": ["1H"], "events": "SWEEP_OR_TAKEN", "window_min": 240}
    for c, v in zip(bad, got[1:]):
        with pytest.raises(sl.ConfigError) as e:
            sl.Config(tuple(c["tfs"]), c["events"], c["window_min"])
        assert v == {"ok": False, "error": str(e.value)}


# ---- page wiring ---------------------------------------------------------------------------------------------------

def test_the_liquidity_panel_is_wired_display_only():
    html, app, srv = INDEX.read_text(encoding="utf-8"), APP_JS.read_text(encoding="utf-8"), SERVER.read_text(encoding="utf-8")
    assert html.index('id="regime"') < html.index('id="liqpanel"') < html.index("Execution refinement · entry / exit evidence")
    assert html.index('src="/bias.js"') < html.index('src="/liquidity.js"') < html.index('src="/app.js"')
    assert '"/liquidity.js"' in srv
    block = app[app.index("// ---- Stage A liquidity taken (liquidity.js)"):app.index("// ---- Execution refinement (execsel.js)")]
    assert "Liq.evaluate(S.liq, S.day.facts, S.asOf * 1000)" in block and "Liq.gate(r, dir)" in block and "Liq.validate(next)" in block
    for forbidden in ("fetch(", "setAsOf", "S.asOf =", ".setData(", "S.day =", "S.bias ="):
        assert forbidden not in block
    assert "renderLiq();" in app[app.index("function renderBias(rows) {"):app.index("// ---- Stage A liquidity taken")]
    assert "initLiq();" in app[app.index("async function init() {"):]
