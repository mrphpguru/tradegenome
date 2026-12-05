"""doc 103 steps 4-7: NIFTY's identity (contracts/venues/nse.json), profile and registry row; live as a chart from
4 Dec 2026 (viewer, feed watch, home page, install job), never in the CoinDCX archive or account sync."""
from datetime import datetime
from decimal import Decimal

from bots.tradegenome_sentinel import markets
from bots.tradegenome_sentinel.instrument import profile as ip
from bots.tradegenome_sentinel.instrument.profile import IST

NIFTY, GOLD = ip.get("nifty"), ip.get("xau")


def test_identity_comes_from_the_nse_venue_contract():
    assert NIFTY.spec.venue == "nse" and NIFTY.feed_pair == NIFTY.spec.symbol == "NSE:NIFTY:INDEX"
    assert NIFTY.units.tick == NIFTY.spec.tick_size == Decimal("0.05") and NIFTY.display_decimals == 2
    assert NIFTY.spec.quote_ccy == "INR" and NIFTY.spec.contract_multiplier is None and not NIFTY.spec.multiplier_verified
    m = markets.get("nifty")
    assert (m.venue, m.pair, m.dp, m.slug, m.port, m.stage) == ("nse", "NSE:NIFTY:INDEX", 2, "nifty", 8780, "live")


def test_unit_values_are_golds_times_the_measured_ratio_on_the_005_grid():
    def scaled(g: Decimal) -> Decimal:
        return max((g * ip.NIFTY_SCALE / Decimal("0.05")).to_integral_value() * Decimal("0.05"), Decimal("0.05")) if g else g
    u, g = NIFTY.units, GOLD.units
    for name in ("ez_stop_buffer", "pool_floor", "primary_slippage", "zsu_slippage", "zsu_buffer_min", "parity_material"):
        assert getattr(u, name) == scaled(getattr(g, name)), name
    assert u.slippage_rows == tuple(scaled(x) for x in g.slippage_rows) == tuple(map(Decimal, ("0", "0.60", "1.55", "3.05")))
    assert NIFTY.risk_policy.min_room == Decimal("61.20") and ip.NIFTY_SCALE == Decimal("6.12")
    m = markets.get("nifty")
    assert Decimal(m.alert_near) == scaled(Decimal("1.00")) and Decimal(m.alert_level_near) == scaled(Decimal("2.00"))


def test_history_periods_and_storage_are_its_own():
    assert NIFTY.history_start == datetime(2021, 8, 20, 9, 15, tzinfo=IST)
    dev, sealed = NIFTY.periods["development"], NIFTY.periods["sealed"]
    assert dev == (NIFTY.history_start, datetime(2026, 8, 1, tzinfo=IST)) and sealed == (dev[1], None)
    assert all(p.startswith("storage/bot-sentinel/instruments/nifty/") for p in vars(NIFTY.storage).values())
    assert NIFTY.viewer_from == datetime(2025, 1, 1, 9, 15, tzinfo=IST) and GOLD.viewer_from is None
    assert NIFTY.forward_from == datetime(2026, 12, 4, 9, 15, tzinfo=IST) and NIFTY.status == ip.PROPOSED and NIFTY.fee_rate == 0 and not NIFTY.fee_confirmed


def test_nifty_runs_as_a_chart_but_never_in_coindcx_jobs():
    from bots.tradegenome_sentinel.account import __main__ as account
    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.archive import daily
    from bots.tradegenome_sentinel.home import server as home
    assert "nifty" in markets.keys() and "nifty" in store.MARKETS and home.NAMES["nifty"] == "Nifty 50"
    # one strategy (RSI 52/32 options, doc 104) on the stored minutes; never a CoinDCX recorder folder
    assert store.MARKETS["nifty"].engines == ("rsi5232",) and store.MARKETS["nifty"].live_dir is None
    assert "nifty" not in account.PAIRS and all(m.key != "nifty" for m in daily.MARKETS.values())
