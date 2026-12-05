"""Rough end-of-day replica: what would the signals the developer did NOT trade have made, priced the same way as the
ones he did? Every trade (ours, one per RSI signal, held until the next signal) is priced at NSE closing prices on
the signal day and the exit day — the same method for the developer's own contracts and for the skipped ones, so the
two are comparable. Not a final backtest (no intraday price, no costs, no hedge roll inside a trade).

Contract choice copies the developer's list: sold = quarterly expiry (Mar/Jun/Sep/Dec) at least 45 days away,
OTM strike on a 500 multiple whose close is nearest 300; hedge = monthly expiry (this month before the 18th, else
next month), strike 500 further OTM. For signals the developer traded, his own contracts are used.
Input (arg 1 = data dir): bhav.tsv, nifty_m1.tsv; results/dev_legs.csv. Writes results/eod_replica.csv.
"""
import sys
from pathlib import Path

import pandas as pd

sys.path.insert(0, str(Path(__file__).parent))
from check_signals import hourly, rsi, signals  # noqa: E402

BASE = Path(__file__).resolve().parents[1]
DATA = Path(sys.argv[1]) if len(sys.argv) > 1 else BASE / "data"


def main():
    b = pd.read_csv(DATA / "bhav.tsv", sep="\t", parse_dates=["d", "e"])
    px = b.set_index(["d", "e", "k"]).sort_index()
    exps = pd.Series(sorted(b.e.unique()))
    monthly = exps.groupby([exps.dt.year, exps.dt.month]).max().tolist()
    quarterly = [e for e in monthly if e.month in (3, 6, 9, 12)]
    h = hourly()
    h["rsi"] = rsi(h.close)
    sig = signals(h)
    L = pd.read_csv(BASE / "results/dev_legs.csv")
    dev = L[L.role.isin(["sold", "hedge"])].copy()
    dev["ts"] = pd.to_datetime(dev.groupby("n").open_date.transform("first") + " " +
                               dev.groupby("n").open_time.transform("first"))
    dev_by_ts = {t: g for t, g in dev.groupby("ts")}
    a, z = dev.ts.min(), pd.Timestamp(L.close_date.dropna().max())
    sig = sig[(sig.ts >= a) & (sig.ts <= z)].reset_index(drop=True)
    spot = h.close

    def close(d, e, k, typ):
        for alt in [0] + [x for x in range(-6, 7) if x]:
            key = (d, e + pd.Timedelta(days=alt), float(k))
            if key in px.index and (alt == 0 or key[1].month == e.month):
                return px.loc[key][f"{typ.lower()}_ltp"]
        return None

    rows = []
    for i, r in sig.iterrows():
        d0 = r.ts.normalize()
        d1 = sig.ts[i + 1].normalize() if i + 1 < len(sig) else None
        if d1 is None:
            break
        typ = r.sell
        g = dev_by_ts.get(r.ts)
        if g is not None:
            s, hd = g[g.role == "sold"].iloc[0], g[g.role == "hedge"].iloc[0]
            ks, es, kh, eh, src = s.strike, pd.Timestamp(s.expiry), hd.strike, pd.Timestamp(hd.expiry), "developer"
        else:
            es = next(e for e in quarterly if (e - d0).days >= 45)
            day = b[(b.d == d0) & (b.e.dt.month == es.month) & (b.e.dt.year == es.year)]
            day = day[day.e == day.e.max()]  # the month's last (= monthly/quarterly) expiry, not a weekly
            sp = spot[spot.index.normalize() == d0].iloc[-1]
            col = f"{typ.lower()}_ltp"
            c = day[(day.k % 500 == 0) & ((day.k > sp) if typ == "CE" else (day.k < sp)) & (day[col] > 0)]
            if c.empty:
                continue
            ks = c.loc[(c[col] - 300).abs().idxmin(), "k"]
            es = c.e.iloc[0]
            kh = ks + 500 if typ == "CE" else ks - 500
            eh = next(e for e in monthly if e >= (d0 if d0.day < 18 else d0 + pd.offsets.MonthBegin(1)))
            src = "skipped"
        s0, s1 = close(d0, es, ks, typ), close(d1, es, ks, typ)
        h0, h1 = close(d0, eh, kh, typ), close(d1, eh, kh, typ) if d1 <= eh else 0.0
        if None in (s0, s1, h0, h1):
            rows.append(dict(ts=r.ts, sell=typ, src=src, note="price missing"))
            continue
        rows.append(dict(ts=r.ts, exit_day=d1.date(), sell=typ, src=src, sold=f"{int(ks)}{typ} {es.date()}",
                         hedge=f"{int(kh)}{typ} {eh.date()}", s0=s0, s1=s1, h0=h0, h1=h1,
                         pts=round((s0 - s1) + (h1 - h0), 2)))
    o = pd.DataFrame(rows)
    o.to_csv(BASE / "results/eod_replica.csv", index=False)
    ok = o.dropna(subset=["pts"])
    print(ok.groupby("src").pts.agg(["count", "sum", "mean"]).round(1).to_string())
    print("\nskipped signals, one by one:")
    print(ok[ok.src == "skipped"][["ts", "exit_day", "sell", "sold", "hedge", "s0", "s1", "h0", "h1", "pts"]]
          .to_string(index=False))
    print("\nnot priced:", o.pts.isna().sum())
    dv = ok[ok.src == "developer"].copy()
    dv["n"] = dv.ts.map(lambda t: dev_by_ts[t].n.iloc[0])
    rep = L.groupby("n").mtm.sum()
    dv["reported"] = dv.n.map(rep)
    print(f"\ndeveloper's traded signals: EOD replica {dv.pts.sum():.1f} pts vs his reported {dv.reported.sum():.1f} "
          f"for the same {len(dv)} trades")


if __name__ == "__main__":
    main()
