"""CoinDCX's spread every minute (cost-1, owner 1 Jan 2027: "dynamic spreads … so net returns reflect true execution
profit"): the top of the public futures order book of every live CoinDCX market, once a minute, so backtests learn each
market's spread by the hour (strategies/costs.build_profile). Read-only public data, no key, no orders; the same endpoint
as the news recorder (news/book.py snap).

Job `spread-book` (ops/linux/sentinel_job.py). Files: storage/bot-sentinel/costs/books/<market>_<YYYY-MM>.jsonl, one line a
minute: {"at_ms", "bid", "ask", "bid_qty", "ask_qty"} (about 90 KB a market a day).
"""
from __future__ import annotations

import json
import time

from bots.tradegenome_sentinel import markets as registry
from bots.tradegenome_sentinel.data import native

OUT = native.STORAGE / "costs" / "books"
EVERY_S = 60


def top(book: dict) -> dict | None:
    """{bid, ask, bid_qty, ask_qty} of a CoinDCX book answer, or None when it has no two sides."""
    try:
        asks = {float(p): float(q) for p, q in (book.get("asks") or {}).items()}
        bids = {float(p): float(q) for p, q in (book.get("bids") or {}).items()}
    except (TypeError, ValueError):
        return None
    if not asks or not bids:
        return None
    a, b = min(asks), max(bids)
    return {"bid": b, "ask": a, "bid_qty": bids[b], "ask_qty": asks[a]} if a >= b > 0 else None


def once(now_ms: int | None = None, snap=None) -> int:
    """One minute's line for every live CoinDCX market; the number written."""
    from bots.tradegenome_sentinel.news import book
    snap = snap or book.snap
    at = now_ms or int(time.time() * 1000)
    month = time.strftime("%Y-%m", time.gmtime(at / 1000))
    OUT.mkdir(parents=True, exist_ok=True)
    n = 0
    for m in (m for m in registry.every() if m.venue == "coindcx" and m.live):
        got = top(snap(m.pair))
        if got:
            with open(OUT / f"{m.key}_{month}.jsonl", "a", encoding="utf-8") as fh:
                fh.write(json.dumps({"at_ms": at, **got}) + "\n")
            n += 1
    return n


def run() -> None:
    while True:
        start = time.time()
        try:
            once()
        except Exception as e:  # noqa: BLE001 - a missed minute is a gap, never fatal
            print(f"spread-book: {type(e).__name__}: {e}"[:200], flush=True)
        time.sleep(max(1.0, EVERY_S - (time.time() - start)))


if __name__ == "__main__":
    run()
