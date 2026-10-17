import json, sys
from collections import Counter
sys.argv += []
exec(open(sys.argv[3]).read().split("cand, phase, reason")[0])  # reuse key() and pend from breakdown.py
reason = {}; out = Counter()
for line in open(LEDGER, encoding="utf-8"):
    r = json.loads(line); ty = r["type"]
    if ty == "candidate": reason[r["candidate"]["id"]] = r["reason"]
    elif ty in ("transition", "stay"): reason[r["candidate"]] = r["reason"]
    elif ty == "assessment" and r["rank_keys"] and r["reasons"][:1] == ["CONFLICT_DIRECTION"]:
        t = r["t"]
        if not any((v["id"], t) in pend for v in r["rank_keys"]): continue
        lab = lambda i: "sr.STAGE3_PENDING" if (i, t) in pend and reason[i] == "sr.EMA_AGAINST" else reason[i]
        for alt in "ABCD":
            o = [v["id"] for v in sorted(r["rank_keys"], key=lambda v: key(v, alt, (v["id"], t) in pend))]
            if lab(o[0]) != reason[r["ranked"][0]]: out[(alt, reason[r["ranked"][0]], lab(o[0]))] += 1
        out[("instants",)] += 1
print(dict(out))
