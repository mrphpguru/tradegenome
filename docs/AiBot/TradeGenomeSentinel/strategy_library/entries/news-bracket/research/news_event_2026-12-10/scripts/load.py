"""Data for the news-event study (PREREGISTRATION.md). Read-only: 1M bars from instrument_bars, event times from the
News Risk Engine's reactions.json, bias runs (doc 106), all from the live tree. Silver's sealed period needs --unseal."""
from __future__ import annotations

import json
import pickle
import sys
from collections import defaultdict
from datetime import UTC, datetime
from pathlib import Path

LIVE_TREE = Path.home() / "sentinel" / "tradegenome"
sys.path.insert(0, str(LIVE_TREE))

from bots.tradegenome_sentinel.alerts import store  # noqa: E402

CACHE = Path("/tmp/claude-1000/-home-sunanda-work/e6d9077c-e07d-525e-b943-f818673fb48a/scratchpad/news_cache")
REACTIONS = LIVE_TREE / "storage" / "bot-sentinel" / "news" / "reactions.json"
MIN = 60_000
TRADE_SET = ("fomc_decision", "us_cpi", "us_jobs")
REPORT_ONLY = ("us_ppi", "us_pce", "us_gdp", "us_retail", "us_ism_mfg", "us_ism_svc", "us_claims")
SILVER_SEALED_MS = int(datetime(2026, 7, 31, 18, 30, tzinfo=UTC).timestamp() * 1000)  # 1 Aug 00:00 IST
INSTRUMENT_ID = {"xau": 52929, "xag": 52930}
MCX_GOLD_IDS = (69, 70, 71, 34082, 45032, 2007930)


def _conn():
    from bots.tradegenome_sentinel.store.db import connect
    return connect()


def _cached(name: str, build):
    CACHE.mkdir(parents=True, exist_ok=True)
    f = CACHE / f"{name}.pkl"
    if f.exists():
        return pickle.loads(f.read_bytes())
    out = build()
    f.write_bytes(pickle.dumps(out))
    return out


def bars(market: str) -> dict[int, tuple[float, float, float, float]]:
    """open ms → (o, h, l, c). Silver stops at the sealed start unless --unseal."""
    def build():
        from bots.tradegenome_sentinel.store import instrument_bars
        c = _conn()
        rows = instrument_bars.minutes(c, store.MARKETS[market].pair, 0, 4_000_000_000_000)
        c.close()
        return {int(t): (float(o), float(h), float(lo), float(cl)) for t, o, h, lo, cl in rows}
    b = _cached(market, build)
    if market == "xag" and "--unseal" not in sys.argv:
        b = {t: v for t, v in b.items() if t < SILVER_SEALED_MS}
    return b


def mcx_gold() -> dict[int, tuple[float, float, float, float]]:
    """Front month per IST day = the contract with the most 1M bars that day."""
    def build():
        c = _conn()
        cur = c.cursor()
        per: dict[int, dict] = {}
        for iid in MCX_GOLD_IDS:
            cur.execute("select ts_utc, open, high, low, close from instrument_bars where instrument_id=%s and "
                        "granularity='m1'", (iid,))
            per[iid] = {int(ts.replace(tzinfo=UTC).timestamp() * 1000): (float(o), float(h), float(lo), float(cl))
                        for ts, o, h, lo, cl in cur.fetchall()}
        c.close()
        day = lambda t: (t + 19_800_000) // 86_400_000  # noqa: E731
        counts: dict[int, dict[int, int]] = defaultdict(lambda: defaultdict(int))
        for iid, b in per.items():
            for t in b:
                counts[day(t)][iid] += 1
        front = {d: max(c_, key=c_.get) for d, c_ in counts.items()}
        return {t: v for iid, b in per.items() for t, v in b.items() if front[day(t)] == iid}
    return _cached("mcx_gold", build)


def events(market_key: str = "xau") -> list[tuple[int, str]]:
    """(release ms, type) for the trade set + report-only types; one event per minute, named by the trade set first."""
    data = json.loads(REACTIONS.read_text(encoding="utf-8"))
    by_ms: dict[int, set] = defaultdict(set)
    for k, v in data.items():
        typ = k.split(":")[0]
        if f"|{market_key}|" in k and typ in TRADE_SET + REPORT_ONLY:
            by_ms[int(v["release_ms"])].add(typ)
    out = []
    for t, types in sorted(by_ms.items()):
        main = [x for x in TRADE_SET if x in types]
        out.append((t, main[0] if main else sorted(types)[0]))
    return out


def all_event_ms() -> set[int]:
    data = json.loads(REACTIONS.read_text(encoding="utf-8"))
    return {int(v["release_ms"]) for v in data.values()}


def bias_runs(market: str) -> dict[str, list[tuple[int, str, str]]]:
    """tf → [(known_ms, label, volatility)] sorted; the label known at a time is the last row with known_ms ≤ it."""
    def build():
        c = _conn()
        cur = c.cursor()
        cur.execute("select tf, known_ms, label, volatility from market_bias_runs where instrument_id=%s "
                    "order by known_ms", (INSTRUMENT_ID[market],))
        out: dict[str, list] = defaultdict(list)
        for tf, k, lab, vol in cur.fetchall():
            out[tf].append((int(k), lab, vol))
        c.close()
        return dict(out)
    return _cached(f"bias_{market}", build)
