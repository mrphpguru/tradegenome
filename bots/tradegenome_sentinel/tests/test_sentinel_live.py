"""Live viewer: the read-only CoinDCX 1M feed (live/feed.py), the live source (live/source.py), the review guard and
the replay-clock helpers (viewer/static/replay.js). Deterministic fixtures, a scripted fake API and a manual clock —
no network, no dependence on the market being open."""
import json
import shutil
import subprocess
from dataclasses import replace
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import UTC, Timeframe
from bots.tradegenome_sentinel.facts.liquidity import liquidity_facts
from bots.tradegenome_sentinel.facts.zones import zone_facts
from bots.tradegenome_sentinel.instrument import pipeline
from bots.tradegenome_sentinel.instrument import profile as ip
from bots.tradegenome_sentinel.live import feed as lf
from bots.tradegenome_sentinel.live.source import LiveSource, compare_facts, fact_dict
from bots.tradegenome_sentinel.tests.test_sentinel_facts import noisy, series_from
from bots.tradegenome_sentinel.viewer import server

D = Decimal
M = timedelta(minutes=1)
T0 = datetime(2026, 4, 13, 10, 0, tzinfo=UTC)  # Monday, open market
REPLAY_JS = Path(__file__).resolve().parents[1] / "viewer/static/replay.js"


def ms(t):
    return int(t.timestamp() * 1000)


def row(t, o="4000.10", h="4001.20", lo="3999.90", c="4000.50", v="12.345"):
    return {"time": ms(t), "open": D(o), "high": D(h), "low": D(lo), "close": D(c), "volume": None if v is None else D(v)}


class Clock:
    def __init__(self, t):
        self.t = t

    def __call__(self):
        return self.t


class FakeAPI:
    """Serves minute rows in [from, to) like the CoinDCX endpoint (the forming minute included); `script` holds
    responses to return instead, one per call (lf.Fetch objects or a callable)."""

    def __init__(self, clock, rows=None):
        self.clock, self.rows, self.script, self.calls = clock, dict(rows or {}), [], []

    def __call__(self, start, end):
        self.calls.append((start, end))
        if self.script:
            r = self.script.pop(0)
            return r(start, end) if callable(r) else r
        data = [r for t, r in sorted(self.rows.items()) if start <= t < end and t <= self.clock.t]
        return lf.Fetch(200, {"s": "ok" if data else "no_data", "data": data})


def minutes(start, n, **kw):
    return {start + M * i: row(start + M * i, **kw) for i in range(n)}


def make_feed(rows, now, start=T0, cache=None):
    clock = Clock(now)
    api = FakeAPI(clock, rows)
    return lf.LiveFeed(ms(start), get=api, clock=clock, cache=cache), api, clock


# ---- live ingestion -----------------------------------------------------------------------------------------------

def test_incremental_fetch_with_overlap_and_no_duplicates():
    rows = minutes(T0, 30)
    feed, api, clock = make_feed(rows, T0 + M * 10 + timedelta(seconds=20))  # minute 10 is forming
    assert feed.poll() == 10 and sorted(feed.candles) == [ms(T0 + M * i) for i in range(10)]
    assert feed.forming is not None and feed.forming.open_ms == ms(T0 + M * 10)
    clock.t = T0 + M * 20 + timedelta(seconds=lf.SETTLE_SECONDS)  # minute 19 has settled
    assert feed.poll() == 10
    start, _ = api.calls[-1]
    assert start == T0 + M * 10 - M * lf.OVERLAP_MINUTES  # newest stored close minus the overlap, not the history
    assert len(feed.candles) == 20 and feed.version == 2
    assert feed.poll() == 0 and feed.version == 2  # nothing new: repeated rows are absorbed


def test_out_of_order_and_repeated_rows_are_stored_once():
    data = [row(T0 + M * 2), row(T0), row(T0 + M), row(T0), row(T0 + M * 2)]
    feed, api, _ = make_feed({}, T0 + M * 5)
    api.script.append(lf.Fetch(200, {"s": "ok", "data": data}))
    assert feed.poll() == 3 and sorted(feed.candles) == [ms(T0 + M * i) for i in range(3)]


def test_forming_candle_is_never_stored_and_is_completed_on_a_later_poll():
    rows = minutes(T0, 3)
    feed, _, clock = make_feed(rows, T0 + M * 2 + timedelta(seconds=30))
    feed.poll()
    assert ms(T0 + M * 2) not in feed.candles and feed.forming.open_ms == ms(T0 + M * 2)
    clock.t = T0 + M * 3 + timedelta(seconds=lf.SETTLE_SECONDS)  # closed and settled
    feed.poll()
    assert ms(T0 + M * 2) in feed.candles and feed.forming is None


def test_timeout_backs_off_never_invents_data_and_recovers():
    rows = minutes(T0, 5)
    feed, api, clock = make_feed(rows, T0 + M * 5)
    feed.poll()
    assert feed.status()["state"] == lf.LIVE
    api.script += [lf.Fetch(None, None, "TimeoutError: timed out")] * 3
    before = dict(feed.candles)
    for k in range(3):
        clock.t += timedelta(seconds=20)
        feed.poll()
    assert feed.candles == before and feed.failures == 3 and "timed out" in feed.last_error
    assert feed.next_due - clock.t == timedelta(seconds=min(lf.POLL_SECONDS * 2 ** 3, lf.MAX_BACKOFF_SECONDS))
    assert feed.status()["state"] == lf.STALE  # last success 60 s ago, newer than DISCONNECTED_AFTER
    clock.t += timedelta(seconds=40)
    assert feed.status()["state"] == lf.DISCONNECTED
    api.rows.update(minutes(T0 + M * 5, 2))
    clock.t = T0 + M * 7 + timedelta(seconds=2)
    feed.poll()
    assert feed.status()["state"] == lf.LIVE and feed.failures == 0 and feed.last_error is None


def test_rate_limit_honours_retry_after():
    feed, api, clock = make_feed({}, T0)
    api.script.append(lf.Fetch(429, None, "HTTP 429 Too Many Requests", retry_after=300))
    feed.poll()
    assert feed.next_due - clock.t == timedelta(seconds=300) and feed.last_success is None
    assert feed.status()["state"] == lf.DISCONNECTED


def test_empty_and_malformed_responses():
    feed, api, clock = make_feed({}, T0 + M * 10)
    api.script += [lf.Fetch(200, {"s": "no_data"}), lf.Fetch(200, {"s": "error", "message": "bad pair"}),
                   lf.Fetch(200, ["not", "a", "dict"])]
    assert feed.poll() == 0 and feed.last_success == clock.t and feed.failures == 0
    assert feed.status()["state"] == lf.STALE  # polls work but no candle: never LIVE without data
    feed.poll()
    assert feed.failures == 1 and "unexpected payload" in feed.last_error
    feed.poll()
    assert feed.failures == 2 and not feed.candles


def test_market_closed_is_reported_instead_of_stale():
    sat = datetime(2026, 4, 18, 12, 0, tzinfo=UTC)
    feed, api, clock = make_feed(minutes(T0, 3), sat, start=T0)
    feed.poll()
    assert feed.status()["state"] == lf.MARKET_CLOSED and feed.status()["market_window"] == "weekend"


def test_revision_is_counted_once_and_never_applied(tmp_path):
    cache = lf.LiveCache(tmp_path)
    feed, api, clock = make_feed(minutes(T0, 3), T0 + M * 3, cache=cache)
    feed.poll()
    original = feed.candles[ms(T0 + M)]
    api.rows[T0 + M] = row(T0 + M, c="4000.60")
    for _ in range(3):
        clock.t += timedelta(seconds=15)
        feed.poll()
    assert feed.candles[ms(T0 + M)] == original and feed.revisions == 1
    again, revs = lf.LiveCache(tmp_path).load()
    assert again[ms(T0 + M)] == original and len(revs) == 1
    reloaded = lf.LiveFeed(ms(T0), get=api, clock=clock, cache=lf.LiveCache(tmp_path))
    assert reloaded.revisions == 1 and reloaded.candles == feed.candles


def test_fractional_volume_and_precision_are_exact_and_unrepresentable_values_are_rejected():
    feed, api, _ = make_feed({}, T0 + M * 5)
    api.script.append(lf.Fetch(200, {"s": "ok", "data": [row(T0, v="244.871234"), row(T0 + M, c="4000.1234567"),
                                                         row(T0 + M * 2, lo="4002")]}))  # 7 dp; low > close
    feed.poll()
    assert feed.candles[ms(T0)].volume == D("244.871234") and list(feed.candles) == [ms(T0)]
    assert feed.rejected == 2


def test_backfill_pages_through_a_long_gap_in_one_poll():
    feed, api, _ = make_feed(minutes(T0, 3), T0 + timedelta(days=9), start=T0 - timedelta(days=8))
    feed.poll()
    assert len(api.calls) >= 2 and len(feed.candles) == 3
    assert all(b - a <= timedelta(minutes=lf.PAGE_MINUTES) for a, b in api.calls)


def test_cache_is_append_only_jsonl(tmp_path):
    cache = lf.LiveCache(tmp_path)
    feed, _, clock = make_feed(minutes(T0, 4), T0 + M * 4 + timedelta(seconds=lf.SETTLE_SECONDS), cache=cache)
    feed.poll()
    text = (tmp_path / "2026-04-13.jsonl").read_text(encoding="utf-8")
    clock.t += timedelta(seconds=30)
    feed.poll()
    assert (tmp_path / "2026-04-13.jsonl").read_text(encoding="utf-8") == text  # nothing new → nothing written


# ---- power cut: damaged recordings and holes ---------------------------------------------------------------------


def recorded_row(t, fetched=None):
    c, _, _ = lf.parse([row(t)], lf.PAIR, lf.RESOLUTION, 2 ** 62)
    return json.dumps(lf._row(c[0], fetched or ms(t) + 90_000))


def test_load_survives_a_power_cut_tail_and_rescues_a_row_glued_after_it(tmp_path):
    good = [recorded_row(T0 + M * i) for i in range(3)]
    (tmp_path / "2026-04-13.jsonl").write_bytes(
        (good[0] + "\n").encode() + b"\0" * 200 + (good[1] + "\n").encode() + b'{"t": 12, "o":\n' + (good[2] + "\n").encode())
    cache = lf.LiveCache(tmp_path)
    candles, _ = cache.load()
    assert sorted(candles) == [ms(T0 + M * i) for i in range(3)]
    assert cache.damaged == 1


def test_a_file_of_only_nul_bytes_counts_as_damaged(tmp_path):
    (tmp_path / "2026-04-13.jsonl").write_bytes(b"\0" * 500)
    cache = lf.LiveCache(tmp_path)
    assert cache.load()[0] == {} and cache.damaged == 1


def test_append_never_glues_a_row_onto_a_torn_line(tmp_path):
    p = tmp_path / "2026-04-13.jsonl"
    p.write_bytes(b"\0" * 50)
    cache = lf.LiveCache(tmp_path)
    c, _, _ = lf.parse([row(T0)], lf.PAIR, lf.RESOLUTION, 2 ** 62)
    cache.append(c, ms(T0) + 90_000)
    assert ms(T0) in cache.load()[0]
    assert p.read_bytes().splitlines()[0] == b"\0" * 50  # the file itself is not rewritten


def _hole_feed(tmp_path, recorded, start, now, rows):
    (tmp_path / "2026-04-13.jsonl").write_text("".join(recorded_row(T0 + M * i) + "\n" for i in recorded), encoding="utf-8")
    return make_feed(rows, now, start=start, cache=lf.LiveCache(tmp_path))


def test_refill_fills_a_hole_behind_start_for_the_files_but_not_the_feed(tmp_path):
    """The 2026-11-02 case: the archive moved start past the outage, so poll() would never ask for those minutes."""
    start = T0 + M * 10
    feed, api, _ = _hole_feed(tmp_path, [0, 1], start, T0 + M * 20, minutes(T0, 20))
    assert feed.refill_holes() == 8
    assert sorted(lf.LiveCache(tmp_path).load()[0]) == [ms(T0 + M * i) for i in range(10)]
    assert feed.candles == {}  # below start: the archive serves them to the viewer
    assert feed.refilled == 8 and len(api.calls) == 1


def test_refill_inside_the_live_range_joins_the_feed_with_its_real_fetch_time(tmp_path):
    feed, _, clock = _hole_feed(tmp_path, [0, 1, 4], T0, T0 + M * 20, minutes(T0, 5))
    assert feed.refill_holes() == 2
    assert sorted(feed.candles) == [ms(T0 + M * i) for i in range(5)]
    assert feed.available_ms[ms(T0 + M * 2)] == ms(clock.t)


def test_refill_asks_nothing_without_holes_or_on_a_fresh_recording(tmp_path):
    feed, api, _ = _hole_feed(tmp_path, [0, 1, 2], T0, T0 + M * 20, minutes(T0, 3))
    assert feed.refill_holes() == 0 and api.calls == []
    fresh, api2, _ = make_feed(minutes(T0, 3), T0 + M * 20, cache=lf.LiveCache(tmp_path / "new"))
    assert fresh.refill_holes() == 0 and api2.calls == []


def test_refill_leaves_a_no_trade_minute_missing_and_survives_a_failed_fetch(tmp_path):
    rows = minutes(T0, 5)
    del rows[T0 + M * 3]
    feed, _, _ = _hole_feed(tmp_path, [0, 1, 4], T0, T0 + M * 20, rows)
    assert feed.refill_holes() == 1 and ms(T0 + M * 3) not in feed.candles
    (tmp_path / "x").mkdir()
    down, api, _ = _hole_feed(tmp_path / "x", [0, 4], T0, T0 + M * 20, rows)
    api.script = [lf.Fetch(None, None, "URLError")]
    assert down.refill_holes() == 0


# ---- live source: aggregation, no premature completion, replay views ------------------------------------------

WINDOWS = {Timeframe.M1: timedelta(hours=4), Timeframe.M3: timedelta(hours=8), Timeframe.M5: timedelta(hours=12), Timeframe.M15: timedelta(days=2),
           Timeframe.H1: timedelta(days=7), Timeframe.H4: timedelta(days=30)}
START, GATED_END = datetime(2026, 4, 6, 0, 0, tzinfo=UTC), datetime(2026, 4, 14, 0, 0, tzinfo=UTC)


def noisy_rows(a, b):
    return {t: {"time": ms(t), "open": x.open, "high": x.high, "low": x.low, "close": x.close, "volume": x.volume}
            for t, x in noisy(START, b).items() if t >= a}  # one continuous series, sliced


def live_source(now, gated_end=GATED_END, rows=None, archive=None, end=None):
    data = noisy(START, end or now)
    gated = {t: b for t, b in data.items() if t < gated_end}
    api_rows = rows if rows is not None else noisy_rows(gated_end, end or now)
    feed, api, clock = make_feed(api_rows, now, start=gated_end)
    src = LiveSource(gated, gated_end, archive or {}, feed, None, WINDOWS, history_start=START)
    return src, feed, api, clock


def test_higher_timeframes_never_complete_early_and_the_forming_candle_is_flagged():
    now = datetime(2026, 4, 14, 10, 7, 30, tzinfo=UTC)
    src, feed, *_ = live_source(now, end=now + M)
    feed.poll()
    end, bars, forming, _ = src.latest_bars()
    assert end == datetime(2026, 4, 14, 10, 7, tzinfo=UTC)
    assert all(b["ct"] <= int(end.timestamp()) for tf in bars for b in bars[tf])
    assert bars["15M"][-1]["ct"] == int(datetime(2026, 4, 14, 10, 0, tzinfo=UTC).timestamp())  # 10:00–10:15 not complete
    f15 = forming["15M"]
    assert f15["forming"] and f15["t"] == int(datetime(2026, 4, 14, 10, 0, tzinfo=UTC).timestamp())
    m1 = src.merged_m1()
    mins = [m1[datetime(2026, 4, 14, 10, k, tzinfo=UTC)] for k in range(7)]
    assert D(f15["o"]) == mins[0].open and D(f15["h"]) >= max(b.high for b in mins)
    assert D(f15["c"]) == feed.forming.close and f15["missing_minutes"] == 0


def test_a_missing_minute_makes_its_buckets_invalid_not_complete():
    now = datetime(2026, 4, 14, 11, 0, 30, tzinfo=UTC)
    rows = noisy_rows(GATED_END, now + M)
    del rows[datetime(2026, 4, 14, 10, 31, tzinfo=UTC)]
    src, feed, *_ = live_source(now, rows=rows, end=now + M)
    feed.poll()
    _, bars, _, _ = src.latest_bars()
    opens = {tf: {b["t"] for b in bars[tf]} for tf in bars}
    for tf, o in (("1M", "10:31"), ("3M", "10:30"), ("5M", "10:30"), ("15M", "10:30"), ("1H", "10:00")):
        t = int(datetime.fromisoformat(f"2026-04-14T{o}:00+00:00").timestamp())
        assert t not in opens[tf], tf


def test_no_bar_opens_inside_the_daily_break_and_the_gap_is_not_counted_missing():
    now = datetime(2026, 4, 14, 23, 30, 30, tzinfo=UTC)  # break 21:00–22:00 UTC (17:00–18:00 New York, EDT)
    src, feed, *_ = live_source(now, rows={t: r for t, r in noisy_rows(GATED_END, now + M).items()
                                           if not (datetime(2026, 4, 14, 21, 0, tzinfo=UTC) <= t < datetime(2026, 4, 14, 22, 0, tzinfo=UTC))},
                                end=now + M)
    feed.poll()
    _, bars, _, _ = src.latest_bars()
    lo, hi = datetime(2026, 4, 14, 21, 0, tzinfo=UTC).timestamp(), datetime(2026, 4, 14, 22, 0, tzinfo=UTC).timestamp()
    for tf in ("1M", "3M", "5M", "15M", "1H"):
        assert not [b for b in bars[tf] if lo <= b["t"] < hi], tf
    snap = src.rebuild()
    assert snap["missing_open_minutes"] == []


def test_live_facts_equal_a_direct_lq05_build_and_rebuilds_never_revise_what_was_shown():
    now = datetime(2026, 4, 15, 12, 0, 30, tzinfo=UTC)
    src, feed, api, clock = live_source(now, end=datetime(2026, 4, 16, 12, 0, tzinfo=UTC))
    feed.poll()
    snap1 = src.rebuild()
    full = series_from(noisy(START, snap1["asof"]), START, snap1["asof"])
    with definition.active(definition.LQ05):
        direct = [fact_dict(f) for f in sorted(liquidity_facts(full) + zone_facts(full), key=lambda f: (f.confirmed_at, f.kind))]
    assert compare_facts(direct, snap1["source"]["facts"], snap1["asof_ms"]) == []
    clock.t = datetime(2026, 4, 16, 9, 0, 30, tzinfo=UTC)
    feed.poll()
    snap2 = src.rebuild()
    assert snap2["asof"] > snap1["asof"] and src.revisions == []
    assert compare_facts(snap1["source"]["facts"], snap2["source"]["facts"], snap1["asof_ms"]) == []


def test_a_rebuild_reusing_the_old_candles_equals_the_full_computation():
    end = datetime(2026, 4, 16, 12, 0, tzinfo=UTC)
    src, *_ = live_source(end, end=end)
    data = noisy(START, end)

    def same(m1, upto):
        got = src._series(m1, upto)
        want = series_from(m1, START, upto)
        for tf in want:
            assert got[tf].entries == want[tf].entries, tf

    def upto(t, drop=()):
        return {k: b for k, b in data.items() if k < t and k not in drop}

    t = datetime(2026, 4, 15, 9, 7, tzinfo=UTC)
    same(upto(t), t)  # first build: nothing to reuse
    assert src._series_cache[3] == t
    kept = src._series_cache[2][Timeframe.M1].entries[0]
    same(upto(t), t)  # no new minute
    assert src._series_cache[2][Timeframe.M1].entries[0] is kept  # reused, not recomputed
    t += M
    same(upto(t), t)  # one new minute
    t += 3 * M
    same(upto(t), t)
    t += timedelta(hours=9)  # a hole of hours in the feed: its minutes stay invalid entries
    hole = {k for k in data if t - timedelta(hours=9) <= k < t - M}
    same(upto(t, hole), t)
    assert src._series_cache[2][Timeframe.M1].entries[0] is kept
    filled = upto(t)  # the hole is refilled: an older minute changed
    same(filled, t)
    assert src._series_cache[2][Timeframe.M1].entries[0] is kept
    old = datetime(2026, 4, 15, 8, 0, tzinfo=UTC)
    changed = {**filled, old: replace(filled[old], close=filled[old].close + D("0.01"))}  # a different copy of an old minute
    same(changed, t)
    gone = {k: b for k, b in changed.items() if k != old}  # a minute removed: all of it again
    same(gone, t)
    assert src._series_cache[2][Timeframe.M1].entries[0] is not kept


@pytest.mark.parametrize("key", sorted(ip.PROFILES))  # a new instrument joins this test by being in PROFILES
def test_every_instrument_reuses_old_candles_with_the_full_result_and_filled_minutes(key):
    end = datetime(2026, 4, 16, 12, 0, tzinfo=UTC)
    src, *_ = live_source(end, end=end)
    src.profile = ip.get(key)
    assert src.profile.key == key
    data = noisy(START, end)
    t = datetime(2026, 4, 15, 9, 7, tzinfo=UTC)
    hole = t + 2 * M  # one missing minute: a filling profile fills it only once the minute after it exists
    first = None
    for upto in (t, t + M, t + 2 * M, t + 3 * M, t + 4 * M):
        m1, _ = pipeline.fill_no_trade(src.profile, {k: b for k, b in data.items() if k < upto and k != hole})
        got = src._series(m1, upto)
        want = series_from(m1, START, upto)
        for tf in want:
            assert got[tf].entries == want[tf].entries, (key, tf, upto)
        first = first or got[Timeframe.M1].entries[0]
        assert got[Timeframe.M1].entries[0] is first  # old candles reused for this instrument too


def test_compare_facts_detects_a_silent_revision():
    f = {"id": "a", "kind": "fvg", "tf": "1H", "side": "bull", "price": "1", "formed_at": "2026-04-14T00:00:00+00:00",
         "confirmed_at_ms": 10, "events": [{"kind": "touch", "at_ms": 20}]}
    g = {**f, "events": [{"kind": "touch", "at_ms": 25}]}
    assert compare_facts([f], [g], 30) == ["a"] and compare_facts([f], [g], 15) == []
    assert compare_facts([f], [], 30) == ["a"]


def test_replay_day_from_live_source_hides_everything_after_the_day_and_after_the_data():
    now = datetime(2026, 4, 15, 6, 0, 30, tzinfo=UTC)
    src, feed, *_ = live_source(now, end=now + M)
    feed.poll()
    snap = src.rebuild()
    day = src.day(datetime(2026, 4, 15, tzinfo=UTC), datetime(2026, 4, 16, tzinfo=UTC))
    cap = min(day["end"], int(snap["asof"].timestamp()))
    assert all(b["ct"] <= cap for tf in day["bars"] for b in day["bars"][tf])
    assert all(f["confirmed_at_ms"] <= day["end"] * 1000 for f in day["facts"])
    assert all(e["at_ms"] <= day["end"] * 1000 for f in day["facts"] for e in f["events"])
    assert day["source"] == "live" and day["data_end"] == int(snap["asof"].timestamp())


def test_replay_keeps_working_when_the_feed_disconnects_and_live_resumes_at_the_latest_close():
    now = datetime(2026, 4, 15, 6, 0, 30, tzinfo=UTC)
    src, feed, api, clock = live_source(now, end=datetime(2026, 4, 15, 8, 0, tzinfo=UTC))
    feed.poll()
    src.rebuild()
    api.script += [lf.Fetch(None, None, "ConnectionError: reset")] * 20
    for _ in range(10):
        clock.t += timedelta(seconds=30)
        feed.poll()
    assert src.status()["state"] == lf.DISCONNECTED
    day = src.day(datetime(2026, 4, 15, tzinfo=UTC), datetime(2026, 4, 16, tzinfo=UTC))
    assert day["bars"]["15M"] and day["facts"] is not None
    api.script.clear()
    clock.t = datetime(2026, 4, 15, 7, 30, 20, tzinfo=UTC)
    feed.poll()
    view = src.live_view()
    assert view["asof"] == int(datetime(2026, 4, 15, 7, 30, tzinfo=UTC).timestamp())
    assert view["status"]["state"] == lf.LIVE and view["forming"]["1H"]["forming"]


def test_source_precedence_gated_over_archive_over_live_with_conflicts_counted():
    now = datetime(2026, 4, 14, 1, 0, 30, tzinfo=UTC)
    t = datetime(2026, 4, 14, 0, 30, tzinfo=UTC)
    rows = noisy_rows(GATED_END, now + M)
    rows[t] = {**rows[t], "close": rows[t]["close"] + D("0.01"), "high": rows[t]["high"] + D("0.01")}
    archived = {k: v for k, v in noisy(START, now).items() if GATED_END <= k <= t}
    src, feed, *_ = live_source(now, rows=rows, archive=archived, end=now + M)
    feed.poll()
    m1 = src.merged_m1()
    assert m1[t] == archived[t] and src.conflicts == 1


# ---- reviews and the replay clock (browser) --------------------------------------------------------------------

def test_reviews_cannot_be_saved_from_live_mode_or_live_data(tmp_path, monkeypatch):
    monkeypatch.setattr(server, "REVIEW_DIR", tmp_path)
    for body in ({"date": "2026-10-13", "mode": "live"}, {"date": "2026-10-12", "source": "live"}):
        with pytest.raises(ValueError):
            server.save_review(body)
    assert not list(tmp_path.iterdir())
    assert server.save_review({"date": "2026-04-16", "verdict": "match", "mode": "replay", "source": "gated"})


@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
def test_replay_clock_starts_at_the_selected_candle_and_never_shows_later_candles():
    script = """
// evaluated as a classic script, as the browser loads it (the repo's package.json makes .js files ES modules)
const R = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return Replay;")();
const bars = [0, 1, 2, 3, 4].map((i) => ({ t: 1000 + i * 900, ct: 1900 + i * 900 }));
const live = [...bars, { t: 5500, ct: 6400, forming: true }];
const pick = R.candleAt(live, 1900 + 19800, 19800);
const start = R.replayStart(pick);
const out = {
  start, forming: R.replayStart(live[5]), none: R.replayStart(null),
  visible: R.visible(live, start.asOf).map((b) => b.t),
  next: R.nextClose(live, start.asOf), next2: R.nextClose(live, 3700), last: R.nextClose(live, 5500),
  prev: R.prevClose(live, start.asOf), prev0: R.prevClose(live, 1900),
  src: [R.sourceFor("2026-10-09", "2026-10-09", true), R.sourceFor("2026-10-10", "2026-10-09", true),
        R.sourceFor("2026-10-10", "2026-10-09", false)],
  day: R.dayOf(Date.parse("2026-04-14T23:59:00Z") / 1000), shift: [R.shiftDay("2026-03-31", 1), R.shiftDay("2026-03-01", -1)],
};
process.stdout.write(JSON.stringify(out));
"""
    out = json.loads(subprocess.run(["node", "-e", script, str(REPLAY_JS)], capture_output=True, text=True,
                                    check=True).stdout)
    assert out["start"] == {"ok": True, "asOf": 2800, "day": "1970-01-01"}  # the selected candle's close, not the latest
    assert not out["forming"]["ok"] and "forming" in out["forming"]["reason"] and not out["none"]["ok"]
    assert out["visible"] == [1000, 1900]  # nothing after the replay time, never the forming candle
    assert (out["next"], out["next2"], out["last"]) == (3700, 4600, None)
    assert (out["prev"], out["prev0"]) == (1900, None)
    assert out["src"] == ["gated", "live", "none"]
    assert out["day"] == "2026-04-14" and out["shift"] == ["2026-04-01", "2026-02-28"]


def test_gated_last_day_counts_a_day_ending_at_a_market_closure_as_complete():
    assert server.gated_last_day(datetime(2026, 10, 9, 21, 0, tzinfo=UTC)).isoformat() == "2026-10-09"  # Fri close
    assert server.gated_last_day(datetime(2026, 10, 8, 12, 0, tzinfo=UTC)).isoformat() == "2026-10-07"  # mid-session
    assert server.gated_last_day(datetime(2026, 10, 9, 0, 0, tzinfo=UTC)).isoformat() == "2026-10-08"  # midnight


def test_gated_closure_window_minutes_are_kept_so_mixed_buckets_match_the_gated_build():
    fri = datetime(2026, 4, 17, 21, 30, tzinfo=UTC)  # inside the weekend closure: in the raw cache, not in the series
    now = datetime(2026, 4, 20, 1, 0, 30, tzinfo=UTC)
    data = noisy(START, now)
    src, feed, *_ = live_source(now, gated_end=datetime(2026, 4, 18, 0, 0, tzinfo=UTC), end=now + M)
    src.gated_m1 = {t: b for t, b in data.items() if t < src.gated_end}
    assert src.merged_m1()[fri] == data[fri]


# ---- settle rule (CoinDCX revises a closed minute for ~10 s; observed 2026-10-13) ---------------------------------

def test_a_minute_is_stored_only_after_it_settled_and_then_with_its_final_content():
    rows = minutes(T0, 3)
    feed, api, clock = make_feed(rows, T0 + M * 2 + timedelta(seconds=1))  # minute 1 closed 1 s ago
    feed.poll()
    assert sorted(feed.candles) == [ms(T0)]
    assert [c.open_ms for c in feed.pending] == [ms(T0 + M), ms(T0 + M * 2)] and feed.forming.open_ms == ms(T0 + M * 2)
    api.rows[T0 + M] = row(T0 + M, c="4000.60", v="13.001")  # the late update CoinDCX applies within seconds
    clock.t = T0 + M * 2 + timedelta(seconds=lf.SETTLE_SECONDS)
    feed.poll()
    assert feed.candles[ms(T0 + M)].close == D("4000.60") and feed.candles[ms(T0 + M)].volume == D("13.001")
    assert feed.revisions == 0 and [c.open_ms for c in feed.pending] == [ms(T0 + M * 2)]


def test_cache_prefers_the_first_settled_observation_over_an_earlier_premature_line(tmp_path):
    t = T0 + M
    early = lf.Candle(lf.PAIR, "1", ms(t), D("1"), D("2"), D("1"), D("1.5"), D("10"))
    final = lf.Candle(lf.PAIR, "1", ms(t), D("1"), D("2"), D("0.9"), D("1.4"), D("11"))
    later = lf.Candle(lf.PAIR, "1", ms(t), D("1"), D("2"), D("0.9"), D("1.3"), D("11"))
    cache = lf.LiveCache(tmp_path)
    cache.append([early], ms(t + M) + 300)  # 0.3 s after the close: premature
    cache.append([final], ms(t + M) + 25_000)  # settled
    cache.append([later], ms(t + M) + 60_000)  # settled and different: a revision, never applied
    got, revs = cache.load()
    assert got[ms(t)] == final and revs == {later.content_sha256}


def test_a_settling_minute_and_the_forming_minute_in_different_buckets_are_two_unfinished_candles():
    from bots.tradegenome_sentinel.live.source import provisional_bars
    m1 = {t: lf_bar for t, lf_bar in noisy(T0, T0 + M * 14).items()}
    pending = [lf.Candle(lf.PAIR, "1", ms(T0 + M * k), D("4000"), D("4001"), D("3999"), D("4000.5"), D("1")) for k in (14, 15)]
    bars15 = provisional_bars(m1, pending, Timeframe.M15)
    assert [b["t"] for b in bars15] == [int(T0.timestamp()), int((T0 + M * 15).timestamp())]
    assert all(b["forming"] for b in bars15) and bars15[0]["missing_minutes"] == 0
    assert D(bars15[0]["c"]) == D("4000.5") and bars15[0]["provisional_minutes"] == 1


# ---- off-session clarity (11_LIVE_VIEWER.md §3, amendment 2026-10-18) ----------------------------------------------

def _fresh_feed(now):
    """A feed whose last poll is now and whose newest completed minute closed one minute ago."""
    start = now.replace(second=0) - M * 10
    feed, *_ = make_feed(minutes(start, 11), now, start=start)
    feed.poll()
    return feed


@pytest.mark.parametrize("now, window", [
    (datetime(2026, 4, 18, 12, 0, 30, tzinfo=UTC), "weekend"),  # Saturday
    (datetime(2026, 4, 14, 21, 30, 30, tzinfo=UTC), "daily_break"),  # Tue 17:30 New York (EDT)
])
def test_a_fresh_feed_in_a_closed_window_is_live_off_session(now, window):
    st = _fresh_feed(now).status()
    assert st["state"] == lf.LIVE_OFF_SESSION and st["market_window"] == window
    assert st["feed_fresh"] is True and st["session_open"] is False


def test_a_fresh_feed_on_a_listed_closed_day_is_live_off_session():
    now = datetime(2026, 4, 3, 12, 0, 30, tzinfo=UTC)  # Good Friday 2026, listed from lq-0.3
    with definition.active(definition.LQ05):
        st = _fresh_feed(now).status()
    assert st["state"] == lf.LIVE_OFF_SESSION and st["market_window"] == definition.THIN_MARKET


def test_a_fresh_feed_in_the_open_session_stays_live():
    st = _fresh_feed(T0 + M * 30 + timedelta(seconds=30)).status()
    assert st["state"] == lf.LIVE and st["session_open"] is True and st["market_window"] is None


def test_stale_and_disconnected_still_win_over_the_session_flag():
    sat = datetime(2026, 4, 18, 12, 0, 30, tzinfo=UTC)
    feed = _fresh_feed(sat)
    assert feed.status(sat + timedelta(minutes=10))["state"] == lf.DISCONNECTED
    assert feed.status(sat + timedelta(seconds=60))["state"] == lf.MARKET_CLOSED  # poll 60 s old: not fresh
    assert feed.status(sat + timedelta(seconds=60))["feed_fresh"] is False


def test_weekend_minutes_update_only_the_forming_candle_and_the_session_block_names_the_friday_close():
    fri_close = datetime(2026, 4, 17, 21, 0, tzinfo=UTC)  # 17:00 New York (EDT)
    now = datetime(2026, 4, 18, 1, 51, 30, tzinfo=UTC)
    src, feed, *_ = live_source(now, end=now + M)
    feed.poll()
    end, bars, forming, _ = src.latest_bars()
    assert end == now.replace(second=0)  # the feed clock: weekend minutes are stored
    for tf in ("3M", "5M", "15M", "1H"):
        assert bars[tf][-1]["ct"] == int(fri_close.timestamp()), tf  # completed session bars stop at the close
        assert forming[tf]["forming"] and forming[tf]["t"] > int(fri_close.timestamp()), tf
    assert D(forming["3M"]["c"]) == feed.forming.close
    v = src.live_view()
    s = v["session"]
    assert s["open"] is False and s["window"] == "weekend" and s["feed_fresh"] is True
    assert s["last_session_bar_close"] == int(fri_close.timestamp())
    assert D(s["latest_price"]) == feed.forming.close and s["latest_price_provisional"] is True
    assert s["latest_price_at"] == int(now.replace(second=0).timestamp())
    assert v["status"]["state"] == lf.LIVE_OFF_SESSION
    assert v["status"]["last_session_bar_close"] == fri_close.isoformat()


def test_in_the_open_session_the_last_session_bar_is_the_newest_minute():
    now = datetime(2026, 4, 14, 10, 7, 30, tzinfo=UTC)
    src, feed, *_ = live_source(now, end=now + M)
    feed.poll()
    s = src.live_view()["session"]
    assert s["open"] is True and s["window"] is None
    assert s["last_session_bar_close"] == int(datetime(2026, 4, 14, 10, 7, tzinfo=UTC).timestamp())


@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
def test_viewer_session_state_reads_the_server_block_and_falls_back_for_an_older_server():
    script = """
const R = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return Replay;")();
const fri = 1776459600, sun = fri + 4 * 3600 + 51 * 60;
const forming = { "1M": { t: sun, ct: sun + 60, c: "4164.95", forming: true } };
const bars = { "1M": [], "3M": [{ t: fri - 180, ct: fri }], "4H": [{ t: fri - 3600, ct: fri + 3 * 3600 }] };
const now = R.liveSession({ status: { state: "LIVE", market_window: "weekend" }, bars, forming,
  session: { open: false, window: "weekend", last_session_bar_close: fri, latest_price: "4164.95",
             latest_price_at: sun, latest_price_provisional: true } });
const old = R.liveSession({ status: { state: "LIVE", market_window: "weekend" }, bars, forming });
const open = R.liveSession({ status: { state: "LIVE", market_window: null }, bars, forming });
const stale = R.liveSession({ status: { state: "STALE", market_window: null }, bars, forming });
const drawn = [{ t: fri - 360 }, { t: fri - 180 }, { t: sun }];
process.stdout.write(JSON.stringify({ now, old, open, stale, brk: R.breakIndex(drawn, fri),
  none: R.breakIndex([{ t: sun }], fri), nolast: R.breakIndex(drawn, null) }));
"""
    out = json.loads(subprocess.run(["node", "-e", script, str(REPLAY_JS)], capture_output=True, text=True,
                                    check=True).stdout)
    fri = 1776459600
    want = {"open": False, "window": "weekend", "lastSessionClose": fri, "price": "4164.95",
            "priceAt": fri + 4 * 3600 + 51 * 60, "provisional": True, "state": "LIVE_OFF_SESSION"}
    assert out["now"] == want and out["old"] == want  # the 4H bucket straddling the close is not a session bar
    assert out["open"]["state"] == "LIVE" and out["open"]["open"] is True
    assert out["stale"]["state"] == "STALE"
    assert (out["brk"], out["none"], out["nolast"]) == (2, 0, -1)
