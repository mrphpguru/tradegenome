"""sr-0.2 → sr-0.4 cross-version comparison (13_… §20; CTO decision 2026-10-17: D1 as sr-0.3, D2 option (b)).

    python -I -c "import runpy,sys; sys.argv=['x','prereg']; runpy.run_module('bots.tradegenome_sentinel.research.compare_runs_sr04', run_name='__main__')"
    python -I -c "import runpy,sys; sys.argv=['x','compare','p4_<new>','p4_<repeat>']; runpy.run_module(...)"

`prereg` fixes every expected outcome before the sr-0.4 replay exists, into a write-once `preregistered.json`:
- sr-0.4 ranks a POI group once, at its seed instant. sr-0.2 seeded every development group at that instant with the
  same rank, so each multi-member group must give exactly one candidate whose primary is sr-0.2's first candidate's
  primary and whose lifecycle equals that candidate's; sr-0.2's two re-rank duplicates must not exist.
- D1 is sr-0.3's (§19.1), so the D1 candidates end as sr-0.3's R-5 and only they and their C4 partners may differ.
- Known in advance from sr-0.3 (not amended after this run): the A2 evidence form, the absorption split and the
  evidence-only allowance for candidates whose evidence links the D2 members.
`compare` checks the run against it and never edits it. It reuses compare_runs' readers unchanged. Files only.
"""
from __future__ import annotations

import json
import sys
from pathlib import Path

from bots.tradegenome_sentinel.research import compare_runs as cr

RESEARCH = cr.RESEARCH
OUT = RESEARCH / "sr04_validation"
OLD_RUN, OLD_SHA = cr.OLD_RUN, cr.OLD_SHA
SR03_RUN = "p4_e09d8d6df46b"
SR03_SHA = "24201c8b1862ac93aca0f5c37a05047a5719977c9167a3994ae2dcca548101bd"
SR03_PREREG = RESEARCH / "sr03_validation/preregistered.json"
SR03_PREREG_SHA = "6d1c5f5839f5bcd9d88da2e6028cd1b8af2be5cb827a5fea215c80ed810bdc0b"
A2_KEY = '["sweep_reclaim", "long", "poi", "2026-02-18T18:33:00+00:00", ["75fd70610031b87b"]]'
DUPLICATES = {"2026-05-04T10:15:00+00:00", "2026-05-11T13:21:00+00:00"}  # sr-0.2's re-rank seeds (D2)


def _groups(run: cr.Run) -> dict:
    """Multi-member sr POI groups: natural-key members -> candidates in seed order."""
    out: dict[tuple, list] = {}
    for cid, c in run.cands.items():
        if c["module_id"] == "sweep_reclaim" and c["phase"] == "context_confirmed" and c["secondary_anchors"]:
            out.setdefault((c["direction"], tuple(sorted(c["anchors"] + c["secondary_anchors"]))), []).append(cid)
    return {k: sorted(v, key=lambda x: run.cands[x]["detected_at"]) for k, v in out.items()}


def prereg() -> dict:
    assert cr.sha256(RESEARCH / OLD_RUN / "ledger.jsonl") == OLD_SHA
    assert cr.sha256(SR03_PREREG) == SR03_PREREG_SHA
    old = cr.Run(RESEARCH / OLD_RUN)
    p3 = json.loads(SR03_PREREG.read_text(encoding="utf-8"))
    groups = {}
    for (direction, members), cids in sorted(_groups(old).items()):
        first = cids[0]
        c = old.cands[first]
        groups[json.dumps([direction, list(members)])] = {
            "detected_at": c["detected_at"], "primary": c["anchors"][0], "key": json.dumps(old.key[first]),
            "sr02_candidates": len(cids), "lifecycle": cr.lifecycle(old.recs[first])}
    dup_keys = sorted(json.dumps(k) for cid, k in old.key.items()
                      if old.cands[cid]["detected_at"] in DUPLICATES and k[2:3] == ("poi",))
    return {
        "status": "pre-registered before the sr-0.4 replay; compare never edits this file",
        "old_run": OLD_RUN, "old_ledger_sha256": OLD_SHA, "sr03_preregistered_sha256": SR03_PREREG_SHA,
        "assertions": {
            "S4-1": "two sr-0.4 replays give byte-identical ledgers",
            "S4-2": "40412 instants, module_defects 0, module_unevaluable_instants 0",
            "S4-3": "the SETUP set (natural key, instant, entry_ref, stop, targets, entry_zone) equals sr-0.2's 45",
            "S4-4": "each multi-member POI group: exactly one candidate, primary = sr-0.2's first candidate's primary, "
                    "lifecycle identical to it (seed, transitions, stays, levels, holds)",
            "S4-5": "only sr-0.2's two re-rank duplicates are unmatched; lifecycle differences only for D1 candidates and "
                    "their C4 partners; evidence-only differences only for those, the D2-linked set and A2",
            "S4-6": "decision class equal at every instant; ranked tie classes and leading reasons equal outside the "
                    "allowed set",
            "S4-7": "each D1 candidate ends at sr-0.3's expected (instant, phase, code)",
            "S4-8": "46 confluence absorptions, split 26 / 15 / 5",
            "S4-9": "against the sr-0.3 run: lifecycle differences only in the POI groups whose primary sr-0.3 changed "
                    "(and sr-0.2's duplicates); decision class equal at every instant"},
        "expected": {"instants": p3["expected"]["instants"], "setups": p3["expected"]["setups"],
                     "d1": p3["expected"]["d1"], "absorptions": p3["expected"]["absorptions"], "groups": groups},
        "allowed": {"d1": p3["allowed"]["d1"], "d1_partners": p3["allowed"]["d1_partners"],
                    "duplicates": dup_keys, "linked_evidence_only": p3["allowed"]["poi_group_linked_evidence_only"],
                    "a2": A2_KEY},
    }


def compare(new_run: str, repeat_run: str | None) -> dict:
    pre_path = OUT / "preregistered.json"
    pre = json.loads(pre_path.read_text(encoding="utf-8"))
    old, new = cr.Run(RESEARCH / OLD_RUN), cr.Run(RESEARCH / new_run)
    assert cr.sha256(old.path) == OLD_SHA
    summary = json.loads((RESEARCH / new_run / "summary.json").read_text(encoding="utf-8"))
    res, fail = {}, []

    def check(name, ok, detail=None):
        res[name] = {"pass": bool(ok), "detail": detail}
        if not ok:
            fail.append(name)

    if repeat_run is not None:
        a, b = cr.sha256(new.path), cr.sha256(RESEARCH / repeat_run / "ledger.jsonl")
        check("S4-1", a == b, {"ledger": a, "repeat": b})
    check("S4-2", summary["instants"] == pre["expected"]["instants"] and summary["module_defects"] == 0
          and summary["module_unevaluable_instants"] == 0,
          {k: summary[k] for k in ("instants", "module_defects", "module_unevaluable_instants")})
    s_old, s_new = pre["expected"]["setups"], cr.setups(new)
    check("S4-3", s_old == s_new, {"old": len(s_old), "new": len(s_new),
                                   "only_old": sorted(set(s_old) - set(s_new)), "only_new": sorted(set(s_new) - set(s_old)),
                                   "differ": sorted(k for k in set(s_old) & set(s_new) if s_old[k] != s_new[k])})
    ng = _groups(new)
    g_res = {}
    for gk, exp in pre["expected"]["groups"].items():
        direction, members = json.loads(gk)
        cids = ng.get((direction, tuple(members)), [])
        got = [{"primary": new.cands[c]["anchors"][0], "detected_at": new.cands[c]["detected_at"],
                "end": [new.recs[c][-1]["t"], new.recs[c][-1].get("reason")]} for c in cids]
        ok = len(cids) == 1 and got[0]["primary"] == exp["primary"] and got[0]["detected_at"] == exp["detected_at"] \
            and json.loads(json.dumps(cr.lifecycle(new.recs[cids[0]]))) == exp["lifecycle"]
        g_res[gk] = {"expected_primary": exp["primary"], "sr02_candidates": exp["sr02_candidates"], "got": got, "pass": ok}
    check("S4-4", all(v["pass"] for v in g_res.values()), g_res)
    al = pre["allowed"]
    life_ok = set(al["d1"]) | set(al["d1_partners"])
    ev_ok = life_ok | set(al["linked_evidence_only"])
    life_diff, ev_diff, missing, a2 = [], [], [], []
    for k in sorted(set(map(json.dumps, old.by_key)) | set(map(json.dumps, new.by_key))):
        kt = cr._k(k)
        a, b = old.by_key.get(kt), new.by_key.get(kt)
        if a is None or b is None:
            missing.append([k, "old" if a else "new"])
            continue
        if cr.lifecycle(old.recs[a]) != cr.lifecycle(new.recs[b]):
            life_diff.append(k)
        elif cr.evidence(old.recs[a]) != cr.evidence(new.recs[b]):
            if k == al["a2"] and cr.evidence_a2(old.recs[a], new.recs[b]):
                a2.append(k)
            else:
                ev_diff.append(k)
    bad_missing = [m for m in missing if not (m[1] == "old" and m[0] in al["duplicates"])]
    bad_life = [k for k in life_diff if k not in life_ok]
    bad_ev = [k for k in ev_diff if k not in ev_ok]
    check("S4-5", not (bad_missing or bad_life or bad_ev) and sorted(m[0] for m in missing) == al["duplicates"], {
        "unmatched": missing, "unmatched_outside_allowed": bad_missing,
        "lifecycle_differences": {"total": len(life_diff), "keys": life_diff, "outside_allowed": bad_life},
        "evidence_only_differences": {"total": len(ev_diff), "keys": ev_diff, "outside_allowed": bad_ev},
        "a2_applied_to": a2})
    allowed = life_ok | set(al["duplicates"])
    dec, rank, reason = [], [], []
    for t, ao in old.assess.items():
        an = new.assess.get(t)
        if an is None or ao["decision"] != an["decision"]:
            dec.append(t)
            continue
        co, cn = cr.tie_classes(old, ao), cr.tie_classes(new, an)
        if co != cn and not cr._within_allowed(co, cn, allowed):
            rank.append(t)
        touches = any(k in allowed for c in co[:1] + cn[:1] for k in c)
        if not touches and cr.top_reasons(old, ao, t) != cr.top_reasons(new, an, t):
            reason.append(t)
    check("S4-6", not (dec or rank or reason) and len(new.assess) == len(old.assess),
          {"instants": len(new.assess), "decision_differences": dec[:50], "rank_differences_outside_allowed": rank[:50],
           "leading_reason_differences_outside_allowed": reason[:50]})
    d1 = []
    for x in pre["expected"]["d1"]:
        cid = new.by_key.get(cr._k(json.dumps(x["key"])))
        last = new.recs[cid][-1] if cid else None
        got = None if last is None or last["type"] != "transition" else [last["t"], last["from"][1], last["reason"]]
        d1.append({"key": x["key"], "expected": x["expected_end"], "got": got, "pass": got == x["expected_end"]})
    check("S4-7", all(r["pass"] for r in d1), d1)
    from bots.tradegenome_sentinel.research import o2_scratch as o2
    cases = o2.classify(o2.load(new.path))
    split = {k: sum(c["class"] == k for c in cases) for k in ("open", "ended_earlier_instant", "ended_same_instant")}
    exp = pre["expected"]["absorptions"]
    check("S4-8", len(cases) == exp["total"] and all(split[k] == exp[k] for k in split), {"total": len(cases), **split})
    s3 = cr.Run(RESEARCH / SR03_RUN)
    assert cr.sha256(s3.path) == SR03_SHA
    changed = {gk for gk, v in g_res.items()
               if [c for c in _groups(s3).get((json.loads(gk)[0], tuple(json.loads(gk)[1])), [])
                   if s3.cands[c]["anchors"][0] != v["expected_primary"]]}
    group_keys = {json.dumps(new.key[c]) for (d, m), cs in ng.items() if json.dumps([d, list(m)]) in changed for c in cs}
    diff3 = []
    for k in sorted(set(map(json.dumps, s3.by_key)) | set(map(json.dumps, new.by_key))):
        kt = cr._k(k)
        a, b = s3.by_key.get(kt), new.by_key.get(kt)
        if a is None or b is None or cr.lifecycle(s3.recs[a]) != cr.lifecycle(new.recs[b]):
            diff3.append(k)
    dec3 = [t for t, a3 in s3.assess.items() if new.assess.get(t, {}).get("decision") != a3["decision"]]
    check("S4-9", set(diff3) <= group_keys and not dec3, {
        "groups_whose_primary_sr03_changed": sorted(changed), "lifecycle_differences": diff3,
        "outside_those_groups": sorted(set(diff3) - group_keys), "decision_differences": dec3[:50]})
    return {"new_run": new_run, "repeat_run": repeat_run, "new_ledger_sha256": cr.sha256(new.path),
            "preregistered_sha256": cr.sha256(pre_path), "code_sha256": cr.sha256(Path(__file__)),
            "results": res, "failed": fail, "passed": not fail}


def main(argv):
    OUT.mkdir(parents=True, exist_ok=True)
    if argv[0] == "prereg":
        path = OUT / "preregistered.json"
        if path.exists():
            raise SystemExit("preregistered.json exists; it is never rewritten")
        path.write_text(json.dumps(prereg(), indent=1, sort_keys=True), encoding="utf-8")
        print(path, cr.sha256(path))
        return
    if argv[0] == "compare":
        out = OUT / f"comparison_{argv[1]}.json"
        if out.exists():
            raise SystemExit(f"{out.name} exists")
        rep = compare(argv[1], argv[2] if len(argv) > 2 else None)
        out.write_text(json.dumps(rep, indent=1, sort_keys=True), encoding="utf-8")
        print(json.dumps({"passed": rep["passed"], "failed": rep["failed"]}), "->", out)
        return
    raise SystemExit(f"unknown command {argv[0]!r}")


if __name__ == "__main__":
    main(sys.argv[1:])
