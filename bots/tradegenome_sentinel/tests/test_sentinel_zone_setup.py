"""zsu-0.2 zone rejection setup assessment (setups/zone_setup.py; doc 30 Stage 4).

Each borrowed rule equals its source: the fact state projection (facts/model.py Fact.state_at), the P23 target, the 4H/1H/15M alignment (viewer/static/mtf.js MTF.alignment, run in Node), the P30
stop buffer and the RiskPolicy checks (engine/risk.risk_view). Then the assessment itself: exact levels, every block
code, the input-end guard and known_at, and the layer names carried by every payload."""
from __future__ import annotations

import itertools
import json
import shutil
import subprocess
from datetime import datetime, timedelta
from decimal import Decimal as D
from pathlib import Path
from types import SimpleNamespace

import pytest

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import UTC
from bots.tradegenome_sentinel.facts import zones01 as z
from bots.tradegenome_sentinel.facts.liquidity import liquidity_facts
from bots.tradegenome_sentinel.facts.zones01_reject import Rejection
from bots.tradegenome_sentinel.live.source import fact_dict
from bots.tradegenome_sentinel.setups import zone_setup as zsu
from bots.tradegenome_sentinel.tests.test_sentinel_facts import noisy, series_from

MTF_JS = Path(__file__).resolve().parents[1] / "viewer/static/mtf.js"
C = datetime(2026, 4, 14, 10, 30, tzinfo=UTC)
T = int(C.timestamp() * 1000)


def zone(side="bull", bottom="4000", top="4004") -> z.Zone:
    return z.Zone("zk", "fvg", "15M", side, D(top), D(bottom), C - timedelta(hours=1), C - timedelta(minutes=30))


def rej(close, n=1) -> Rejection:
    return Rejection("zk", C, C + timedelta(seconds=25), C - timedelta(minutes=3), D(0), D(0), D(0), D(close), n)


def fact(fid, kind, tf, side, price, confirmed=C - timedelta(hours=2), events=()):
    return {"id": fid, "kind": kind, "tf": tf, "side": side, "price": str(price),
            "confirmed_at_ms": int(confirmed.timestamp() * 1000),
            "events": [{"kind": k, "at_ms": int(a.timestamp() * 1000)} for k, a in events]}


def regime_rows(labels: dict, atr5="5", atr15="10") -> dict:
    out = {}
    for tf, label in labels.items():
        out[tf] = [{"at_ms": T - 60_000, "label": label, "atr": {"5M": atr5, "15M": atr15}.get(tf, "1")}]
    for tf, a in (("5M", atr5), ("15M", atr15)):
        out.setdefault(tf, [{"at_ms": T - 60_000, "label": "ranging", "atr": a}])
    return out


UP = {"4H": "trending_up", "1H": "trending_up", "15M": "trending_up"}


# ---- borrowed rules equal their sources -------------------------------------------------------------------------------

@pytest.fixture(scope="module")
def lq_facts():
    start, end = datetime(2026, 4, 6, tzinfo=UTC), datetime(2026, 4, 11, tzinfo=UTC)
    with definition.active(definition.LQ05):
        return liquidity_facts(series_from(noisy(start, end), start, end))


def test_fact_state_equals_the_fact_models_state_at(lq_facts):
    ts = [datetime(2026, 4, d, h, 7, tzinfo=UTC) for d in (7, 8, 9, 10) for h in (3, 11, 19)]
    n = 0
    for f in lq_facts:
        d = fact_dict(f)
        for t in ts:
            assert zsu.fact_state(d, int(t.timestamp() * 1000)) == f.state_at(t)
            n += 1
    assert n > 500


@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
def test_alignment_equals_the_viewers_rule_for_every_label_combination():
    labels = ["trending_up", "trending_down", "transition_up", "transition_down", "ranging", None]
    cases = list(itertools.product(labels, repeat=3))
    asof = T // 1000
    days = []
    for combo in cases:
        regime, bars = {}, {}
        for tf, label, sec in zip(("4H", "1H", "15M"), combo, (14400, 3600, 900)):
            if label is None:
                continue
            close = asof - (asof % sec)
            regime[tf] = [{"opened_at": datetime.fromtimestamp(close - sec, UTC).isoformat(),
                           "at": datetime.fromtimestamp(close, UTC).isoformat(), "at_ms": close * 1000,
                           "label": label, "atr": "1"}]
            bars[tf] = [{"t": close - sec, "ct": close}]
        days.append({"regime": regime, "bars": bars})
    script = ('const MTF = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return MTF;")();\n'
              'const days = JSON.parse(require("fs").readFileSync(0, "utf8"));\n'
              f'process.stdout.write(JSON.stringify(days.map((d) => MTF.alignment(MTF.rows(d, {asof})).state)));')
    js = json.loads(subprocess.run(["node", "-e", script, str(MTF_JS)], input=json.dumps(days), capture_output=True,
                                   text=True, encoding="utf-8", check=True).stdout)
    for d, want in zip(days, js):
        assert zsu.alignment(d["regime"], T)[0] == want, d["regime"]
    assert len(set(js)) == 7  # every alignment state occurs


# ---- the assessment ----------------------------------------------------------------------------------------------------

def test_an_actionable_long_has_the_p24_entry_p30_stop_p23_target_and_passing_checks():
    facts = [fact("pdh", "liq.pdh", "1D", "buy_side", "4040"), fact("near", "liq.level", "1H", "buy_side", "4030")]
    a = zsu.assess(zone(), rej("4006"), facts, regime_rows(UP, atr5="5", atr15="10"))
    assert a.status == "ACTIONABLE" and a.codes == () and a.side == "long"
    assert a.entry_ref == D("4006")  # P24: the confirming close
    assert a.stop == D("4000") - D("0.5")  # P30: bottom − max(0.10 × 5, 0.20)
    assert a.target == {"id": "near", "kind": "liq.level", "tf": "1H", "price": "4030"}  # nearest, not PDH
    assert D(a.risk["stop_distance"]) == D("6.5") and D(a.risk["room"]) == 24 and a.risk["rr_gross"] == "3.69"
    assert [c[0] for c in a.risk["checks"]] == ["min_room", "min_rr", "stop_sanity"] and all(c[2] for c in a.risk["checks"])
    assert ["entry.spread", None] in a.risk["costs"]  # spread reported as unknown, never zero
    assert a.known_at == C + timedelta(seconds=25) and a.bias == "aligned_bullish"


def test_the_buffer_floor_and_a_short_mirror():
    facts = [fact("pdl", "liq.pdl", "1D", "sell_side", "3960")]
    a = zsu.assess(zone("bear"), rej("3998"), facts,
                   regime_rows({"4H": "trending_down", "1H": "trending_down", "15M": "ranging"}, atr5="1", atr15="4"))
    assert a.side == "short" and a.stop == D("4004") + D("0.20")  # 0.10 × 1 < 0.20: the floor
    assert a.target["id"] == "pdl" and a.status == "ACTIONABLE" and a.bias == "context_down_intraday_pausing"


@pytest.mark.parametrize("facts,regime,codes", [
    ([], regime_rows(UP), ("NO_TARGET",)),
    ([fact("t", "liq.level", "1H", "buy_side", "4012")], regime_rows(UP), ("RISK.TARGET_TOO_CLOSE", "RISK.RR_TOO_LOW")),
    ([fact("t", "liq.level", "1H", "buy_side", "4030")], regime_rows(UP, atr15="40"), ("RISK.STOP_TOO_TIGHT",)),
    ([fact("t", "liq.level", "1H", "buy_side", "4030")],
     regime_rows({"4H": "trending_down", "1H": "trending_down", "15M": "trending_down"}), ("HTF.AGAINST",)),
    ([fact("t", "liq.level", "1H", "buy_side", "4030")], regime_rows({"4H": "trending_up", "1H": "trending_up", "15M": "unknown"}),
     ("HTF.UNKNOWN",)),
    ([fact("t", "liq.level", "1H", "buy_side", "4030")], {"4H": [], "1H": [], "15M": []}, ("ATR.UNKNOWN", "HTF.UNKNOWN")),
])
def test_each_failing_input_blocks_with_its_code(facts, regime, codes):
    a = zsu.assess(zone(), rej("4006"), facts, regime)
    assert a.status == "BLOCKED" and a.codes == codes


def test_a_target_not_active_at_c_or_on_the_wrong_side_is_never_chosen():
    facts = [fact("taken", "liq.level", "1H", "buy_side", "4020", events=[("taken", C - timedelta(minutes=5))]),
             fact("later", "liq.level", "4H", "buy_side", "4021", confirmed=C + timedelta(minutes=1)),
             fact("m15", "liq.level", "15M", "buy_side", "4022"),
             fact("sell", "liq.level", "1H", "sell_side", "4023"),
             fact("ok", "liq.pool", "4H", "buy_side", "4031")]
    assert zsu.assess(zone(), rej("4006"), facts, regime_rows(UP)).target["id"] == "ok"


def test_assessments_wait_for_inputs_covering_c_and_carry_the_rejection_known_at():
    view = SimpleNamespace(zones={"15M": (SimpleNamespace(zone=zone(), events=()),)})
    rs = {"zk": (rej("4006", 1), Rejection("zk", C + timedelta(minutes=9), C + timedelta(minutes=9, seconds=22),
                                           C, D(0), D(0), D(0), D("4005"), 2))}
    facts = [fact("t", "liq.level", "1H", "buy_side", "4030")]
    got = zsu.assess_all(view, rs, facts, regime_rows(UP), C + timedelta(minutes=5))
    assert [a.rejection_n for a in got["zk"]] == [1]  # the second closes after the inputs' end: withheld
    got = zsu.assess_all(view, rs, facts, regime_rows(UP), C + timedelta(minutes=9))
    assert [(a.rejection_n, a.known_at) for a in got["zk"]] == [(1, C + timedelta(seconds=25)),
                                                                (2, C + timedelta(minutes=9, seconds=22))]


def test_every_assessment_names_its_layers_and_units():
    c = zsu.contract()
    assert c["layers"] == {"zone": "zone-0.1", "trigger": "rej-0.1", "bias": "regime-0.3", "target": "lq-0.5",
                           "risk": "xau-lq01-1", "fee": "coindcx-fee-1"}
    assert "points and R only" in c["units"] and "spread unknown" in c["units"]
    assert c["status"] == "experimental · development · provisional · not evidence" and c["version"] == "zsu-0.2"
    assert c["supersedes"] == "zsu-0.1" and "spread is not included" in c["costs"]


# ---- end to end: overlay → assessments → page status, and the development measurement's setups --------------------------

E2E_START, E2E_END = datetime(2026, 4, 6, tzinfo=UTC), datetime(2026, 4, 23, tzinfo=UTC)


@pytest.fixture(scope="module")
def e2e():
    from bots.tradegenome_sentinel import observer_mtf
    from bots.tradegenome_sentinel.data.bars import Timeframe
    from bots.tradegenome_sentinel.facts import zones01_stream as zs
    from bots.tradegenome_sentinel.tests.test_sentinel_zones01_stream import FAST
    from bots.tradegenome_sentinel.viewer import zones01_overlay as zo
    START, END = E2E_START, E2E_END  # a week of warm-up: regime-0.3 4H needs it, else every bias is HTF.UNKNOWN
    DATA = noisy(START, END)
    ov = zo.evaluate(zs.final(DATA), END, "t", START, FAST)
    with definition.active(definition.LQ05):
        series = observer_mtf.all_series(DATA, END, START)
        facts = [fact_dict(f) for f in liquidity_facts({tf: s for tf, s in series.items() if tf is not Timeframe.M30})]
        regime = observer_mtf.compute(series)["regime"]
    ov.add_setups(facts, regime, END)
    return ov


def test_every_rejection_inside_the_inputs_has_one_assessment_with_its_known_at(e2e):
    n = 0
    for key, rs in e2e.rejections.items():
        got = e2e.setups.get(key, ())
        assert [(a.rejection_n, a.at, a.known_at) for a in got] == [(x.n, x.at, x.known_at) for x in rs]
        n += len(got)
    assert n > 20 and {a.status for rs in e2e.setups.values() for a in rs} == {"ACTIONABLE", "BLOCKED"}


@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
def test_the_page_setup_status_follows_watching_in_zone_and_the_assessment_from_its_known_at(e2e):
    from bots.tradegenome_sentinel.tests.test_sentinel_viewer_zones01 import node
    p = e2e.day(E2E_START, E2E_END)
    row = next(r for rs in p["zones"].values() for r in rs if r["setups"] and r["events"][0][0] == "z_touch"
               and r["events"][0][1] < r["setups"][0]["at_ms"])
    a, touch = row["setups"][0], row["events"][0][1]
    ts = [row["confirmed_ms"] // 1000, touch // 1000, a["at_ms"] // 1000 - 1, a["known_ms"] // 1000]
    out = node("process.stdout.write(JSON.stringify(P.ts.map((t) => { const r = Z01.at(P.p, t, { tfs: Z01.TFS, "
               "ended: true }).find((x) => x.z.key === P.k); return r ? r.setup.status : null; })))",
               {"p": p, "ts": ts, "k": row["key"]})
    assert out[0] == "WATCHING" and out[1] == "IN_ZONE" and out[2] in ("IN_ZONE", "ACTIONABLE", "BLOCKED")
    assert out[3] == a["status"]
    assert p["setup"]["layers"]["zone"] == "zone-0.1" and p["setup"]["status"].startswith("experimental")


def test_the_development_measurement_simulates_only_actionable_assessments_inside_the_period(e2e, monkeypatch):
    from bots.tradegenome_sentinel.research.zones01 import setups_dev as sd
    START, END = E2E_START, E2E_END
    monkeypatch.setattr(sd, "DEV_FROM", START)
    monkeypatch.setattr(sd, "DEV_TO", END)
    ss = sd.setups(e2e)
    acts = [a for rs in e2e.setups.values() for a in rs if a.status == "ACTIONABLE"]
    assert len(ss) == len(acts) > 50 and all(s.module == "zone_setup@zsu-0.2" for s in ss)
    by = {f"{a.zone_key}#{a.rejection_n}": a for a in acts}
    for s in ss:
        a = by[s.candidate]
        assert (s.direction, s.C, s.entry_ref, s.stop, s.target) == (a.side, a.at, a.entry_ref, a.stop,
                                                                      D(a.target["price"]))
    assert all(s.candidate.endswith("#1") for s in sd.setups(e2e, first_only=True))
    assert sd.STATUS.startswith("development · provisional · not evidence")
    assert sd.DEV_TO == END and sd.SLIPPAGE_ROWS == (D("0.00"), D("0.10"), D("0.25"), D("0.50"))


# ---- zsu-0.2: a fully mitigated zone never gives a new ACTIONABLE setup (stabilisation fix) --------------------------------

def ev(kind, at):
    return z.ZoneEvent(kind, at)


GOOD = [fact("t", "liq.level", "1H", "buy_side", "4030")]


@pytest.mark.parametrize("events,state,blocked", [
    ((), z.ACTIVE, False),
    ((ev(z.Z_TOUCH, C - timedelta(minutes=9)), ev(z.Z_PARTIAL, C - timedelta(minutes=6))), z.PARTIALLY_MITIGATED, False),
    ((ev(z.Z_TOUCH, C - timedelta(minutes=9)), ev(z.Z_PARTIAL, C - timedelta(minutes=6)),
      ev(z.Z_FULL, C - timedelta(minutes=3))), z.FULLY_MITIGATED, True),
    ((ev(z.Z_TOUCH, C - timedelta(minutes=2)), ev(z.Z_PARTIAL, C - timedelta(minutes=1)), ev(z.Z_FULL, C)),
     z.FULLY_MITIGATED, True),  # full at the confirming close itself: known at C, blocks
    ((ev(z.Z_TOUCH, C - timedelta(minutes=2)), ev(z.Z_PARTIAL, C - timedelta(minutes=1)),
      ev(z.Z_FULL, C + timedelta(minutes=1))), z.PARTIALLY_MITIGATED, False),  # a later event is never read
])
def test_a_fully_mitigated_zone_is_blocked_with_its_own_code_and_keeps_its_levels(events, state, blocked):
    a = zsu.assess(zone(), rej("4006"), GOOD, regime_rows(UP), events)
    assert a.zone_state == state
    assert (a.status, a.codes) == (("BLOCKED", (zsu.ZONE_FULL,)) if blocked else ("ACTIONABLE", ()))
    assert a.stop is not None and a.target is not None and a.risk is not None  # still shown for context


def test_the_zone_code_comes_first_and_other_failing_checks_are_still_reported():
    full = (ev(z.Z_TOUCH, C - timedelta(minutes=9)), ev(z.Z_PARTIAL, C - timedelta(minutes=6)),
            ev(z.Z_FULL, C - timedelta(minutes=3)))
    a = zsu.assess(zone(), rej("4006"), [], regime_rows(UP), full)
    assert a.codes == (zsu.ZONE_FULL, "NO_TARGET")


def test_end_to_end_no_actionable_setup_comes_from_a_fully_mitigated_zone_and_the_zone_stays_visible(e2e):
    zones = {k.zone.key: k for rs in e2e.view.zones.values() for k in rs}
    blocked = 0
    for key, rs in e2e.setups.items():
        events = tuple(e.event for e in zones[key].events)
        for a in rs:
            full = z.state_at(zones[key].zone, tuple(e for e in events if e.at <= a.at), a.at) == z.FULLY_MITIGATED
            assert (zsu.ZONE_FULL in a.codes) == full
            if full:
                assert a.status == "BLOCKED"
                blocked += 1
    assert blocked > 0
    p = e2e.day(E2E_START, E2E_END)
    sent = {r["key"]: r for rs in p["zones"].values() for r in rs}
    some = next(k for k, rs in e2e.setups.items() if any(zsu.ZONE_FULL in a.codes for a in rs))
    assert some in sent and any(zsu.ZONE_FULL in a["codes"] for a in sent[some]["setups"])


# ---- calculation audit: entry, stop, target, fees, slippage, net R; explicit unknowns; no currency -------------------------

@pytest.mark.parametrize("side,close,target,atr5,atr15", [("bull", "4006", "4030", "5", "10"),
                                                          ("bear", "3998", "3960", "3", "8")])
def test_every_number_equals_a_hand_computation(side, close, target, atr5, atr15):
    q = zone(side)
    long = side == "bull"
    facts = [fact("t", "liq.level", "1H", "buy_side" if long else "sell_side", target)]
    regime = regime_rows(UP if long else {"4H": "trending_down", "1H": "trending_down", "15M": "trending_down"},
                         atr5=atr5, atr15=atr15)
    a = zsu.assess(q, rej(close), facts, regime)
    entry, tgt = D(close), D(target)
    buffer = max(D("0.10") * D(atr5), D("0.20"))
    stop = q.bottom - buffer if long else q.top + buffer
    assert (a.entry_ref, a.stop, D(a.target["price"])) == (entry, stop, tgt)
    one_r, room = abs(entry - stop), abs(tgt - entry)
    fee_in, fee_out = D("0.0001") * entry, D("0.0001") * tgt
    cost = fee_in + fee_out + 2 * D("0.25")
    r = a.risk
    assert (D(r["stop_distance"]), D(r["room"]), D(r["cost_total"])) == (one_r, room, cost)
    assert r["costs"] == [["entry.fee", str(fee_in)], ["entry.spread", None], ["exit.fee", str(fee_out)],
                          ["exit.spread", None]]
    assert r["spread_included"] is False and r["slippage_per_fill"] == "0.25"
    trunc = lambda d: str(d.quantize(D("0.01"), rounding="ROUND_DOWN"))
    assert r["rr_gross"] == trunc(room / one_r) and r["rr_net"] == trunc((room - cost) / (one_r + cost))
    assert (D(r["rr_net"]) < D(r["rr_gross"])) and a.status == "ACTIONABLE"


def test_no_currency_or_pnl_field_exists_in_any_assessment():
    a = zsu.assess(zone(), rej("4006"), GOOD, regime_rows(UP)).to_json()
    flat = json.dumps(a).lower()
    assert not any(w in flat for w in ("inr", "usd", "currency", "pnl", "notional", "lot", "quantity"))
    assert zsu.contract()["units"].startswith("price points and R only (contract multiplier unverified)")


def test_prepared_targets_equal_nearest_target_on_random_fact_sets():
    """doc 96 B1d: Targets.nearest (sorted, walk outward) returns exactly nearest_target's fact, ties by id included."""
    import random
    rnd = random.Random(7)
    kinds = [("liq.level", "1H"), ("liq.level", "4H"), ("liq.pool", "1H"), ("liq.pdh", "1D"), ("liq.pdl", "1D"),
             ("liq.level", "15M"), ("liq.pool", "5M"), ("fvg", "1H")]  # the last three are never targets
    checked = 0
    for case in range(60):
        facts = []
        for i in range(rnd.randint(0, 40)):
            kind, tf = rnd.choice(kinds)
            confirmed = rnd.randint(0, 100)
            events = sorted(({"kind": rnd.choice(["touch", "taken", "sweep", "pooled", "run"]), "at_ms": rnd.randint(0, 200)}
                             for _ in range(rnd.randint(0, 3))), key=lambda e: e["at_ms"])
            facts.append({"id": f"f{rnd.randint(0, 30):02d}-{i}", "kind": kind, "tf": tf,
                          "side": rnd.choice(["buy_side", "sell_side"]), "price": str(4000 + rnd.choice(range(-6, 7))),
                          "confirmed_at_ms": confirmed, "events": events})
        tg = zsu.Targets(facts)
        for _ in range(15):
            ref, t, side = D(4000 + rnd.choice(range(-7, 8))), rnd.randint(0, 220), rnd.choice(["long", "short"])
            assert tg.nearest(side, ref, t) is zsu.nearest_target(facts, side, ref, t), (case, side, ref, t)
            checked += 1
    assert checked == 900
