"""P3 acceptance (12_OPPORTUNITY_ENGINE_ARCHITECTURE.md §10 P3, §7.2 T1/T2/T5/T7): the engine core with two fake
modules of different phase graphs. Synthetic data only; no network, no database."""
from __future__ import annotations

import ast
import copy
import hashlib
import json
from dataclasses import replace
from datetime import timedelta
from decimal import Decimal
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.engine.contracts import (
    ACTIONABLE, AWAITING, DETECTED, Levels, Target, params_hash)
from bots.tradegenome_sentinel.engine.engine import ENGINE_VERSION, candidate_key, overlap_group
from bots.tradegenome_sentinel.engine.ledger import Ledger, dumps
from bots.tradegenome_sentinel.engine.rank import rank_key
from bots.tradegenome_sentinel.engine.risk import risk_view
from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
from bots.tradegenome_sentinel.tests import engine_scenario as sc
from bots.tradegenome_sentinel.tests.fakes import fake_alpha, fake_beta
from bots.tradegenome_sentinel.tests.fakes.fake_alpha import FakeAlpha
from bots.tradegenome_sentinel.tests.fakes.fake_beta import FakeBeta

PKG = Path(__file__).resolve().parents[1]
S = "bots.tradegenome_sentinel."


@pytest.fixture(scope="module")
def scenario():
    return sc.run()


def by_module(e, module_id, direction):
    return next(c for c in e.candidates() if c.module_id == module_id and c.direction == direction)


def path(c):
    return [(h.at.strftime("%H:%M"), h.phase, h.state, h.reason) for h in c.history]


# ---- both modules through the same core ------------------------------------------------------------------------

def test_both_fake_modules_seed_advance_and_terminate_on_their_own_phase_graphs(scenario):
    e, _ = scenario
    assert path(by_module(e, "fake_alpha", "long")) == [
        ("02:06", "seen", "DETECTED", "fa.UNDECIDED"), ("02:45", "confirmed", "DEVELOPING", "fa.NO_RETEST"),
        ("03:12", "retest", "AWAITING_CONFIRMATION", "fa.NO_HOLD"), ("03:45", "trigger", "ACTIONABLE", ""),
        ("05:00", "trigger", "EXPIRED", "fa.DONE")]
    assert path(by_module(e, "fake_alpha", "short")) == [
        ("02:21", "seen", "DETECTED", "fa.UNDECIDED"), ("02:30", "seen", "INVALIDATED", "fa.SWEPT")]
    assert path(by_module(e, "fake_beta", "short")) == [
        ("02:00", "touch", "DETECTED", "fb.NO_CE"), ("02:12", "ce", "DETECTED", "fb.SETTLING"),
        ("02:45", "settle", "DEVELOPING", "fb.NOT_RANGING"), ("02:45", "regime_ok", "DEVELOPING", "fb.NOT_READY"),
        ("03:15", "ready", "AWAITING_CONFIRMATION", "fb.WAITING"), ("04:00", "ready", "INVALIDATED", "fb.ZONE_INVALID")]
    assert path(by_module(e, "fake_beta", "long")) == [
        ("02:03", "touch", "DETECTED", "fb.NO_CE"), ("02:15", "ce", "DETECTED", "fb.SETTLING"),
        ("02:45", "settle", "DEVELOPING", "fb.NOT_RANGING"), ("03:00", "settle", "EXPIRED", "fb.MITIGATED")]
    assert len(e.candidates()) == 4
    # different graphs: alpha one phase per state up to ACTIONABLE; beta two phases per state, never ACTIONABLE
    assert [s for _, s in fake_alpha.MANIFEST.phases] != [s for _, s in fake_beta.MANIFEST.phases]
    assert all(h.state != ACTIONABLE for c in e.candidates() if c.module_id == "fake_beta" for h in c.history)


def test_several_phases_in_one_instant_are_separate_transitions_with_the_same_time(scenario):
    e, _ = scenario
    beta = by_module(e, "fake_beta", "short")
    two = [h for h in beta.history if h.at == sc.at(2, 45)]
    assert [h.phase for h in two] == ["settle", "regime_ok"]  # C3: re-stepped, no phase skipped


def test_decisions_and_reasons_are_explicit_at_every_instant(scenario):
    _, out = scenario
    d = {t.strftime("%H:%M"): a for t, a in out.items()}
    assert d["00:30"].decision == "UNEVALUABLE" and d["00:30"].reasons == ("fake_alpha:WARMUP_15M", "fake_beta:WARMUP_1H")
    assert d["01:30"].decision == "WAIT" and d["01:30"].reasons == ("NO_CANDIDATE", "fake_beta:WARMUP_1H")
    assert d["02:00"].reasons == ("fb.NO_CE",)
    assert d["03:15"].decision == "WAIT" and d["03:15"].reasons[0] == "CONFLICT_DIRECTION"
    assert d["03:45"].decision == "WAIT" and d["03:45"].reasons[0] == "CONFLICT_DIRECTION"  # alpha ACTIONABLE, held
    assert d["04:00"].decision == "SETUP" and d["04:00"].best == by_module(scenario[0], "fake_alpha", "long").id
    assert d["05:00"].reasons == ("NO_CANDIDATE",)
    for a in out.values():
        if a.decision in ("WAIT", "UNEVALUABLE"):
            assert a.reasons, a.t
        assert a.available_at == a.t + timedelta(seconds=20)


def test_opposite_directions_awaiting_or_later_give_wait_with_an_explicit_conflict(scenario):
    e, out = scenario
    a = out[sc.at(3, 30)]
    alpha, beta = by_module(e, "fake_alpha", "long"), by_module(e, "fake_beta", "short")
    assert [(c.kind, c.blocking, {c.a, c.b}) for c in a.conflicts] == [("direction", True, {alpha.id, beta.id})]
    assert out[sc.at(4)].conflicts == ()  # beta ended: the conflict is gone and alpha's SETUP stands


def test_same_module_opposite_candidates_are_held_not_merged(scenario):
    e, out = scenario
    held = [r for r in e.ledger.records if r["type"] == "held"]
    beta_long = by_module(e, "fake_beta", "long")
    # held at every instant from 02:45 (both at or past `settle`) until the long's zone is mitigated at 03:00
    assert [(r["t"][11:16], r["candidate"], r["code"]) for r in held] == [
        (f"02:{m}", beta_long.id, "fb.CONFLICT") for m in ("45", "48", "51", "54", "57")]
    assert [c.kind for c in out[sc.at(2, 45)].conflicts] == ["held"]
    assert beta_long.id != by_module(e, "fake_beta", "short").id


def test_duplicate_seeds_create_no_duplicate_and_used_anchors_are_refused_once(scenario):
    e, _ = scenario
    keys = [c.id for c in e.candidates()]
    assert len(keys) == len(set(keys)) == 4  # alpha re-proposed both seeds at every instant
    refused = [r for r in e.ledger.records if r["type"] == "seed_refused"]
    assert sorted((r["module_id"], r["direction"], r["code"]) for r in refused) == [
        ("fake_alpha", "long", "fa.ANCHOR_USED"), ("fake_alpha", "short", "fa.ANCHOR_USED"),
        ("fake_beta", "long", "fb.ANCHOR_USED"), ("fake_beta", "short", "fb.ANCHOR_USED")]


def test_candidate_keys_and_overlap_groups_are_stable_functions_of_their_inputs(scenario):
    e, _ = scenario
    c = by_module(e, "fake_alpha", "long")
    ph = params_hash("fake_alpha", "fa-0.1", {"stop_points": Decimal("2.00"), "expiry_minutes": 120})
    assert c.params_hash == ph
    assert c.id == candidate_key("fake_alpha", "fa-0.1", ph, "coindcx:B-XAU_USDT", "long", c.anchors)
    assert c.overlap_group == overlap_group("long", c.anchors)
    assert candidate_key("fake_alpha", "fa-0.1", ph, "coindcx:B-XAU_USDT", "short", c.anchors) != c.id


def test_the_rank_key_is_exposed_and_reproduces_the_order(scenario):
    _, out = scenario
    a = out[sc.at(3, 30)]
    assert [k["stage"] for k in a.rank_keys] == [AWAITING, AWAITING]
    assert [k["id"] for k in a.rank_keys] == list(a.ranked)
    assert set(a.rank_keys[0]) == {"stage", "blocking_against", "rr_net", "conditions", "detected_at", "id"}
    by_hand = sorted(a.rank_keys, key=lambda k: (k["blocking_against"], -Decimal(k["rr_net"]), k["detected_at"]))
    assert [k["id"] for k in by_hand] == list(a.ranked)
    assert all(k not in json.dumps(a.rank_keys) for k in ("probability", "confidence", "score"))


def test_failed_risk_checks_keep_the_candidate_awaiting_with_an_engine_code(scenario):
    e, _ = scenario
    stays = [r for r in e.ledger.records if r["type"] == "stay" and r["engine_reason"]]
    assert stays[0]["t"][11:16] == "03:30" and stays[0]["reason"] == "RISK.STOP_TOO_TIGHT"  # ATR(15M) unknown at 03:30
    e2, out2 = sc.run(policy=cx.RISK_POLICY)  # the real XAU policy: room 10.00, RR 1.5 gross, stop ≥ 0.25 × ATR(15M)
    alpha = by_module(e2, "fake_alpha", "long")
    assert ACTIONABLE not in [h.state for h in alpha.history]  # its 2-point stop is too tight for XAU
    assert {r["reason"] for r in e2.ledger.records if r["type"] == "stay" and r["engine_reason"]} == {
        "RISK.STOP_TOO_TIGHT"}


def test_risk_arithmetic_is_exact_with_truncated_display():
    lv = Levels(Decimal("4166.30"), Decimal("4155.35"), "protected_extreme",
                (Target(Decimal("4184.60"), "x"),), sc.at(9))
    rv = risk_view(lv, "buy", cx.FEES, cx.RISK_POLICY, Decimal("6.40"), Decimal("0.10"))
    assert (rv.stop_distance, rv.room) == (Decimal("10.95"), Decimal("18.30"))
    fees = Decimal("0.0001") * Decimal("4166.30") + Decimal("0.0001") * Decimal("4184.60")
    assert rv.cost_total == fees + Decimal("0.20")
    assert rv.rr_net == (Decimal("18.30") - rv.cost_total) / (Decimal("10.95") + rv.cost_total)
    assert rv.rr_gross_display == "1.67" and rv.passed  # 18.30 / 10.95 = 1.6712… truncated, never rounded
    assert dict(rv.costs)["entry.spread"] is None  # unknown spread is listed, never counted as zero
    tight = risk_view(replace(lv, stop=Decimal("4165.00")), "buy", cx.FEES, cx.RISK_POLICY, Decimal("6.40"),
                      Decimal("0.10"))
    assert tight.failing_codes() == ("RISK.STOP_TOO_TIGHT",)  # 1.30 < 1.60


# ---- determinism and the ledger --------------------------------------------------------------------------------

def test_two_runs_write_byte_identical_ledgers(tmp_path):
    a, b = tmp_path / "a.jsonl", tmp_path / "b.jsonl"
    sc.run(a)
    sc.run(b)
    assert a.read_bytes() == b.read_bytes() and a.stat().st_size > 0
    lines = a.read_text(encoding="utf-8").splitlines()
    assert [json.loads(x)["seq"] for x in lines] == list(range(len(lines)))
    assert all(dumps(json.loads(x)) == x for x in lines)  # canonical serialization
    print("ledger digest:", hashlib.sha256(a.read_bytes()).hexdigest()[:16], "records:", len(lines))


def test_a_ledger_file_is_never_reused(tmp_path):
    p = tmp_path / "run.jsonl"
    sc.run(p)
    with pytest.raises(FileExistsError):
        Ledger(p)


def test_every_assessment_carries_the_version_set(scenario):
    _, out = scenario
    v = next(iter(out.values())).versions
    assert v["engine"] == ENGINE_VERSION and v["instrument"] == "coindcx:B-XAU_USDT" and v["calendar"] == "lq-0.5"
    assert v["cost_model"] == "coindcx-fee-1" and v["risk_policy"] == "test-relaxed"
    assert set(v["modules"]) == {"fake_alpha@fa-0.1", "fake_beta@fb-0.1"} and v["context"]["context"] == "ctx-0.1"


def test_a_closed_instant_is_wait_market_closed_and_calls_no_module():
    e, h = sc.engine()
    before = len(e.ledger.records)
    a = e.evaluate(h.at(sc.T0 + timedelta(hours=22, minutes=15)))  # Monday daily break (EST)
    assert (a.decision, a.reasons) == ("WAIT", ("MARKET_CLOSED",))
    assert [r["type"] for r in e.ledger.records[before:]] == ["assessment"]


def test_instants_must_increase():
    e, h = sc.engine()
    e.evaluate(h.at(sc.at(1)))
    with pytest.raises(ValueError):
        e.evaluate(h.at(sc.at(1)))


# ---- T1 · truncation invariance, T2 · no future evidence --------------------------------------------------------

def test_t1_candidate_transitions_up_to_a_cut_do_not_depend_on_later_data():
    cut = sc.at(3, 21)
    full = sc.wave(int((sc.END - sc.T0) / sc.M))
    future = {t: replace(b, close=b.close + 3, high=b.high + 9) if t >= cut else b for t, b in full.items()}
    trunc = {t: b for t, b in full.items() if t < cut}
    fs = sc.facts()
    cut_facts = {}
    for k, f in fs.items():
        if f.confirmed_at <= cut:
            g = sc.fact(f.kind, f.tf, f.side, str(f.price), f.confirmed_at,
                        [(ev.kind, ev.at) for ev in f.events if ev.at <= cut], f.attributes)
            assert g.id == f.id
            cut_facts[k] = g
    e_full, _ = sc.run(hist=sc.history(future, sc.END, fs))
    e_cut, _ = sc.run(hist=sc.history(trunc, cut, cut_facts), until=cut)
    upto = [r for r in e_full.ledger.records if r.get("t", "") <= cut.isoformat()]
    cut_records = [r for r in e_cut.ledger.records if r.get("t", "") <= cut.isoformat()]
    # 98 records (modules, candidates, transitions, assessments); eng-0.2 adds the beta short's two C4 stays
    assert upto == cut_records and len(upto) == 98
    assert {r["type"] for r in upto} >= {"module", "candidate", "transition", "assessment", "held", "seed_refused"}


def test_t2_no_recorded_evidence_is_later_than_its_record(scenario):
    e, _ = scenario
    n = 0
    for r in e.ledger.records:
        for ev in r.get("evidence") or []:
            assert ev["observed_at"] <= r["t"], r
            n += 1
    assert n == 29  # every evidence item written in the scenario (eng-0.2: +2 on the held short's stays)


# ---- T5 · purity and import isolation, T7 · module neutrality ---------------------------------------------------

ALLOWED = {"__future__", "dataclasses", "datetime", "decimal", "typing", "collections.abc", "fractions", "math",
           S + "engine.contracts"}


def _imports(p: Path) -> set[str]:
    out = set()
    for node in ast.walk(ast.parse(p.read_text(encoding="utf-8"))):
        if isinstance(node, ast.Import):
            out.update(a.name for a in node.names)
        elif isinstance(node, ast.ImportFrom) and node.module:
            out.add(node.module)
    return out


def module_files():
    files = sorted((PKG / "tests" / "fakes").glob("fake_*.py"))
    if (PKG / "modules").exists():
        files += sorted((PKG / "modules").rglob("*.py"))
    return files


def test_t5_modules_import_only_the_engine_contract():
    """From P4 a real module may also import the strategy-free `modules.common` (bo-0.1 §11: the take group is
    "the same function" as sr-0.1's) and its own `params.py`; `common` itself imports only the contract (12_… §17)."""
    files = module_files()
    assert len(files) >= 3
    for f in files:
        allowed = set(ALLOWED)
        if f.is_relative_to(PKG / "modules"):
            allowed |= {"bisect", S + "modules", S + "modules.common"}
            if f.parent != PKG / "modules":
                allowed.add(f"{S}modules.{f.parent.name}.params")
        assert _imports(f) <= allowed, (f.name, sorted(_imports(f) - allowed))


def test_t5_modules_are_pure(scenario):
    _, out = scenario
    h = sc.history()
    for mod in (FakeAlpha(), FakeBeta()):
        state = copy.deepcopy(vars(mod))
        params = {p.name: p.default for p in mod.manifest.params_schema}
        for t in (sc.at(2, 15), sc.at(3, 15), sc.at(4)):
            ctx = h.at(t)
            first = dumps(list(mod.seed(ctx, params)))
            assert first == dumps(list(mod.seed(h.at(t), params)))
        assert vars(mod) == state  # no state kept between calls


def test_t7_the_core_names_no_module_phase_reason_or_family():
    names = set()
    for m in (fake_alpha.MANIFEST, fake_beta.MANIFEST):
        names |= {m.module_id, m.version, m.reason_prefix} | {p for p, _ in m.phases} | {r.code for r in m.reason_codes}
    names |= {"sweep_reclaim", "breakout_retest", "trend_pullback", "trap_sequence", "sr.", "bo."}
    for f in sorted((PKG / "engine").glob("*.py")) + sorted((PKG / "context").glob("*.py")) + \
            sorted((PKG / "instrument").glob("*.py")):
        consts = {n.value for n in ast.walk(ast.parse(f.read_text(encoding="utf-8")))
                  if isinstance(n, ast.Constant) and isinstance(n.value, str)}
        assert not {c for c in consts if any(x == c or (x.endswith(".") and c.startswith(x)) for x in names)}, f.name
        assert not {m for m in _imports(f) if m.startswith(S + "tests") or m.startswith(S + "modules")}, f.name


def test_t6_the_engine_holds_no_market_literal():
    for f in sorted((PKG / "engine").glob("*.py")):
        for n in ast.walk(ast.parse(f.read_text(encoding="utf-8"))):
            if isinstance(n, ast.Call) and getattr(n.func, "id", None) == "Decimal" and n.args:
                a = n.args[0]
                assert not (isinstance(a, ast.Constant) and isinstance(a.value, str)), (f.name, ast.unparse(n))
            if isinstance(n, ast.Constant) and isinstance(n.value, float):
                raise AssertionError((f.name, n.value))
            if isinstance(n, ast.Constant) and isinstance(n.value, str):
                assert not any(x in n.value for x in ("XAU", "USDT", "coindcx", "NIFTY")) or len(n.value) > 60, n.value


def test_registration_refuses_a_malformed_manifest():
    e, _ = sc.engine(modules=())
    bad = replace(fake_alpha.MANIFEST, phases=(("a", DETECTED), ("b", AWAITING)))  # skips DEVELOPING
    with pytest.raises(ValueError):
        e.register(type("M", (), {"manifest": bad, "seed": None, "step": None})())
    e.register(FakeAlpha())
    with pytest.raises(ValueError):
        e.register(FakeAlpha())  # one registration per module id
    with pytest.raises(ValueError):
        sc.engine(modules=())[0].register(FakeBeta(), {"unknown_param": 1})
