"""Other markets' data and viewer plumbing (data/market_data.py, live/feed.py pair, zone-0.1 / ez-0.1 scope; doc 31 §6).

Network calls are faked: these tests never reach CoinDCX.
"""
from __future__ import annotations

import json
from datetime import datetime, timedelta, timezone
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel.data import market_data as md
from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.data.bars import Timeframe
from bots.tradegenome_sentinel.data.loader import load_cache
from bots.tradegenome_sentinel.instrument import pipeline
from bots.tradegenome_sentinel.instrument import profile as ip
from bots.tradegenome_sentinel.data.bars import Bar
from bots.tradegenome_sentinel.live import feed as lf
from bots.tradegenome_sentinel.viewer import entry_overlay as eo
from bots.tradegenome_sentinel.viewer import zones01_overlay as z01

UTC = timezone.utc
GAS = ip.get("natgas")
T0 = datetime(2026, 4, 2, 0, 0, tzinfo=UTC)  # a Thursday: open market from Wednesday 18:00 New York


def row(t: datetime, price: str) -> dict:
    p = float(price)
    return {"time": int(t.timestamp() * 1000), "open": p, "high": round(p + 0.002, 3), "low": round(p - 0.001, 3), "close": p, "volume": 10.0}


def fake_get(rows: list[dict]):
    calls = []

    def get(resolution, start, end):
        calls.append((resolution, start, end))
        data = [r for r in rows if start.timestamp() * 1000 <= r["time"] < end.timestamp() * 1000]
        return native.Response(200, {"s": "ok" if data else "no_data", "data": data})
    get.calls = calls
    return get


@pytest.fixture
def gas_profile(tmp_path, monkeypatch):
    monkeypatch.setattr(md, "root", lambda: tmp_path)
    p = ip.Profile(**{**GAS.__dict__, "history_start": T0})
    return p


def test_download_writes_golds_cache_format_for_the_profiles_pair_and_refuses_gold(gas_profile, tmp_path):
    rows = [row(T0 + timedelta(minutes=k), "3.100") for k in range(90) if k != 40]
    get = fake_get(rows)
    path = md.download(gas_profile, now=T0 + timedelta(minutes=90), get=get)
    assert path == tmp_path / GAS.storage.cache_1m and path.with_name(path.stem + "_requests.json").exists()
    body = json.loads(path.read_text(encoding="utf-8"))
    assert body["pair"] == "B-NATGAS_USDT" and body["resolution"] == "1" and body["provenance"]["profile"] == "natgas"
    s = load_cache(path, Timeframe.M1)
    assert len(s.bars) == 89 and s.bars[T0].close == Decimal("3.100")  # the loader reads it unchanged
    with pytest.raises(SystemExit, match="gold's data has its own gated pipeline"):
        md.market("xau")


def test_gate_counts_missing_open_market_minutes_closed_window_rows_and_off_grid_prices(gas_profile, tmp_path):
    t0 = datetime(2026, 4, 9, 19, 0, tzinfo=UTC)  # Thursday 15:00 New York; the daily break is 21:00-22:00 UTC (2 Apr: Good Friday eve)
    p = ip.Profile(**{**gas_profile.__dict__, "history_start": t0})
    rows = [row(t0 + timedelta(minutes=k), "3.100") for k in range(120) if k not in (10, 11, 50)]
    rows += [row(t0 + timedelta(minutes=130), "3.200"),  # 21:10: inside the daily break
             {**row(t0 + timedelta(minutes=200), "3.100"), "close": 3.1005}]  # 22:20, off the 0.001 grid
    path = md.download(p, now=t0 + timedelta(minutes=201), get=fake_get(rows))
    r = md.gate(p, path)
    assert r["missing_open_minutes"] == 3 + 20  # minutes 10, 11, 50 and 22:00-22:19 (the break is not counted)
    assert {"from": (t0 + timedelta(minutes=10)).isoformat(), "to": (t0 + timedelta(minutes=12)).isoformat(), "minutes": 2} in r["longest_missing_runs"]
    assert r["rows_in_closed_windows"] == {"daily_break": 1}
    assert r["off_tick_grid"]["count"] == 1 and any("off the 0.001 tick grid" in f for f in r["flags"])
    assert r["loader_issues"] == {}


def test_the_live_feed_records_the_profiles_pair(tmp_path):
    t = int((T0 + timedelta(minutes=1)).timestamp() * 1000)
    rows = [{"time": t + k * 60_000, "open": Decimal("3.1"), "high": Decimal("3.102"), "low": Decimal("3.099"), "close": Decimal("3.101"),
             "volume": Decimal("5")} for k in range(3)]
    feed = lf.LiveFeed(t, get=lambda a, b: lf.Fetch(200, {"s": "ok", "data": rows}), cache=lf.LiveCache(tmp_path, "B-NATGAS_USDT"),
                       pair="B-NATGAS_USDT", clock=lambda: T0 + timedelta(minutes=10))
    feed.poll()
    assert feed.candles and {c.pair for c in feed.candles.values()} == {"B-NATGAS_USDT"}
    again = lf.LiveCache(tmp_path, "B-NATGAS_USDT").load()[0]
    assert {c.pair for c in again.values()} == {"B-NATGAS_USDT"} and set(again) == set(feed.candles)
    assert lf.LiveFeed(0).pair == lf.LiveCache().pair == native.PAIR  # gold by default


def test_zone01_and_ez_replay_take_the_markets_scope_buffer_and_sealed_text():
    scope = datetime(2026, 4, 3, tzinfo=UTC)
    sealed = "Natural gas: sealed"
    assert z01.replay_day(None, None, scope, scope + timedelta(days=1), scope, sealed) == {"status": "sealed", "reason": sealed}
    assert z01.replay_day(None, None, scope - timedelta(days=1), scope, scope, sealed)["status"] == "pending"
    rd = eo.ReplayDays({}, scope, buffer=GAS.units.ez_stop_buffer, sealed=sealed)
    assert rd.buffer == Decimal("0.001") and rd.day(scope, scope + timedelta(days=1)) == {"status": "sealed", "reason": sealed}
    gold = eo.ReplayDays({}, z01.SCOPE_TO)
    assert gold.buffer == Decimal("0.5") and gold.sealed == z01.SEALED.replace("zone-0.1", "ez-0.1")


# ---- no-trade minutes (owner decision D-NG6) --------------------------------------------------------------------------------

def bars(t0, present: dict[int, str]) -> dict:
    return {t0 + timedelta(minutes=k): Bar(Timeframe.M1, t0 + timedelta(minutes=k), Decimal(p), Decimal(p) + Decimal("0.002"),
                                           Decimal(p) - Decimal("0.001"), Decimal(p), Decimal("7")) for k, p in present.items()}


def test_isolated_no_trade_minutes_are_filled_flat_at_the_previous_close_and_marked():
    t0 = datetime(2026, 4, 9, 19, 0, tzinfo=UTC)  # Thursday; open until the 21:00 UTC daily break
    m1 = bars(t0, {0: "3.100", 1: "3.101", 3: "3.105", 4: "3.104", 7: "3.110", 9: "3.111", 13: "3.2"})  # missing 2 | 5, 6 | 8 | 10-12
    one = ip.Profile(**{**GAS.__dict__, "no_trade_fill": 1})
    assert pipeline.fill_no_trade(one, m1)[1] == [t0 + timedelta(minutes=k) for k in (2, 8)]  # max run 1: (5, 6) stays missing
    out, syn = pipeline.fill_no_trade(GAS, m1)  # natural gas: runs of up to 2 (D-NG8); the 3-minute run 10-12 stays missing
    assert syn == [t0 + timedelta(minutes=k) for k in (2, 5, 6, 8)]
    b = out[t0 + timedelta(minutes=2)]
    assert (b.open, b.high, b.low, b.close, b.volume) == (Decimal("3.101"),) * 4 + (Decimal(0),)
    assert out[t0 + timedelta(minutes=6)].close == Decimal("3.104") and out[t0 + timedelta(minutes=8)].close == Decimal("3.110")
    assert t0 + timedelta(minutes=10) not in out and set(m1) <= set(out) and all(out[k] is m1[k] for k in m1)


def test_no_fill_across_a_closed_window_at_the_edges_or_for_gold():
    brk = datetime(2026, 4, 9, 20, 58, tzinfo=UTC)  # 20:58, 20:59 open; 21:00-22:00 the daily break
    m1 = bars(brk, {0: "3.1", 62: "3.2", 64: "3.3"})  # 20:58 | missing 20:59 + break | 22:00 | missing 22:01 | 22:02
    isolated_only = ip.Profile(**{**GAS.__dict__, "closed_fill": False})
    out, syn = pipeline.fill_no_trade(isolated_only, m1)
    assert syn == [brk + timedelta(minutes=63)]  # only 22:01: between two present open-market minutes
    gold_out, gold_syn = pipeline.fill_no_trade(ip.get("xau"), m1)
    assert gold_syn == [] and gold_out == m1 and ip.get("xau").no_trade_fill == 0 and GAS.no_trade_fill == 2
    t0 = datetime(2026, 4, 9, 19, 0, tzinfo=UTC)
    assert pipeline.fill_no_trade(GAS, bars(t0, {1: "3.1", 2: "3.1"}))[1] == []  # nothing before the first minute


def test_the_gate_reports_filled_and_still_missing_minutes(gas_profile):
    t0 = datetime(2026, 4, 9, 19, 0, tzinfo=UTC)
    p = ip.Profile(**{**gas_profile.__dict__, "history_start": t0})
    rows = [row(t0 + timedelta(minutes=k), "3.100") for k in range(60) if k not in (10, 20, 21, 30, 31, 32)]
    path = md.download(p, now=t0 + timedelta(minutes=60), get=fake_get(rows))
    r = md.gate(p, path)
    assert r["missing_open_minutes"] == 6 and r["no_trade_fill"]["filled_minutes"] == 3
    assert r["no_trade_fill"]["still_missing_open_minutes"] == 3 and r["no_trade_fill"]["max_run"] == 2


# ---- closed-window minutes inside a mixed 4H bucket (owner decision D-NG7) ------------------------------------------------

def test_missing_daily_break_minutes_inside_the_mixed_4h_bucket_are_filled_from_the_previous_close():
    t0 = datetime(2026, 4, 9, 20, 0, tzinfo=UTC)  # the 20:00-24:00 UTC 4H bucket; the daily break is 21:00-22:00
    m1 = bars(t0, {**{k: "3.100" for k in range(60)}, 70: "3.150", **{k: "3.200" for k in range(120, 240)}})
    out, syn = pipeline.fill_no_trade(GAS, m1)
    assert syn == [t0 + timedelta(minutes=k) for k in range(60, 120) if k != 70]
    assert out[t0 + timedelta(minutes=69)].close == Decimal("3.100") and out[t0 + timedelta(minutes=71)].close == Decimal("3.150")
    assert all(out[t].volume == 0 and out[t].high == out[t].low for t in syn) and out[t0 + timedelta(minutes=70)] is m1[t0 + timedelta(minutes=70)]
    assert pipeline.fill_counts(syn) == {"filled_minutes": 59, "open_market": 0, "closed_window": 59}
    from bots.tradegenome_sentinel.data.aggregate import aggregate
    assert t0 not in aggregate(m1, Timeframe.H4).bars and t0 in aggregate(out, Timeframe.H4).bars  # the 4H candle now builds
    assert pipeline.fill_no_trade(ip.get("xau"), m1)[1] == []  # gold: off


def test_closed_minutes_are_not_filled_in_wholly_closed_buckets_or_without_a_later_minute():
    fri = datetime(2026, 4, 10, 20, 0, tzinfo=UTC)  # Friday; the weekend starts 21:00 UTC (17:00 New York)
    sun = datetime(2026, 4, 12, 20, 0, tzinfo=UTC)  # Sunday; the market opens 22:00 UTC
    m1 = {**bars(fri, {k: "3.1" for k in range(60)}), **bars(sun, {k: "3.3" for k in range(120, 240)})}
    out, syn = pipeline.fill_no_trade(GAS, m1)
    assert syn[0] == fri + timedelta(minutes=60) and syn[-1] == sun + timedelta(minutes=119)
    assert all(t < fri + timedelta(hours=4) or t >= sun for t in syn)  # Saturday's wholly closed buckets stay empty
    assert len(syn) == 180 + 120 and out[sun + timedelta(minutes=119)].close == Decimal("3.1")
    edge = bars(fri, {k: "3.1" for k in range(60)})
    assert pipeline.fill_no_trade(GAS, edge)[1] == []  # nothing after the last minute (causal)
