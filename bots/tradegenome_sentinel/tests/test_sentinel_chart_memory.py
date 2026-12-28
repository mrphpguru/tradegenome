"""The chart's memory savings change nothing in what is answered (doc 96 §7.5, 28 Dec 2026)."""
from __future__ import annotations

import json
import time
from datetime import datetime, timedelta, timezone
from decimal import Decimal
from types import SimpleNamespace

from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import build
from bots.tradegenome_sentinel.live.feed import LiveCache
from bots.tradegenome_sentinel.live.source import BarRows, LiveSource, candle_bar
from bots.tradegenome_sentinel.store.candles import Candle
from bots.tradegenome_sentinel.viewer.fixed_ema import FixedEma
from bots.tradegenome_sentinel.viewer.state import State

UTC = timezone.utc
T0 = datetime(2026, 3, 3, 10, 0, tzinfo=UTC)
M = timedelta(minutes=1)


def minutes(n, hole=()):
    p = [Decimal(x) for x in ("10", "12", "9", "11")]
    return {T0 + M * i: Bar(Timeframe.M1, T0 + M * i, *p, Decimal(1)) for i in range(n) if i not in hole}


def test_series_answers_and_shares_its_times():
    m1 = minutes(20, hole={7})
    s = build(Timeframe.M1, m1, None, T0 + M * 20, start=T0)
    assert s._closes == [e.closes_at for e in s.entries] and len(s) == 20
    assert [s.index_of(e.opened_at) for e in s.entries] == list(range(20)) and s.index_of(T0 - M) is None
    assert [s.first_index_from(T0 + timedelta(seconds=30 + 60 * i)) for i in range(20)] == list(range(1, 21))
    assert s._closes[0] is s.entries[1].opened_at is m1[T0 + M].opened_at
    rows = BarRows(s)
    want = [(e.opened_at, e.closes_at, e.bar) for e in s.entries if e.valid]
    assert list(rows) == want == list(rows) and len(rows) == 19 and rows[-1] == want[-1] and rows[2:4] == want[2:4]


def candle(close="11"):
    return Candle("P", "1", int(T0.timestamp() * 1000), *(Decimal(x) for x in ("10", "12", "9", close)), Decimal(5))


def test_a_live_minute_has_one_bar_until_its_candle_changes():
    src = SimpleNamespace(_live_bars={})
    a, b = candle(), candle("11.5")
    first = LiveSource._bar_of(src, a)
    assert first == candle_bar(a) and LiveSource._bar_of(src, a) is first
    assert LiveSource._bar_of(src, b) == candle_bar(b) != first


def test_the_recording_keeps_every_number_as_written(tmp_path):
    t = int(T0.timestamp() * 1000)
    rows = [{"t": t + i * 60_000, "o": "1.0", "h": "1.00", "l": "1.0", "c": "1.00", "v": None if i else "2.50", "sha": "x",
             "fetched_at_ms": t + i * 60_000 + 90_000} for i in range(2)]
    (tmp_path / "2026-03-03.jsonl").write_text("\n".join(map(json.dumps, rows)))
    got, _ = LiveCache(tmp_path, "P").load()
    assert [[str(x) for x in (c.open, c.high, c.low, c.close, c.volume)] for c in got.values()] == \
        [["1.0", "1.00", "1.0", "1.00", "2.50"], ["1.0", "1.00", "1.0", "1.00", "None"]]


def test_an_ema_line_nobody_asks_for_is_dropped_and_comes_back_the_same():
    rows = [(i * 60, i * 60 + 60, 1.0, 2.0, 0.5, 1.0 + i) for i in range(30)]
    st = SimpleNamespace(FEMA_IDLE_S=State.FEMA_IDLE_S, _fema=FixedEma(), _fema_wk={("all", "1M"): rows, ("weekend", "1M"): rows},
                         _fema_wk_used={"all": time.monotonic() - 3600, "weekend": time.monotonic()},
                         _fema_wk_ema={"all": FixedEma()})
    was = st._fema.get(lambda tf: rows, 1, 60, 5, "close")
    State._drop_idle_fema(st)
    assert len(st._fema.cache) == 1 and list(st._fema_wk) == [("weekend", "1M")] and st._fema_wk_ema == {}
    st._fema.used = {k: time.monotonic() - 3600 for k in st._fema.used}
    State._drop_idle_fema(st)
    assert st._fema.cache == {} and st._fema.get(lambda tf: rows, 1, 60, 5, "close") == was
