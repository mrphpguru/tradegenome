"""Scratch analysis (read-only): effect of pending-condition semantics on reasons, ranking, decisions and the P6
first-reason field, by counterfactual re-ranking of the recorded assessments. Ranking is output-only in eng-0.2
(modules read neither ranks nor last_reason), so lifecycles, SETUPs and P6 trades cannot change; this is checked, not
assumed, where the ledger allows.

usage: python analyse.py <ledger.jsonl> <probe.json> <oracle findings.jsonl> <out.json>
"""
import json
import sys
from collections import Counter, defaultdict
from decimal import Decimal
from fractions import Fraction

LEDGER, PROBE, FINDINGS, OUT = sys.argv[1:5]
PROGRESS = ("DETECTED", "DEVELOPING", "AWAITING_CONFIRMATION", "ACTIONABLE")
PENDING_CODE = "sr.STAGE3_PENDING"  # placeholder name for the proposal; not a code of any version

probe = json.load(open(PROBE))
pend = {(r["ledger_id"], r["t"]) for r in probe["rows"] if r["pending"] and r["ledger_id"]}
unmapped = sum(1 for r in probe["rows"] if r["pending"] and not r["ledger_id"])
unev = set()
for line in open(FINDINGS, encoding="utf-8"):
    f = json.loads(line)
    if f["verdict"] == "UNEVALUABLE":
        unev.add((tuple(f["at"][0]), f["at"][1]))


def frac(cond):
    if not cond:
        return 0, 0
    m, d = (int(x) for x in cond.split(" of "))
    return m, d


def key(v, alt, pending):
    st = PROGRESS.index(v["stage"]) if v["stage"] in PROGRESS else -1
    net = None if v["rr_net"] is None else Decimal(str(v["rr_net"]))
    m, d = frac(v["conditions"])
    p = 1 if pending else 0
    if alt == "A":    # status quo: pending counts as unmet
        k4 = (-(Fraction(m, d) if d else Fraction(0)),)
    elif alt == "B":  # pending excluded from numerator and denominator
        k4 = (-(Fraction(m, d - p) if d - p else Fraction(0)),)
    elif alt == "C":  # pending counted as met
        k4 = (-(Fraction(m + p, d) if d else Fraction(0)),)
    elif alt == "D":  # met fraction first, then fewer evaluated failures (pending is neither)
        k4 = (-(Fraction(m, d) if d else Fraction(0)), Fraction(d - m - p, d) if d else Fraction(0))
    return (-st, v["blocking_against"], net is None, -(net or 0)) + k4 + (v["detected_at"], v["id"])


last_reason, state, cand = {}, {}, {}
res = {"alts": {}}
checks = Counter()
per_alt = {a: {"order_changed": 0, "best_changed": 0, "decision_changed": 0, "lead_reason_changed": Counter(),
               "first_reason": Counter(), "pending_position_moves": Counter()} for a in "ABCD"}
label_only = {"lead_reason_changed": Counter(), "first_reason": Counter()}
pending_instants, pending_reasons, pending_first = 0, Counter(), Counter()
the_265 = 0
reason_series = defaultdict(list)  # cid -> [(t, reason_now, pending_now)] at assessment instants

for line in open(LEDGER, encoding="utf-8"):
    r = json.loads(line)
    ty = r["type"]
    if ty == "candidate":
        c = r["candidate"]
        cand[c["id"]] = c
        last_reason[c["id"]], state[c["id"]] = r["reason"], c["state"]
    elif ty == "transition":
        last_reason[r["candidate"]], state[r["candidate"]] = r["reason"], r["to"][0]
    elif ty == "stay":
        last_reason[r["candidate"]] = r["reason"]
    elif ty == "assessment":
        t, views = r["t"], r["rank_keys"]
        conf_dir = any(x["blocking"] and x["kind"] == "direction" for x in r["conflicts"])
        u = [f"{m}:{cd}" for m, cds in sorted(r["unevaluable"].items()) for cd in cds]
        # validate the reconstruction against what the engine recorded
        if views:
            ranked_a = [v["id"] for v in sorted(views, key=lambda v: key(v, "A", False))]
            checks["order_reproduced" if ranked_a == r["ranked"] else "order_NOT_reproduced"] += 1
            if r["decision"] in ("WAIT", "WATCH") and not conf_dir:
                checks["lead_reason_ok" if last_reason[r["best"]] == r["reasons"][0] else "lead_reason_BAD"] += 1
        for v in views:
            reason_series[v["id"]].append((t, last_reason[v["id"]], (v["id"], t) in pend))
        here = [v["id"] for v in views if (v["id"], t) in pend]
        if not here:
            continue
        pending_instants += 1
        for cid in here:
            pending_reasons[last_reason[cid]] += 1
            if r["ranked"][0] == cid:
                pending_first[last_reason[cid]] += 1
            c = cand[cid]
            k = ("sr", c["direction"], c["anchors"][0])
            if (k, t) in unev:
                the_265 += 1

        def relabel(cid):
            if (cid, t) in pend and last_reason[cid] == "sr.EMA_AGAINST":
                return PENDING_CODE
            return last_reason[cid]

        def decide(best_id, lab):
            if r["decision"] in ("UNEVALUABLE",) or r["reasons"][:1] == ["MARKET_CLOSED"]:
                return r["decision"], r["reasons"][0]
            if best_id is None:
                return "WAIT", "NO_CANDIDATE"
            s = state[best_id]
            if conf_dir:
                return "WAIT", "CONFLICT_DIRECTION"
            if s == "ACTIONABLE":
                return "SETUP", (u[0] if u else "-")
            return ("WATCH" if s == "AWAITING_CONFIRMATION" else "WAIT"), lab(best_id)

        base_dec, base_lead = decide(r["ranked"][0], lambda x: last_reason[x])
        checks["decision_reproduced" if base_dec == r["decision"] else "decision_NOT_reproduced"] += 1
        _, lab_lead = decide(r["ranked"][0], relabel)
        if lab_lead != base_lead:
            label_only["lead_reason_changed"][f"{base_lead} -> {lab_lead}"] += 1
        for a in "ABCD":
            order = [v["id"] for v in sorted(views, key=lambda v: key(v, a, (v["id"], t) in pend))]
            pa = per_alt[a]
            if order != r["ranked"]:
                pa["order_changed"] += 1
            for cid in here:
                pa["pending_position_moves"][r["ranked"].index(cid) - order.index(cid)] += 1
            if order[0] != r["ranked"][0]:
                pa["best_changed"] += 1
            dec, lead = decide(order[0], relabel)
            if dec != base_dec:
                pa["decision_changed"] += 1
            if lead != base_lead:
                pa["lead_reason_changed"][f"{base_lead} -> {lead}"] += 1
            if lead != base_lead:
                pa["first_reason"][base_lead] -= 1
                pa["first_reason"][lead] += 1
        if lab_lead != base_lead:
            label_only["first_reason"][base_lead] -= 1
            label_only["first_reason"][lab_lead] += 1

# stay records a relabel would add or remove (a stay is written when a candidate's reason changes between steps)
stay_delta = 0
for cid, series in reason_series.items():
    old = [x[1] for x in series]
    new = [PENDING_CODE if (p and rs == "sr.EMA_AGAINST") else rs for _, rs, p in series]
    ch = lambda s: sum(1 for i in range(1, len(s)) if s[i] != s[i - 1])  # noqa: E731
    stay_delta += ch(new) - ch(old)

out = {"ledger": LEDGER, "probe": PROBE, "checks": dict(checks),
       "pending_candidate_instants": len(pend), "pending_unmapped_to_ledger": unmapped,
       "pending_candidates": len({c for c, _ in pend}),
       "assessment_instants_with_a_pending_candidate": pending_instants,
       "pending_by_current_reason": dict(pending_reasons),
       "pending_ranked_first_by_current_reason": dict(pending_first),
       "pending_matching_oracle_unevaluable": the_265, "oracle_unevaluable": len(unev),
       "label_only": {k: dict(v) for k, v in label_only.items()},
       "alternatives": {a: {k: (dict(v) if isinstance(v, Counter) else v) for k, v in pa.items()}
                        for a, pa in per_alt.items()},
       "stay_record_delta_from_relabel_estimate": stay_delta}
for a in out["alternatives"].values():
    a["first_reason"] = {k: v for k, v in a["first_reason"].items() if v}
    a["pending_position_moves"] = {str(k): v for k, v in sorted(a["pending_position_moves"].items())}
out["label_only"]["first_reason"] = {k: v for k, v in out["label_only"]["first_reason"].items() if v}
json.dump(out, open(OUT, "w"), indent=1, sort_keys=True, default=str)
print(json.dumps(out, indent=1, sort_keys=True, default=str))
