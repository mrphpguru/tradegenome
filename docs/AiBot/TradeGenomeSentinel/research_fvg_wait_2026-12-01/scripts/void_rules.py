"""Apply the void rules of PLAN.md to the fills; each rule only removes fills."""
import json
from pathlib import Path
OUT = Path(__file__).resolve().parents[1] / "results"
F = [r for r in json.loads((OUT / "fills.json").read_text()) if r["closed"] and r["r"] is not None]
print("closed fills with a result:", len(F), " missing r:", sum(1 for r in json.loads((OUT / 'fills.json').read_text()) if r['closed'] and r['r'] is None))
RULES = [("live rule (no extra void)", lambda r: False),
         ("void: 1R target touched before the fill", lambda r: r["target_before_fill"]),
         ("void: price went ≥ 0.5R away before the fill", lambda r: r["away_r"] >= 0.5),
         ("void: price went ≥ 0.75R away before the fill", lambda r: r["away_r"] >= 0.75)] + \
        [(f"void: not filled within {n} min", (lambda n: lambda r: r["wait_min"] > n)(n)) for n in (15, 30, 60, 120, 240)]
lines = ["| Rule | Market | Half | Kept fills | Won % | Net R kept | Removed fills | Net R removed | Removed won % |", "|---|---|---|---:|---:|---:|---:|---:|---:|"]
for name, void in RULES:
    for mk in ("cl", "natgas"):
        for half in ("A", "B", "all"):
            rs = [r for r in F if r["market"] == mk and (half == "all" or r["half"] == half)]
            keep = [r for r in rs if not void(r)]; gone = [r for r in rs if void(r)]
            k = lambda xs: (len(xs), round(100 * sum(1 for x in xs if x["r"] > 0) / len(xs), 1) if xs else 0, round(sum(x["r"] for x in xs), 1))
            a, b = k(keep), k(gone)
            lines.append(f"| {name} | {mk} | {half} | {a[0]} | {a[1]} | {a[2]:+.1f} | {b[0]} | {b[2]:+.1f} | {b[1]} |")
(OUT / "void_rules.md").write_text("\n".join(lines))
print("\n".join(l for l in lines if "| all |" in l or l.startswith("| Rule") or l.startswith("|---")))
print("\nwait-time spread (min):", sorted(r["wait_min"] for r in F)[len(F)//4], sorted(r["wait_min"] for r in F)[len(F)//2], sorted(r["wait_min"] for r in F)[3*len(F)//4])
print("target touched before fill:", sum(r["target_before_fill"] for r in F), "of", len(F))
