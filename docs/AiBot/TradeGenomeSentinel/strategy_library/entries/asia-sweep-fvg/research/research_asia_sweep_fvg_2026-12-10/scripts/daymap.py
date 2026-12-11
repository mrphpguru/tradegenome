"""Descriptive map (owner "come with idea on data"): after the first break of the 16-20 NY box in 20:00-24:00 NY,
what does gold do by 04:00 NY? Learning months vs later months, so an idea is only kept if both agree."""
import json
from pathlib import Path
from grid import data

rows = []
for m in ("xau", "xag"):
    ss, _ = data(m, "2026-02-19", "2026-11-11")
    for s in ss:
        if not s.box["A"] or s.w0 >= s.w1[24]:
            continue
        hi, lo = s.box["A"]
        size = hi - lo
        b = s.b
        first = next(((i, "up" if b[i][2] > hi else "down") for i in range(s.w0, s.w1[24]) if b[i][2] > hi or b[i][3] < lo), None)
        if not first:
            rows.append({"m": m, "day": s.d.isoformat(), "kind": "no break"})
            continue
        i, d = first
        rest = [x for x in b[i:] if x[0] < s.t_exit[24]]
        sg = 1 if d == "up" else -1
        edge = hi if d == "up" else lo
        ext = max((sg * (x[2] if sg > 0 else x[3]) for x in rest), default=0) * sg
        run_beyond = sg * (ext - edge) / size
        back_inside = any((x[4] < hi if sg > 0 else x[4] > lo) for x in rest[1:])
        other_side = any((x[3] < lo if sg > 0 else x[2] > hi) for x in rest)
        last = rest[-1][4]
        end_pos = sg * (last - edge) / size
        rows.append({"m": m, "day": s.d.isoformat(), "kind": d, "run_beyond_box": round(run_beyond, 2), "back_inside": back_inside,
                     "other_side": other_side, "end_beyond_box": round(end_pos, 2), "box": round(size, 2)})


def show(sel, name):
    br = [r for r in sel if r["kind"] != "no break"]
    n = len(br)
    if not n:
        return
    f = lambda k: round(100 * sum(r[k] for r in br) / n)
    ends = sorted(r["end_beyond_box"] for r in br)
    print(f"{name:22} sessions {len(sel):3} break {n:3} | back inside {f('back_inside')}% | reach other side {f('other_side')}% "
          f"| run beyond >=1 box {round(100*sum(r['run_beyond_box']>=1 for r in br)/n)}% | ends beyond edge {round(100*sum(e>0 for e in ends)/n)}% "
          f"| median end {ends[n//2]:+.2f} box")


for m in ("xau", "xag"):
    for a, z, nm in (("2026-02-19", "2026-06-24", "learning"), ("2026-06-24", "2026-11-11", "later")):
        show([r for r in rows if r["m"] == m and a <= r["day"] < z], f"{m} {nm}")
    for d in ("up", "down"):
        show([r for r in rows if r["m"] == m and r["kind"] == d], f"{m} first break {d}")
(Path(__file__).resolve().parents[1] / "results" / "daymap.json").write_text(json.dumps(rows))
