"""Where the gold E1 trades miss (owner 8 Dec 'but where it miss'): each trade's path until 16:00 London."""
import sys
from datetime import datetime, timedelta
import engine as E, load
B = sys.argv[1] if len(sys.argv) > 1 else "07:00"
frm, tf, to = load.window("xau", "development"); fee, slip, tick = load.costs("xau")
mk = E.Market(load.minutes("xau", frm, to), fee, slip, tick)
d = datetime.fromtimestamp(tf / 1000, E.LON).date(); rows = []
while E.lon_wall(d, 16 * 60) < to:
    if d.weekday() < 5:
        r = E.scan(mk, d, B, "E1", lambda *a: True)
        if "trade" in r:
            tr = r["trade"]; s = tr["side"]; Ep = tr["entry"]
            stop = tr["X"] - s * 0.1 * tr["atr"]; R = (Ep - stop) * s
            other = tr["lo"] if s < 0 else tr["hi"]; mid = (tr["hi"] + tr["lo"]) / 2
            dist = (Ep - other) * -s
            if 0.2 * tr["atr"] <= R <= 2 * tr["atr"] and dist >= R:
                end = E.lon_wall(d, 16 * 60); j = tr["i"]; best = 0; outcome = "time"; t_out = None
                while j < len(mk.t) and mk.t[j] < end:
                    fav = (Ep - mk.l[j]) if s < 0 else (mk.h[j] - Ep)
                    if (mk.h[j] >= stop) if s < 0 else (mk.l[j] <= stop):
                        outcome = "stop"; t_out = mk.t[j]; break
                    best = max(best, fav)
                    if best >= dist: outcome = "other side"; t_out = mk.t[j]; break
                    j += 1
                ent_t = datetime.fromtimestamp(mk.t[tr["i"]] / 1000, E.LON)
                rows.append(dict(day=d, side="sell" if s < 0 else "buy", ent=ent_t.strftime("%H:%M"), R=R, dist_R=dist / R,
                                 box_atr=(tr["hi"] - tr["lo"]) / tr["atr"], best_frac=best / dist, reached_mid=best >= (Ep - mid) * -s,
                                 out=outcome, mins=(t_out - mk.t[tr["i"]]) / 60000 if t_out else None))
    d += timedelta(days=1)
n = len(rows); print(B, "trades", n)
from collections import Counter
print(Counter(r["out"] for r in rows))
st = [r for r in rows if r["out"] == "stop"]
print("stops: median minutes to stop", sorted(r["mins"] for r in st)[len(st)//2], "within 30 min", sum(r["mins"] <= 30 for r in st), "within 60", sum(r["mins"] <= 60 for r in st))
print("stops that first got halfway to other side", sum(r["best_frac"] >= .5 for r in st), "reached box middle first", sum(r["reached_mid"] for r in st), "barely moved (<25%)", sum(r["best_frac"] < .25 for r in st))
tm = [r for r in rows if r["out"] == "time"]
print("time exits: how far they got (fraction of way)", sorted(round(r["best_frac"], 2) for r in tm))
print("target distance in R: median", round(sorted(r["dist_R"] for r in rows)[n//2], 2))
for lab, f in (("box narrow <2 ATR", lambda r: r["box_atr"] < 2), ("box 2-4 ATR", lambda r: 2 <= r["box_atr"] < 4), ("box >=4 ATR", lambda r: r["box_atr"] >= 4)):
    g = [r for r in rows if f(r)]; print(lab, len(g), Counter(r["out"] for r in g))
for lab in ("sell", "buy"):
    g = [r for r in rows if r["side"] == lab]; print(lab, len(g), Counter(r["out"] for r in g))
for lab, f in (("entry before 08:00 (pre-London)", lambda r: r["ent"] < "08:00"), ("entry 08:00-10:00 (London open)", lambda r: r["ent"] >= "08:00")):
    g = [r for r in rows if f(r)]; print(lab, len(g), Counter(r["out"] for r in g))
