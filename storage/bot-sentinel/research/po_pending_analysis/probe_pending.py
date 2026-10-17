"""Scratch probe (read-only): run an oracle's compared simulation in memory and record every stage-3 (phase 1)
evaluation of an sr candidate together with whether a stage-3 window bar has closed yet. Nothing in the repo is
written; the oracle module is wrapped in this process only.

usage: python probe_pending.py <oracle package: oracle_st3 | oracle_st3_sr04> <out.json>
"""
import importlib
import json
import sys
import time

sys.path.insert(0, r"D:/laragon/www/tradegenome")
pkg = "bots.tradegenome_sentinel.research." + sys.argv[1]
en = importlib.import_module(pkg + ".engine")
io = importlib.import_module(pkg + ".inputs")
lg = importlib.import_module(pkg + ".ledger")
rn = importlib.import_module(pkg + ".run")
cal = importlib.import_module(pkg + ".calendar")

seen = {}
orig = en.sr_progress


def probe(mk, c, ctx, t, rd):
    out = orig(mk, c, ctx, t, rd)
    if c.phase == 1 and ctx.ccat is not None:
        s15 = mk.s["15M"]
        w0 = s15.first_opening_at_or_after(ctx.ccat - 15)
        while w0 < len(s15.closes) and s15.closes[w0] < ctx.ccat:
            w0 += 1
        j = s15.upto(t) - 1
        k = (c.key, t)
        rec = seen.setdefault(k, {"pending": j < w0, "reasons": set(), "first_close": None})
        rec["reasons"].add(out.reason or out.kind)
        if w0 < len(s15.closes):
            rec["first_close"] = cal.iso(s15.closes[w0])
    return out


en.sr_progress = probe
t0 = time.time()
led = lg.load(io.LEDGER)
assert io.sha256(io.LEDGER) == io.LEDGER_SHA256
mk, _ = rn.prepare()
rn.simulate(mk, led, rn.Tally())
rows = []
for (key, t), r in sorted(seen.items(), key=lambda x: (x[0][1], x[0][0])):
    lc = led.by_key.get(key)
    rows.append({"key": list(key), "ledger_id": None if lc is None else lc.id, "t": cal.iso(t),
                 "pending": r["pending"], "oracle_reasons": sorted(r["reasons"]), "first_close": r["first_close"]})
json.dump({"oracle": sys.argv[1], "ledger": str(io.LEDGER), "ledger_sha256": io.LEDGER_SHA256,
           "seconds": round(time.time() - t0), "rows": rows}, open(sys.argv[2], "w"), indent=0)
print(sys.argv[1], len(rows), "phase-1 evaluations;", sum(r["pending"] for r in rows), "pending;",
      round(time.time() - t0), "s")
