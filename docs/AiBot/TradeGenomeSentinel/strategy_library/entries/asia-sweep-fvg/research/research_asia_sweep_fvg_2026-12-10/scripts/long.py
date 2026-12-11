"""PREREGISTRATION_9: frozen rules on the longest canonical series (load_long.py). python long.py
-> results/long_<market>.json (per year, halves, beats-random, regime terciles, forward month 11 Nov - 10 Dec 2026).
Rules are frozen; anything not in PREREGISTRATION_9 is under "exploratory"."""
from __future__ import annotations

import json
from datetime import date, timedelta
from pathlib import Path
from statistics import quantiles

from engine2 import Cfg2, Sess, ema200_15m
from grid import control, run, stats
from load_long import SOURCE, minutes

OUT = Path(__file__).resolve().parents[1] / "results"
RULES = {
    "0.1": Cfg2(),
    "0.2": Cfg2(entry="middle", be=False),
    "grid5#1": Cfg2(box="D", tp="box", entry="middle", be=True, be_lock=0.1, swing=2),
    "P": Cfg2(box="P", entry="middle", be=True, be_lock=0.1, win=26),
}
FWD = ("2026-11-11", "2026-12-11")  # NY session dates, forward month


def sessions(bars):
    d, z, ss = date.fromtimestamp(bars[0][0] / 1000), date(2026, 12, 10), []
    while d <= z:
        if d.weekday() in (6, 0, 1, 2, 3):
            s = Sess(bars, d)
            if s.w0 < s.w1[24]:
                ss.append(s)
        d += timedelta(1)
    return ss


def asia_range(s):
    seg = s.b[s.w0:s.w1[24]]
    return max(x[2] for x in seg) - min(x[3] for x in seg) if seg else None


def terc_tags(ss):
    rng = [asia_range(s) for s in ss]
    trail = [None] * len(ss)
    for i in range(20, len(ss)):
        prev = [r for r in rng[i - 20:i] if r is not None]
        trail[i] = sum(prev) / len(prev) if len(prev) >= 15 else None
    half = len(ss) // 2
    cuts = quantiles([t for t in trail[:half] if t is not None], n=3)
    tag = {}
    for s, t in zip(ss, trail):
        if t is not None:
            tag[s.d.isoformat()] = "low" if t <= cuts[0] else ("mid" if t <= cuts[1] else "high")
    return tag, [round(c, 3) for c in cuts]


def block(m, ss, ema, c, mid=None):
    ts = run(m, ss, ema, c)
    return ts, stats(ts, mid) | {"beats": control(m, ss, ts, c) if ts else None}


def main(m):
    bars = minutes(m)
    ss, ema = sessions(bars), ema200_15m(bars)
    mid = ss[len(ss) // 2].d.isoformat()
    tag, cuts = terc_tags(ss)
    res = {"market": m, "source": SOURCE[m], "first_session": ss[0].d.isoformat(), "last_session": ss[-1].d.isoformat(),
           "sessions": len(ss), "minutes": len(bars), "half_split": mid, "tercile_cuts_first_half": cuts,
           "tercile_sessions": {k: {"h1": sum(v == k and d < mid for d, v in tag.items()),
                                    "h2": sum(v == k and d >= mid for d, v in tag.items())} for k in ("low", "mid", "high")},
           "rules": {}}
    for name, c in RULES.items():
        ts, all_ = block(m, ss, ema, c, mid)
        years = {}
        for y in sorted({s.d.year for s in ss}):
            sy = [s for s in ss if s.d.year == y]
            years[y] = block(m, sy, ema, c)[1]
        terc = {}
        for k in ("low", "mid", "high"):
            tk = [t for t in ts if tag.get(t["day"]) == k]
            terc[k] = stats(tk, mid) | {"n_h1": sum(t["day"] < mid for t in tk), "n_h2": sum(t["day"] >= mid for t in tk),
                                 "holds": False, "by_year": {y: round(sum(t["r"] for t in tk if t["day"][:4] == str(y)), 2) for y in years}}
        for k, v in terc.items():
            v["holds"] = bool(v["n"] >= 30 and v["h1"] > 0 and v["h2"] > 0 and
                              sum(x > 0 for x in v["by_year"].values()) / len(v["by_year"]) >= 2 / 3)
        fwd = block(m, [s for s in ss if FWD[0] <= s.d.isoformat() < FWD[1]], ema, c)[1]
        quarters = {}
        for t in ts:
            q = f"{t['day'][:4]}Q{(int(t['day'][5:7]) - 1) // 3 + 1}"
            quarters.setdefault(q, []).append(t)
        held_years = sum(v["net"] > 0 for v in years.values()) / len(years)
        res["rules"][name] = {
            "all": all_, "years": years, "terciles": terc, "forward_month": fwd,
            "pass_years": bool(all_["net"] > 0 and held_years >= 2 / 3 and (all_["beats"] or 0) >= 90),
            "years_available": len(years),
            "exploratory": {"quarters": {q: stats(v) for q, v in sorted(quarters.items())}},
        }
        print(m, name, json.dumps(res["rules"][name]["all"]), "fwd", json.dumps(fwd))
    (OUT / f"long_{m}.json").write_text(json.dumps(res, indent=1, default=str), encoding="utf-8")


if __name__ == "__main__":
    for mk in ("xau", "xag"):
        main(mk)
