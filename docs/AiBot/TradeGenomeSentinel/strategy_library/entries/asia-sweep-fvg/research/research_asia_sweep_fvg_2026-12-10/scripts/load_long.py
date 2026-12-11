"""PREREGISTRATION_9: the longest canonical 1M gold/silver series that trades 20:00-04:00 NY, read from an export of
MySQL instrument_bars (read-only). On the T40 (checked 11 Dec 2026) the only such series are CoinDCX XAUUSDT / XAGUSDT
perpetuals (provider coindcx, one vendor, no fill-ins): there is no CME or OANDA gold/silver in the database.
Export (SELECT only): ~/work/scratch/asia_long/<market>_m1.csv  (t_ms,open,high,low,close), see REPORT.md.
Same bar shape, market_open filter and COSTS as load.py."""
from __future__ import annotations

import csv
import os
from pathlib import Path

from load import COSTS, NY, market_open  # noqa: F401  (same costs, same hours)

DIR = Path(os.environ.get("ASIA_LONG_DIR", Path.home() / "work/scratch/asia_long"))
SOURCE = {"xau": "COINDCX:XAUUSDT:PERP (instrument 52929, provider coindcx)",
          "xag": "COINDCX:XAGUSDT:PERP (instrument 52930, provider coindcx)"}


def minutes(market: str) -> list[tuple[int, float, float, float, float]]:
    out = []
    with open(DIR / f"{market}_m1.csv", newline="") as f:
        for r in csv.DictReader(f):
            t = int(float(r["t"]))
            if market_open(t):
                out.append((t, float(r["open"]), float(r["high"]), float(r["low"]), float(r["close"])))
    out.sort()
    return out


# PREREGISTRATION_10 addendum: crude + natgas (CoinDCX perps from 1 Apr 2026). Added to load.COSTS (the same dict
# grid.control reads): fee per fill, slippage, SL buffer = instrument/profile.py fee_rate, primary_slippage.
SOURCE |= {"cl": "COINDCX:CLUSDT:PERP (instrument 52931, provider coindcx)",
           "natgas": "COINDCX:NATGASUSDT:PERP (instrument 52932, provider coindcx)"}
COSTS.setdefault("cl", (0.000118, 0.01, 0.01))
COSTS.setdefault("natgas", (0.000118, 0.001, 0.001))
