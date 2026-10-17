"""Scratch probe (read-only): record every stage-4 (phase 2) evaluation of an sr candidate in an oracle's compared
simulation, run in memory, with whether a 5M entry of the stage-4 window has closed yet. Window start as the module
(13_... §19.2): the close of the stage-3 passing 15M bar; 5M entries opening at or after it.
usage: python probe_stage4.py <oracle package> <out.json>"""
import importlib, json, sys, time
sys.path.insert(0, r"D:/laragon/www/tradegenome")
pkg = "bots.tradegenome_sentinel.research." + sys.argv[1]
en = importlib.import_module(pkg + ".engine"); io = importlib.import_module(pkg + ".inputs")
lg = importlib.import_module(pkg + ".ledger"); rn = importlib.import_module(pkg + ".run")
cal = importlib.import_module(pkg + ".calendar")
seen, orig = {}, en.sr_progress
def probe(mk, c, ctx, t, rd):
    out = orig(mk, c, ctx, t, rd)
    if c.phase == 2 and c.s3_bar_close is not None:
        s5 = mk.s["5M"]
        i = s5.first_opening_at_or_after(c.s3_bar_close)
        j = s5.upto(t) - 1
        rec = seen.setdefault((c.key, t), {"no_window_bar": j < i, "outs": set(),
                                            "first_window_close": cal.iso(s5.closes[i]) if i < len(s5.closes) else None,
                                            "context_start": cal.iso(ctx.start)})
        rec["outs"].add(out.kind + ":" + (out.reason or ""))
    return out
en.sr_progress = probe
t0 = time.time()
led = lg.load(io.LEDGER); assert io.sha256(io.LEDGER) == io.LEDGER_SHA256
mk, _ = rn.prepare(); rn.simulate(mk, led, rn.Tally())
rows = [{"key": list(k), "ledger_id": (led.by_key.get(k).id if led.by_key.get(k) else None), "t": cal.iso(t),
         **{a: (sorted(b) if isinstance(b, set) else b) for a, b in r.items()}}
        for (k, t), r in sorted(seen.items(), key=lambda x: (x[0][1], x[0][0]))]
json.dump({"oracle": sys.argv[1], "ledger_sha256": io.LEDGER_SHA256, "rows": rows}, open(sys.argv[2], "w"), indent=0)
print(sys.argv[1], len(rows), "stage-4 evaluations;", sum(r["no_window_bar"] for r in rows), "before the first window bar;",
      round(time.time() - t0), "s")
