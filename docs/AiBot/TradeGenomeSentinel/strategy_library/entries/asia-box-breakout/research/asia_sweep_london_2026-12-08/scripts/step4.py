"""Step 4 (PREREGISTRATION_4.md): the frozen step-3 rule on the sealed periods (one-shot) and on full data."""
import json, random
from collections import defaultdict
from datetime import datetime, timedelta, timezone
import engine as E, load
from breakout import scan, sim
from run import pf, stats
from bots.tradegenome_sentinel.instrument import profile as ip
from bots.tradegenome_sentinel.store.db import connect
from bots.tradegenome_sentinel.store import instrument_bars

def rule(mk, days):
    def allow(s, t, px):
        _, ema = mk.at15(t); return ema is not None and ((px > ema) if s > 0 else (px < ema))
    rows = []
    for dd in days:
        r = scan(mk, dd, "06:00", "K1", allow)
        if "skip" in r: continue
        tr = r["trade"]; s = tr["side"]; R = (tr["entry"] - (tr["edge"] - s * 1.5 * tr["atr"])) * s
        if R <= 0 or R > 3 * tr["atr"]: continue
        te = E.lon_wall(dd, 960); a = sim(mk, tr, s, R, None, te); b = sim(mk, tr, -s, R, None, te)
        if a is None or b is None: continue
        rows.append({**a, "r_opp": b["r"], "day": dd.isoformat(), "month": dd.strftime("%Y-%m"), "side": "buy" if s > 0 else "sell",
                     "entry": tr["entry"], "R_px": R})
    return rows

def summary(rows, usd_per_pt=None):
    st = stats(rows)
    rng = random.Random(20261208); rp, rt = [], []
    for _ in range(500):
        rs = [x["r"] if rng.random() < .5 else x["r_opp"] for x in rows]; rp.append(pf(rs)); rt.append(sum(rs))
    rp.sort(); rt.sort()
    st.update(random_median_r=round(rt[250], 2), random_p95_pf=round(rp[474], 2), pct_vs_random=sum(t < st.get("total_r", 0) for t in rt) / 5,
              buy_r=round(sum(x["r"] for x in rows if x["side"] == "buy"), 2), sell_r=round(sum(x["r"] for x in rows if x["side"] == "sell"), 2))
    if usd_per_pt: st["usd_04"] = round(sum(x["r"] * x["R_px"] for x in rows) * usd_per_pt, 2)
    m = defaultdict(list)
    for x in rows: m[x["month"]].append(x["r"])
    st["by_month"] = {k: [len(v), round(sum(v), 2)] for k, v in sorted(m.items())}
    return st

def ms(d): return int(d.timestamp() * 1000)
def days_between(mk, a_ms, to_ms):
    d = datetime.fromtimestamp(a_ms / 1000, E.LON).date(); out = []
    if E.lon_wall(d, 0) < a_ms: d += timedelta(days=1)
    while E.lon_wall(d, 960) < min(to_ms, mk.t[-1]):
        if d.weekday() < 5: out.append(d)
        d += timedelta(days=1)
    return out

now = ms(datetime.now(timezone.utc))
res = {}
for m in ("xau", "xag", "cl", "natgas", "btc", "eth"):
    p = ip.get(m); fee, slip, tick = load.costs(m)
    first = ms(p.periods["development"][0])
    read_from = ms(p.periods["warm-up"][0]) if m == "xau" else first
    mk = E.Market(load.minutes(m, read_from, now), fee, slip, tick)
    sealed_from = ms(p.periods["holdout"][0]) if m == "xau" else ms(p.periods["sealed"][0])
    full_from = first if m == "xau" else first + 3 * 86_400_000
    usd = 0.4 if m == "xau" else None
    sealed = rule(mk, days_between(mk, sealed_from, now)); full = rule(mk, days_between(mk, full_from, now))
    res[m] = {"sealed_from": datetime.fromtimestamp(sealed_from / 1000, timezone.utc).date().isoformat(),
              "sealed": summary(sealed, usd), "full": summary(full, usd), "sealed_trades": sealed, "full_trades": full}
    s, f = res[m]["sealed"], res[m]["full"]
    print(f"{m} SEALED from {res[m]['sealed_from']}: n={s.get('trades')} win={s.get('win_pct')} PF={s.get('pf')} R={s.get('total_r')} "
          f"woB3={s.get('net_wo_best3')} rand_med={s['random_median_r']} pct={s['pct_vs_random']} buy={s['buy_r']} sell={s['sell_r']} usd={s.get('usd_04')}")
    print(f"   months {s['by_month']}")
    print(f"{m} FULL: n={f.get('trades')} win={f.get('win_pct')} PF={f.get('pf')} R={f.get('total_r')} dd={f.get('dd_r')} streak={f.get('streak')} "
          f"woB3={f.get('net_wo_best3')} rand_med={f['random_median_r']} pct={f['pct_vs_random']} buy={f['buy_r']} sell={f['sell_r']} usd={f.get('usd_04')}")
    print(f"   months {f['by_month']}")
(load.STUDY / "results" / "step4.json").write_text(json.dumps(res, default=str))
