"""Scratch analysis round 2 (read-only): PO-1b, PO-4, PO-5 and the 265 / 526 / 249 reconciliation, by counterfactual
re-ranking of a recorded run. Every counterfactual is computed only after the reconstruction reproduces the engine's
recorded order, leading reason and decision; the script stops otherwise.

usage: python analyse2.py <ledger.jsonl> <stage-3 probe.json> <stage-4 probe.json> <oracle findings.jsonl> <out.json>
"""
import json
import sys
from collections import Counter, defaultdict
from decimal import Decimal
from fractions import Fraction

LEDGER, P3, P4, FINDINGS, OUT = sys.argv[1:6]
PROGRESS = ("DETECTED", "DEVELOPING", "AWAITING_CONFIRMATION", "ACTIONABLE")
NEW = "sr.STAGE3_PENDING"

pend3 = {(r["ledger_id"], r["t"]) for r in json.load(open(P3))["rows"] if r["pending"] and r["ledger_id"]}
s4rows = [r for r in json.load(open(P4))["rows"] if r["ledger_id"]]
nowin4 = {(r["ledger_id"], r["t"]): r for r in s4rows if r["no_window_bar"]}
unev, oracle_at = set(), defaultdict(Counter)
for line in open(FINDINGS, encoding="utf-8"):
    f = json.loads(line)
    if f["unit"] == "candidate_instant":
        k = (tuple(f["at"][0]), f["at"][1])
        oracle_at[k][f["verdict"]] += 1
        if f["verdict"] == "UNEVALUABLE":
            unev.add(k)

phase_lists = {}


def mf(c):
    return (0, 0) if not c else tuple(int(x) for x in c.split(" of "))


def phase_ord(mod, ph):
    lst = phase_lists[mod]
    st = dict(lst)[ph]
    return [p for p, s in lst if s == st].index(ph)


def key(v, alt, pend, phase_first=False, ph=None):
    """alt: A status quo, D three-valued; `pend` = number of PENDING conditions of this candidate at this instant."""
    st = PROGRESS.index(v["stage"]) if v["stage"] in PROGRESS else -1
    net = None if v["rr_net"] is None else Decimal(str(v["rr_net"]))
    m, d = mf(v["conditions"])
    k1 = (-st,) + ((-ph,) if phase_first else ())
    if alt == "A":
        k4 = (-(Fraction(m, d) if d else Fraction(0)),)
    else:
        k4 = (-(Fraction(m, d) if d else Fraction(0)), Fraction(d - m - pend, d) if d else Fraction(0))
    return k1 + (v["blocking_against"], net is None, -(net or 0)) + k4 + (v["detected_at"], v["id"])


cand, state, phase, reason = {}, {}, {}, {}
life = defaultdict(list)          # cid -> [(t, phase, reason)] at every assessment instant it is ranked
checks = Counter()
rows_t = {}                       # t -> compact assessment info for instants of interest
res = {"overtakes_D": [], "phase_first": {}, "stage4": {}, "reconcile": {}}
pf = {name: Counter() for name in ("A_vs_AP", "D_vs_DP")}
pf_examples = defaultdict(list)
s4 = Counter()
s4_first = Counter()
s4_rank = Counter()
first_U, first_D = set(), set()   # pending-EMA candidate-instants ranked first under A / D
lead_D = Counter()
mult = Counter()


def lead_of(r, best, lab):
    if r["decision"] == "UNEVALUABLE" or r["reasons"][:1] == ["MARKET_CLOSED"]:
        return r["decision"], r["reasons"][0]
    if best is None:
        return "WAIT", "NO_CANDIDATE"
    if any(x["blocking"] and x["kind"] == "direction" for x in r["conflicts"]):
        return "WAIT", "CONFLICT_DIRECTION"
    s = state[best]
    if s == "ACTIONABLE":
        u = [f"{m}:{c}" for m, cs in sorted(r["unevaluable"].items()) for c in cs]
        return "SETUP", (u[0] if u else "-")
    return ("WATCH" if s == "AWAITING_CONFIRMATION" else "WAIT"), lab(best)


for line in open(LEDGER, encoding="utf-8"):
    r = json.loads(line)
    ty = r["type"]
    if ty == "module":
        phase_lists[r["module_id"]] = [tuple(p) for p in r["phases"]]
    elif ty == "candidate":
        c = r["candidate"]
        cand[c["id"]] = c
        state[c["id"]], phase[c["id"]], reason[c["id"]] = c["state"], c["phase"], r["reason"]
    elif ty == "transition":
        state[r["candidate"]], phase[r["candidate"]], reason[r["candidate"]] = r["to"][0], r["to"][1], r["reason"]
    elif ty == "stay":
        reason[r["candidate"]] = r["reason"]
    elif ty == "assessment" and r["rank_keys"]:
        t, views = r["t"], r["rank_keys"]
        vid = {v["id"]: v for v in views}
        for v in views:
            life[v["id"]].append((t, phase[v["id"]], reason[v["id"]]))
        pe = lambda i: 1 if (i, t) in pend3 else 0  # noqa: E731
        ph = lambda i: phase_ord(cand[i]["module_id"], phase[i])  # noqa: E731
        lab = lambda i: NEW if (i, t) in pend3 and reason[i] == "sr.EMA_AGAINST" else reason[i]  # noqa: E731
        A = [v["id"] for v in sorted(views, key=lambda v: key(v, "A", 0))]
        if A != r["ranked"]:
            raise SystemExit(f"rank order not reproduced at {t}")
        dA, lA = lead_of(r, A[0], lambda i: reason[i])
        if dA != r["decision"] or (lA != (r["reasons"][0] if r["reasons"] else "-") and r["decision"] != "SETUP"):
            raise SystemExit(f"decision/lead not reproduced at {t}: {dA} {lA} vs {r['decision']} {r['reasons']}")
        checks["reproduced"] += 1
        D = [v["id"] for v in sorted(views, key=lambda v: key(v, "D", pe(v["id"])))]
        AP = [v["id"] for v in sorted(views, key=lambda v: key(v, "A", 0, True, ph(v["id"])))]
        DP = [v["id"] for v in sorted(views, key=lambda v: key(v, "D", pe(v["id"]), True, ph(v["id"])))]
        here = [i for i in r["ranked"] if (i, t) in pend3]
        if len(here) > 1:
            mult[len(here)] += 1
        for i in here:
            if reason[i] == "sr.EMA_AGAINST":
                if A[0] == i:
                    first_U.add((i, t))
                if D[0] == i:
                    first_D.add((i, t))
        dD, lD = lead_of(r, D[0], lab)
        if dD != dA:
            raise SystemExit(f"decision changed under D at {t}")
        if lD != lA:
            lead_D[f"{lA} -> {lD}"] += 1
        if D[0] != A[0]:
            o, n = A[0], D[0]
            res["overtakes_D"].append({
                "t": t, "decision": r["decision"],
                "new_best": {"id": n, "module": cand[n]["module_id"], "direction": cand[n]["direction"],
                             "anchors": cand[n]["anchors"], "phase": phase[n], "conditions": vid[n]["conditions"],
                             "reason": reason[n], "pending": bool(pe(n)), "label_D": lab(n)},
                "old_best": {"id": o, "module": cand[o]["module_id"], "direction": cand[o]["direction"],
                             "anchors": cand[o]["anchors"], "phase": phase[o], "conditions": vid[o]["conditions"],
                             "reason": reason[o], "pending": bool(pe(o))},
                "same_phase": phase[n] == phase[o], "same_module": cand[n]["module_id"] == cand[o]["module_id"],
                "same_direction": cand[n]["direction"] == cand[o]["direction"],
                "lead": [lA, lD], "best_under_DP": DP[0], "kept_under_phase_first": DP[0] == n})
        for name, x, y in (("A_vs_AP", A, AP), ("D_vs_DP", D, DP)):
            if x != y:
                pf[name]["order_changed"] += 1
            if x[0] != y[0]:
                pf[name]["best_changed"] += 1
                sm = cand[x[0]]["module_id"] == cand[y[0]]["module_id"]
                pf[name]["best_changed_same_module" if sm else "best_changed_cross_module"] += 1
                pf[name][f"best {cand[x[0]]['module_id']}:{phase[x[0]]} -> {cand[y[0]]['module_id']}:{phase[y[0]]}"] += 1
                dy, ly = lead_of(r, y[0], (lambda i: reason[i]) if name == "A_vs_AP" else lab)
                if dy != (dA if name == "A_vs_AP" else dD):
                    pf[name]["decision_changed"] += 1
                if len(pf_examples[name]) < 5:
                    pf_examples[name].append([t, x[0], phase[x[0]], vid[x[0]]["conditions"], y[0], phase[y[0]],
                                              vid[y[0]]["conditions"]])
        # stage 4 before the first window bar
        for i in r["ranked"]:
            if (i, t) in nowin4:
                s4["candidate_instants"] += 1
                s4[f"reason {reason[i]} | {vid[i]['conditions']}"] += 1
                if A[0] == i:
                    s4_first[reason[i]] += 1
                if (i, t) in nowin4 and phase[i] != "htf_confirmed":
                    s4[f"phase after the step: {phase[i]}"] += 1
        # hypothetical: NO_5M_BREAK before the first window bar treated as 2 pending (D), diagnostic only
        p4 = lambda i: 2 if (i, t) in nowin4 and reason[i] == "sr.NO_5M_BREAK" and vid[i]["conditions"] == "0 of 2" else 0  # noqa: E731
        if any(p4(i) for i in r["ranked"]):
            s4_rank["instants"] += 1
            D4 = [v["id"] for v in sorted(views, key=lambda v: key(v, "D", pe(v["id"]) + p4(v["id"])))]
            if D4 != D:
                s4_rank["order_changed_vs_D"] += 1
            if D4[0] != D[0]:
                s4_rank["best_changed_vs_D"] += 1
                s4_rank[f"{cand[D[0]]['module_id']}:{phase[D[0]]}:{reason[D[0]]} -> {phase[D4[0]]}:{reason[D4[0]]}"] += 1
                if lead_of(r, D4[0], lab)[0] != dD:
                    s4_rank["decision_changed"] += 1

# ---- stage 4: lifecycle facts from the probe ---------------------------------------------------------------------
adv = [r for r in s4rows if r["no_window_bar"] and any(o.startswith("advance") for o in r["outs"])]
res["stage4"] = {
    "evaluations_before_first_window_bar": len(nowin4),
    "candidates": len({c for c, _ in nowin4}),
    "assessed": dict(s4),
    "ranked_first_by_reason": dict(s4_first),
    "passed_stage4_before_first_window_bar": {"evaluations": len(adv), "candidates": len({r["ledger_id"] for r in adv}),
                                              "examples": adv[:5]},
    "oracle_verdicts_at_those_instants": dict(sum((oracle_at[(("sr", cand[c]["direction"], cand[c]["anchors"][0]), t)]
                                                  for c, t in nowin4 if c in cand), Counter())),
    "hypothetical_pending_ranking_D": dict(s4_rank),
}

# ---- PO-1b: the two countertrend pending instants ----------------------------------------------------------------
ct = []
for (i, t) in sorted(pend3):
    lf = dict((x[0], x) for x in life.get(i, []))
    if i in cand and t in lf and lf[t][2] == "sr.EMA_AGAINST":
        cond = None
        ct.append((i, t))
res["po1b"] = []
for (i, t) in ct:
    seq = life[i]
    pos = [k for k, x in enumerate(seq) if x[0] == t][0]
    res["po1b"].append({"id": i, "t": t})
res["po1b"] = [x for x in res["po1b"]]  # filtered to 2-of-4 below, once conditions are known

# ---- reconciliation ---------------------------------------------------------------------------------------------
U = {(c, t) for c, t in pend3 if c in cand and ("sr", cand[c]["direction"], cand[c]["anchors"][0]) and
     (("sr", cand[c]["direction"], cand[c]["anchors"][0]), t) in unev}
ema = {(c, t) for c, t in pend3 if c in cand and dict((x[0], x[2]) for x in life[c]).get(t) == "sr.EMA_AGAINST"}
res["reconcile"] = {
    "oracle_unevaluable": len(unev), "pending_stage3": len(pend3), "pending_with_EMA_AGAINST": len(ema),
    "oracle_unevaluable_equals_pending_with_EMA_AGAINST": U == ema and len(U) == len(unev),
    "pending_by_reason": dict(Counter(dict((x[0], x[2]) for x in life[c]).get(t) for c, t in pend3)),
    "instants_with_pending": len({t for _, t in pend3}), "instants_with_2plus_pending": dict(mult),
    "ema_pending_ranked_first_A": len(first_U), "ema_pending_ranked_first_D": len(first_D),
    "first_D_minus_first_A": len(first_D - first_U), "first_A_not_first_D": len(first_U - first_D),
    "lead_reason_changes_D": dict(lead_D),
}
never = ema - first_D
res["reconcile"]["ema_pending_never_first_under_D"] = len(never)
whynot = Counter()
for c, t in never:
    whynot[t] += 0
res["never_first_D"] = sorted([c, t] for c, t in never)
res["life"] = {c: life[c] for c in {x["new_best"]["id"] for x in res["overtakes_D"]} |
               {x["old_best"]["id"] for x in res["overtakes_D"]} | {c for c, _ in ema}}
res["phase_first"] = {k: dict(v) for k, v in pf.items()}
res["phase_first_examples"] = dict(pf_examples)
res["checks"] = dict(checks)
json.dump(res, open(OUT, "w"), indent=1, sort_keys=True, default=str)
print(json.dumps({k: res[k] for k in ("checks", "reconcile", "stage4", "phase_first")}, indent=1, default=str))
print("overtakes_D", len(res["overtakes_D"]), Counter((x["same_phase"], x["same_module"], x["new_best"]["reason"])
                                                     for x in res["overtakes_D"]))
