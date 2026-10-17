"""PO-1b: the countertrend pending-EMA instants ('2 of 4'), with each candidate's full per-instant history."""
import json, sys
LEDGER, P3 = sys.argv[1:3]
pend = {(r["ledger_id"], r["t"]) for r in json.load(open(P3))["rows"] if r["pending"] and r["ledger_id"]}
cand, reason, phase, state, ev = {}, {}, {}, {}, {}
hits, hist = [], {}
for line in open(LEDGER, encoding="utf-8"):
    r = json.loads(line); ty = r["type"]
    if ty == "candidate":
        c = r["candidate"]; cand[c["id"]] = c; reason[c["id"]], phase[c["id"]], state[c["id"]] = r["reason"], c["phase"], c["state"]
    elif ty == "transition":
        reason[r["candidate"]], phase[r["candidate"]], state[r["candidate"]] = r["reason"], r["to"][1], r["to"][0]
        if r["candidate"] in hist: hist[r["candidate"]].append(["TRANSITION", r["t"], r["from"], r["to"], r["reason"]])
    elif ty == "stay":
        reason[r["candidate"]] = r["reason"]
        st3 = [e["inputs"] for e in r["evidence"] if e["code"] == "sr.stage3"]
        ev[r["candidate"]] = st3[0] if st3 else ev.get(r["candidate"])
    elif ty == "assessment":
        for k, v in enumerate(r["rank_keys"]):
            i = v["id"]
            if (i, r["t"]) in pend and reason[i] == "sr.EMA_AGAINST" and v["conditions"] == "2 of 4":
                hits.append(i); hist.setdefault(i, [])
            if i in hist:
                hist[i].append([r["t"], phase[i], reason[i], v["conditions"], "pending" if (i, r["t"]) in pend else "",
                                f"rank {k+1}/{len(r['ranked'])}", r["decision"], r["reasons"][:1],
                                "best=" + (r["best"] or "")])
for i in dict.fromkeys(hits):
    c = cand[i]
    print("CANDIDATE", i, c["module_id"], c["direction"], "anchors", c["anchors"], "secondary", c["secondary_anchors"],
          "detected", c["detected_at"], "seed phase", c["phase"])
    print("  last stage3 evidence inputs:", ev.get(i))
    for row in hist[i]: print("  ", row)
