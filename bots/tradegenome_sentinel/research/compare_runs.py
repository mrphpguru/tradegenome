"""sr-0.2 → sr-0.3 cross-version comparison (21_SR_0_3_FIX_PLAN.md §5, decision-package contract C-1 … C-6).

    python -I -c "import runpy,sys; sys.argv=['x','prereg']; runpy.run_module('bots.tradegenome_sentinel.research.compare_runs', run_name='__main__')"
    python -I -c "import runpy,sys; sys.argv=['x','compare','p4_<new>']; runpy.run_module(...)"

`prereg` fixes every expected outcome and the allowed-difference sets from the sr-0.2 ledger and the ST-3 oracle report
**before** the sr-0.3 replay exists, into a write-once `preregistered.json`. `compare` checks the new run against it
and never edits it. Files only; nothing is changed in either ledger.
"""
from __future__ import annotations

import hashlib
import json
import sys
from bisect import bisect_right
from collections import defaultdict
from pathlib import Path

REPO = Path(__file__).resolve().parents[3]
RESEARCH = REPO / "storage/bot-sentinel/research"
OUT = RESEARCH / "sr03_validation"
OLD_RUN = "p4_fbb36b5102a1"
OLD_SHA = "232fc39cc2733df3f282a626802f0eb2d80be84d2a7e64572496760eb17f4345"
ORACLE_REPORT = RESEARCH / "oracle_st3_bt3/report.json"
ORACLE_SHA = "2d3754c68b1ddd78743192d0e3587d4d66aac9b9e63d810386ad00fdc2998075"
NEW_EVIDENCE = {"sr.reported_poi", "sr.window_over"}  # record-only items sr-0.3 adds (13_… §19.4, §19.5)
D1_CODE = {"context_confirmed": "sr.CONFIRMATION_EXPIRED", "htf_confirmed": "sr.SETUP_EXPIRED"}
D2_GROUPS = {  # 13_… §19.4: the four development POI groups whose primary the time-invariant key changes
    "2026-04-23": "06e2532f07e49826", "2026-05-04": "2ce9d259cf03b929", "2026-05-11": "ae0fb2a2d0183d7b",
    "2026-06-04": "ce3c616a8df11904"}


def sha256(p: Path) -> str:
    return hashlib.sha256(p.read_bytes()).hexdigest()


# ---- ledger reading -------------------------------------------------------------------------------------------

class Run:
    def __init__(self, run_dir: Path):
        self.path = run_dir / "ledger.jsonl"
        self.cands, self.recs, self.assess, self.refused = {}, defaultdict(list), {}, []
        for line in self.path.read_text(encoding="utf-8").splitlines():
            r = json.loads(line)
            t = r["type"]
            if t == "candidate":
                self.cands[r["candidate"]["id"]] = r["candidate"]
                self.recs[r["candidate"]["id"]].append(r)
            elif t in ("transition", "stay", "held"):
                self.recs[r["candidate"]].append(r)
            elif t == "assessment":
                self.assess[r["t"]] = r
            elif t == "seed_refused":
                self.refused.append(r)
        self.key = {cid: natural_key(c) for cid, c in self.cands.items()}
        self.by_key = {}
        for cid, k in self.key.items():
            assert k not in self.by_key, ("duplicate natural key", k)
            self.by_key[k] = cid
        self._reason = {cid: [(r["t"], reason_of(r)) for r in rs if reason_of(r)] for cid, rs in self.recs.items()}

    def reason_at(self, cid: str, t: str) -> str | None:
        rs = self._reason[cid]
        i = bisect_right([x for x, _ in rs], t) - 1
        return rs[i][1] if i >= 0 else None


def natural_key(c: dict) -> tuple:
    """C-1: sweep and bo candidates by (module, direction, primary fact); sr POI candidates by their group (direction,
    seed instant, members), because their primary may legitimately differ between versions."""
    if c["module_id"] == "sweep_reclaim" and c["phase"] == "context_confirmed":
        return (c["module_id"], c["direction"], "poi", c["detected_at"],
                tuple(sorted(c["anchors"] + c["secondary_anchors"])))
    return (c["module_id"], c["direction"], c["anchors"][0])


def reason_of(r: dict) -> str | None:
    if r["type"] == "candidate":
        return r["reason"]
    if r["type"] == "held":
        return r["code"]
    return r.get("reason") or None


def lifecycle(rs: list) -> list:
    """Every record of a candidate without evidence and ids: the state machine, reasons, levels and holds."""
    out = []
    for r in rs:
        if r["type"] == "candidate":
            c = r["candidate"]
            out.append(("seed", r["t"], c["state"], c["phase"], r["reason"]))
        elif r["type"] == "transition":
            out.append(("transition", r["t"], tuple(r["from"]), tuple(r["to"]), r["reason"], _levels(r.get("levels"))))
        elif r["type"] == "stay":
            out.append(("stay", r["t"], r["state"], r["phase"], r["reason"], r.get("engine_reason"),
                        _levels(r.get("levels"))))
        else:
            out.append(("held", r["t"], r["proposal"]["to_phase"]))
    return out


def _levels(lv):
    return None if lv is None else json.dumps(lv, sort_keys=True)


def evidence(rs: list) -> list:
    out = []
    for r in rs:
        ev = r.get("evidence") or (r.get("proposal") or {}).get("evidence") or []
        out.append([json.dumps(e, sort_keys=True) for e in ev if e["code"] not in NEW_EVIDENCE])
    return out


def setups(run: Run) -> dict:
    out = {}
    for cid, rs in run.recs.items():
        for r in rs:
            if r["type"] == "transition" and r["to"][0] == "ACTIONABLE":
                lv = r["levels"]
                out[json.dumps(run.key[cid])] = {"t": r["t"], "entry_ref": lv["entry_ref"], "stop": lv["stop"],
                                                 "targets": [x["price"] for x in lv["targets"]],
                                                 "entry_zone": lv["entry_zone"]}
    return out


# ---- pre-registration -----------------------------------------------------------------------------------------

def prereg() -> dict:
    old_dir = RESEARCH / OLD_RUN
    assert sha256(old_dir / "ledger.jsonl") == OLD_SHA and sha256(ORACLE_REPORT) == ORACLE_SHA
    old = Run(old_dir)
    oracle = json.loads(ORACLE_REPORT.read_text(encoding="utf-8"))
    d1 = []
    for x in oracle["d1_candidates"]:
        cid = x["ledger_id"]
        assert cid in old.cands and old.cands[cid]["anchors"][0] == x["candidate"][2], x
        x = {**x, "candidate": list(old.key[cid])}
        phase = next(r for r in reversed(old.recs[cid]) if r["t"] < x["first"] and r["type"] in
                     ("candidate", "transition", "stay"))
        ph = phase["candidate"]["phase"] if phase["type"] == "candidate" else (
            phase["to"][1] if phase["type"] == "transition" else phase["phase"])
        end = max(r["t"] for r in old.recs[cid])
        d1.append({"key": list(x["candidate"]), "expected_end": [x["first"], ph, D1_CODE[ph]], "old_end": end})
    # C-6(b): sr candidates of the other direction open at phase >= context_confirmed while a D1 candidate was held
    partners = set()
    for x in d1:
        lo, hi = x["expected_end"][0], x["old_end"]
        for cid, c in old.cands.items():
            if c["module_id"] != "sweep_reclaim" or c["direction"] == x["key"][1]:
                continue
            times = [r["t"] for r in old.recs[cid]]
            phases_ok = any((r["type"] == "transition" and r["to"][1] != "take") or
                            (r["type"] == "candidate" and r["candidate"]["phase"] != "take") for r in old.recs[cid])
            if phases_ok and min(times) <= hi and max(times) >= lo:
                partners.add(json.dumps(old.key[cid]))
    # C-6(c): the four POI groups, and candidates whose confluence partners name a member (evidence only)
    groups, members = [], set()
    for day, primary in D2_GROUPS.items():
        ks = [k for k in old.by_key if k[2] == "poi" and k[3].startswith(day) and primary in k[4]]
        assert len(ks) >= 1, day
        for k in ks:
            groups.append(json.dumps(k))
            members.update(k[4])
    linked = set()
    for cid, rs in old.recs.items():
        for r in rs:
            for e in (r.get("evidence") or []):
                if e["code"] in ("sr.absorbed_into", "sr.confluence", "for.poi_confluence") and \
                        members.intersection(e.get("fact_ids") or ()):
                    linked.add(json.dumps(old.key[cid]))
    body = {
        "status": "pre-registered before the sr-0.3 replay; compare never edits this file",
        "old_run": OLD_RUN, "old_ledger_sha256": OLD_SHA, "oracle_report_sha256": ORACLE_SHA,
        "assertions": {
            "R-1": "two sr-0.3 replays give byte-identical ledgers",
            "R-2": "40412 instants, module_defects 0, module_unevaluable_instants 0",
            "R-3": "the SETUP set (natural key, instant, entry_ref, stop, targets, entry_zone) equals sr-0.2's 45",
            "R-4": "C-2 decision class equal at every instant; C-3 ranked tie classes equal; C-4 leading-reason set "
                   "and best tie class equal; C-5 evidence equal except sr.reported_poi / sr.window_over and "
                   "candidate-id items; C-6 every other difference inside the pre-registered sets",
            "R-5": "each D1 candidate ends at its expected (instant, phase, code)",
            "R-6": "one candidate per D2 group with the static primary, ending as listed",
            "R-7": "46 confluence absorptions, split 26 / 15 / 5",
        },
        "expected": {
            "instants": 40412, "setups": setups(old), "d1": d1,
            "d2": {"2026-05-04": ["2ce9d259cf03b929", "2026-05-04T10:15:00+00:00", "sr.CONTEXT_INVALIDATED"],
                   "2026-05-11": ["ae0fb2a2d0183d7b", "2026-05-11T13:21:00+00:00", "sr.CONTEXT_INVALIDATED"]},
            "absorptions": {"total": 46, "open": 26, "ended_earlier_instant": 15, "ended_same_instant": 5},
        },
        "allowed": {"d1": [json.dumps(x["key"]) for x in d1], "d1_partners": sorted(partners),
                    "poi_groups": sorted(groups), "poi_group_linked_evidence_only": sorted(linked)},
    }
    return body


# ---- comparison -----------------------------------------------------------------------------------------------

def compare(new_run: str, addendum: Path | None = None) -> dict:
    pre_path = OUT / "preregistered.json"
    pre = json.loads(pre_path.read_text(encoding="utf-8"))
    add, a2_key = None, None
    if addendum is not None:  # owner-approved expectation amendments; the original file is never edited
        add = json.loads(addendum.read_text(encoding="utf-8"))
        assert add["amends"]["sha256"] == sha256(pre_path), "the addendum names another pre-registration"
        for a in add["amendments"]:
            if a["id"] == "A1":
                assert pre["expected"]["d2"][a["group"]] == a["was"]
                pre["expected"]["d2"][a["group"]] = a["now"]
            elif a["id"] == "A2":
                a2_key = json.dumps(a["candidate_key"])
            else:
                raise ValueError(a["id"])
    old, new = Run(RESEARCH / OLD_RUN), Run(RESEARCH / new_run)
    assert sha256(old.path) == OLD_SHA
    summary = json.loads((RESEARCH / new_run / "summary.json").read_text(encoding="utf-8"))
    res, fail = {}, []

    def check(name, ok, detail=None):
        res[name] = {"pass": bool(ok), "detail": detail}
        if not ok:
            fail.append(name)

    check("R-2", summary["instants"] == pre["expected"]["instants"] and summary["module_defects"] == 0
          and summary["module_unevaluable_instants"] == 0,
          {k: summary[k] for k in ("instants", "module_defects", "module_unevaluable_instants")})
    s_old, s_new = pre["expected"]["setups"], setups(new)
    check("R-3", s_old == s_new, {"old": len(s_old), "new": len(s_new),
                                  "only_old": sorted(set(s_old) - set(s_new)), "only_new": sorted(set(s_new) - set(s_old)),
                                  "differ": sorted(k for k in set(s_old) & set(s_new) if s_old[k] != s_new[k])})
    allowed = set(pre["allowed"]["d1"]) | set(pre["allowed"]["d1_partners"]) | set(pre["allowed"]["poi_groups"])
    ev_only = set(pre["allowed"]["poi_group_linked_evidence_only"])
    life_diff, ev_diff, missing, a2_applied = [], [], [], []
    for k in sorted(set(map(json.dumps, old.by_key)) | set(map(json.dumps, new.by_key))):
        kt = _k(k)
        a, b = old.by_key.get(kt), new.by_key.get(kt)
        if a is None or b is None:
            missing.append([k, "old" if a else "new" if b else "?"])
            continue
        if lifecycle(old.recs[a]) != lifecycle(new.recs[b]):
            life_diff.append(k)
        elif evidence(old.recs[a]) != evidence(new.recs[b]):
            if k == a2_key and evidence_a2(old.recs[a], new.recs[b]):
                a2_applied.append(k)
            else:
                ev_diff.append(k)
    unexplained_life = [k for k in life_diff if k not in allowed]
    unexplained_ev = [k for k in ev_diff if k not in allowed | ev_only]
    unexplained_missing = [m for m in missing if m[0] not in allowed]
    # C-2 … C-4 per instant
    dec_diff, rank_diff, reason_diff = [], [], []
    for t, ao in old.assess.items():
        an = new.assess.get(t)
        if an is None or ao["decision"] != an["decision"]:
            dec_diff.append(t)
            continue
        co, cn = tie_classes(old, ao), tie_classes(new, an)
        if co != cn and not _within_allowed(co, cn, allowed):
            rank_diff.append(t)
        touches_allowed = any(k in allowed for c in co[:1] + cn[:1] for k in c)
        if not touches_allowed and top_reasons(old, ao, t) != top_reasons(new, an, t):
            reason_diff.append(t)
    check("R-4", not (unexplained_life or unexplained_ev or unexplained_missing or dec_diff or rank_diff
                      or reason_diff), {
        "decision_differences": dec_diff[:50], "rank_differences_outside_allowed": rank_diff[:50],
        "leading_reason_differences_outside_allowed": reason_diff[:50],
        "lifecycle_differences": {"total": len(life_diff), "outside_allowed": unexplained_life},
        "evidence_only_differences": {"total": len(ev_diff), "outside_allowed": unexplained_ev},
        "unmatched_candidates": missing, "unmatched_outside_allowed": unexplained_missing,
        "addendum_A2_applied_to": a2_applied})
    d1_res = []
    for x in pre["expected"]["d1"]:
        cid = new.by_key.get(_k(json.dumps(x["key"])))
        last = new.recs[cid][-1] if cid else None
        got = None if last is None or last["type"] != "transition" else [last["t"], last["from"][1], last["reason"]]
        d1_res.append({"key": x["key"], "expected": x["expected_end"], "got": got, "pass": got == x["expected_end"]})
    check("R-5", all(r["pass"] for r in d1_res), d1_res)
    d2_res = {}
    for day, (primary, t_end, code) in pre["expected"]["d2"].items():
        cs = [cid for cid, c in new.cands.items() if c["module_id"] == "sweep_reclaim" and c["phase"] ==
              "context_confirmed" and c["detected_at"].startswith(day) and
              primary in c["anchors"] + c["secondary_anchors"]]
        ends = [[new.cands[c]["anchors"][0], new.recs[c][-1]["t"], new.recs[c][-1].get("reason")] for c in cs]
        d2_res[day] = {"candidates": ends, "pass": ends == [[primary, t_end, code]]}
    check("R-6", all(v["pass"] for v in d2_res.values()), d2_res)
    from bots.tradegenome_sentinel.research import o2_scratch as o2
    cases = o2.classify(o2.load(new.path))
    split = {k: sum(c["class"] == k for c in cases) for k in ("open", "ended_earlier_instant", "ended_same_instant")}
    exp = pre["expected"]["absorptions"]
    check("R-7", len(cases) == exp["total"] and all(split[k] == exp[k] for k in split), {"total": len(cases), **split})
    return {"new_run": new_run, "new_ledger_sha256": sha256(new.path), "preregistered_sha256": sha256(pre_path),
            "addendum": None if addendum is None else {"file": addendum.name, "sha256": sha256(addendum)},
            "code_sha256": sha256(Path(__file__)), "results": res, "failed": fail, "passed": not fail}


def evidence_a2(old_rs: list, new_rs: list) -> bool:
    """Addendum A2: lifecycles are already identical here. The `sr.stage3` item may be absent only in records where
    sr-0.3's §19.1 expiry check fired (the record carries `sr.window_over`); every other item must be identical."""
    if len(old_rs) != len(new_rs):
        return False
    for o, n in zip(old_rs, new_rs):
        eo = [json.dumps(e, sort_keys=True) for e in (o.get("evidence") or []) if e["code"] not in NEW_EVIDENCE]
        en = [json.dumps(e, sort_keys=True) for e in (n.get("evidence") or []) if e["code"] not in NEW_EVIDENCE]
        if any(e["code"] == "sr.window_over" for e in (n.get("evidence") or [])) and n["type"] == "transition"                 and n["to"][0] == "EXPIRED" and o["type"] == "transition" and o["to"] == n["to"]                 and o["t"] == n["t"] and o["reason"] == n["reason"]:
            eo = [e for e in eo if json.loads(e)["code"] != "sr.stage3"]
        if eo != en:
            return False
    return True


def _poi_key(k):
    return (k[0], k[1], k[2], k[3], tuple(k[4]))


def tie_classes(run: Run, a: dict) -> list:
    """C-3: `ranked` as an ordered list of tie classes; candidates equal on every rank key except the id are one
    unordered class."""
    out, prev = [], None
    for rk in a["rank_keys"]:
        sig = tuple((k, rk[k]) for k in sorted(rk) if k != "id")
        key = json.dumps(run.key[rk["id"]])
        if sig == prev:
            out[-1].add(key)
        else:
            out.append({key})
            prev = sig
    return [sorted(c) for c in out]


def top_reasons(run: Run, a: dict, t: str) -> tuple:
    """C-4: the engine codes, then the set of the top tie class's own reasons."""
    classes = tie_classes(run, a)
    engine = tuple(r for r in a["reasons"] if not r.startswith(("sr.", "bo.", "RISK.")) and ":" not in r)
    if not classes:
        return engine, ()
    ids = {run.by_key[_k(k)] for k in classes[0]}
    return engine, tuple(sorted(run.reason_at(cid, t) or "" for cid in ids))


def _k(s):
    k = json.loads(s)
    return _poi_key(k) if len(k) == 5 else tuple(k)


def _within_allowed(co, cn, allowed) -> bool:
    """A ranking difference is explained only if it disappears once the allowed candidates are removed from both
    sides: the remaining candidates must form the same ordered tie classes."""
    strip = lambda cs: [c2 for c2 in ([k for k in c if k not in allowed] for c in cs) if c2]  # noqa: E731
    return strip(co) == strip(cn)


def proposed_verdicts(new_run: str) -> list[dict]:
    """S-7 / P5-1: a delegated verdict is *proposed* only for a SETUP candidate whose whole sr-0.3 lifecycle (seed,
    transitions, stays, levels, holds) equals its sr-0.2 counterpart, whose sr-0.2 verdict is `correct`. Proposals are
    written to the validation folder, never to reviews/: publishing them is the owner's decision."""
    old, new = Run(RESEARCH / OLD_RUN), Run(RESEARCH / new_run)
    reviews = REPO / "storage/bot-sentinel/reviews/candidates"
    out = []
    for k, rec in setups(new).items():
        kt = _k(k)
        a, b = old.by_key.get(kt), new.by_key.get(kt)
        verdict_file = reviews / f"{OLD_RUN}_{a}.json" if a else None
        prior = json.loads(verdict_file.read_text(encoding="utf-8")) if verdict_file and verdict_file.exists() else None
        same = a is not None and lifecycle(old.recs[a]) == lifecycle(new.recs[b])
        c = new.cands[b]
        entry = {"candidate_key": json.loads(k), "new_candidate_id": b, "old_candidate_id": a,
                 "lifecycle_identical": same, "old_verdict": prior and prior["verdict"],
                 "old_record": verdict_file.name if prior else None}
        if same and prior and prior["verdict"] == "correct":
            entry["proposed_record"] = {
                "kind": "candidate_review", "candidate_id": b, "module": f"{c['module_id']}@{c['module_version']}",
                "params_hash": c["params_hash"], "direction": c["direction"], "verdict": "correct",
                "notes": (f"PROPOSED delegated verdict (S-7), not published and not owner-accepted. Run {new_run}. "
                          f"Provenance: {verdict_file.name} ('correct'); this candidate's seed, transitions, stays, "
                          f"levels and holds are identical to its sr-0.2 counterpart {a}. Specification validation, "
                          "not a profitability judgement."),
                "ledger_run": new_run, "ledger_sha256": sha256(new.path), "setup": rec}
        else:
            entry["requires"] = "individual review (lifecycle differs or no correct prior verdict)"
        out.append(entry)
    return out


def main(argv):
    OUT.mkdir(parents=True, exist_ok=True)
    if argv[0] == "verdicts":
        out = OUT / f"proposed_p5_verdicts_{argv[1]}.json"
        if out.exists():
            raise SystemExit(f"{out.name} exists")
        rows = proposed_verdicts(argv[1])
        out.write_text(json.dumps(rows, indent=1, sort_keys=True), encoding="utf-8")
        print(len(rows), "SETUPs;", sum("proposed_record" in r for r in rows), "proposed;",
              sum("requires" in r for r in rows), "need individual review")
        return
    if argv[0] == "prereg":
        path = OUT / "preregistered.json"
        if path.exists():
            raise SystemExit("preregistered.json exists; it is never rewritten")
        path.write_text(json.dumps(prereg(), indent=1, sort_keys=True), encoding="utf-8")
        print(path, sha256(path))
    elif argv[0] == "compare":
        addendum = OUT / argv[2] if len(argv) > 2 else None
        out = OUT / (f"comparison_{argv[1]}.json" if addendum is None else
                     f"comparison_{argv[1]}_{addendum.stem.replace('preregistered_', '')}.json")
        if out.exists():
            raise SystemExit(f"{out.name} exists")
        rep = compare(argv[1], addendum)
        out.write_text(json.dumps(rep, indent=1, sort_keys=True), encoding="utf-8")
        print(json.dumps({k: v["pass"] for k, v in rep["results"].items()}), "passed" if rep["passed"] else "FAILED")


if __name__ == "__main__":
    main(sys.argv[1:])
