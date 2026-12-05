"""Check every price in the developer's list against the NSE end-of-day close (bhavcopy) of the SAME contract
(strike, type, expiry), same day. Sheet prices are intraday (1-hour candle close), the bhavcopy is 15:30, so NIFTY's
move between the two is shown; a put moves opposite to NIFTY, a call with it.
Input (arg 1 = data dir): bhav.tsv (d, e, k, ce_ltp, ce_volume, pe_ltp, pe_volume), nifty_m1.tsv; results/dev_legs.csv.
Writes results/prices_vs_bhavcopy.csv.
"""
import sys
from pathlib import Path

import pandas as pd

BASE = Path(__file__).resolve().parents[1]
DATA = Path(sys.argv[1]) if len(sys.argv) > 1 else BASE / "data"
FIX = {("hedge_roll", "2025-01-18"): "2023-01-18"}  # typo in the PDF (year)


def main():
    b = pd.read_csv(DATA / "bhav.tsv", sep="\t", parse_dates=["d", "e"]).set_index(["d", "e", "k"]).sort_index()
    m = pd.read_csv(DATA / "nifty_m1.tsv", sep="\t", parse_dates=["ts_utc"])
    m["ts"] = m.ts_utc + pd.Timedelta(hours=5, minutes=30)
    m = m.set_index("ts").close
    day_close = m.groupby(m.index.normalize()).last()
    L = pd.read_csv(BASE / "results/dev_legs.csv")
    L["open_date"] = [FIX.get((r, d), d) for r, d in zip(L.role, L.open_date)]
    out = []
    for _, r in L.iterrows():
        for when in ("open", "close"):
            d, t = r[f"{when}_date"], r[f"{when}_time"]
            if pd.isna(d):
                continue
            px = r.entry_px if when == "open" else r.exit_px
            d = pd.Timestamp(d)
            key = (d, pd.Timestamp(r.expiry), float(r.strike))
            row = dict(n=r.n, line=r.line, role=r.role, when=when, date=d.date(), time=t,
                       contract=f"{r.strike}{r.typ} {r.expiry}", sheet=px)
            col = "ce" if r.typ == "CE" else "pe"
            if key not in b.index:  # NSE moved the expiry (holiday / Thursday→Tuesday); bhavcopy kept the old date
                for alt in range(-6, 7):
                    k2 = (d, key[1] + pd.Timedelta(days=alt), key[2])
                    if alt and k2[1].month == key[1].month and k2 in b.index:
                        key = k2
                        break
            if key in b.index:
                x = b.loc[key]
                row.update(bhav_close=x[f"{col}_ltp"], bhav_volume=x[f"{col}_volume"])
            ts = pd.Timestamp(f"{d.date()} {t}") - pd.Timedelta(minutes=1) if isinstance(t, str) else None
            at = m.get(ts) if ts is not None else None
            row.update(nifty_at_time=at, nifty_close=day_close.get(d))
            out.append(row)
    o = pd.DataFrame(out)
    o["diff"] = (o.sheet - o.bhav_close).round(2)
    o["diff_pct"] = (o["diff"] / o.bhav_close * 100).round(1)
    o["nifty_move_after"] = (o.nifty_close - o.nifty_at_time).round(1)
    o.to_csv(BASE / "results/prices_vs_bhavcopy.csv", index=False)
    x = o.dropna(subset=["bhav_close"])
    print("prices:", len(o), " found in bhavcopy:", len(x), " not found:", len(o) - len(x))
    print(o[o.bhav_close.isna()][["n", "line", "role", "when", "date", "contract", "sheet"]].to_string(index=False))
    print("\n|sheet - 15:30 close| points by leg:")
    print(x.assign(a=x["diff"].abs()).groupby("role").a.describe(percentiles=[.5, .75, .9]).round(1).to_string())
    print("\nwithin 10 %:", (x.diff_pct.abs() <= 10).mean().round(3), " within 25 %:",
          (x.diff_pct.abs() <= 25).mean().round(3))
    print("\nsold leg at entry, NSE volume that day = 0 (no trade in that contract):",
          ((x.role == "sold") & (x.when == "open") & (x.bhav_volume == 0)).sum(), "of",
          ((x.role == "sold") & (x.when == "open")).sum())
    print("\nworst 30 by points:")
    cols = ["n", "line", "role", "when", "date", "time", "contract", "sheet", "bhav_close", "bhav_volume", "diff",
            "nifty_at_time", "nifty_close", "nifty_move_after"]
    print(x.reindex(x["diff"].abs().sort_values(ascending=False).index)[cols].head(30).to_string(index=False))


if __name__ == "__main__":
    main()
