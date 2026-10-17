"""PO-5: the 38 top-candidate changes under D listed by class, with each candidate's outcome; and the status-quo
instants where a less-advanced sr phase already leads a more-advanced one (what phase-first would change today)."""
import json, sys
from collections import Counter, defaultdict
LEDGER, R2 = sys.argv[1:3]
r2 = json.load(open(R2))
end, setup, phase, cand = {}, set(), {}, {}
sq = []  # status quo: best sr in an earlier DEVELOPING phase than another same-state sr candidate ranked below
ORD = {"context_confirmed": 0, "htf_confirmed": 1, "ltf_break": 2}
for line in open(LEDGER, encoding="utf-8"):
    r = json.loads(line); ty = r["type"]
    if ty == "candidate":
        c = r["candidate"]; cand[c["id"]] = c; phase[c["id"]] = c["phase"]
    elif ty == "transition":
        phase[r["candidate"]] = r["to"][1]
        if r["to"][0] == "ACTIONABLE": setup.add(r["candidate"])
        if r["to"][0] in ("INVALIDATED", "EXPIRED", "CLOSED", "WITHDRAWN"): end[r["candidate"]] = [r["t"], r["to"][0], r["reason"]]
    elif ty == "assessment" and r["rank_keys"]:
        b = r["ranked"][0]; vb = r["rank_keys"][0]
        if cand[b]["module_id"] == "sweep_reclaim" and phase[b] in ORD:
            for v in r["rank_keys"][1:]:
                i = v["id"]
                if cand[i]["module_id"] == "sweep_reclaim" and v["stage"] == vb["stage"] and phase.get(i) in ORD \
                        and ORD[phase[i]] > ORD[phase[b]]:
                    sq.append([r["t"], b, phase[b], vb["conditions"], vb["blocking_against"], i, phase[i], v["conditions"],
                               v["blocking_against"], r["decision"], r["reasons"][:1]])
                    break
out = lambda i: {"end": end.get(i), "reached_setup": i in setup}  # noqa: E731
cls = defaultdict(list)
for x in r2["overtakes_D"]:
    k = "cross_phase" if not x["same_phase"] else ("countertrend_needs_sweep" if x["new_best"]["reason"] == "sr.COUNTERTREND_NEEDS_SWEEP" else "same_phase_ema")
    cls[k].append(x)
for k in ("countertrend_needs_sweep", "cross_phase"):
    print(f"== {k}: {len(cls[k])}")
    for x in cls[k]:
        n, o = x["new_best"], x["old_best"]
        print(f"  {x['t']} {x['decision']} lead {x['lead'][0]} -> {x['lead'][1]} | kept under phase-first: {x['kept_under_phase_first']}")
        print(f"    new best {n['id']} {n['direction']} {n['anchors']} {n['phase']} {n['conditions']} {n['reason']} pending={n['pending']} outcome {out(n['id'])}")
        print(f"    was best {o['id']} {o['direction']} {o['anchors']} {o['phase']} {o['conditions']} {o['reason']} pending={o['pending']} outcome {out(o['id'])}")
x28 = cls["same_phase_ema"]
print(f"== same_phase_ema: {len(x28)}; days", dict(Counter(x['t'][:10] for x in x28)))
print("   same direction:", Counter(x["same_direction"] for x in x28), "| kept under phase-first:", Counter(x["kept_under_phase_first"] for x in x28))
print("   new-best reached SETUP:", sum(out(x['new_best']['id'])['reached_setup'] for x in x28), "| old-best reached SETUP:", sum(out(x['old_best']['id'])['reached_setup'] for x in x28))
print("   distinct pairs:", len({(x['new_best']['id'], x['old_best']['id']) for x in x28}))
print("== status quo (eng-0.2, no pending change): sr best in an earlier phase than a same-state sr candidate below it:", len(sq))
for row in sq: print("  ", row)
