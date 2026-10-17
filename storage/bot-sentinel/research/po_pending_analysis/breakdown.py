import json, sys
from collections import Counter
from decimal import Decimal
from fractions import Fraction
LEDGER, PROBE = sys.argv[1:3]
PROGRESS = ("DETECTED", "DEVELOPING", "AWAITING_CONFIRMATION", "ACTIONABLE")
pend = {(r["ledger_id"], r["t"]) for r in json.load(open(PROBE))["rows"] if r["pending"] and r["ledger_id"]}
def mf(c):
    if not c: return 0, 0
    return tuple(int(x) for x in c.split(" of "))
def key(v, alt, p):
    st = PROGRESS.index(v["stage"]) if v["stage"] in PROGRESS else -1
    net = None if v["rr_net"] is None else Decimal(str(v["rr_net"]))
    m, d = mf(v["conditions"]); p = int(p)
    k4 = {"A": (-(Fraction(m, d) if d else 0),), "B": (-(Fraction(m, d - p) if d - p else 0),),
          "C": (-(Fraction(m + p, d) if d else 0),),
          "D": (-(Fraction(m, d) if d else 0), Fraction(d - m - p, d) if d else 0)}[alt]
    return (-st, v["blocking_against"], net is None, -(net or 0)) + k4 + (v["detected_at"], v["id"])
cand, phase, reason = {}, {}, {}
rows = Counter(); ex = {}; nontop = []
for line in open(LEDGER, encoding="utf-8"):
    r = json.loads(line); ty = r["type"]
    if ty == "candidate":
        c = r["candidate"]; cand[c["id"]] = c; phase[c["id"]] = c["phase"]; reason[c["id"]] = r["reason"]
    elif ty == "transition":
        phase[r["candidate"]] = r["to"][1]; reason[r["candidate"]] = r["reason"]
    elif ty == "stay":
        reason[r["candidate"]] = r["reason"]
    elif ty == "assessment" and r["rank_keys"]:
        t = r["t"]; views = {v["id"]: v for v in r["rank_keys"]}
        if not any((i, t) in pend for i in views): continue
        for alt in "BCD":
            order = [v["id"] for v in sorted(r["rank_keys"], key=lambda v: key(v, alt, (v["id"], t) in pend))]
            if order[0] != r["ranked"][0]:
                o, n = r["ranked"][0], order[0]
                ov, nv = views[o], views[n]
                k = (alt, f"{cand[o]['module_id']}:{phase[o]}:{ov['conditions']}:{reason[o]}{':PENDING' if (o,t) in pend else ''}",
                     f"{phase[n]}:{nv['conditions']}:{reason[n]}", r["decision"])
                rows[k] += 1; ex.setdefault(k, t)
            elif order != r["ranked"] and alt == "C":
                nontop.append((t, [(views[i]["conditions"], phase[i], (i, t) in pend) for i in r["ranked"]], [(views[i]["conditions"]) for i in order]))
for k, v in sorted(rows.items()): print(v, k, "e.g.", ex[k])
print("non-top order changes (C):"); [print(x) for x in nontop]
