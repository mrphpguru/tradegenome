"""Data for the EMA 5/9 cross hammer study: 1M caches (read-only), market hours, timeframe candles, costs, periods.

Reads Sentinel's code and data only (doc 81 §2.3): instrument profiles (fees, slippage, periods), the CME calendar
(metals and energy: market hours only, the house OANDA-style default) and the session catalog (doc 75).
"""
from __future__ import annotations

import hashlib
import json
import pickle
import sys
from dataclasses import dataclass
from datetime import UTC, datetime
from pathlib import Path

import numpy as np

ROOT = Path(__file__).resolve().parents[5]
sys.path.insert(0, str(ROOT))
from bots.tradegenome_sentinel.instrument import profile as _profile  # noqa: E402
from bots.tradegenome_sentinel.data import sessions as _cme  # noqa: E402
from bots.tradegenome_sentinel import session_catalog as _sc  # noqa: E402

LIVE = Path.home() / "sentinel" / "tradegenome"  # the caches live in the live checkout (gitignored data)
CACHE = Path("/tmp/hammer-cache")
MARKETS = {  # study key -> (profile key, cache file, market hours only)
    "gold": ("xau", LIVE / "storage/bot-backtest/xau_usdt_1m.json", True),
    "silver": ("xag", LIVE / "storage/bot-sentinel/instruments/xag/cache/xag_usdt_1m.json", True),
    "crude": ("cl", LIVE / "storage/bot-sentinel/instruments/cl/cache/cl_usdt_1m.json", True),
    "natgas": ("natgas", LIVE / "storage/bot-sentinel/instruments/natgas/cache/natgas_usdt_1m.json", True),
    "btc": ("btc", LIVE / "storage/bot-sentinel/instruments/btc/cache/btc_usdt_1m.json", False),
    "eth": ("eth", LIVE / "storage/bot-sentinel/instruments/eth/cache/eth_usdt_1m.json", False),
}
MIN = 60_000


@dataclass
class Minutes:
    market: str
    t: np.ndarray  # ms, open of the minute
    o: np.ndarray
    h: np.ndarray
    l: np.ndarray
    c: np.ndarray
    sha256: str
    fee_rate: float
    slip: float
    tick: float
    dev: tuple[int, int]  # ms [from, to)


def _ms(d: datetime) -> int:
    return int(d.timestamp() * 1000)


def minutes(market: str) -> Minutes:
    pkey, path, hours_only = MARKETS[market]
    CACHE.mkdir(exist_ok=True)
    raw = path.read_bytes()
    sha = hashlib.sha256(raw).hexdigest()
    pk = CACHE / f"{market}_{sha[:12]}.pkl"
    p = _profile.PROFILES[pkey]
    dev = p.periods["development"]
    if pk.exists():
        t, o, h, l, c = pickle.loads(pk.read_bytes())
    else:
        rows = json.loads(raw)["rows"]
        rows.sort(key=lambda r: r["time"])
        keep = []
        for r in rows:
            if hours_only and _cme.closed(datetime.fromtimestamp(r["time"] / 1000, UTC)) is not None:
                continue
            keep.append(r)
        t = np.array([r["time"] for r in keep], dtype=np.int64)
        o, h, l, c = (np.array([float(r[k]) for r in keep]) for k in ("open", "high", "low", "close"))
        pk.write_bytes(pickle.dumps((t, o, h, l, c)))
    return Minutes(market, t, o, h, l, c, sha, float(p.fee_rate), float(p.units.primary_slippage),
                   float(p.units.tick), (_ms(dev[0]), _ms(dev[1])))


@dataclass
class Candles:
    tf: int  # minutes
    t: np.ndarray  # ms open
    o: np.ndarray
    h: np.ndarray
    l: np.ndarray
    c: np.ndarray
    m0: np.ndarray  # index of first minute
    m1: np.ndarray  # index past last minute


def candles(m: Minutes, tf: int) -> Candles:
    """Timeframe candles from the minutes on UTC epoch boundaries (buckets with no minute do not exist)."""
    b = m.t // (tf * MIN)
    starts = np.flatnonzero(np.r_[True, b[1:] != b[:-1]])
    ends = np.r_[starts[1:], len(b)]
    return Candles(tf, b[starts] * tf * MIN, m.o[starts], np.maximum.reduceat(m.h, starts),
                   np.minimum.reduceat(m.l, starts), m.c[ends - 1], starts, ends)


def ema(x: np.ndarray, n: int) -> np.ndarray:
    k = 2.0 / (n + 1)
    out = np.empty_like(x)
    e = x[0]
    for i, v in enumerate(x):
        e = v * k + e * (1 - k)
        out[i] = e
    return out


def session_of(ms: int, market: str) -> str:
    return _sc.session_of(int(ms), MARKETS[market][0])
