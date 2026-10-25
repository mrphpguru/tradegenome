"""Stage A chain stagea-0.1 (setups/stage_a_chain.py; viewer/static/chain.js; owner decisions 2026-10-20).

bias (long / short) -> zone side = bias -> opposite-side liquidity within the window before C -> the zone was created by
a break in the trade direction closing at or after a qualifying liquidity event -> first rejection. Every step is
evaluated at the rejection's close C and always reported.
"""
from __future__ import annotations

import json
import random
import shutil
import subprocess
from datetime import datetime, timedelta
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import observer_mtf
from bots.tradegenome_sentinel.data.bars import UTC
from bots.tradegenome_sentinel.facts import entry_zones as ez
from bots.tradegenome_sentinel.facts import liquidity as lq
from bots.tradegenome_sentinel.live.source import fact_dict
from bots.tradegenome_sentinel.setups import stage_a_bias as sb
from bots.tradegenome_sentinel.setups import stage_a_chain as sc
from bots.tradegenome_sentinel.setups import stage_a_liquidity as sl
from bots.tradegenome_sentinel.tests.test_sentinel_facts import noisy, series_from
from bots.tradegenome_sentinel.viewer import entry_overlay as eo

STATIC = Path(__file__).resolve().parents[1] / "viewer/static"
CHAIN_JS, LIQ_JS, APP_JS, INDEX = (STATIC / "chain.js", STATIC / "liquidity.js", STATIC / "app.js", STATIC / "index.html")
SERVER = Path(__file__).resolve().parents[1] / "viewer/server.py"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
MIN = 60_000
C = 1_780_000_000_000 - 1_780_000_000_000 % (60 * MIN) + 30 * MIN  # an epoch ms at hh:30 UTC
BRK = C - 40 * MIN
LONG = {"direction": "long", "reason": "Bullish majority: 3 of 4 selected timeframes."}


def fvg(key="F", side="bull", tf="3M", confirmed=C - 90 * MIN):
    return {"key": key, "kind": "fvg", "tf": tf, "side": side, "confirmed_ms": confirmed, "known_ms": confirmed,
            "derived_from": [], "attributes": {}}


def ob(key="O", side="bull", tf="3M", brk=BRK, label="CHoCH", of="F", known=None):
    return {"key": key, "kind": "ob", "tf": tf, "side": side, "confirmed_ms": brk, "known_ms": known or brk,
            "derived_from": [of], "attributes": {"break_label": label, "break_at": "x"}}


def entry(side="long", n=1, at=C):
    return [at, at, side, "4100.00", "4095.50", "4.50", n]


def liq(*events, side="sell_side"):
    facts = [{"id": f"f{i}", "kind": "liq.level", "tf": "1H", "side": side, "price": "4090.000000", "confirmed_at_ms": C - 600 * MIN,
              "events": [{"kind": k, "at_ms": at}]} for i, (k, at) in enumerate(events)]
    return sl.candidates(sl.DEFAULT, facts)


def run(z=None, e=None, rows=None, bias=LONG, cands=None):
    z = z or fvg()
    rows = [z, ob()] if rows is None else rows
    return sc.evaluate(z, e or entry(), rows, bias, sl.DEFAULT, liq(("taken", BRK - 30 * MIN)) if cands is None else cands)


def failed(r):
    return [x["step"] for x in r["steps"] if not x["pass"]]


# ---- the steps -----------------------------------------------------------------------------------------------------

def test_a_full_chain_passes_with_every_step_reported():
    r = run()
    assert r["pass"] and r["failed"] is None and [x["step"] for x in r["steps"]] == list(sc.STEPS)
    assert r["steps"][3]["reason"] == (f"CHoCH↑ 3M closed {sc.hm(BRK)} IST after sell-side liquidity taken "
                                       f"{sc.hm(BRK - 30 * MIN)} IST — created this FVG↑")
    assert r["steps"][2]["reason"].startswith("Sell-side 1H liquidity taken 1h 10m ago")


def test_wait_bias_and_side_mismatch_fail_their_own_steps():
    assert failed(run(bias={"direction": "WAIT", "reason": "WAIT: no strict majority"})) == ["bias", "zone_side"]
    r = run(bias={"direction": "short", "reason": "Bearish majority"})
    assert r["failed"] == "zone_side" and failed(r) == ["zone_side"]


def test_no_liquidity_fails_liquidity_and_structure():
    r = run(cands=liq(("taken", C - 5 * 60 * MIN)))  # 5 h before C: outside the 4 h window
    assert failed(r) == ["liquidity", "structure"] and r["failed"] == "liquidity"
    assert r["steps"][3]["reason"].endswith("with no qualifying sell-side liquidity event before it in the window")


@pytest.mark.parametrize("at,ok", [(BRK - 1, True), (BRK, True), (BRK + 1, False), (C - 1, False)])
def test_the_liquidity_event_must_come_at_or_before_the_break(at, ok):
    r = run(cands=liq(("taken", at)))
    assert r["steps"][2]["pass"]  # liquidity within the window either way
    assert r["steps"][3]["pass"] is ok


def test_wrong_side_liquidity_does_not_count():
    assert failed(run(cands=liq(("taken", BRK - 10 * MIN), side="buy_side"))) == ["liquidity", "structure"]


def test_structure_needs_the_order_block_built_on_the_fvg_visible_at_c():
    assert failed(run(rows=[fvg()])) == ["structure"]
    assert failed(run(rows=[fvg(), ob(brk=C + MIN)])) == ["structure"]  # confirmed after C
    assert failed(run(rows=[fvg(), ob(known=C + 1)])) == ["structure"]  # known after C
    assert failed(run(rows=[fvg(), ob(of="other")])) == ["structure"]
    assert run(rows=[fvg(), ob(brk=C)])["pass"]  # a break closing at C itself is known at C


def test_an_order_block_carries_its_own_break_and_its_side_must_match():
    o = ob(key="O2", label="BOS", of="F")
    r = run(z=o, rows=[o])
    assert r["pass"] and r["steps"][3]["reason"].startswith(f"BOS↑ 3M closed {sc.hm(BRK)} IST after")
    bear = ob(side="bear", label="MSS")
    r = run(rows=[fvg(), bear])
    assert failed(r) == ["structure"] and r["steps"][3]["reason"] == f"MSS↓ 3M closed {sc.hm(BRK)} IST is against the long rejection"


def test_only_the_first_rejection_passes():
    r = run(e=entry(n=2))
    assert failed(r) == ["first_rejection"] and r["steps"][4]["reason"] == "rejection 2 of the zone; only the first counts"


def test_the_valid_rule_reads_the_ez02_verdict():
    ok = sc.evaluate(fvg(), entry() + [["VALID", 1, "0.4", "wick"]], [fvg(), ob()], LONG, sl.DEFAULT,
                     liq(("taken", BRK - 30 * MIN)), "valid")
    assert ok["pass"] and ok["version"] == "stagea-0.2" and [x["step"] for x in ok["steps"]] == list(sc.STEPS_BY_RULE["valid"])
    assert ok["steps"][4]["reason"] == "valid rejection: first return after price left the zone, wick 40% into it, rejection wick"
    for q, reason in ((["NO_DEPARTURE", 0, None, None], sc.QUALITY_TEXT["NO_DEPARTURE"]),
                      (["LATER_RETURN", 2, None, None], "return 2 to the zone; only the first return counts"),
                      (["SHALLOW", 1, "0.125", None], "the wick reached only 12% into the zone (needs 25%)"), (None, "no ez-0.2 verdict for this rejection")):
        r = sc.evaluate(fvg(), entry() + ([q] if q else []), [fvg(), ob()], LONG, sl.DEFAULT, liq(("taken", BRK - 30 * MIN)), "valid")
        assert failed(r) == ["valid_rejection"] and r["steps"][4]["reason"] == reason
    # a second ez-0.1 rejection can still be the valid one (the first return's first rejection after an earlier chop)
    assert sc.evaluate(fvg(), entry(n=3) + [["VALID", 1, "0.3", "reclaim"]], [fvg(), ob()], LONG, sl.DEFAULT,
                       liq(("taken", BRK - 30 * MIN)), "valid")["pass"]


def test_shorts_mirror_longs():
    z, o = fvg(side="bear"), ob(side="bear", label="BOS")
    r = sc.evaluate(z, entry("short"), [z, o], {"direction": "short", "reason": "Bearish majority: 4 of 4 selected timeframes."},
                    sl.DEFAULT, liq(("sweep", BRK - 5 * MIN), side="buy_side"))
    assert r["pass"] and "after buy-side liquidity swept" in r["steps"][3]["reason"]


# ---- page (Node): parity -------------------------------------------------------------------------------------------

def node(body: str, payload=None):
    script = ('const Liq = new Function(require("fs").readFileSync(process.argv[2], "utf8") + "; return Liq;")();\n'
              'const Chain = new Function("Liq", require("fs").readFileSync(process.argv[1], "utf8") + "; return Chain;")(Liq);\n'
              'const P = JSON.parse(require("fs").readFileSync(0, "utf8"));\n' + body)
    out = subprocess.run(["node", "-e", script, str(CHAIN_JS), str(LIQ_JS)], input=json.dumps(payload), capture_output=True,
                         text=True, encoding="utf-8", check=True).stdout
    return json.loads(out)


@need_node
def test_page_and_python_give_identical_results_and_reasons():
    rng = random.Random(20261020)
    cases = []
    for _ in range(400):
        side = rng.choice(["bull", "bear"])
        z = fvg(side=side, confirmed=C - rng.randint(5, 200) * MIN) if rng.random() < 0.7 else None
        o = ob(side=rng.choice([side, side, "bear" if side == "bull" else "bull"]), label=rng.choice(["BOS", "CHoCH", "MSS"]),
               brk=C - rng.randint(-5, 200) * MIN, known=None)
        if z is None:
            z = o
        rows = [z] + ([o] if o is not z and rng.random() < 0.8 else [])
        facts = [{"id": f"{rng.getrandbits(32):08x}", "kind": rng.choice(["liq.level", "liq.pool", "liq.pdl"]), "tf": rng.choice(["1H", "4H"]),
                  "side": rng.choice(["sell_side", "buy_side"]), "price": f"{4000 + rng.randint(0, 9999) / 100:.2f}",
                  "confirmed_at_ms": C - 900 * MIN,
                  "events": [{"kind": rng.choice(["taken", "sweep", "run"]), "at_ms": C - rng.randint(-10, 400) * MIN}]}
                 for _ in range(rng.randint(0, 6))]
        cfg = {"tfs": rng.sample(sl.LIQ_TFS, rng.randint(1, 2)), "events": rng.choice(list(sl.EVENT_MODES)),
               "window_min": rng.choice(sl.WINDOWS_MIN)}
        bias = rng.choice([LONG, {"direction": "short", "reason": "Bearish"}, {"direction": "WAIT", "reason": "WAIT: tie"}])
        cases.append({"z": z, "rows": rows, "e": entry(rng.choice(["long", "short"]), rng.choice([1, 1, 2, 3])), "bias": bias,
                      "cfg": cfg, "facts": facts})
    got = node("""process.stdout.write(JSON.stringify(P.map((c) => { const cfg = Liq.validate(c.cfg).config;
      return Chain.evaluate(c.z, c.e, c.rows, c.bias, cfg, Liq.candidates(cfg, c.facts)); })));""", cases)
    want = []
    for c in cases:
        cfg = sl.Config(tuple(c["cfg"]["tfs"]), c["cfg"]["events"], c["cfg"]["window_min"])
        want.append(sc.evaluate(c["z"], c["e"], c["rows"], c["bias"], cfg, sl.candidates(cfg, c["facts"])))
    assert got == want
    assert any(w["pass"] for w in want) and {w["failed"] for w in want} >= set(sc.STEPS)
    verdicts = [None, ["VALID", 1, "0.4", "wick"], ["VALID", 1, "0.295", "reclaim"], ["NO_DEPARTURE", 0, None, None],
                ["LATER_RETURN", 2, None, None], ["REPEAT", 1, None, None], ["SHALLOW", 1, "0.125", None], ["SHAPE", 1, "0.5", None]]
    for c in cases:
        c["e"] = c["e"] + [rng.choice(verdicts)]
    got = node("""process.stdout.write(JSON.stringify(P.map((c) => { const cfg = Liq.validate(c.cfg).config;
      return Chain.evaluate(c.z, c.e, c.rows, c.bias, cfg, Liq.candidates(cfg, c.facts), "valid"); })));""", cases)
    want = []
    for c in cases:
        cfg = sl.Config(tuple(c["cfg"]["tfs"]), c["cfg"]["events"], c["cfg"]["window_min"])
        want.append(sc.evaluate(c["z"], c["e"], c["rows"], c["bias"], cfg, sl.candidates(cfg, c["facts"]), "valid"))
    assert got == want and any(w["pass"] for w in want)
    assert {w["failed"] for w in want} >= set(sc.STEPS_BY_RULE["valid"]) and {w["version"] for w in want} == {"stagea-0.2"}


# ---- no look-ahead, end to end ---------------------------------------------------------------------------------------

def test_the_chain_at_c_is_the_same_from_data_ending_at_c():
    """zones, rejections, regime and liquidity facts rebuilt from the minutes closed by C give the same chain at C."""
    day = datetime(2026, 4, 15, tzinfo=UTC)
    start = ez.window_start(day)
    m1 = noisy(start - timedelta(days=1), day + timedelta(days=1))
    end = day + timedelta(days=1)

    def inputs(T):
        data = {t: b for t, b in m1.items() if b.closes_at <= T}
        p = eo.payload(ez.final_window(data, day, T), day, end, "test")
        regime = observer_mtf.compute(observer_mtf.all_series(data, T, start))["regime"]
        facts = [fact_dict(f) for f in lq.liquidity_facts(series_from(data, start, T))]
        return p, regime, facts

    def chain(p, regime, facts, tf, key, at):
        z = next(r for r in p["zones"][tf] if r["key"] == key)
        e = next(x for x in z["entries"] if x[0] == at)
        bias = sb.at(sb.DEFAULT, regime, at)
        return sc.evaluate(z, e, p["zones"][tf], bias, sl.DEFAULT, sl.candidates(sl.DEFAULT, facts))

    full = inputs(end)
    picks = [(tf, z["key"], e[0]) for tf in ("1M", "3M", "5M") for z in full[0]["zones"][tf] for e in z["entries"]
             if day.timestamp() * 1000 + 8 * 3_600_000 <= e[0] < end.timestamp() * 1000]
    assert picks
    rng = random.Random(3)
    for tf, key, at in rng.sample(picks, 4):
        cut = inputs(datetime.fromtimestamp(at / 1000, UTC))
        assert chain(*full, tf, key, at) == chain(*cut, tf, key, at)


# ---- page wiring ---------------------------------------------------------------------------------------------------

def test_the_chain_is_wired_display_only():
    html, app, srv = INDEX.read_text(encoding="utf-8"), APP_JS.read_text(encoding="utf-8"), SERVER.read_text(encoding="utf-8")
    # doc 37: the chain is the "why" inside the Now card, above liquidity and the analysis tabs
    assert html.index('id="tvpanel"') < html.index('id="chainpanel"') < html.index('id="liqpanel"') < html.index("Execution refinement · entry / exit evidence")
    assert html.index('src="/liquidity.js"') < html.index('src="/chain.js"') < html.index('src="/app.js"')
    assert '"/chain.js"' in srv
    block = app[app.index("// ---- Stage A chain (chain.js)"):app.index("// ---- Execution refinement (execsel.js)")]
    assert "Chain.evaluate(z, entry, p.zones[tf] || [], biasAt(entry[0] / 1000), S.liq, S.chainCands, CHAIN_RULE)" in block
    assert 'const CHAIN_RULE = "valid";' in block  # the page's rule: stagea-0.2 (doc 32)
    assert "MTF.rows(rd.day, tsec, { pendingTfs: rd.pendingTfs })" in block  # bias at C, not at the clock
    for forbidden in ("fetch(", "setAsOf", "S.asOf =", ".setData(", "S.day =", "S.bias =", "S.liq ="):
        assert forbidden not in block
    assert "${chainBadge(z, it.entry, tf)}" in app and "chainChecklist(z, ents[ents.length - 1], z.tf)" in app
    assert "renderChain();" in app[app.index("function renderLiq() {"):app.index("// ---- Stage A chain (chain.js)")]
