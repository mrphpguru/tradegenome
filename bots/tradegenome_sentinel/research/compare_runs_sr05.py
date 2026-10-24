"""sr-0.4 → sr-0.5 / eng-0.3 acceptance (26_PENDING_CONDITIONS_SPEC_DRAFT.md §6, AC-1 … AC-16; CTO 2026-10-17).

    python -c "import runpy,sys; sys.argv=['x','prereg']; runpy.run_module('bots.tradegenome_sentinel.research.compare_runs_sr05', run_name='__main__')"
    python -c "... sys.argv=['x','compare','p4_<new>','<repeat run dir>','<sr-0.2 replay dir>','<sr-0.4 replay dir>'] ..."
    python -c "... sys.argv=['x','prereg_p6'] ..."
    python -c "... sys.argv=['x','p6','p6_<new>'] ..."

`prereg` runs before any sr-0.5 run exists. It derives every expected set from the base run `p4_960ed0f706a1` and the
committed evidence (the stage-3 pending probe, the stage-4 probe and the sr-0.4 oracle findings) by applying the
approved rules (26_ §5) as a counterfactual on the recorded rank inputs. It first requires that its reconstruction
reproduces the base run's recorded order, reasons and decisions at every instant, and that its counts equal the
figures 26_ approved; otherwise it writes nothing. `compare` and `p6` check a new run against the write-once files and
never edit them. Files only; nothing in any run, oracle or review store is changed.
"""
from __future__ import annotations

import json
import sys
from collections import Counter, defaultdict
from decimal import Decimal
from fractions import Fraction
from pathlib import Path

from bots.tradegenome_sentinel.engine.contracts import PROGRESS, params_hash
from bots.tradegenome_sentinel.engine.engine import candidate_key
from bots.tradegenome_sentinel.research import compare_runs as cr
from bots.tradegenome_sentinel.research import p6_compare as pc

RESEARCH = cr.RESEARCH
OUT = RESEARCH / "sr05_validation"
BASE_RUN, BASE_SHA = "p4_960ed0f706a1", "8620654f22239becc030c330014a15529c6444296d56b7d63bd7e9d078fa597b"
BASE_P6, BASE_P6_MANIFEST = "p6_e5e1c392e3445fcb", "ecf22fe2d6c26e1f5da5b2cc877c94e97d8ddb3f8bb17c456fd51233b7e5893e"
SR02_RUN, SR02_SHA = "p4_fbb36b5102a1", "232fc39cc2733df3f282a626802f0eb2d80be84d2a7e64572496760eb17f4345"
EVIDENCE = RESEARCH / "po_pending_analysis"
INPUTS = {  # path relative to RESEARCH -> sha256 (committed in 1525d20)
    "po_pending_analysis/probe_sr04.json": "18b774ad785ea6989b8504126b539936c64f51a9ef33b0744645549460a4b074",
    "po_pending_analysis/round2/stage4_sr04.json": "024913f8b4fdb5983a12a26be80a4ea90f9af165c96caa468924ac7dcd6baad2",
    "po_pending_analysis/round2/round2_sr04.json": "599a4db84a86cffee4d157c95158add1199ba7d3b7106b0b24fc031396568d1c",
    "oracle_st3_bt3_sr04/findings.jsonl": "de1953c92efba0366345e973866b553ead78d383c0f7cb99c9199d64495a3365",
}
# 26_ §4 / §6 on the sr-0.4 base: the counts the derived sets must have before anything is written
APPROVED = {"pending": 526, "pending_ema": 265, "pending_held": 105, "order_changed": 40, "best_changed": 38,
            "lead_changed": 249, "lead_changed_from": {"sr.EMA_AGAINST": 246, "sr.NO_DISPLACEMENT": 3},
            "stage4_early_passes": 48, "setups": 45, "p6_records": 641}
NEW, EMA, HOLD = "sr.STAGE3_PENDING", "sr.EMA_AGAINST", "sr.CONFLICT_CONTEXT"
PO1B = {"key": ["sweep_reclaim", "short", "54f65c6f70ae9990"],
        "expected": {"2026-03-09T20:09:00+00:00": NEW, "2026-03-09T20:12:00+00:00": NEW,
                     "2026-03-09T20:15:00+00:00": EMA}}
FIELD = "decision_instants_from_p4_summary.first_reason"


# ---- reading a run, instant by instant ------------------------------------------------------------------------------

def walk(path: Path):
    """Per assessment: decision, reasons, the ranked natural keys with their rank views, and each ranked candidate's
    reason and phase at the end of the instant (the engine's `last_reason`)."""
    nk, reason, phase = {}, {}, {}
    with open(path, encoding="utf-8") as f:
        for line in f:
            r = json.loads(line)
            ty = r["type"]
            if ty == "candidate":
                c = r["candidate"]
                nk[c["id"]] = json.dumps(cr.natural_key(c))
                reason[c["id"]], phase[c["id"]] = r["reason"], c["phase"]
            elif ty == "transition":
                reason[r["candidate"]], phase[r["candidate"]] = r["reason"], r["to"][1]
            elif ty == "stay":
                reason[r["candidate"]] = r["reason"]
            elif ty == "assessment":
                ids = [v["id"] for v in r["rank_keys"]]
                yield {"t": r["t"], "decision": r["decision"], "reasons": list(r["reasons"]),
                       "u": [f"{m}:{c}" for m, cs in sorted(r["unevaluable"].items()) for c in cs],
                       "ranked": [nk[i] for i in ids],
                       "views": {nk[v["id"]]: {k: x for k, x in v.items() if k != "id"} for v in r["rank_keys"]},
                       "reason": {nk[i]: reason[i] for i in ids}, "phase": {nk[i]: phase[i] for i in ids}}


def counts(cond: str | None) -> tuple[int, int, int]:
    if not cond:
        return 0, 0, 0
    head, _, tail = cond.partition(", ")
    m, d = (int(x) for x in head.split(" of "))
    return m, d, int(tail.split(" ")[0]) if tail else 0


def rank_key(v: dict, k: str, rule: str, pending: int) -> tuple:
    """eng-0.2 (`A`) or eng-0.3 (`D`) key 4 over a recorded rank view; the natural key replaces the id (same order:
    the id only breaks exact ties, and the reconstruction check below proves the order is reproduced)."""
    st = PROGRESS.index(v["stage"]) if v["stage"] in PROGRESS else -1
    net = None if v["rr_net"] is None else Decimal(str(v["rr_net"]))
    m, d, _ = counts(v["conditions"])
    met = Fraction(m, d) if d else Fraction(0)
    k4 = (-met,) if rule == "A" else (-met, Fraction(d - m - pending, d) if d else Fraction(0))
    return (-st, v["blocking_against"], net is None, -(net or 0)) + k4 + (v["detected_at"],)


def new_ids(base: cr.Run) -> dict:
    """Natural key -> the candidate id the sr-0.5 run will give it. The engine's id is a hash of (module, version,
    params hash, instrument, direction, anchors); the params hash is a hash of (module, version, params). Both formulas
    are the engine's own; they must reproduce every sr-0.4 id before they are used for sr-0.5. bo ids do not change."""
    params = {}
    for line in base.path.read_text(encoding="utf-8").splitlines():
        r = json.loads(line)
        if r["type"] == "module":
            params[r["module_id"]] = (r["version"], r["params"], r["params_hash"])
        else:
            break
    v4, p, ph4 = params["sweep_reclaim"]
    assert params_hash("sweep_reclaim", v4, p) == ph4
    ph5 = params_hash("sweep_reclaim", "sr-0.5", p)
    out = {}
    for cid, c in base.cands.items():
        if c["module_id"] == "sweep_reclaim":
            assert candidate_key("sweep_reclaim", v4, ph4, c["instrument"], c["direction"], c["anchors"]) == cid
            cid = candidate_key("sweep_reclaim", "sr-0.5", ph5, c["instrument"], c["direction"], c["anchors"])
        out[json.dumps(cr.natural_key(c))] = cid
    return out


def expected_reasons(a: dict, best: str | None, label) -> list:
    """The engine's decision reasons (eng-0.2 §5.4, unchanged in eng-0.3) for a given best candidate and labels."""
    r = a["reasons"]
    if a["decision"] == "UNEVALUABLE" or r[:1] == ["MARKET_CLOSED"] or best is None:
        return r
    if r[:1] == ["CONFLICT_DIRECTION"]:
        out = ["CONFLICT_DIRECTION", label(best)] + a["u"]
    elif a["decision"] == "SETUP":
        out = list(a["u"])
    else:
        out = [label(best)] + a["u"]
    return [x for x in out if x]


# ---- pre-registration -----------------------------------------------------------------------------------------------

def _inputs_ok() -> dict:
    got = {p: cr.sha256(RESEARCH / p) for p in INPUTS}
    assert got == INPUTS, ("evidence inputs changed", got)
    assert cr.sha256(RESEARCH / BASE_RUN / "ledger.jsonl") == BASE_SHA
    return got


def prereg() -> dict:
    _inputs_ok()
    base = cr.Run(RESEARCH / BASE_RUN)
    nk = {cid: json.dumps(k) for cid, k in base.key.items()}
    probe = json.loads((EVIDENCE / "probe_sr04.json").read_text(encoding="utf-8"))
    pending = {(nk[r["ledger_id"]], r["t"]) for r in probe["rows"] if r["pending"]}
    unev = set()
    by_anchor = defaultdict(list)
    for cid, c in base.cands.items():
        if c["module_id"] == "sweep_reclaim":
            by_anchor[(c["direction"], c["anchors"][0])].append(nk[cid])
    for line in (RESEARCH / "oracle_st3_bt3_sr04/findings.jsonl").read_text(encoding="utf-8").splitlines():
        f = json.loads(line)
        if f["verdict"] == "UNEVALUABLE":
            (_, d, anchor), t = f["at"][0], f["at"][1]
            keys = [k for k in by_anchor[(d, anchor)] if (k, t) in pending]
            assert len(keys) == 1, (f["at"], keys)
            unev.add((keys[0], t))
    stage4 = json.loads((EVIDENCE / "round2/stage4_sr04.json").read_text(encoding="utf-8"))
    early4 = sorted({nk[r["ledger_id"]] for r in stage4["rows"] if r["no_window_bar"]
                     and any(o.startswith("advance") for o in r["outs"])})

    ema, held = set(), set()
    order_changed, best_changed, lead_changed, lead_from = [], {}, {}, Counter()
    expected_order, expected_reasons_at, pending_views = {}, {}, {}
    ids = new_ids(base)
    id_order, id_reasons, id_lead, base_first = {}, {}, Counter(), {}
    instants = 0
    for a in walk(base.path):
        instants += 1
        t = a["t"]
        if not a["ranked"]:
            continue
        pe = {k: int((k, t) in pending) for k in a["ranked"]}
        base_first[t] = a["ranked"][0]
        # diagnostic, not an acceptance criterion: the exact order the engine will produce, with its id tie-break
        # applied to the sr-0.5 ids (26_'s figures hold the ids fixed)
        exact = sorted(a["ranked"], key=lambda k: rank_key(a["views"][k], k, "D", pe[k]) + (ids[k],))
        label_x = lambda k: NEW if pe[k] and a["reason"][k] == EMA else a["reason"][k]  # noqa: E731
        reasons_x = expected_reasons(a, exact[0], label_x)
        if exact != a["ranked"]:
            id_order[t] = exact
        if reasons_x != a["reasons"]:
            id_reasons[t] = reasons_x
            if reasons_x[:1] != a["reasons"][:1]:
                id_lead[f"{a['reasons'][0] if a['reasons'] else '-'} -> {reasons_x[0] if reasons_x else '-'}"] += 1
        order_a = sorted(a["ranked"], key=lambda k: (rank_key(a["views"][k], k, "A", 0), k))
        # the recorded order uses candidate ids for exact ties; require the reconstruction to match it
        assert [k for k in order_a] == a["ranked"] or _ties_only(a, order_a), ("order not reproduced", t)
        assert expected_reasons(a, a["ranked"][0], lambda k: a["reason"][k]) == a["reasons"], ("reasons", t)
        if not any(pe.values()):
            continue
        for k in a["ranked"]:
            if pe[k]:
                pending_views[f"{k} @ {t}"] = a["views"][k]["conditions"]
                if a["reason"][k] == EMA:
                    ema.add((k, t))
                elif a["reason"][k] == HOLD:
                    held.add((k, t))
        order_d = sorted(a["ranked"], key=lambda k: (rank_key(a["views"][k], k, "D", pe[k]),
                                                     a["ranked"].index(k)))
        label = lambda k: NEW if pe[k] and a["reason"][k] == EMA else a["reason"][k]  # noqa: E731
        assert a["views"][order_d[0]]["stage"] == a["views"][a["ranked"][0]]["stage"], ("best state changed", t)
        exp = expected_reasons(a, order_d[0], label)
        expected_order[t] = order_d
        expected_reasons_at[t] = exp
        if order_d != a["ranked"]:
            order_changed.append(t)
        if order_d[0] != a["ranked"][0]:
            best_changed[t] = {"base": a["ranked"][0], "expected": order_d[0]}
        if exp[:1] != a["reasons"][:1]:
            lead_changed[t] = [a["reasons"][0] if a["reasons"] else "-", exp[0]]
            lead_from[lead_changed[t][0]] += 1
    assert ema == unev, ("oracle UNEVALUABLE set != pending with EMA_AGAINST", len(ema), len(unev))
    got = {"pending": len(pending), "pending_ema": len(ema), "pending_held": len(held),
           "order_changed": len(order_changed), "best_changed": len(best_changed), "lead_changed": len(lead_changed),
           "lead_changed_from": dict(lead_from), "stage4_early_passes": len(early4), "setups": len(cr.setups(base))}
    want = {k: v for k, v in APPROVED.items() if k != "p6_records"}
    if got != want:
        raise SystemExit(f"derived counts differ from 26_: {got} vs {want}; nothing written")
    return {
        "status": "pre-registered before any sr-0.5 run exists; compare never edits this file",
        "contract": "26_PENDING_CONDITIONS_SPEC_DRAFT.md §6 AC-1 … AC-19 (CTO approval 2026-10-17)",
        "base_run": BASE_RUN, "base_ledger_sha256": BASE_SHA, "inputs": _inputs_ok(), "instants": instants,
        "counts": got,
        "clarification_ac10": (
            "26_ §5.2 adds the record-only input `ema_state` to every sr.stage3 evidence item, so every record "
            "carrying that item differs from the base in that one input. AC-10 is checked on all other record "
            "content with exactly that input removed; the number of records differing only by it is reported, and "
            "the input itself is checked against its definition (pending iff window_entries = 0; met iff the item's "
            "polarity is 'for'). Recorded here before the run."),
        "expected": {
            "AC-3 pending": sorted(f"{k} @ {t}" for k, t in pending),
            "AC-3 pending conditions (base)": pending_views,
            "AC-4 STAGE3_PENDING": sorted(f"{k} @ {t}" for k, t in ema),
            "AC-5 PO-1b": PO1B,
            "AC-6 held pending (CONFLICT_CONTEXT)": sorted(f"{k} @ {t}" for k, t in held),
            "AC-7 order changed": sorted(order_changed), "AC-7 best changed": best_changed,
            "AC-7 expected order at instants with a pending candidate": expected_order,
            "AC-9 expected reasons at instants with a pending candidate": expected_reasons_at,
            "AC-9 lead changed": lead_changed,
            "AC-11 stage-4 early passes": early4,
            "AC-12 setups": cr.setups(base),
        },
        "id_aware_prediction": {
            "status": "diagnostic, not an acceptance criterion, and not a replacement for one. 26_'s AC-7, AC-9 and "
                      "AC-13 figures were computed with candidate ids held fixed. The engine breaks exact rank ties "
                      "by candidate id, and every sr id changes with the module version, so exact ties between sr "
                      "and bo candidates can resolve differently in an sr-0.5 run. This is the exact order and "
                      "reasons the engine will produce, using the sr-0.5 ids computed with the engine's own id "
                      "formula (verified against every sr-0.4 id). AC-7, AC-9 and AC-13 are evaluated as written.",
            "sr_ids_reproduced": sum(1 for k in ids if k.startswith('["sweep_reclaim"')),
            "order_differs_from_base": id_order, "reasons_differ_from_base": id_reasons,
            "counts": {"order_changed": len(id_order),
                       "best_changed": sum(1 for t, o in id_order.items() if o[0] != base_first[t]),
                "lead_changed": sum(id_lead.values())},
            "lead_changes": dict(id_lead),
            "first_reason_delta": _delta(id_lead)},
        "assertions": {
            "AC-1": "two sr-0.5 replays give byte-identical ledgers",
            "AC-2": "the sr-0.2 and sr-0.4 module sets replay byte-identically (232fc39c…, 8620654f…) under eng-0.2",
            "AC-3": "exactly the 526 pending candidate-instants report a pending count (1), with the base conditions; "
                    "no other candidate-instant does",
            "AC-4": "sr.STAGE3_PENDING is the module reason at exactly the 265; sr.EMA_AGAINST at none of the 526",
            "AC-5": "PO-1b candidate: STAGE3_PENDING at 20:09 and 20:12, EMA_AGAINST at 20:15",
            "AC-6": "the 105 held pending candidate-instants keep sr.CONFLICT_CONTEXT",
            "AC-7": "rank order equals the expected order everywhere: different from the base at exactly the 40 "
                    "instants, best candidate at exactly the 38",
            "AC-8": "decision class equal to the base at all instants",
            "AC-9": "reasons equal the expected reasons everywhere: leading reason differs at exactly the 249 "
                    "(246 from EMA_AGAINST, 3 from NO_DISPLACEMENT); second reasons at CONFLICT_DIRECTION unchanged",
            "AC-10": "natural keys, seeds, transitions, holds and levels equal; stays differ only where the reason is "
                     "STAGE3_PENDING or is the first reason after it; evidence equal apart from ema_state",
            "AC-11": "the 48 early stage-4 passes are unchanged; no candidate past stage 3 reports a pending count",
            "AC-12": "the same 45 SETUPs (natural key, instant, entry_ref, stop, targets, entry zone)",
            "AC-16": "bo candidates' relative rank order equals the base at every instant"},
    }


def _delta(lead_changes: Counter) -> dict:
    out = Counter()
    for change, n in lead_changes.items():
        a, b = change.split(" -> ")
        out[a] -= n
        out[b] += n
    return {k: v for k, v in sorted(out.items()) if v}


def _ties_only(a: dict, order: list) -> bool:
    """The reconstruction may differ from the recorded order only inside exact ties, which the engine breaks by id."""
    sig = lambda k: rank_key(a["views"][k], k, "A", 0)  # noqa: E731
    return [sig(k) for k in order] == [sig(k) for k in a["ranked"]]


# ---- comparison -----------------------------------------------------------------------------------------------------

def _strip_ema_state(ev: list) -> list:
    out = []
    for e in ev:
        if e["code"] == "sr.stage3":
            e = {**e, "inputs": {k: v for k, v in e["inputs"].items() if k != "ema_state"}}
        out.append(json.dumps(e, sort_keys=True))
    return out


def _ev(r: dict) -> list:
    return r.get("evidence") or (r.get("proposal") or {}).get("evidence") or []


def _stay(r: dict) -> tuple:
    return r["t"], r["state"], r["phase"], r["reason"], r.get("engine_reason"), cr._levels(r.get("levels"))


def compare(new_run: str, repeat_dir: str, sr02_dir: str, sr04_dir: str) -> dict:
    pre_path = OUT / "preregistered.json"
    pre = json.loads(pre_path.read_text(encoding="utf-8"))
    ex = pre["expected"]
    _inputs_ok()
    res, fail = {}, []

    def check(name, ok, detail=None):
        res[name] = {"pass": bool(ok), "detail": detail}
        if not ok:
            fail.append(name)

    new_path = RESEARCH / new_run / "ledger.jsonl"
    a1, b1 = cr.sha256(new_path), cr.sha256(Path(repeat_dir) / "ledger.jsonl")
    check("AC-1", a1 == b1, {"ledger": a1, "repeat": b1})
    s2, s4 = cr.sha256(Path(sr02_dir) / "ledger.jsonl"), cr.sha256(Path(sr04_dir) / "ledger.jsonl")
    check("AC-2", s2 == SR02_SHA and s4 == BASE_SHA, {"sr-0.2": [s2, SR02_SHA], "sr-0.4": [s4, BASE_SHA]})

    pending = {tuple(x.split(" @ ")) for x in ex["AC-3 pending"]}
    ema = {tuple(x.split(" @ ")) for x in ex["AC-4 STAGE3_PENDING"]}
    held = {tuple(x.split(" @ ")) for x in ex["AC-6 held pending (CONFLICT_CONTEXT)"]}
    base_iter = walk(RESEARCH / BASE_RUN / "ledger.jsonl")
    got_pending, bad_pending_view, reason_new, ac9_bad, ac9_lead = set(), [], {}, [], Counter()
    order_bad, order_changed, best_changed, dec_bad, bo_bad, view_bad, late_pending = [], [], [], [], [], [], []
    idp = pre["id_aware_prediction"]
    id_order_bad, id_reasons_bad = [], []
    n = 0
    for a in walk(new_path):
        b = next(base_iter)
        n += 1
        t = a["t"]
        assert b["t"] == t
        if a["decision"] != b["decision"]:
            dec_bad.append(t)
        exp_order = ex["AC-7 expected order at instants with a pending candidate"].get(t, b["ranked"])
        if a["ranked"] != exp_order:
            order_bad.append(t)
        if a["ranked"] != b["ranked"]:
            order_changed.append(t)
        if a["ranked"][:1] != b["ranked"][:1]:
            best_changed.append(t)
        exp_reasons = ex["AC-9 expected reasons at instants with a pending candidate"].get(t, b["reasons"])
        if a["reasons"] != exp_reasons:
            ac9_bad.append(t)
        if a["ranked"] != idp["order_differs_from_base"].get(t, b["ranked"]):
            id_order_bad.append(t)
        if a["reasons"] != idp["reasons_differ_from_base"].get(t, b["reasons"]):
            id_reasons_bad.append(t)
        if a["reasons"][:1] != b["reasons"][:1]:
            ac9_lead[f"{b['reasons'][0] if b['reasons'] else '-'} -> {a['reasons'][0] if a['reasons'] else '-'}"] += 1
        bo_a = [k for k in a["ranked"] if k.startswith('["breakout_retest"')]
        bo_b = [k for k in b["ranked"] if k.startswith('["breakout_retest"')]
        if bo_a != bo_b:
            bo_bad.append(t)
        for k, v in a["views"].items():
            m, d, p = counts(v["conditions"])
            if p:
                got_pending.add((k, t))
                if a["phase"][k] != "context_confirmed":
                    late_pending.append([k, t, a["phase"][k]])
            bv = b["views"].get(k)
            want = dict(bv) if bv else None
            if want is not None and (k, t) in pending:
                want["conditions"] = f"{want['conditions']}, 1 pending"
            if v != want:
                view_bad.append([k, t])
            if (k, t) in pending:
                reason_new[(k, t)] = a["reason"][k]
    assert next(base_iter, None) is None
    check("AC-3", got_pending == pending and not view_bad,
          {"pending": len(got_pending), "expected": len(pending), "missing": sorted(map(str, pending - got_pending))[:20],
           "unexpected": sorted(map(str, got_pending - pending))[:20], "rank_views_differing": view_bad[:20],
           "rank_views_differing_count": len(view_bad)})
    is_new = {x for x, r in reason_new.items() if r == NEW}
    ema_while_pending = sorted(str(x) for x, r in reason_new.items() if r == EMA)
    check("AC-4", is_new == ema and not ema_while_pending,
          {"STAGE3_PENDING": len(is_new), "expected": len(ema), "EMA_AGAINST_while_pending": ema_while_pending[:20]})
    po = PO1B
    po_got = {t: reason_new.get((json.dumps(po["key"]), t)) for t in po["expected"]}
    if po_got["2026-03-09T20:15:00+00:00"] is None:  # not pending at 20:15: read the run's reason there
        po_got["2026-03-09T20:15:00+00:00"] = _reason_at(new_path, json.dumps(po["key"]), "2026-03-09T20:15:00+00:00")
    check("AC-5", po_got == po["expected"], po_got)
    held_bad = sorted(str(x) for x in held if reason_new.get(x) != HOLD)
    check("AC-6", not held_bad, {"held": len(held), "not_conflict_context": held_bad})
    exp_best = set(ex["AC-7 best changed"])
    check("AC-7", not order_bad and sorted(order_changed) == ex["AC-7 order changed"] and set(best_changed) == exp_best,
          {"order_not_as_expected": order_bad[:20], "order_changed": len(order_changed),
           "best_changed": len(best_changed), "best_changed_outside_expected": sorted(set(best_changed) - exp_best)})
    check("AC-8", not dec_bad and n == pre["instants"], {"instants": n, "decision_differences": dec_bad[:20]})
    want9 = {f"{k} -> {NEW}": v for k, v in pre["counts"]["lead_changed_from"].items()}
    check("AC-9", not ac9_bad and dict(ac9_lead) == want9,
          {"reasons_not_as_expected": ac9_bad[:20], "lead_changes": dict(ac9_lead)})
    check("AC-16", not bo_bad, {"bo_order_differences": bo_bad[:20]})

    base, new = cr.Run(RESEARCH / BASE_RUN), cr.Run(RESEARCH / new_run)
    res10 = _ac10(base, new)
    check("AC-10", res10["pass"], res10)
    early_bad = [k for k in ex["AC-11 stage-4 early passes"] if _ltf(base, k) != _ltf(new, k) or _ltf(new, k) is None]
    check("AC-11", not early_bad and not late_pending,
          {"early_passes": len(ex["AC-11 stage-4 early passes"]), "changed": early_bad,
           "pending_past_stage3": late_pending[:20]})
    s_new = cr.setups(new)
    check("AC-12", s_new == ex["AC-12 setups"], {"setups": len(s_new),
                                                 "differ": sorted(set(s_new) ^ set(ex["AC-12 setups"]))})
    diagnostics = {"id_aware_prediction": {
        "note": "not an acceptance criterion (see preregistered.json id_aware_prediction.status)",
        "order_matches_exact_prediction_at_every_instant": not id_order_bad, "order_mismatches": id_order_bad[:20],
        "reasons_match_exact_prediction_at_every_instant": not id_reasons_bad,
        "reason_mismatches": id_reasons_bad[:20], "observed": {"order_changed": len(order_changed),
                                                    "best_changed": len(best_changed),
                                                    "lead_changes": dict(ac9_lead)}}}
    return {"new_run": new_run, "new_ledger_sha256": a1, "preregistered_sha256": cr.sha256(pre_path),
            "code_sha256": cr.sha256(Path(__file__)), "results": res, "failed": fail, "passed": not fail,
            "diagnostics": diagnostics}


def _reason_at(path: Path, key: str, t: str) -> str | None:
    for a in walk(path):
        if a["t"] == t:
            return a["reason"].get(key)
    return None


def _ltf(run: cr.Run, k: str):
    cid = run.by_key.get(cr._k(k))
    return None if cid is None else next((r["t"] for r in run.recs[cid] if r["type"] == "transition"
                                          and r["to"][1] == "ltf_break"), None)


def _ac10(base: cr.Run, new: cr.Run) -> dict:
    keys_b, keys_n = set(map(json.dumps, base.by_key)), set(map(json.dumps, new.by_key))
    bad, ev_bad, ema_state_only, ema_state_wrong, stays_dropped = [], [], 0, [], Counter()
    for k in sorted(keys_b & keys_n):
        rb, rn = base.recs[base.by_key[cr._k(k)]], new.recs[new.by_key[cr._k(k)]]
        fixed_b = [r for r in rb if r["type"] != "stay"]
        fixed_n = [r for r in rn if r["type"] != "stay"]
        if cr.lifecycle(fixed_b) != cr.lifecycle(fixed_n):
            bad.append([k, "seed/transition/held"])
            continue
        # stays: drop the new run's STAGE3_PENDING stays and the first stay after each; drop the base's stays at the
        # instants where the new run reported STAGE3_PENDING; everything else must be equal, in order
        sn = [r for r in rn if r["type"] == "stay"]
        drop_n, pend_t = set(), set()
        for i, r in enumerate(sn):
            if r["reason"] == NEW:
                drop_n.add(i)
                pend_t.add(r["t"])
                if i + 1 < len(sn) and sn[i + 1]["reason"] != NEW:
                    drop_n.add(i + 1)
        keep_n = [r for i, r in enumerate(sn) if i not in drop_n]
        keep_b = [r for r in rb if r["type"] == "stay" and r["t"] not in pend_t
                  and not any(r["t"] == sn[i]["t"] for i in drop_n)]
        stays_dropped["new"] += len(drop_n)
        stays_dropped["base"] += sum(1 for r in rb if r["type"] == "stay") - len(keep_b)
        if [_stay(r) for r in keep_b] != [_stay(r) for r in keep_n]:
            bad.append([k, "stays outside the allowed records"])
            continue
        for x, y in zip(fixed_b + keep_b, fixed_n + keep_n):
            if _strip_ema_state(_ev(x)) != _strip_ema_state(_ev(y)):
                ev_bad.append([k, x["t"], x["type"]])
            elif json.dumps(_ev(x), sort_keys=True) != json.dumps(_ev(y), sort_keys=True):
                ema_state_only += 1
        for r in rn:
            for e in _ev(r):
                if e["code"] == "sr.stage3":
                    i = e["inputs"]
                    want = "pending" if i.get("window_entries") == "0" else ("met" if e["polarity"] == "for" else "unmet")
                    if i.get("ema_state") != want:
                        ema_state_wrong.append([k, r["t"], i.get("ema_state"), want])
    return {"pass": keys_b == keys_n and not bad and not ev_bad and not ema_state_wrong,
            "natural_keys": [len(keys_b), len(keys_n)], "only_base": sorted(keys_b - keys_n)[:10],
            "only_new": sorted(keys_n - keys_b)[:10], "lifecycle_differences": bad[:20],
            "lifecycle_differences_count": len(bad), "evidence_differences": ev_bad[:20],
            "evidence_differences_count": len(ev_bad), "records_differing_only_by_ema_state": ema_state_only,
            "ema_state_not_as_defined": ema_state_wrong[:20], "stays_set_aside": dict(stays_dropped)}


# ---- P6 (AC-13) -----------------------------------------------------------------------------------------------------

def prereg_p6() -> dict:
    pre = json.loads((OUT / "preregistered.json").read_text(encoding="utf-8"))
    lead = pre["counts"]["lead_changed_from"]
    delta = {k: -v for k, v in lead.items()}
    delta[NEW] = sum(lead.values())
    assert delta == {"sr.EMA_AGAINST": -246, "sr.NO_DISPLACEMENT": -3, NEW: 249}
    return {"status": "pre-registered before the sr-0.5 P6 run exists; never edited",
            "base_p6": BASE_P6, "base_p6_manifest_sha256": BASE_P6_MANIFEST,
            "authoritative_p6": pc.OLD_P6, "authoritative_p6_manifest_sha256": pc.OLD_P6_MANIFEST,
            "expected": {"sim.jsonl": f"identical to {BASE_P6} by natural key, {APPROVED['p6_records']} records",
                         "metrics.json": f"identical to {BASE_P6} except {FIELD}",
                         FIELD + " delta": delta, "SIM-OR-1": "0 failures",
                         "authoritative P6 run": "untouched"},
            "id_aware_prediction (diagnostic, not a criterion)": {
                FIELD + " delta": pre["id_aware_prediction"]["first_reason_delta"]}}


def p6(new_p6: str) -> dict:
    pre = json.loads((OUT / "preregistered_p6.json").read_text(encoding="utf-8"))
    res, fail = {}, []

    def check(name, ok, detail):
        res[name] = {"pass": bool(ok), "detail": detail}
        if not ok:
            fail.append(name)

    old_dir, new_dir = RESEARCH / BASE_P6, RESEARCH / new_p6
    assert cr.sha256(old_dir / "manifest.json") == BASE_P6_MANIFEST
    new_man = json.loads((new_dir / "manifest.json").read_text(encoding="utf-8"))
    new_plan = json.loads((new_dir / "plan.json").read_text(encoding="utf-8"))
    ledger_run = new_plan["inputs"]["ledger_run"]
    check("P6 run integrity", new_dir.name == f"p6_{new_man['plan_hash']}"
          and all(cr.sha256(new_dir / f) == h for f, h in new_man["files"].items())
          and new_man["reconciliation_passed"] and new_man["vocabulary_guard_passed"]
          and new_plan["inputs"]["engine"] == "eng-0.3" and "sweep_reclaim@sr-0.5" in new_plan["inputs"]["modules"],
          {"plan_hash": new_man["plan_hash"], "ledger_run": ledger_run, "engine": new_plan["inputs"]["engine"],
           "vocabulary_guard_passed": new_man["vocabulary_guard_passed"]})
    base_run, new_run = cr.Run(RESEARCH / BASE_RUN), cr.Run(RESEARCH / ledger_run)
    old_ids = {cid: json.dumps(k) for cid, k in base_run.key.items()}
    new_ids = {cid: json.dumps(k) for cid, k in new_run.key.items()}
    so, sn = pc._sim(old_dir, old_ids), pc._sim(new_dir, new_ids)
    differ = sorted(str(k) for k in set(so) & set(sn) if so[k] != sn[k])
    check("AC-13 sim.jsonl", not differ and set(so) == set(sn) and len(sn) == APPROVED["p6_records"],
          {"records": [len(so), len(sn)], "differ": differ[:20], "only_base": sorted(map(str, set(so) - set(sn)))[:20],
           "only_new": sorted(map(str, set(sn) - set(so)))[:20]})
    mo = pc._replace_ids(json.loads((old_dir / "metrics.json").read_text(encoding="utf-8")), old_ids)
    mn = pc._replace_ids(json.loads((new_dir / "metrics.json").read_text(encoding="utf-8")), new_ids)
    head, leaf = FIELD.split(".")
    fo, fn = mo[head].pop(leaf), mn[head].pop(leaf)
    delta = {k: fn.get(k, 0) - fo.get(k, 0) for k in sorted(set(fo) | set(fn)) if fn.get(k, 0) != fo.get(k, 0)}
    check("AC-13 first_reason delta", delta == pre["expected"][FIELD + " delta"],
          {"delta": delta, "expected": pre["expected"][FIELD + " delta"]})
    mdiff = [k for k in sorted(set(mo) | set(mn)) if mo.get(k) != mn.get(k)]
    check("AC-13 metrics.json otherwise identical", not mdiff, {"top_level_keys_differing": mdiff})
    from bots.tradegenome_sentinel.research import p6_sr03_oracle_check as oc
    sim = oc.check(new_p6, "sr-0.5")
    check("AC-13 SIM-OR-1", sim["passed"] and not sim["failures"],
          {k: sim[k] for k in ("compared", "compared_per_variant", "passed")} | {"failures": sim["failures"][:20]})
    auth = RESEARCH / pc.OLD_P6
    auth_man = json.loads((auth / "manifest.json").read_text(encoding="utf-8"))
    check("AC-13 authoritative P6 untouched", cr.sha256(auth / "manifest.json") == pc.OLD_P6_MANIFEST
          and all(cr.sha256(auth / f) == h for f, h in auth_man["files"].items()), {"run": pc.OLD_P6})
    idd = pre["id_aware_prediction (diagnostic, not a criterion)"][FIELD + " delta"]
    diagnostics = {"id_aware_prediction": {"note": "not an acceptance criterion", "expected_delta": idd,
                                           "observed_delta": delta, "matches": delta == idd}}
    return {"new_p6": new_p6, "preregistered_p6_sha256": cr.sha256(OUT / "preregistered_p6.json"),
            "diagnostics": diagnostics,
            "code_sha256": cr.sha256(Path(__file__)), "results": res, "failed": fail, "passed": not fail,
            "sim_or_1": sim}


def _write(out: Path, rep: dict) -> None:
    if out.exists():
        raise SystemExit(f"{out.name} exists; it is never rewritten")
    out.write_text(json.dumps(rep, indent=1, sort_keys=True), encoding="utf-8", newline="\n")
    print(out, cr.sha256(out))


def main(argv):
    OUT.mkdir(parents=True, exist_ok=True)
    if argv[0] == "prereg":
        _write(OUT / "preregistered.json", prereg())
    elif argv[0] == "compare":
        rep = compare(*argv[1:5])
        print(json.dumps({k: v["pass"] for k, v in rep["results"].items()}), "passed" if rep["passed"] else "FAILED")
        _write(OUT / f"comparison_{argv[1]}.json", rep)
    elif argv[0] == "prereg_p6":
        _write(OUT / "preregistered_p6.json", prereg_p6())
    elif argv[0] == "p6":
        rep = p6(argv[1])
        print(json.dumps({k: v["pass"] for k, v in rep["results"].items()}), "passed" if rep["passed"] else "FAILED")
        _write(OUT / f"p6_comparison_{argv[1]}.json", rep)
    else:
        raise SystemExit(f"unknown command {argv[0]!r}")


if __name__ == "__main__":
    main(sys.argv[1:])
