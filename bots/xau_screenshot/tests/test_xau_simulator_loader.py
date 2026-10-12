"""Historical trade simulator — data loader (Checkpoint A). Offline: synthetic 15m/1m candles behind a fake read-only
endpoint; the pure ladder engine is the one already approved."""
import hashlib
import json
from datetime import timedelta
from decimal import Decimal

import pytest

from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, INCOMPLETE, TRAIL, horizon
from bots.xau_screenshot.backtest.replay import WINDOW, evaluate_window
from bots.xau_screenshot.coach import simulator
from bots.xau_screenshot.coach.inspector import reconstruct
from bots.xau_screenshot.coach.simulator import LoaderError, load, run_simulation
from bots.xau_screenshot.config import REPO_ROOT
from bots.xau_screenshot.market_data.candles import BAR
from bots.xau_screenshot.models import Signal

from test_xau_candle_inspector import Endpoint, first_with, history_at, market


@pytest.fixture(autouse=True)
def fresh_caches():
    simulator.clear_caches()
    yield
    simulator.clear_caches()


@pytest.fixture(scope="module")
def world():
    endpoint, first = market(3, 2)
    now = first + BAR * 372 + timedelta(minutes=7)
    h = history_at(endpoint, now)
    buy, _ = first_with(h, Signal.BUY)
    wait, _ = first_with(h, Signal.WAIT)
    return endpoint, now, h, buy, wait


def fresh(endpoint):
    return Endpoint(endpoint.rows["15"], endpoint.rows["1"])


# --- the signal and its inputs ---------------------------------------------------------------------------------------


def test_load_uses_the_replayed_signal_and_verified_minutes(world, tmp_path):
    endpoint, now, h, buy, _ = world
    data = load(buy.opened_at, get=fresh(endpoint), now=now, cache_dir=tmp_path)
    d = reconstruct(h, buy)
    assert (data.side, data.entry_price, data.structural) == ("BUY", d.next_open, d.ctx.evaluation.structural_sl)
    assert data.entry_at == buy.closes_at and data.candles[0].opened_at == data.entry_at
    assert all(data.candles[i + 1].opened_at - data.candles[i].opened_at == BAR for i in range(len(data.candles) - 1))
    assert data.candles[-1].closes_at <= now  # completed candles only
    assert len(data.minutes) == 15 * len(data.candles)  # every minute verified (clean synthetic data)
    assert data.source_1m == "CoinDCX (read-only)" and "0 mismatched" in data.checks[1]


def test_ema_is_the_engine_ema_over_the_same_window(world, tmp_path):
    endpoint, now, h, buy, _ = world
    data = load(buy.opened_at, get=fresh(endpoint), now=now, cache_dir=tmp_path)
    index = {c.opened_at: i for i, c in enumerate(h.completed)}
    for c in data.candles[:-1:7]:
        i = index[c.opened_at]
        _, snap = evaluate_window(h.completed[i - WINDOW + 1: i + 1], h.completed[i + 1].open)
        assert data.ema_at(c.opened_at) == snap.completed_ema


def test_wait_unavailable_and_unopened_signals_are_refused(world, tmp_path):
    endpoint, now, h, buy, wait = world
    with pytest.raises(LoaderError, match="WAIT"):
        load(wait.opened_at, get=fresh(endpoint), now=now, cache_dir=tmp_path)
    with pytest.raises(LoaderError, match="cannot be reconstructed"):
        load(h.completed[5].opened_at, get=fresh(endpoint), now=now, cache_dir=tmp_path)
    with pytest.raises(LoaderError, match="has not opened yet"):
        load(buy.opened_at, get=fresh(endpoint), now=buy.closes_at - timedelta(minutes=1), cache_dir=tmp_path)


# --- request failures, empty and malformed data --------------------------------------------------------------------------


@pytest.mark.parametrize("which", ["15", "1"])
def test_request_failures_and_rate_limits_raise_a_clear_error(world, tmp_path, which):
    endpoint, now, h, buy, _ = world

    class Failing(Endpoint):
        def __call__(self, resolution, start, end):
            if resolution == which:
                raise OSError("HTTP Error 429: Too Many Requests")
            return super().__call__(resolution, start, end)

    with pytest.raises(LoaderError, match="429"):
        load(buy.opened_at, get=Failing(endpoint.rows["15"], endpoint.rows["1"]), now=now, cache_dir=tmp_path)


def test_empty_minute_response_gives_an_incomplete_simulation_not_an_exit(world, tmp_path):
    endpoint, now, h, buy, _ = world
    run = run_simulation(buy.opened_at, get=Endpoint(endpoint.rows["15"], []), now=now, cache_dir=tmp_path)
    for mode in (CLOSE_ALL, TRAIL):
        last = run.snapshots(mode)[-1]
        assert last.status == INCOMPLETE and last.closed_by == "" and last.filled_qty == 0
        assert "Unverified one-minute data" in last.events[-1].text


def test_malformed_and_mismatched_minutes_stop_the_replay_at_that_candle(world, tmp_path):
    endpoint, now, h, buy, _ = world
    bad_at = int((buy.closes_at + BAR * 3 + timedelta(minutes=2)).timestamp() * 1000)
    rows1 = [dict(r, high=str(Decimal(r["high"]) + 50)) if r["time"] == bad_at else r for r in endpoint.rows["1"]]
    rows1.append({"time": bad_at + 60_000 * 3, "open": "x", "high": "y", "low": "z", "close": "?"})  # unreadable
    run = run_simulation(buy.opened_at, get=Endpoint(endpoint.rows["15"], rows1), now=now, cache_dir=tmp_path)
    assert "1 mismatched" in run.data.checks[1] and "1 malformed" in run.data.checks[1]
    for snaps in run.runs.values():
        last = snaps[-1]
        if last.status == INCOMPLETE:  # still open when it reached the bad candle
            assert last.candle_open < buy.closes_at + BAR * 3 and "Unverified" in last.events[-1].text
        assert all(s.candle_open < buy.closes_at + BAR * 3 for s in snaps[1:])  # nothing replayed past it


def test_missing_fifteen_minute_candle_is_never_bridged(world, tmp_path):
    endpoint, now, h, buy, _ = world
    gap = int((buy.closes_at + BAR * 2).timestamp() * 1000)
    rows15 = [r for r in endpoint.rows["15"] if r["time"] != gap]
    run = run_simulation(buy.opened_at, get=Endpoint(rows15, endpoint.rows["1"]), now=now, cache_dir=tmp_path)
    for snaps in run.runs.values():
        assert all(s.candle_open < buy.closes_at + BAR * 2 for s in snaps[1:])


# --- caches ---------------------------------------------------------------------------------------------------------------


def test_repeat_and_mode_switch_reuse_the_loaded_data(world, tmp_path):
    endpoint, now, h, buy, _ = world
    counted = fresh(endpoint)
    first = run_simulation(buy.opened_at, get=counted, now=now, cache_dir=tmp_path)
    calls = len(counted.calls)
    again = run_simulation(buy.opened_at, get=counted, now=now, cache_dir=tmp_path)
    assert again is first and len(counted.calls) == calls  # no new request
    assert set(first.runs) == {CLOSE_ALL, TRAIL}  # both TP2 choices come from the same data
    assert first.snapshots(CLOSE_ALL)[:2] == first.snapshots(TRAIL)[:2]


def test_the_backtest_cache_is_used_only_when_it_covers_the_period(world, tmp_path):
    endpoint, now, h, buy, _ = world
    (tmp_path / "xau_usdt_1m.json").write_text(json.dumps({"rows": endpoint.rows["1"]}), encoding="utf-8")
    counted = fresh(endpoint)
    data = load(buy.opened_at, get=counted, now=now, cache_dir=tmp_path)
    assert data.source_1m == "backtest cache" and [c[0] for c in counted.calls] == ["15"]
    short = [r for r in endpoint.rows["1"] if r["time"] < (buy.closes_at + BAR * 4).timestamp() * 1000]
    (tmp_path / "xau_usdt_1m.json").write_text(json.dumps({"rows": short}), encoding="utf-8")
    simulator.clear_caches()
    counted = fresh(endpoint)
    data = load(buy.opened_at, get=counted, now=now, cache_dir=tmp_path)
    assert data.source_1m == "CoinDCX (read-only)" and "1" in [c[0] for c in counted.calls]


# --- horizon and look-ahead ------------------------------------------------------------------------------------------------


def test_fourteen_day_window_is_a_maximum(world, tmp_path):
    endpoint, now, h, buy, _ = world
    counted = fresh(endpoint)
    later = buy.closes_at + timedelta(days=20)
    data = load(buy.opened_at, get=counted, now=later, cache_dir=tmp_path)
    assert data.end == buy.closes_at + horizon()  # never more than the rulebook's 14 days, never past now
    assert all(end <= data.end for _, _, end in counted.calls)
    assert data.candles[-1].closes_at <= data.end  # only what exists, and nothing past the window


def test_later_data_cannot_change_earlier_snapshots(world, tmp_path):
    endpoint, now, h, buy, _ = world
    base = run_simulation(buy.opened_at, get=fresh(endpoint), now=now, cache_dir=tmp_path)
    simulator.clear_caches()
    cut = (buy.closes_at + BAR * 2).timestamp() * 1000
    crash = lambda r: dict(r, open="1000", high="1001", low="999", close="1000") if r["time"] >= cut else r  # noqa: E731
    changed = run_simulation(buy.opened_at, get=Endpoint([crash(r) for r in endpoint.rows["15"]],
                                                         [crash(r) for r in endpoint.rows["1"]]), now=now,
                             cache_dir=tmp_path)
    for mode in (CLOSE_ALL, TRAIL):
        a, b = base.snapshots(mode), changed.snapshots(mode)
        assert a[:3] == b[:3] or (a[:2] == b[:2] and a[2].status != "open")


def test_loader_reads_only(world, tmp_path):
    endpoint, now, h, buy, _ = world
    folder = REPO_ROOT / "storage" / "bot-coach"
    files = {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in folder.glob("*") if p.is_file()} \
        if folder.exists() else {}
    (tmp_path / "xau_usdt_1m.json").write_text(json.dumps({"rows": endpoint.rows["1"]}), encoding="utf-8")
    cache_before = (tmp_path / "xau_usdt_1m.json").read_bytes()
    run_simulation(buy.opened_at, get=fresh(endpoint), now=now, cache_dir=tmp_path)
    assert (tmp_path / "xau_usdt_1m.json").read_bytes() == cache_before
    after = {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in folder.glob("*") if p.is_file()} \
        if folder.exists() else {}
    assert after == files


# --- input parity with the backtest (the engines differ by design; their inputs must not) -------------------------------


def test_simulator_inputs_equal_the_backtest_inputs_for_the_same_signal(world, tmp_path):
    """Same signal, Entry 1 price and time, EMA5 per candle, structural stop and 1-minute bars as the backtest's
    replay (`backtest.replay.replay` + `backtest.history.validate`) of the same raw rows."""
    from bots.xau_screenshot.backtest.history import validate
    from bots.xau_screenshot.backtest.replay import replay

    endpoint, now, h, buy, _ = world
    data = load(buy.opened_at, get=fresh(endpoint), now=now, cache_dir=tmp_path)
    v, candles, bt_minutes = validate(endpoint.rows["15"], endpoint.rows["1"], as_of=now)
    points = {p.candle.opened_at: p for p in replay(candles, v.valid)}
    point = points[buy.opened_at]
    assert (point.signal.value, point.entry_price, point.entry_at) == (data.side, data.entry_price, data.entry_at)
    by_open = {c.opened_at: c for c in candles}
    i = sorted(by_open).index(buy.opened_at)
    window = [by_open[t] for t in sorted(by_open)[i - WINDOW + 1: i + 1]]
    evaluation, _ = evaluate_window(window, point.entry_price)
    assert evaluation.structural_sl == data.structural
    compared = 0
    for c in data.candles:  # the backtest's completed EMA5 of the same candle
        p = points.get(c.opened_at)
        if p is not None and p.completed_ema is not None:
            assert data.ema_at(c.opened_at) == p.completed_ema
            compared += 1
    assert compared >= len(data.candles) - 1
    assert data.minutes and all(bt_minutes[t] == bar for t, bar in data.minutes.items())  # same verified bars
    assert {c.opened_at for c in data.candles if c.opened_at in v.valid} ==         {t.replace(minute=t.minute - t.minute % 15) for t in data.minutes}
