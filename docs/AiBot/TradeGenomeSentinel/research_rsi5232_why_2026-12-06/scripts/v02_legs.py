"""Writes results/backtest_v02_a1.csv: the 0.2 rule (0.1 + "sit out the next signal when the previous signal came
≤ 5 calendar days before") — one row per leg, the same columns as the 0.1 study's backtest_d30.csv. Its gross and
prices feed the 0.2 baseline (strategies/tracker.py), which applies today's charges itself.
Usage: python3 v02_legs.py <data dir>
"""
import sys
from pathlib import Path

import pandas as pd

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parents[1] / "research_rsi5232_sl_2026-12-06/scripts"))
DATA = sys.argv[1]
import sl  # noqa: E402

B, CS = sl.B, sl.CS


def main():
    ch = B.Chains(Path(DATA) / "bhav.tsv")
    h = CS.hourly()
    h["rsi"] = CS.rsi(h.close)
    spot, rolls, days = B.spot_close(h), B.roll_days(ch), ch.days
    ev = sl.to_days(sl.sig_levels(h), days)
    sig_days = [d for d, _ in ev]

    def allow(d, s):
        i = sig_days.index(d)
        return i == 0 or (d - sig_days[i - 1]).days > 5

    legs = sl.simulate(ev, ch, spot, rolls, allow=allow)
    df = pd.DataFrame(legs)
    # trade numbers 1..n in entry order, as the 0.1 CSV
    order = df.groupby("trade").open_day.min().sort_values().index
    df["trade"] = df.trade.map({t: i + 1 for i, t in enumerate(order)})
    df = df.sort_values(["trade", "open_day"])
    cols = ["trade", "side", "role", "typ", "e", "k", "open_day", "open_px", "close_day", "close_px", "why", "gross", "cost", "net"]
    df[cols].to_csv(HERE.parent / "results/backtest_v02_a1.csv", index=False)
    s = B.summarise(legs)
    print("trades", s["trades"], "net", s["net"], "dev", B.summarise(legs, hi=sl.DEV_END)["net"], "conf", B.summarise(legs, lo=sl.CONF_START)["net"])


if __name__ == "__main__":
    main()
