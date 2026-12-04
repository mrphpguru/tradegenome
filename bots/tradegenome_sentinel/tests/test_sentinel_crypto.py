"""Bitcoin and ether (68_CRYPTO_LIVE_RECORDING.md): profiles, a 24/7 live feed, and the readers' folders."""
from __future__ import annotations

import json
from datetime import UTC, datetime
from decimal import Decimal

from bots.tradegenome_sentinel.instrument import profile as ip
from bots.tradegenome_sentinel.live import feed as live_feed
from bots.tradegenome_sentinel.live.feed import Fetch, LiveCache

SAT = datetime(2026, 11, 7, 12, 0, 30, tzinfo=UTC)  # a Saturday: metals are closed, crypto trades
MS = int(SAT.timestamp() * 1000) // 60_000 * 60_000


def _rows(n):
    return [{"time": MS - (n - i) * 60_000, "open": 70000 + i, "high": 70010 + i, "low": 69990 + i, "close": 70005 + i,
             "volume": 1.5} for i in range(n)]


def test_a_crypto_feed_records_and_is_live_on_a_weekend_where_a_metals_feed_is_off_session(tmp_path):
    get = lambda a, b: Fetch(200, {"s": "ok", "data": _rows(5)})  # noqa: E731
    f = live_feed.LiveFeed(MS - 600_000, get=get, clock=lambda: SAT, cache=LiveCache(tmp_path, "B-BTC_USDT"),
                           pair="B-BTC_USDT", always_open=ip.get("btc").always_open)
    assert f.poll() == 5
    lines = [json.loads(x) for x in (tmp_path / "2026-11-07.jsonl").read_text(encoding="utf-8").splitlines()]
    assert len(lines) == 5 and lines[-1]["c"] == "70009"
    st = f.status(SAT)
    assert st["state"] == "LIVE" and st["session_open"] is True and st["feed_fresh"] is True
    metals = live_feed.LiveFeed(MS - 600_000, get=get, clock=lambda: SAT, always_open=ip.get("xag").always_open)
    metals.poll()
    assert metals.status(SAT)["state"] == "LIVE_OFF_SESSION"


def test_crypto_profiles_scale_gold_units_on_their_tick_and_record_where_the_readers_look():
    from bots.tradegenome_sentinel import markets
    from bots.tradegenome_sentinel.news import candles
    from bots.tradegenome_sentinel.status import now
    gold = ip.get("xau").units
    for key, tick, scale in (("btc", Decimal("0.1"), Decimal("27.88")), ("eth", Decimal("0.01"), Decimal("1.10"))):
        p = ip.get(key)
        assert p.always_open and p.units.tick == p.spec.tick_size == tick and p.display_decimals == markets.get(key).dp  # paused 4 Dec: no viewer / alert store row
        assert p.units.pool_floor == (gold.pool_floor * scale / tick).to_integral_value() * tick
        assert all(v % tick == 0 for v in (p.units.ez_stop_buffer, p.units.primary_slippage, *p.units.slippage_rows))
        assert now.CRYPTO[key] == p.feed_pair and candles.live_dir(key).as_posix().endswith(p.storage.live_1m)
    assert not any(ip.get(k).always_open for k in ("xau", "natgas", "xag", "cl"))
