"""Instrument profiles (instrument/profile.py; 31_MULTI_INSTRUMENT_ARCHITECTURE.md).

Gold's profile is the accepted record of today's values: each one must equal the constant the engine, the research
code and the viewer actually use, so the profile cannot drift from them while the engine is wired to read it.
Natural gas is a proposal: its values must be consistent with its own tick and kept apart from gold's data.
"""
from __future__ import annotations

from datetime import datetime
from decimal import Decimal
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.data import gate, native, parity
from bots.tradegenome_sentinel.data.gate_lq02 import PERIODS
from bots.tradegenome_sentinel.data.session_series import HISTORY_START
from bots.tradegenome_sentinel.facts import entry_zones, liquidity, zones01
from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
from bots.tradegenome_sentinel.instrument import profile as ip
from bots.tradegenome_sentinel.live import feed
from bots.tradegenome_sentinel.setups import zone_setup
from bots.tradegenome_sentinel.state import lifecycle
from bots.tradegenome_sentinel.store import candles
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.facts import zones as zf
from bots.tradegenome_sentinel.instrument import pipeline
from bots.tradegenome_sentinel.tests.test_sentinel_facts import M, noisy, series_from, utc

REPO = Path(__file__).resolve().parents[3]
GOLD, GAS = ip.get("xau"), ip.get("natgas")


def rel(p: Path) -> str:
    return Path(p).resolve().relative_to(REPO).as_posix()


def test_the_gold_profile_is_exactly_what_the_code_uses():
    u = GOLD.units
    assert GOLD.status == ip.ACCEPTED
    assert GOLD.spec == cx.SPEC and GOLD.risk_policy == cx.RISK_POLICY and GOLD.fee_rate == cx.FEES.rate
    assert GOLD.feed_pair == native.PAIR == zones01.PAIR == cx.SPEC.symbol
    assert u.tick == lifecycle.TICK == cx.SPEC.tick_size and GOLD.spec.price_scale == candles.SCALE
    assert u.ez_stop_buffer == entry_zones.STOP_BUFFER and u.pool_floor == liquidity.POOL_FLOOR
    assert u.zsu_slippage == zone_setup.SLIPPAGE and u.zsu_buffer_min == zone_setup.BUFFER_MIN
    assert u.parity_material == parity.MATERIAL_POINTS
    assert GOLD.history_start == HISTORY_START and GOLD.periods == PERIODS


def test_gold_keeps_its_existing_storage_locations():
    s = GOLD.storage
    assert s.cache_1m == rel(gate.CACHE_1M) and s.live_1m == rel(feed.LIVE_DIR) and s.native == rel(native.STORAGE / "native")
    assert s.observer == "storage/bot-sentinel/observer" and s.research == "storage/bot-sentinel/research"


def test_every_unit_value_sits_on_the_markets_tick_grid_and_is_at_least_one_tick():
    for p in ip.PROFILES.values():
        u = p.units
        assert u.tick == p.spec.tick_size and -u.tick.as_tuple().exponent == p.display_decimals
        values = [u.ez_stop_buffer, u.pool_floor, u.primary_slippage, u.zsu_slippage, u.zsu_buffer_min,
                  u.parity_material, *u.slippage_rows]
        assert all(v % u.tick == 0 for v in values), p.key
        assert all(v >= u.tick for v in values if v), p.key
        assert p.risk_policy.min_room is None or p.risk_policy.min_room % u.tick == 0


def test_natural_gas_is_approved_with_its_own_data_identity_and_periods():
    assert GAS.status == ip.APPROVED and GAS.fee_confirmed and GAS.fee_rate == Decimal("0.000118")
    dev, sealed = GAS.periods["development"], GAS.periods["sealed"]
    assert dev[0] == GAS.history_start and dev[1] == sealed[0] == datetime(2026, 8, 1, tzinfo=ip.IST) and sealed[1] is None
    assert GAS.feed_pair == GAS.spec.symbol == "B-NATGAS_USDT" and GAS.spec.instrument_id == "coindcx:B-NATGAS_USDT"
    assert GAS.units.tick == Decimal("0.001") and GAS.display_decimals == 3
    gold_paths = set(vars(GOLD.storage).values())
    assert all(p.startswith("storage/bot-sentinel/instruments/natgas/") for p in vars(GAS.storage).values())
    assert not gold_paths & set(vars(GAS.storage).values())
    assert GAS.spec.spec_version != GOLD.spec.spec_version and GAS.risk_policy.version != GOLD.risk_policy.version
    assert GAS.history_start > GOLD.history_start


def test_profiles_are_looked_up_by_key_and_unknown_markets_are_refused():
    assert ip.get() is GOLD and set(ip.PROFILES) == {"xau", "natgas", "xag", "cl", "btc", "eth", "nifty"}
    with pytest.raises(KeyError, match="unknown instrument 'silver'; known: btc, cl, eth, natgas, nifty, xag, xau"):
        ip.get("silver")
    assert GAS.to_json()["status"] == "approved" and GOLD.to_json()["tick"] == "0.01"


# ---- the profile-driven entry points (instrument/pipeline.py) --------------------------------------------------------

START, END = utc(2026, 4, 6, 0, 0), utc(2026, 4, 11, 0, 0)


def as_json(facts):
    return [f.to_json() for f in facts]


def gas_scale(data):
    """Gold-like test prices moved to a natural-gas-like level: x 0.001, on the 0.001 grid (moves of a few ticks)."""
    q = lambda v: (v * Decimal("0.001")).quantize(Decimal("0.001"))
    return {t: Bar(b.tf, b.opened_at, q(b.open), q(b.high), q(b.low), q(b.close), b.volume) for t, b in data.items()}


@pytest.fixture(scope="module")
def gold_series():
    return series_from(noisy(START, END), START, END)


@pytest.fixture(scope="module")
def gas_series():
    return series_from(gas_scale(noisy(START, END)), START, END)


def test_gold_through_the_pipeline_is_exactly_the_default_engine(gold_series):
    want = sorted(liquidity.liquidity_facts(gold_series) + zf.zone_facts(gold_series), key=lambda f: (f.confirmed_at, f.kind))
    assert as_json(pipeline.facts(GOLD, gold_series)) == as_json(want)
    assert as_json(pipeline.facts(GOLD, gold_series, zones=False)) == as_json(liquidity.liquidity_facts(gold_series))
    m1 = noisy(START, END)
    day = utc(2026, 4, 9, 0, 0)
    a, b = pipeline.entry_zones_day(GOLD, m1, day, day + M * 1440), entry_zones.final_window(m1, day, day + M * 1440)
    assert {k: [(e.entry, e.stop, e.risk) for e in v] for k, v in a.entries.items()} ==            {k: [(e.entry, e.stop, e.risk) for e in v] for k, v in b.entries.items()} and a.entries


def test_natural_gas_values_are_the_ones_applied(gas_series):
    gas = pipeline.facts(GAS, gas_series, zones=False)
    u = GAS.units
    gold_tick = liquidity.liquidity_facts(gas_series, u.pool_floor, GOLD.units.tick)  # only the tick differs (10 gas ticks)
    gold_floor = liquidity.liquidity_facts(gas_series, GOLD.units.pool_floor, u.tick)  # only the pool floor differs
    m1 = {e.opened_at: e.bar for e in gas_series[Timeframe.M1].entries}
    takes = [(f, e) for f in gas for e in f.events if e.kind == "taken"]
    assert takes
    for f, e in takes:  # every take trades at least one natural-gas tick (0.001) beyond the level
        bar = m1[e.at - M]
        assert (bar.high >= f.price + GAS.units.tick) if f.side == "buy_side" else (bar.low <= f.price - GAS.units.tick)
    n_takes = lambda fs: sum(e.kind == "taken" for f in fs for e in f.events)
    n_pools = lambda fs: sum(f.kind == "liq.pool" for f in fs)
    assert n_takes(gas) > n_takes(gold_tick)  # a 10-tick threshold misses takes the 1-tick one sees
    assert n_pools(gas) < n_pools(gold_floor)  # a 0.20 floor (~5% of price) would pool far more levels


def test_natural_gas_fvg_ob_stops_use_its_buffer():
    m1 = gas_scale(noisy(START, END))
    day = utc(2026, 4, 9, 0, 0)
    res = pipeline.entry_zones_day(GAS, m1, day, day + M * 1440)
    zones = {k.zone.key: k.zone for rows in res.view.zones.values() for k in rows}
    entries = [(zones[k], e) for k, es in res.entries.items() for e in es]
    assert entries
    for q, e in entries:
        assert e.stop == (q.bottom - Decimal("0.001") if q.side == "bull" else q.top + Decimal("0.001"))
    assert pipeline.fees(GAS).rate == Decimal("0.000118") and pipeline.fees(GOLD).rate == cx.FEES.rate


def test_natural_gas_zone_fills_use_its_tick_and_the_frozen_module_value_is_restored(gas_series):
    before = lifecycle.TICK
    zones_ng = [f for f in pipeline.facts(GAS, gas_series) if f.kind in ("fvg", "ob")]
    assert lifecycle.TICK == before == Decimal("0.01")  # restored after the call
    m1 = {e.opened_at: e.bar for e in gas_series[Timeframe.M1].entries}
    fills = [(f, e) for f in zones_ng for e in f.events if e.kind == "fill"]
    assert fills
    for f, e in fills:  # filled = traded at least one natural-gas tick through the far side
        bar, top, bottom = m1[e.at - M], Decimal(f.attributes["top"]), Decimal(f.attributes["bottom"])
        assert bar.low <= bottom - GAS.units.tick if f.side == "bull" else bar.high >= top + GAS.units.tick
    n_fills = lambda fs: sum(e.kind == "fill" for f in fs for e in f.events)
    assert n_fills(zones_ng) > n_fills(zf.zone_facts(gas_series))  # gold's 0.01 needs 10 gas ticks through


def _live_keys():
    from bots.tradegenome_sentinel import markets
    return sorted(m.key for m in markets.viewers())


def test_a_profile_is_either_a_live_market_or_a_building_registry_row():
    from bots.tradegenome_sentinel import markets
    assert set(ip.PROFILES) == {m.key for m in markets.every()}
    assert {m.key for m in markets.every() if not m.live} == {"btc", "eth"}  # paused 4 Dec 2026: no viewer (T40 memory)


@pytest.mark.parametrize("key", _live_keys())  # a market fails here, once live, until it is wired like the others
def test_every_market_is_wired_the_same(key):
    import json
    from pathlib import Path

    from bots.tradegenome_sentinel.account import __main__ as account
    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.archive import daily
    from bots.tradegenome_sentinel.viewer import journal

    pkg = Path(__file__).resolve().parents[1]
    p, m = ip.get(key), store.MARKETS[key]
    if p.spec.venue == "coindcx":
        assert m.pair == p.feed_pair == account.PAIRS[key]
        assert p.feed_pair in {x.pair for x in daily.MARKETS.values()}  # daily archive and MySQL
        assert journal.SYMBOLS[key][0] == p.feed_pair.removeprefix("B-").replace("_", "")
        assert key in account.STRATEGY_NAMES
    else:  # NSE (doc 103): the minutes already live in MySQL (no venue archive); no CoinDCX account to sync
        assert p.spec.venue == "nse" and m.pair == p.feed_pair and key not in account.PAIRS
        assert p.feed_pair not in {x.pair for x in daily.MARKETS.values()}
    assert next(x for x in json.loads((pkg / "strategies/registry.json").read_text(encoding="utf-8"))["markets"] if x["key"] == key)["state"] == "connected"
    from bots.tradegenome_sentinel import appmap, markets
    assert key in markets.keys() and markets.get(key).port == m.port  # viewer job (install.sh reads `markets viewers`)
    assert m.port in {s["port"] for s in appmap.services()}  # served + phone link
    assert p.forward_from or key == ip.DEFAULT  # the live recording's start
