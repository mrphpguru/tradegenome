"""Daily map (owner 8 Dec: build from what gold does every day). Gold development only (19 Feb - 24 Jun 2026).
Descriptive: no rule, no trades. For each weekday: the Asia box (00:00 -> box end, London clock), what London did with
it until 10:00 and 16:00, and the facts known at the box end (clues). Writes results/daymap_<box>.json."""
import json, sys
from collections import Counter
from datetime import datetime, timedelta, timezone
import engine as E, load

B = sys.argv[1] if len(sys.argv) > 1 else "07:00"
frm, tf, to = load.window("xau", "development"); fee, slip, tick = load.costs("xau")
mk = E.Market(load.minutes("xau", frm, to), fee, slip, tick)
alld = sorted({datetime.fromtimestamp(t / 1000, E.LON).date() for t in mk.t[::60]})
dirs = E.day_close_dirs(mk, alld)
d = datetime.fromtimestamp(tf / 1000, E.LON).date(); days = []
while E.lon_wall(d, 16 * 60) < to:
    if d.weekday() < 5:
        L0, Bm = E.lon_wall(d, 0), E.lon_wall(d, E.BOX_ENDS[B])
        a, b = mk.idx(L0), mk.idx(Bm)
        if b - a >= 0.8 * (Bm - L0) / 60000:
            hi, lo = max(mk.h[a:b]), min(mk.l[a:b]); atr, ema = mk.at15(Bm)
            p = d - timedelta(days=1)
            while p.weekday() >= 5: p -= timedelta(days=1)
            e10, e16 = mk.idx(E.lon_wall(d, 600)), mk.idx(E.lon_wall(d, 960))
            first, ft = None, None
            for j in range(b, e10):
                if mk.h[j] >= hi + max(tick, .05 * atr): first, ft = -1, j; break  # high swept: sweep side "up"
                if mk.l[j] <= lo - max(tick, .05 * atr): first, ft = 1, j; break
            row = dict(day=d.isoformat(), wd=d.strftime("%a"), box_hi=hi, box_lo=lo, atr=atr, box_atr=(hi - lo) / atr,
                       asia_drift="up" if mk.c[b - 1] > mk.o[a] else "down", prev_day={1: "up", -1: "down"}.get(dirs.get(p), "?"),
                       ema200=None if ema is None else ("above" if mk.c[b - 1] > ema else "below"))
            if first is None:
                hi16, lo16 = max(mk.h[b:e16]), min(mk.l[b:e16])
                row.update(type="quiet", note="no sweep by 10:00",
                           later_out="up" if hi16 > hi else ("down" if lo16 < lo else "inside"))
            else:
                up = first == -1  # swept the high
                edge, other = (hi, lo) if up else (lo, hi)
                sgn = 1 if up else -1  # breakout direction
                ext16 = ext10 = 0.0; back_in = 0.0; other_hit = None; run_t = None; ret_before_run = 0.0
                for j in range(ft, e16):
                    ext = (mk.h[j] - edge) if up else (edge - mk.l[j])
                    if j < e10: ext10 = max(ext10, ext)
                    ext16 = max(ext16, ext)
                    inside = (edge - mk.l[j]) if up else (mk.h[j] - edge)
                    back_in = max(back_in, inside)
                    if run_t is None:
                        ret_before_run = max(ret_before_run, inside)
                        if ext >= atr: run_t = mk.t[j]
                    if other_hit is None and ((mk.l[j] <= other) if up else (mk.h[j] >= other)):
                        other_hit = mk.t[j]
                    if other_hit is not None and ext16 > 0:  # keep scanning for ext16 anyway
                        pass
                c16 = mk.c[e16 - 1]
                end_pos = "beyond" if (c16 > hi if up else c16 < lo) else ("other side" if (c16 < lo if up else c16 > hi) else "inside")
                if other_hit is not None and (run_t is None or other_hit < run_t):
                    typ = "fake-out (reversal)"
                elif run_t is not None:
                    typ = "breakout run"
                else:
                    typ = "poke and stall"
                row.update(type=typ, sweep_side="high" if up else "low", sweep_time=datetime.fromtimestamp(mk.t[ft] / 1000, E.LON).strftime("%H:%M"),
                           ext10_atr=ext10 / atr, ext16_atr=ext16 / atr, back_in_atr=back_in / atr,
                           pullback_before_run_atr=ret_before_run / atr if run_t else None,
                           run_time=datetime.fromtimestamp(run_t / 1000, E.LON).strftime("%H:%M") if run_t else None,
                           end_16=end_pos,
                           with_prev=("yes" if (sgn == 1) == (row["prev_day"] == "up") else "no") if row["prev_day"] != "?" else "?",
                           with_ema=("yes" if (sgn == 1) == (row["ema200"] == "above") else "no") if row["ema200"] else "?",
                           with_drift="yes" if (sgn == 1) == (row["asia_drift"] == "up") else "no",
                           chart=f"https://t40.taila10275.ts.net/s/gold/?mode=live&view=trading&show={datetime.fromtimestamp(mk.t[ft]/1000, timezone.utc).strftime('%Y-%m-%dT%H:%M:00Z')}&tf=3M")
            days.append(row)
    d += timedelta(days=1)
(load.STUDY / "results" / f"daymap_{B.replace(':','')}.json").write_text(json.dumps(days, default=str))
n = len(days); print(B, "days", n); C = Counter(r["type"] for r in days); print(C)
med = lambda xs: round(sorted(xs)[len(xs)//2], 2) if xs else None
for t in C:
    g = [r for r in days if r["type"] == t]
    if t == "quiet":
        print(t, Counter(r["later_out"] for r in g)); continue
    print(f"{t}: n={len(g)} sweep time med {sorted(r['sweep_time'] for r in g)[len(g)//2]} | ext by 16:00 med {med([r['ext16_atr'] for r in g])} ATR | back inside box med {med([r['back_in_atr'] for r in g])} ATR | end16 {Counter(r['end_16'] for r in g)}")
    for k in ("with_prev", "with_ema", "with_drift"):
        print("   ", k, Counter(r[k] for r in g))
br = [r for r in days if r["type"] == "breakout run"]
print("breakout run: pullback back inside before the +1 ATR run, med", med([r["pullback_before_run_atr"] for r in br]),
      "dist", sorted(round(r["pullback_before_run_atr"], 2) for r in br))
print("run reached +1 ATR at med", sorted(r["run_time"] for r in br)[len(br)//2], "| ext16 dist", sorted(round(r["ext16_atr"], 1) for r in br))
sw = [r for r in days if r["type"] != "quiet"]
for lab, f in (("box <4 ATR", lambda r: r["box_atr"] < 4), ("box 4-6", lambda r: 4 <= r["box_atr"] < 6), ("box >=6", lambda r: r["box_atr"] >= 6)):
    g = [r for r in sw if f(r)]; print(lab, len(g), Counter(r["type"] for r in g))
for lab, f in (("sweep before 08:00", lambda r: r["sweep_time"] < "08:00"), ("sweep 08:00-10:00", lambda r: r["sweep_time"] >= "08:00")):
    g = [r for r in sw if f(r)]; print(lab, len(g), Counter(r["type"] for r in g))
print("box_atr distribution", sorted(round(r["box_atr"], 1) for r in days))
