"""Data for the Asia sweep -> London reversal study (PREREGISTRATION.md). Read-only: 1M bars from instrument_bars and
the market profiles (costs, periods) of the live tree. Never reads a sealed period. Run with the live tree's venv."""
from __future__ import annotations

import pickle
import sys
from datetime import datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
STUDY = HERE.parent
LIVE_TREE = Path.home() / "sentinel" / "tradegenome"
sys.path.insert(0, str(LIVE_TREE))

from bots.tradegenome_sentinel.alerts import store  # noqa: E402
from bots.tradegenome_sentinel.instrument import profile as ip  # noqa: E402

CACHE = Path("/tmp/claude-1000/-home-sunanda-work/a2108508-65c0-563a-9b43-f4a012792022/scratchpad/asia_cache")
NAME = {"xau": "Gold", "xag": "Silver", "cl": "Crude oil", "natgas": "Natural gas", "btc": "Bitcoin", "eth": "Ether"}


def ms(d: datetime) -> int:
    return int(d.timestamp() * 1000)


def window(market: str, period: str) -> tuple[int, int, int]:
    """(read-from ms, trade-from ms, to ms). Gold may warm up in its warm-up period; markets with a sealed period start
    reading at their development start (the first days only warm the indicators). Sealed data is never returned."""
    p = ip.get(market)
    a, b = p.periods[period]
    if period in ("sealed",) or (period == "holdout" and "--unseal" not in sys.argv):
        raise SystemExit(f"{market} {period} is sealed")
    read_from = ms(p.periods["warm-up"][0]) if (market == "xau" and period == "development") else ms(a)
    if market == "xau" and period != "development":
        read_from = ms(a) - 5 * 86_400_000  # the days before are already-open data (development / validation)
    to = ms(b) if b else ms(datetime.now().astimezone())
    return read_from, ms(a), to


def costs(market: str) -> tuple[float, float, float]:
    """(fee rate per fill, slippage per market fill in price, tick)."""
    p = ip.get(market)
    return float(p.fee_rate), float(p.units.primary_slippage), float(p.units.tick)


def minutes(market: str, frm: int, to: int) -> list[tuple[int, float, float, float, float]]:
    CACHE.mkdir(parents=True, exist_ok=True)
    f = CACHE / f"{market}_{frm}_{to}.pkl"
    if f.exists():
        return pickle.loads(f.read_bytes())
    from bots.tradegenome_sentinel.store.db import connect
    from bots.tradegenome_sentinel.store import instrument_bars
    conn = connect()
    rows = instrument_bars.minutes(conn, store.MARKETS[market].pair, frm, to)
    conn.close()
    out = [(int(t), float(o), float(h), float(lo), float(c)) for t, o, h, lo, c in rows]
    f.write_bytes(pickle.dumps(out))
    return out
