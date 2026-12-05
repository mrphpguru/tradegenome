"""Check the developer's entries against RSI(14) 52/32 on NIFTY 1-hour candles built from the canonical NIFTY 1M
series (SmartAPI, instrument_bars id 1). Candles start 09:15 IST and are labelled by their close (10:15 … 15:15,
15:30). Sold PE = RSI closed above 52; sold CE = RSI closed below 32. Stop-and-reverse.
Input (arg 1 = data dir): nifty_m1.tsv; results/dev_legs.csv. Writes results/entries_vs_rsi.csv.
"""
import sys
from pathlib import Path

import pandas as pd

BASE = Path(__file__).resolve().parents[1]
DATA = Path(sys.argv[1]) if len(sys.argv) > 1 else BASE / "data"
LOWER, UPPER = 32, 52


def hourly():
    m = pd.read_csv(DATA / "nifty_m1.tsv", sep="\t", parse_dates=["ts_utc"])
    m["ts"] = m.ts_utc + pd.Timedelta(hours=5, minutes=30)
    t = m.ts.dt.time
    m = m[(t >= pd.Timestamp("09:15").time()) & (t < pd.Timestamp("15:30").time())]
    start = (m.ts - pd.Timedelta(minutes=15)).dt.floor("h") + pd.Timedelta(minutes=15)
    h = m.groupby(start).agg(close=("close", "last"))
    end = h.index + pd.Timedelta(hours=1)
    h.index = end.where(h.index.time != pd.Timestamp("15:15").time(), h.index + pd.Timedelta(minutes=15))
    return h


def rsi(c, n=14):
    d = c.diff()
    up = d.clip(lower=0).ewm(alpha=1 / n, adjust=False).mean()
    dn = (-d.clip(upper=0)).ewm(alpha=1 / n, adjust=False).mean()
    return 100 - 100 / (1 + up / dn)


def signals(h):
    pos, rows = None, []
    for ts, v in h.rsi.iloc[100:].items():
        new = "CE" if v < LOWER else "PE" if v > UPPER else None
        if new and new != pos:
            rows.append((ts, new))
            pos = new
    return pd.DataFrame(rows, columns=["ts", "sell"])


def main():
    h = hourly()
    h["rsi"] = rsi(h.close)
    sig = signals(h)
    L = pd.read_csv(BASE / "results/dev_legs.csv")
    s = L[L.role == "sold"].copy()
    s["ts"] = pd.to_datetime(s.open_date + " " + s.open_time)
    s["rsi_prev"] = s.ts.map(h.rsi.shift(1)).round(1)
    s["rsi"] = s.ts.map(h.rsi).round(1)
    s["our_signal_here"] = s.ts.isin(sig.ts)
    sg = sig.set_index("ts")
    s["our_signal_before"] = [
        str(sg[(sg.index <= t) & (sg.sell == ty)].index.max()) for t, ty in zip(s.ts, s.typ)]
    s.to_csv(BASE / "results/entries_vs_rsi.csv", index=False)
    print(f"entries on our exact signal candle: {s.our_signal_here.sum()} / {len(s)}")
    off = s[~s.our_signal_here]
    print(off[["n", "typ", "ts", "rsi_prev", "rsi", "our_signal_before"]].to_string(index=False))
    a, b = s.ts.min(), s.ts.max()
    ours = sig[(sig.ts >= a) & (sig.ts <= b)]
    miss = ours[~ours.ts.isin(s.ts)]
    print(f"\nour signals {a:%Y-%m-%d} → {b:%Y-%m-%d}: {len(ours)}; developer entries: {len(s)}; "
          f"our signals with no entry at that candle: {len(miss)}")
    print(miss.to_string(index=False))


if __name__ == "__main__":
    main()
