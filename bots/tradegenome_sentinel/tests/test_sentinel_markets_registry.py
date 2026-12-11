"""The market registry (config/markets.json) must reproduce every market table the modules used before it existed.

The literals below are the tables as they were in the code on 2 Dec 2026, copied once. Each module now builds its table
from the registry; these tests prove the built tables are exactly the old ones, so moving to the registry changed
nothing. A new market changes the registry and these expectations together, deliberately.
"""
import importlib.util
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import appmap, markets
from bots.tradegenome_sentinel.account import __main__ as account
from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.archive import daily
from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.home import server as home
from bots.tradegenome_sentinel.instrument import profile
from bots.tradegenome_sentinel.lens import words
from bots.tradegenome_sentinel.live.feed import LIVE_DIR
from bots.tradegenome_sentinel.news import catalog

ORDER = ("xau", "natgas", "xag", "cl", "btc", "eth", "nifty")  # NIFTY live 4 Dec 2026 (doc 103 step 7)
VIEWERS = ("xau", "natgas", "xag", "cl", "nifty")  # BTC / ETH paused 4 Dec 2026 (owner: T40 memory for NIFTY)
INSTR = native.STORAGE / "instruments"


def _feed_watch():
    path = Path(markets.REPO) / "bots/tradegenome_sentinel/ops/linux/feed_watch.py"
    spec = importlib.util.spec_from_file_location("feed_watch_under_test", path)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def test_registry_lists_the_six_markets_in_order_and_agrees_with_profiles_and_venue():
    assert markets.keys() == ORDER
    assert {m.key for m in markets.every()} == set(profile.PROFILES) == set(ORDER)
    assert [m.key for m in markets.every() if not m.live] == ["btc", "eth"]
    assert tuple(m.key for m in markets.viewers()) == VIEWERS
    for m in markets.every():
        p = profile.get(m.key)
        assert (m.pair, m.dp) == (p.feed_pair, p.display_decimals), m.key


def test_alert_store_markets_are_unchanged():
    want = {
        "xau": ("GOLD", "B-XAU_USDT", 8766, 2, "1.00", "2.00", LIVE_DIR, ("ema5", "emabuy", "trend200", "asiabo", "newsbr", "asiafvg")),  # Asia box breakout 8 Dec (doc 105)
        "natgas": ("NATGAS", "B-NATGAS_USDT", 8768, 3, "0.005", "0.010", None, ()),
        "xag": ("SILVER", "B-XAG_USDT", 8772, 2, "0.03", "0.06", INSTR / "xag" / "live" / "1m", ("ema5", "newsbr")),
        "cl": ("CRUDE", "B-CL_USDT", 8774, 2, "0.05", "0.10", INSTR / "cl" / "live" / "1m", ("ema5",)),
        "btc": ("BTC", "B-BTC_USDT", 8776, 1, "27.9", "55.8", None, ()),
        "eth": ("ETH", "B-ETH_USDT", 8778, 2, "1.10", "2.20", None, ()),
        "nifty": ("NIFTY", "NSE:NIFTY:INDEX", 8780, 2, "6.10", "12.25", None, ("rsi5232",)),  # RSI 52/32 options on stored minutes (doc 104)
    }
    assert tuple(store.MARKETS) == ORDER  # SL / close / trail / auto / decisions keep every synced market
    assert tuple(store.VIEWERS) == VIEWERS  # only code calling a viewer's port reads this
    got = {k: (m.label, m.pair, m.port, m.dp, m.near, m.level_near, m.live_dir, m.engines) for k, m in store.MARKETS.items()}
    assert got == want
    assert all(m.key == k for k, m in store.MARKETS.items())


def test_archive_markets_are_unchanged():
    from datetime import date
    want = {
        "gold": ("B-XAU_USDT", daily.ARCHIVE_DIR, daily.FIRST_DAY, "", False),
        "natgas": ("B-NATGAS_USDT", INSTR / "natgas" / "archive", date(2026, 3, 27), "natgas/", False),
        "silver": ("B-XAG_USDT", INSTR / "xag" / "archive", date(2026, 1, 19), "xag/", False),
        "crude": ("B-CL_USDT", INSTR / "cl" / "archive", date(2026, 3, 27), "cl/", False),
        "btc": ("B-BTC_USDT", INSTR / "btc" / "archive", date(2020, 12, 31), "btc/", True),
        "eth": ("B-ETH_USDT", INSTR / "eth" / "archive", date(2022, 7, 31), "eth/", True),
    }
    got = {k: (m.pair, m.root, m.first, m.prefix, m.always_open) for k, m in daily.MARKETS.items()}
    assert got == want and all(m.key == k for k, m in daily.MARKETS.items())


def test_names_ports_pairs_and_account_tables_are_unchanged():
    assert home.NAMES == {"xau": "Gold", "natgas": "Natural gas", "xag": "Silver", "cl": "Crude oil", "btc": "Bitcoin",
                          "eth": "Ether", "nifty": "Nifty 50"}
    assert _feed_watch().FEEDS == {8766: ("gold", "xau"), 8768: ("natural gas", "natgas"), 8772: ("silver", "xag"),
                                   8774: ("crude", "cl"), 8780: ("nifty", "nifty")}
    assert account.PAIRS == {"xau": "B-XAU_USDT", "natgas": "B-NATGAS_USDT", "xag": "B-XAG_USDT", "cl": "B-CL_USDT",
                             "btc": "B-BTC_USDT", "eth": "B-ETH_USDT"}
    assert account.STRATEGY_NAMES == {"xau": "CoinDCX Gold", "natgas": "CoinDCX Natural Gas", "xag": "CoinDCX Silver",
                                      "cl": "CoinDCX Crude Oil", "btc": "CoinDCX Bitcoin", "eth": "CoinDCX Ether"}
    assert account.BACKFILL_FROM_MARKET == {"xag": "2026-11-03", "cl": "2026-11-03", "btc": "2026-11-10", "eth": "2026-11-10"}


def test_app_map_market_pages_are_unchanged():
    got = [(s["id"], s["port"], s["path"], s["title"]) for s in appmap.services() if s.get("market")]
    assert got == [("xau", 8766, "/s/gold/", "GOLD"), ("natgas", 8768, "/s/natgas/", "NATGAS"),
                   ("xag", 8772, "/s/silver/", "SILVER"), ("cl", 8774, "/s/crude/", "CRUDE"),
                   ("nifty", 8780, "/s/nifty/", "NIFTY")]


def test_feature_market_lists_only_name_registered_markets():
    assert set(catalog.MARKETS) <= set(markets.keys()) and set(words.LIVE_MARKETS) <= set(markets.keys())


def test_cli_lists_for_the_shell_scripts(capsys):
    for arg, want in (("keys", " ".join(ORDER)),
                      ("viewers", "viewer-xau viewer-natgas viewer-xag viewer-cl viewer-nifty"),
                      ("archive", "gold natgas silver crude btc eth")):
        assert markets.main([arg]) == 0
        assert capsys.readouterr().out.strip() == want


def test_unknown_market_names_the_known_ones():
    with pytest.raises(KeyError, match="known: xau, natgas"):
        markets.get("banknifty")
