"""Post-run amendment of AC-7, AC-9 and AC-13 for sr-0.5 (CTO decision 2026-10-18), recorded beside the
pre-registration and never in it; and the eng-0.3 zero-condition impact report.

    python -c "import runpy,sys; sys.argv=['x','amend']; runpy.run_module('bots.tradegenome_sentinel.research.amend_sr05', run_name='__main__')"
    python -c "... sys.argv=['x','recheck','<repeat run dir>','<sr-0.2 replay dir>','<sr-0.4 replay dir>'] ..."
    python -c "... sys.argv=['x','p6'] ..."
    python -c "... sys.argv=['x','zero'] ..."

The original pre-registration (`preregistered.json`, `preregistered_p6.json`), the original comparisons (where AC-7,
AC-9 and AC-13 fail as written), the runs and `compare_runs_sr05.py` are left exactly as they are. This module adds
write-once files to `sr05_validation/`:
- `amendment_ac7_ac9_ac13.json`: the original criteria and results by file hash; the cause; the pre-run id-aware
  prediction it rests on; the amended expectations as exact natural-key sets and counts, each change classed as the
  approved semantic change or an exact tie broken by the new candidate ids; and every requirement that is retained.
- `comparison_amended_<run>.json` / `p6_comparison_amended_<p6>.json`: the original comparisons re-run unchanged
  (and required to equal the original files' results), then AC-7A, AC-9A and AC-13A against the amendment.
- `zero_condition_report.json`: where eng-0.3's "(0, 0) when declared = 0" rule orders differently from eng-0.2.
"""
from __future__ import annotations

import json
import sys
from collections import Counter
from pathlib import Path

from bots.tradegenome_sentinel.research import compare_runs as cr
from bots.tradegenome_sentinel.research import compare_runs_sr05 as c5

OUT = c5.OUT
RUN, RUN_SHA = "p4_7ac915c02603", "50e6cb754bafdb3249586fa54b467b076e75115deff9b2ab91fb529e9736df12"
P6_RUN, P6_MANIFEST = "p6_dcdcba38520d3f94", "553905a221f18c114f08bc20be44f200fc5d035ff2ace4588f599316b4e2cc1b"
PINNED = {
    "preregistered.json": "43e93c9e08f1820c1383992621456a75b05abbd9c5b3e8ee1e82bf26fea76d42",
    "preregistered_p6.json": "f476a537bf85905160dac2cf11cdef9ad63bc081557befc2f5ae59b1de0df212",
    f"comparison_{RUN}.json": "fb84053b50a879116ec39aa4a336a66fcd2d1208fdd39e7a64deaff9a285798a",
    f"p6_comparison_{P6_RUN}.json": "ff713566a43ea0f8b46aa6be516cab33af13afcfbc8140407ca9efa9452922e3",
}
AMENDMENT = OUT / "amendment_ac7_ac9_ac13.json"
FIELD = c5.FIELD
CAUSE = (
    "The engine breaks exact rank ties by candidate id (rank key 5), and the id is a hash that includes the module "
    "version, so every sweep_reclaim id changes from sr-0.4 to sr-0.5 while breakout_retest ids do not. Where an sr and "
    "a bo candidate (or two sr candidates) tie on every rank key, the new ids can resolve the tie the other way. 26_'s "
    "AC-7, AC-9 and AC-13 figures were computed with the ids held fixed, so they contain only the approved semantic "
    "change. Before the run, preregistered.json recorded the exact order and reasons the engine would produce with the "
    "sr-0.5 ids (id_aware_prediction, computed with the engine's own id formula, verified against all 658 sr-0.4 ids). "
    "The run equals that prediction at every instant. No decision, lifecycle, SETUP or P6 trade depends on these ties.")


def _pinned() -> dict:
    got = {n: cr.sha256(OUT / n) for n in PINNED}
    assert got == PINNED, ("original sr-0.5 validation files changed", got)
    assert cr.sha256(c5.RESEARCH / RUN / "ledger.jsonl") == RUN_SHA
    return got


def _load(name: str) -> dict:
    return json.loads((OUT / name).read_text(encoding="utf-8"))


# ---- the amendment --------------------------------------------------------------------------------------------------

def amend() -> dict:
    _pinned()
    pre, pre6 = _load("preregistered.json"), _load("preregistered_p6.json")
    orig, orig6 = _load(f"comparison_{RUN}.json"), _load(f"p6_comparison_{P6_RUN}.json")
    idp = pre["id_aware_prediction"]
    ex = pre["expected"]
    pending = {tuple(x.split(" @ ")) for x in ex["AC-3 pending"]}
    sem_best, sem_lead = ex["AC-7 best changed"], ex["AC-9 lead changed"]
    sem_order = set(ex["AC-7 order changed"])
    best, lead, order, notes = {}, {}, {}, Counter()
    for a in c5.walk(c5.RESEARCH / c5.BASE_RUN / "ledger.jsonl"):
        t = a["t"]
        if t not in idp["order_differs_from_base"] and t not in idp["reasons_differ_from_base"]:
            continue
        pe = {k: int((k, t) in pending) for k in a["ranked"]}
        key = lambda k: c5.rank_key(a["views"][k], k, "D", pe[k])  # noqa: E731 (eng-0.3 key without the id)
        new = idp["order_differs_from_base"].get(t, a["ranked"])
        # the semantic order: eng-0.3 keys with the base's own tie order; the id-aware order may differ from it only
        # inside exact ties (same eng-0.3 key on every component but the id)
        semantic = sorted(a["ranked"], key=lambda k: (key(k), a["ranked"].index(k)))
        within_ties = [key(k) for k in new] == [key(k) for k in semantic]
        assert within_ties, ("the id-aware order differs from the semantic order outside exact ties", t)
        if new != a["ranked"]:
            cls = "semantic" if t in sem_order and new == semantic else (
                "semantic+id_tie" if t in sem_order else "id_tie")
            order[t] = cls
            notes["order " + cls] += 1
        if new[0] != a["ranked"][0]:
            if t in sem_best:
                assert sem_best[t]["expected"] == new[0], ("semantic best differs", t)
                cls = "semantic"
            else:
                assert key(new[0]) == key(a["ranked"][0]), ("best change that is not an exact tie", t)
                cls = "id_tie"
            best[t] = {"base": a["ranked"][0], "new": new[0], "class": cls}
            notes["best " + cls] += 1
        reasons = idp["reasons_differ_from_base"].get(t, a["reasons"])
        if reasons[:1] != a["reasons"][:1]:
            old_l, new_l = (a["reasons"][0] if a["reasons"] else "-"), reasons[0]
            if t in sem_lead:
                assert sem_lead[t] == [old_l, new_l], ("semantic lead differs", t)
                cls = "semantic"
            else:
                assert best.get(t, {}).get("class") == "id_tie", ("lead change without an id-tie best change", t)
                cls = "id_tie"
            lead[t] = {"base": old_l, "new": new_l, "class": cls}
            notes["lead " + cls] += 1
    assert set(sem_best) <= set(best) and set(sem_lead) <= set(lead) and sem_order <= set(order)
    counts = {"order_changed": len(order), "best_changed": len(best), "lead_changed": len(lead)}
    assert counts == idp["counts"], (counts, idp["counts"])
    lead_comp = Counter(f"{v['base']} -> {v['new']}" for v in lead.values())
    return {
        "status": "POST-RUN amendment, NOT pre-registered. Proposal prepared under the CTO decision of 2026-10-18; "
                  "the amendment itself awaits CTO review. The original criteria and their failed results are "
                  "unchanged in the files pinned below.",
        "approval": {"preparation_authorised_by": "CTO", "date": "2026-10-18",
                     "scope": "AC-7, AC-9 and AC-13 only; no engine or module change",
                     "amendment_approved": False},
        "provenance": {"pinned_files": PINNED, "run": [RUN, RUN_SHA], "p6": [P6_RUN, P6_MANIFEST],
                       "pre_run_prediction": {"file": "preregistered.json", "sha256": PINNED["preregistered.json"],
                                              "path": "id_aware_prediction", "counts": idp["counts"],
                                              "lead_changes": idp["lead_changes"],
                                              "first_reason_delta": idp["first_reason_delta"]},
                       "observed_match": {
                           "order_at_every_instant": orig["diagnostics"]["id_aware_prediction"][
                               "order_matches_exact_prediction_at_every_instant"],
                           "reasons_at_every_instant": orig["diagnostics"]["id_aware_prediction"][
                               "reasons_match_exact_prediction_at_every_instant"],
                           "first_reason_delta": orig6["diagnostics"]["id_aware_prediction"]["matches"]}},
        "cause": CAUSE,
        "original": {
            "AC-7": {"criterion": pre["assertions"]["AC-7"], "expected": {"order_changed": 40, "best_changed": 38},
                     "observed": {k: orig["results"]["AC-7"]["detail"][k] for k in ("order_changed", "best_changed")},
                     "pass": orig["results"]["AC-7"]["pass"]},
            "AC-9": {"criterion": pre["assertions"]["AC-9"], "expected": pre["counts"]["lead_changed_from"],
                     "observed": orig["results"]["AC-9"]["detail"]["lead_changes"],
                     "pass": orig["results"]["AC-9"]["pass"]},
            "AC-13": {"criterion": pre6["expected"], "observed_delta":
                      orig6["results"]["AC-13 first_reason delta"]["detail"]["delta"],
                      "pass": orig6["results"]["AC-13 first_reason delta"]["pass"],
                      "other_sub_checks": {k: v["pass"] for k, v in orig6["results"].items()
                                           if k != "AC-13 first_reason delta"}}},
        "amended": {
            "AC-7A": {"criterion": "rank order (natural keys) equals preregistered.json id_aware_prediction "
                                   "order_differs_from_base at exactly the instants listed there and the base order "
                                   "everywhere else; the best candidate changes at exactly the instants below, to "
                                   "the natural key given; every change outside the 38 semantic ones is an exact tie "
                                   "on all eng-0.3 rank keys, broken by candidate id",
                      "counts": {"order_changed": len(order), "best_changed": len(best)},
                      "classes": {k: v for k, v in sorted(notes.items()) if k.startswith(("order", "best"))},
                      "order_changed": order, "best_changed": best},
            "AC-9A": {"criterion": "decision reasons equal preregistered.json id_aware_prediction "
                                   "reasons_differ_from_base where listed and the base reasons everywhere else; the "
                                   "leading reason changes at exactly the instants below",
                      "counts": {"lead_changed": len(lead)}, "composition": dict(lead_comp),
                      "classes": {k: v for k, v in sorted(notes.items()) if k.startswith("lead")},
                      "lead_changed": lead},
            "AC-13A": {"criterion": f"{FIELD} changes by exactly the delta below; every other AC-13 sub-check is "
                                    "retained unchanged",
                       "delta": idp["first_reason_delta"]}},
        "retained_unchanged": {
            "AC-8": "decision class equal to the base at all 40,412 instants",
            "AC-12": "the same 45 SETUPs",
            "AC-13 sim.jsonl": "641 records identical to p6_e5e1c392e3445fcb by natural key",
            "AC-13 metrics.json": f"identical except {FIELD}",
            "AC-13 SIM-OR-1": "0 failures",
            "AC-13 authoritative P6": "untouched",
            "AC-1 … AC-6, AC-10, AC-11, AC-14 … AC-19": "as pre-registered (26_ §6)",
            "AC-7 / AC-9 semantic content": "the 38 best changes and the 249 leading-reason changes of the original "
                                            "criteria, each with its pre-registered new value, are required inside "
                                            "AC-7A / AC-9A"},
    }


# ---- re-checks ------------------------------------------------------------------------------------------------------

def _walk_changes(path: Path) -> tuple[dict, dict, dict]:
    base = c5.walk(c5.RESEARCH / c5.BASE_RUN / "ledger.jsonl")
    order, best, lead = {}, {}, {}
    for a in c5.walk(path):
        b = next(base)
        if a["ranked"] != b["ranked"]:
            order[a["t"]] = a["ranked"]
        if a["ranked"][:1] != b["ranked"][:1]:
            best[a["t"]] = {"base": b["ranked"][0], "new": a["ranked"][0]}
        if a["reasons"][:1] != b["reasons"][:1]:
            lead[a["t"]] = {"base": b["reasons"][0] if b["reasons"] else "-",
                            "new": a["reasons"][0] if a["reasons"] else "-"}
    return order, best, lead


def recheck(repeat_dir: str, sr02_dir: str, sr04_dir: str) -> dict:
    _pinned()
    am = json.loads(AMENDMENT.read_text(encoding="utf-8"))
    orig = _load(f"comparison_{RUN}.json")
    base = c5.compare(RUN, repeat_dir, sr02_dir, sr04_dir)
    same = base["results"] == orig["results"] and base["failed"] == orig["failed"]
    order, best, lead = _walk_changes(c5.RESEARCH / RUN / "ledger.jsonl")
    pre = _load("preregistered.json")
    a7, a9 = am["amended"]["AC-7A"], am["amended"]["AC-9A"]
    ok7 = (set(order) == set(a7["order_changed"])
           and all(order[t] == pre["id_aware_prediction"]["order_differs_from_base"][t] for t in order)
           and {t: {"base": v["base"], "new": v["new"]} for t, v in a7["best_changed"].items()} == best)
    ok9 = ({t: {"base": v["base"], "new": v["new"]} for t, v in a9["lead_changed"].items()} == lead
           and Counter(f"{v['base']} -> {v['new']}" for v in lead.values()) == Counter(a9["composition"]))
    others = [n for n in base["failed"] if n not in ("AC-7", "AC-9")]
    return {"run": RUN, "amendment_sha256": cr.sha256(AMENDMENT), "code_sha256": cr.sha256(Path(__file__)),
            "as_preregistered": {"results": base["results"], "failed": base["failed"],
                                 "identical_to_original_comparison": same},
            "AC-7A": {"pass": ok7, "order_changed": len(order), "best_changed": len(best)},
            "AC-9A": {"pass": ok9, "lead_changed": len(lead),
                      "composition": dict(Counter(f"{v['base']} -> {v['new']}" for v in lead.values()))},
            "failed_other_than_AC-7_AC-9": others,
            "passed_with_amendment": ok7 and ok9 and not others and same}


def p6() -> dict:
    _pinned()
    am = json.loads(AMENDMENT.read_text(encoding="utf-8"))
    orig = _load(f"p6_comparison_{P6_RUN}.json")
    base = c5.p6(P6_RUN)
    same = base["results"] == orig["results"] and base["failed"] == orig["failed"]
    delta = base["results"]["AC-13 first_reason delta"]["detail"]["delta"]
    ok = delta == am["amended"]["AC-13A"]["delta"]
    others = [n for n in base["failed"] if n != "AC-13 first_reason delta"]
    return {"p6": P6_RUN, "amendment_sha256": cr.sha256(AMENDMENT), "code_sha256": cr.sha256(Path(__file__)),
            "as_preregistered": {"results": base["results"], "failed": base["failed"],
                                 "identical_to_original_comparison": same},
            "AC-13A": {"pass": ok, "delta": delta, "expected": am["amended"]["AC-13A"]["delta"]},
            "retained": {k: base["results"][k]["pass"] for k in base["results"] if k != "AC-13 first_reason delta"},
            "failed_other_than_first_reason": others, "passed_with_amendment": ok and not others and same}


# ---- eng-0.3 zero-condition behaviour ---------------------------------------------------------------------------------

def _zero_key(v: dict, k: str, pending: int, declared0_failed: int) -> tuple:
    """eng-0.3's key 4, with the failed component for declared = 0 set to `declared0_failed`: 0 is the rule as
    specified (26_ §5.3); 1 is the alternative that ties "no conditions" with "0 of d", as eng-0.2 does."""
    key = c5.rank_key(v, k, "D", pending)
    m, d, _ = c5.counts(v["conditions"])
    if d:
        return key
    return key[:5] + (key[5] + declared0_failed,) + key[6:]


def zero() -> dict:
    _pinned()
    pre = _load("preregistered.json")
    pending = {tuple(x.split(" @ ")) for x in pre["expected"]["AC-3 pending"]}
    out = {}
    for label, path, pend in (("sr-0.4 base, nothing pending", c5.RESEARCH / c5.BASE_RUN / "ledger.jsonl", set()),
                              ("sr-0.5 run, as recorded", c5.RESEARCH / RUN / "ledger.jsonl", pending)):
        kinds, changed, pairs, tops = Counter(), [], Counter(), 0
        for a in c5.walk(path):
            if not a["ranked"]:
                continue
            t = a["t"]
            pe = {k: int((k, t) in pend) for k in a["ranked"]}
            for k, v in a["views"].items():
                if not c5.counts(v["conditions"])[1]:
                    kinds[f"{json.loads(k)[0]} | {a['phase'][k]} | {v['stage']} | {a['reason'][k]}"] += 1
            spec = sorted(a["ranked"], key=lambda k: (_zero_key(a["views"][k], k, pe[k], 0), a["ranked"].index(k)))
            assert spec == a["ranked"] or label.startswith("sr-0.4"), ("the recorded order is not eng-0.3's", t)
            alt = sorted(a["ranked"], key=lambda k: (_zero_key(a["views"][k], k, pe[k], 1), a["ranked"].index(k)))
            if label.startswith("sr-0.4"):
                spec = sorted(a["ranked"], key=lambda k: (_zero_key(a["views"][k], k, 0, 0), a["ranked"].index(k)))
                alt = a["ranked"]  # eng-0.2, as recorded
            if spec != alt:
                changed.append(t)
                tops += spec[0] != alt[0]
                for i, k in enumerate(spec):
                    if alt.index(k) > i:
                        pairs[f"{k} over {alt[i]}"] += 1
        out[label] = {"candidate_instants_without_declared_conditions": dict(kinds),
                      "instants_where_the_rule_changes_the_order": changed, "count": len(changed),
                      "top_candidate_changes": tops, "pairs": dict(pairs)}
    return {"question": "eng-0.3 key 4 is (0, 0) when declared = 0 (26_ §5.3). With nothing pending, eng-0.2 ties "
                        "'no conditions' with '0 of d'; eng-0.3 ranks 'no conditions' first. Where does that change "
                        "an order in the recorded runs?",
            "method": "re-rank every recorded assessment from its recorded rank inputs: (a) the sr-0.4 base under the "
                      "eng-0.3 key with nothing pending vs its recorded eng-0.2 order; (b) the sr-0.5 run under the "
                      "eng-0.3 key as specified (which must reproduce the recorded order) vs the alternative that "
                      "gives 'no conditions' the failed share of '0 of d'. Ties keep the recorded order.",
            "results": out, "code_sha256": cr.sha256(Path(__file__))}


def _write(out: Path, rep: dict) -> None:
    if out.exists():
        raise SystemExit(f"{out.name} exists; it is never rewritten")
    out.write_text(json.dumps(rep, indent=1, sort_keys=True), encoding="utf-8", newline="\n")
    print(out, cr.sha256(out))


def main(argv):
    if argv[0] == "amend":
        _write(AMENDMENT, amend())
    elif argv[0] == "recheck":
        rep = recheck(*argv[1:4])
        print(json.dumps({k: rep[k] for k in ("AC-7A", "AC-9A", "failed_other_than_AC-7_AC-9", "passed_with_amendment")}))
        _write(OUT / f"comparison_amended_{RUN}.json", rep)
    elif argv[0] == "p6":
        rep = p6()
        print(json.dumps({k: rep[k] for k in ("AC-13A", "failed_other_than_first_reason", "passed_with_amendment")}))
        _write(OUT / f"p6_comparison_amended_{P6_RUN}.json", rep)
    elif argv[0] == "zero":
        rep = zero()
        print(json.dumps({k: {x: y for x, y in v.items() if x != "instants_where_the_rule_changes_the_order"}
                          for k, v in rep["results"].items()}, indent=1))
        _write(OUT / "zero_condition_report.json", rep)
    else:
        raise SystemExit(f"unknown command {argv[0]!r}")


if __name__ == "__main__":
    main(sys.argv[1:])
