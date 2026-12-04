"""Instrument profiles (31_MULTI_INSTRUMENT_ARCHITECTURE.md): everything that differs between markets, in one record.

A profile bundles the existing contracts (spec.InstrumentSpec, risk.RiskPolicy) with what is still hard-coded for gold
elsewhere: the feed pair, display decimals, the fee rate, the price-unit values (in that market's price points), the
history start and the storage namespace. Adding a market = adding one profile (plus its data); no engine change.

Status:
  accepted  the values in use today (gold). tests/test_sentinel_instrument_profile.py proves each one equals the
            constant the engine and research code actually use, so the profile can never drift from them.
  approved  values decided by the owner (natural gas, 2026-10-20: fee 0.0118% as listed; development 1 Apr - 31 Jul,
            August onward sealed; unit values as proposed). Unit values are gold's scaled by the measured volatility
            ratio (median ATR(5M) XAU / NATGAS = 985, ATR(15M) 951, 5M range 933; CoinDCX 1 Apr - 20 Oct 2026),
            rounded to the market's tick with a one-tick minimum.

The engine takes the price-unit values as parameters with gold's values as defaults; instrument/pipeline.py calls it
with a profile's values.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime, timedelta, timezone
from decimal import Decimal

from bots.tradegenome_sentinel.instrument.risk import RiskPolicy
from bots.tradegenome_sentinel.instrument.spec import InstrumentSpec

UTC = timezone.utc
VERSION = "profiles-0.1"
ACCEPTED, APPROVED, PROPOSED = "accepted", "approved", "proposed"
IST = timezone(timedelta(hours=5, minutes=30))


@dataclass(frozen=True)
class UnitParams:
    """Values expressed in the market's price points (everything else in the engine is ATR- or tick-relative)."""

    tick: Decimal  # state/lifecycle.TICK: "traded beyond" = at least one tick
    ez_stop_buffer: Decimal  # facts/entry_zones.STOP_BUFFER: FVG / OB stop beyond the zone's far edge
    pool_floor: Decimal  # facts/liquidity.POOL_FLOOR: minimum equal-highs / lows tolerance
    slippage_rows: tuple[Decimal, ...]  # research/plan.SLIPPAGE_ROWS: per market fill
    primary_slippage: Decimal  # research/plan.PRIMARY_SLIPPAGE
    zsu_slippage: Decimal  # setups/zone_setup.SLIPPAGE
    zsu_buffer_min: Decimal  # setups/zone_setup.BUFFER_MIN
    parity_material: Decimal  # data/parity.MATERIAL_POINTS


@dataclass(frozen=True)
class Storage:
    """Where this market's data lives, relative to the repository root."""

    native: str  # downloaded native candles
    cache_1m: str  # the gated 1M cache
    live_1m: str  # the live recorder's day files
    observer: str  # observer snapshots (facts, regime)
    research: str  # research runs


@dataclass(frozen=True)
class Profile:
    key: str
    name: str
    status: str
    spec: InstrumentSpec
    feed_pair: str  # CoinDCX public candles `pair`
    display_decimals: int  # prices on the page
    fee_rate: Decimal  # per fill, fraction of notional
    fee_confirmed: bool
    risk_policy: RiskPolicy
    calendar: str  # data/sessions definition family
    history_start: datetime  # first data the market's pipeline reads
    periods: dict  # name -> (from, to | None); research reads only what its period allows (sealed periods are not read)
    units: UnitParams
    storage: Storage
    notes: tuple[str, ...] = ()
    # no-trade minutes (owner decision D-NG6, 2026-10-20): a run of at most this many missing open-market minutes with a
    # present open-market minute on both sides is a minute without trades — filled with a flat candle at the previous
    # close, volume 0, and marked synthetic (instrument/pipeline.fill_no_trade). 0 = off (gold).
    no_trade_fill: int = 0
    # closed-window minutes inside a mixed bucket (owner decision D-NG7, 2026-10-20): a bucket that holds both open-market
    # minutes and part of a closed window (the 20:00 UTC 4H bucket holds the daily break) is built only when all its
    # minutes exist; when the feed does not print through the closed window, its missing minutes are filled the same
    # way (flat at the previous close, volume 0, synthetic). False = off (gold, which prints through).
    closed_fill: bool = False
    # Live forward period (owner decision 2026-10-21, doc 33 Option A): from this instant on, data is the live forward
    # record — replayable for trade review and forward tracking, never used to fit a rule. The sealed periods end here.
    forward_from: datetime | None = None
    # crypto (bitcoin, ether): trades 24/7. The live recorder has no session window (feed status and the supervisor's
    # feed watch); the session bars still follow the lq-0.x calendar (data/sessions is global, one calendar for all).
    always_open: bool = False
    # first minute the chart viewer loads (None = history_start). NIFTY (doc 103 step 6): five years of 1M would need
    # ~2 GB in the viewer; the chart loads from 2025, research still reads the whole history.
    viewer_from: datetime | None = None

    @property
    def fills(self) -> bool:
        return self.no_trade_fill > 0 or self.closed_fill

    def to_json(self) -> dict:
        return {"version": VERSION, "key": self.key, "name": self.name, "status": self.status,
                "instrument_id": self.spec.instrument_id, "spec_version": self.spec.spec_version,
                "feed_pair": self.feed_pair, "tick": str(self.units.tick), "display_decimals": self.display_decimals,
                "fee_rate": str(self.fee_rate), "fee_confirmed": self.fee_confirmed, "no_trade_fill": self.no_trade_fill,
                "closed_fill": self.closed_fill,
                "forward_from": self.forward_from.isoformat() if self.forward_from else None,
                "risk_policy": self.risk_policy.version, "calendar": self.calendar,
                "history_start": self.history_start.isoformat(),
                "periods": {k: [a.isoformat(), b.isoformat() if b else None] for k, (a, b) in self.periods.items()}}


def _venue(key: str, venue_file: str = "coindcx") -> dict:
    """The market's facts from the platform's venue contract (contracts/venues/coindcx.json — the file Laravel onboards
    the instruments from, ONE_PRODUCT_PLAN C3): name, CoinDCX pair, quote currency, tick, display decimals. Everything
    the engine decides (fees, risk, units, periods, storage, the identities saved results are fingerprinted with) stays
    here."""
    import json
    from pathlib import Path
    venue = json.loads((Path(__file__).resolve().parents[3] / "contracts" / "venues" / f"{venue_file}.json").read_text(encoding="utf-8"))
    return next(m for m in venue["markets"] if m["key"] == key)


def _gold() -> Profile:
    v = _venue("xau")
    tick = Decimal(v["tick"])
    return Profile(
        key="xau", name=v["name"], status=ACCEPTED,
        spec=InstrumentSpec(instrument_id="coindcx:B-XAU_USDT", venue="coindcx", symbol=v["pair"], quote_ccy=v["quote_ccy"],
                            tick_size=tick, price_scale=6, contract_multiplier=None, multiplier_verified=False,
                            spec_version="coindcx-xau-1"),
        feed_pair=v["pair"], display_decimals=v["display_decimals"], fee_rate=Decimal("0.0001"), fee_confirmed=True,
        risk_policy=RiskPolicy(version="xau-lq01-1", min_room=Decimal("10.00"), min_rr=Decimal("1.5"),
                               stop_sanity_atr=("15M", Decimal("0.25")), max_entries_per_day=4,
                               daily_stop_r=Decimal("-3"), max_hold=timedelta(hours=3)),
        calendar="cme-globex (data/sessions, lq-0.x definitions)",
        history_start=datetime(2026, 1, 19, 12, 0, tzinfo=UTC),
        forward_from=datetime(2026, 10, 10, 11, 44, tzinfo=UTC),  # the end of the gated dataset; holdout before it
        periods={"warm-up": (datetime(2026, 1, 19, 12, 0, tzinfo=UTC), datetime(2026, 2, 19, tzinfo=IST)),
                 "development": (datetime(2026, 2, 19, tzinfo=IST), datetime(2026, 6, 24, tzinfo=IST)),
                 "validation": (datetime(2026, 6, 24, tzinfo=IST), datetime(2026, 8, 17, tzinfo=IST)),
                 "holdout": (datetime(2026, 8, 17, tzinfo=IST), None)},
        units=UnitParams(tick=tick, ez_stop_buffer=Decimal("0.5"), pool_floor=Decimal("0.20"),
                         slippage_rows=(Decimal("0.00"), Decimal("0.10"), Decimal("0.25"), Decimal("0.50")),
                         primary_slippage=Decimal("0.10"), zsu_slippage=Decimal("0.25"), zsu_buffer_min=Decimal("0.20"),
                         parity_material=Decimal("0.10")),
        # gold keeps its existing (legacy) locations; nothing moves
        storage=Storage(native="storage/bot-sentinel/native", cache_1m="storage/bot-backtest/xau_usdt_1m.json",
                        live_1m="storage/bot-sentinel/live/1m", observer="storage/bot-sentinel/observer",
                        research="storage/bot-sentinel/research"),
    )


def _natgas() -> Profile:
    v = _venue("natgas")
    tick = Decimal(v["tick"])
    root = "storage/bot-sentinel/instruments/natgas"
    return Profile(
        key="natgas", name=v["name"], status=APPROVED,
        spec=InstrumentSpec(instrument_id="coindcx:B-NATGAS_USDT", venue="coindcx", symbol=v["pair"], quote_ccy=v["quote_ccy"],
                            tick_size=tick, price_scale=6, contract_multiplier=None, multiplier_verified=False,
                            spec_version="coindcx-natgas-1"),
        feed_pair=v["pair"], display_decimals=v["display_decimals"], fee_rate=Decimal("0.000118"), fee_confirmed=True,
        risk_policy=RiskPolicy(version="natgas-proposed-1", min_room=Decimal("0.010"), min_rr=Decimal("1.5"),
                               stop_sanity_atr=("15M", Decimal("0.25")), max_entries_per_day=4,
                               daily_stop_r=Decimal("-3"), max_hold=timedelta(hours=3)),
        calendar="cme-globex (data/sessions, lq-0.x definitions) — NYMEX natural gas keeps the COMEX hours; holidays to verify",
        history_start=datetime(2026, 4, 1, 10, 10, tzinfo=UTC),  # first CoinDCX 1M data (listed late March 2026)
        # owner 2026-10-20: development April - July; everything from 1 Aug sealed (its validation / holdout split is
        # decided when it is unsealed). The first days of development double as warm-up for the 4H / 1H labels.
        periods={"development": (datetime(2026, 4, 1, 10, 10, tzinfo=UTC), datetime(2026, 8, 1, tzinfo=IST)),
                 "sealed": (datetime(2026, 8, 1, tzinfo=IST), None)},
        units=UnitParams(tick=tick, ez_stop_buffer=Decimal("0.001"), pool_floor=Decimal("0.001"),
                         slippage_rows=(Decimal("0.000"), Decimal("0.001"), Decimal("0.002"), Decimal("0.003")),
                         primary_slippage=Decimal("0.001"), zsu_slippage=Decimal("0.001"), zsu_buffer_min=Decimal("0.001"),
                         parity_material=Decimal("0.001")),
        storage=Storage(native=f"{root}/native", cache_1m=f"{root}/cache/natgas_usdt_1m.json", live_1m=f"{root}/live/1m",
                        observer=f"{root}/observer", research=f"{root}/research"),
        notes=(
            "Tick 0.001 at a price near 3: median ATR(5M) is ~3.5 ticks, so the one-tick minimum dominates the scaled "
            "values (gold's 0.5-point stop buffer scales to 0.0005, below one tick).",
            "Slippage rows are 0 / 1 / 2 / 3 ticks: a fraction of a tick cannot be filled.",
            "Fee is CoinDCX's listed 0.0118% per fill (confirmed by the owner 2026-10-20).",
            "No monthly roll gaps were seen: the largest 5M open-vs-previous-close move from 1 Apr to 20 Oct 2026 is 4 ticks.",
            "Isolated missing minutes are no-trade minutes (a re-download does not return them): filled flat, marked "
            "synthetic (owner decisions D-NG6, D-NG8: runs of up to 2 minutes); otherwise each one resets the 15M / 1H / 4H structure state.",
            "The feed prints only ~76% of the daily-break minutes, so the 20:00 UTC 4H bucket (which holds the break) "
            "was mostly invalid: its missing closed-window minutes are filled the same way (owner decision D-NG7).",
        ),
        no_trade_fill=2,  # runs of up to 2 minutes (owner decision D-NG8, 2026-10-20)
        closed_fill=True,
        forward_from=datetime(2026, 10, 20, 8, 41, tzinfo=UTC),  # the live recording's start; sealed 1 Aug to here
    )


def _silver() -> Profile:
    v = _venue("xag")
    tick = Decimal(v["tick"])
    root = "storage/bot-sentinel/instruments/xag"
    return Profile(
        key="xag", name=v["name"], status=PROPOSED,
        spec=InstrumentSpec(instrument_id="coindcx:B-XAG_USDT", venue="coindcx", symbol=v["pair"], quote_ccy=v["quote_ccy"],
                            tick_size=tick, price_scale=6, contract_multiplier=None, multiplier_verified=False,
                            spec_version="coindcx-xag-1"),
        feed_pair=v["pair"], display_decimals=v["display_decimals"], fee_rate=Decimal("0.000118"), fee_confirmed=False,
        risk_policy=RiskPolicy(version="xag-proposed-1", min_room=Decimal("0.31"), min_rr=Decimal("1.5"),
                               stop_sanity_atr=("15M", Decimal("0.25")), max_entries_per_day=4,
                               daily_stop_r=Decimal("-3"), max_hold=timedelta(hours=3)),
        calendar="cme-globex (data/sessions, lq-0.x definitions) — COMEX silver keeps gold's hours; holidays as gold",
        history_start=datetime(2026, 1, 19, 14, 22, tzinfo=UTC),  # the first CoinDCX 1M row (gate 2026-10-30)
        # proposed (owner to decide), as gold: a month of warm-up, development to the end of July, August onward sealed
        periods={"warm-up": (datetime(2026, 1, 19, 14, 22, tzinfo=UTC), datetime(2026, 2, 19, tzinfo=IST)),
                 "development": (datetime(2026, 2, 19, tzinfo=IST), datetime(2026, 8, 1, tzinfo=IST)),
                 "sealed": (datetime(2026, 8, 1, tzinfo=IST), None)},
        # gold's values / 32.4 (median ATR(5M) XAU / XAG, CoinDCX 1 Apr - 20 Oct 2026), on the 0.01 grid, one tick minimum
        units=UnitParams(tick=tick, ez_stop_buffer=Decimal("0.02"), pool_floor=Decimal("0.01"),
                         slippage_rows=(Decimal("0.00"), Decimal("0.01"), Decimal("0.02"), Decimal("0.03")),
                         primary_slippage=Decimal("0.01"), zsu_slippage=Decimal("0.01"), zsu_buffer_min=Decimal("0.01"),
                         parity_material=Decimal("0.01")),
        storage=Storage(native=f"{root}/native", cache_1m=f"{root}/cache/xag_usdt_1m.json", live_1m=f"{root}/live/1m",
                        observer=f"{root}/observer", research=f"{root}/research"),
        notes=(
            "Measured 2026-10-30 (CoinDCX public candles, 1 Apr - 20 Oct): median price 66.0, ATR(5M) 0.101 (~10 ticks), "
            "ATR(15M) 0.189; volatility ratio XAU/XAG 32.4 (5M), 33.1 (15M). 58,177 5M bars, as gold: printed continuously.",
            "Fee is CoinDCX's listed 0.0118% per fill; not yet confirmed by the owner.",
            "Slippage rows are 0 / 1 / 2 / 3 ticks (gold's rows scale to a fraction of a tick at the small end).",
            "Live on main from 2026-11-03 (owner: all four markets behave the same): struct-0.1, as gold and natural gas. The "
            "naming-0.1 bias of the earlier silver decision was dropped (feat/silver deleted 18 Nov 2026).",
            "Data gate 2026-10-30: 408,685 rows to 30 Oct, 99.95% of open-market minutes; besides the minutes before the first "
            "row, 4 missing minutes in 2 runs (27 May, 15 Jun); prints through weekends and the daily break as gold; 0 prices "
            "off the 0.01 grid. So no-trade and closed-window fills stay off, as for gold.",
        ),
        forward_from=datetime(2026, 11, 3, 10, 38, tzinfo=UTC),  # the live recording's start, as natural gas
    )


def _crude() -> Profile:
    v = _venue("cl")
    tick = Decimal(v["tick"])
    root = "storage/bot-sentinel/instruments/cl"
    return Profile(
        key="cl", name=v["name"], status=PROPOSED,
        spec=InstrumentSpec(instrument_id="coindcx:B-CL_USDT", venue="coindcx", symbol=v["pair"], quote_ccy=v["quote_ccy"],
                            tick_size=tick, price_scale=6, contract_multiplier=None, multiplier_verified=False,
                            spec_version="coindcx-cl-1"),
        feed_pair=v["pair"], display_decimals=v["display_decimals"], fee_rate=Decimal("0.000118"), fee_confirmed=False,
        risk_policy=RiskPolicy(version="cl-proposed-1", min_room=Decimal("0.50"), min_rr=Decimal("1.5"),
                               stop_sanity_atr=("15M", Decimal("0.25")), max_entries_per_day=4,
                               daily_stop_r=Decimal("-3"), max_hold=timedelta(hours=3)),
        calendar="cme-globex (data/sessions, lq-0.x definitions) — NYMEX WTI keeps the COMEX hours; holidays to verify",
        history_start=datetime(2026, 4, 1, 10, 30, tzinfo=UTC),  # the first CoinDCX 1M row (gate 2026-11-02)
        # proposed (owner to decide), as natural gas: development to the end of July, August onward sealed; the first
        # days of development double as warm-up
        periods={"development": (datetime(2026, 4, 1, 10, 30, tzinfo=UTC), datetime(2026, 8, 1, tzinfo=IST)),
                 "sealed": (datetime(2026, 8, 1, tzinfo=IST), None)},
        # gold's values / 20.2 (median ATR(5M) XAU / CL, CoinDCX 1 Apr - 10 Oct 2026), on the 0.01 grid, one tick minimum
        units=UnitParams(tick=tick, ez_stop_buffer=Decimal("0.02"), pool_floor=Decimal("0.01"),
                         slippage_rows=(Decimal("0.00"), Decimal("0.01"), Decimal("0.02"), Decimal("0.03")),
                         primary_slippage=Decimal("0.01"), zsu_slippage=Decimal("0.01"), zsu_buffer_min=Decimal("0.01"),
                         parity_material=Decimal("0.01")),
        storage=Storage(native=f"{root}/native", cache_1m=f"{root}/cache/cl_usdt_1m.json", live_1m=f"{root}/live/1m",
                        observer=f"{root}/observer", research=f"{root}/research"),
        notes=(
            "WTI, not Brent: CoinDCX also lists B-BZ_USDT; B-CL_USDT is the owner's 'crude oil' until they say otherwise.",
            "Measured 2026-11-02 (CoinDCX public candles, 1 Apr - 10 Oct, the end of gold's cache): median price 90.2, "
            "ATR(5M) 0.164 (~16 ticks), ATR(15M) 0.302; volatility ratio XAU/CL 20.2 (5M), 21.2 (15M).",
            "Fee is CoinDCX's listed 0.0118% per fill (instrument API 2026-11-02); not yet confirmed by the owner.",
            "Slippage rows are 0 / 1 / 2 / 3 ticks, as silver.",
            "Live on main from 2026-11-03 (owner: all four markets behave the same): struct-0.1, as gold and natural gas.",
            "Data gate 2026-11-02: 309,577 rows, 0 missing open-market minutes after the first row; prints through the "
            "daily break and thin market (100%) and weekends (5 of 91,200 missing); 0 prices off the 0.01 grid. So no-trade "
            "and closed-window fills stay off, as for gold.",
            "No roll gaps: the largest 1M open-vs-previous-close move is 0.25 (25 ticks), at a weekend reopen.",
            "Heavy prints inside the daily break exist (10 Sep 21:42-21:43 UTC, 6.14 in two minutes): the perpetual trades "
            "there while the session calendar calls it closed, so such moves are not session bars.",
        ),
        forward_from=datetime(2026, 11, 3, 10, 39, tzinfo=UTC),  # the live recording's start, as natural gas
    )


def _crypto(key: str, scale: Decimal, measured: str) -> Profile:
    """Bitcoin and ether (owner 2026-11-10: "create viewer for both as we have other instrument"). Unit values are gold's
    times the measured ATR(5M) ratio (CoinDCX 1 Apr - 20 Oct 2026), on the market's tick, one tick minimum."""
    v = _venue(key)
    pair, name, tick = v["pair"], v["name"], Decimal(v["tick"])
    root = f"storage/bot-sentinel/instruments/{key}"

    def u(gold: str) -> Decimal:
        v = (Decimal(gold) * scale / tick).to_integral_value() * tick
        return max(v, tick) if Decimal(gold) else Decimal(0) * tick
    start = datetime(2026, 1, 9, tzinfo=UTC)  # the archive's first common day with the metals; older days are archived only
    return Profile(
        key=key, name=name, status=PROPOSED,
        spec=InstrumentSpec(instrument_id=f"coindcx:{pair}", venue="coindcx", symbol=pair, quote_ccy=v["quote_ccy"],
                            tick_size=tick, price_scale=6, contract_multiplier=Decimal(1), multiplier_verified=False,
                            spec_version=f"coindcx-{key}-1"),
        feed_pair=pair, display_decimals=v["display_decimals"], fee_rate=Decimal("0.00059"), fee_confirmed=False,
        risk_policy=RiskPolicy(version=f"{key}-proposed-1", min_room=u("10.00"), min_rr=Decimal("1.5"),
                               stop_sanity_atr=("15M", Decimal("0.25")), max_entries_per_day=4,
                               daily_stop_r=Decimal("-3"), max_hold=timedelta(hours=3)),
        calendar="cme-globex (data/sessions, lq-0.x definitions) — the metals' session bars; the coin trades 24/7",
        history_start=start,
        periods={"development": (start, datetime(2026, 8, 1, tzinfo=IST)), "sealed": (datetime(2026, 8, 1, tzinfo=IST), None)},
        units=UnitParams(tick=tick, ez_stop_buffer=u("0.5"), pool_floor=u("0.20"),
                         slippage_rows=tuple(u(x) for x in ("0.00", "0.10", "0.25", "0.50")),
                         primary_slippage=u("0.10"), zsu_slippage=u("0.25"), zsu_buffer_min=u("0.20"),
                         parity_material=u("0.10")),
        storage=Storage(native=f"{root}/native", cache_1m=f"{root}/cache/{key}_usdt_1m.json", live_1m=f"{root}/live/1m",
                        observer=f"{root}/observer", research=f"{root}/research"),
        notes=(
            measured,
            "Fee is CoinDCX's listed taker fee 0.059% per fill (maker 0.0236%; instrument API 2026-11-10); not yet "
            "confirmed by the owner.",
            "Chart only: no alerts or strategy yet. Session bars follow the metals' calendar (weekends "
            "and the daily break are closed windows) although the coin trades 24/7; every minute is still recorded.",
        ),
        forward_from=datetime(2026, 11, 10, 17, 53, tzinfo=UTC),  # the live recording's start (10 Nov 2026)
        always_open=True,
    )


def _btc() -> Profile:
    return _crypto("btc", Decimal("27.88"),
                   "Measured 2026-11-10 (CoinDCX 1M, 1 Apr - 20 Oct): median price 74,687, ATR(5M) 91.1; ratio BTC/XAU 27.88.")


def _eth() -> Profile:
    return _crypto("eth", Decimal("1.10"),
                   "Measured 2026-11-10 (CoinDCX 1M, 1 Apr - 20 Oct): median price 2,172.6, ATR(5M) 3.59; ratio ETH/XAU 1.10.")


# NIFTY (doc 103 step 4, 4 Dec 2026): gold's unit values x 6.12, the measured volatility ratio (median ATR(5M) over
# 1 Apr - 10 Oct 2026, the end of gold's cache: NIFTY 21.51 (index session minutes, instrument_bars) / gold 3.514
# (CoinDCX cache); 5M range ratio 6.26). On NSE's 0.05 tick, one tick minimum.
NIFTY_SCALE = Decimal("6.12")


def _nifty() -> Profile:
    v = _venue("nifty", "nse")
    tick = Decimal(v["tick"])
    root = "storage/bot-sentinel/instruments/nifty"

    def u(gold: str) -> Decimal:
        x = (Decimal(gold) * NIFTY_SCALE / tick).to_integral_value() * tick
        return max(x, tick) if Decimal(gold) else Decimal(0) * tick
    start = datetime(2021, 8, 20, 3, 45, tzinfo=UTC)  # 09:15 IST, the first NIFTY 1M minute in instrument_bars
    sealed = datetime(2026, 8, 1, tzinfo=IST)
    return Profile(
        key="nifty", name=v["name"], status=PROPOSED,
        spec=InstrumentSpec(instrument_id="nse:NIFTY", venue="nse", symbol=v["pair"], quote_ccy=v["quote_ccy"],
                            tick_size=tick, price_scale=2, contract_multiplier=None, multiplier_verified=False,
                            spec_version="nse-nifty-1"),
        feed_pair=v["pair"], display_decimals=v["display_decimals"], fee_rate=Decimal("0"), fee_confirmed=False,
        risk_policy=RiskPolicy(version="nifty-proposed-1", min_room=u("10.00"), min_rr=Decimal("1.5"),
                               stop_sanity_atr=("15M", Decimal("0.25")), max_entries_per_day=4,
                               daily_stop_r=Decimal("-3"), max_hold=timedelta(hours=3)),
        calendar="nse (data/nse_calendar: Laravel trading_calendar NSE_IDX + config/sessions.json markets.nse; "
                 "bars anchored at the 09:15 open, doc 103 N2)",
        history_start=start,
        periods={"development": (start, sealed), "sealed": (sealed, None)},
        units=UnitParams(tick=tick, ez_stop_buffer=u("0.5"), pool_floor=u("0.20"),
                         slippage_rows=tuple(u(x) for x in ("0.00", "0.10", "0.25", "0.50")),
                         primary_slippage=u("0.10"), zsu_slippage=u("0.25"), zsu_buffer_min=u("0.20"),
                         parity_material=u("0.10")),
        storage=Storage(native=f"{root}/native", cache_1m=f"{root}/cache/nifty_1m.json", live_1m=f"{root}/live/1m",
                        observer=f"{root}/observer", research=f"{root}/research"),
        notes=(
            "Measured 2026-12-04 (1 Apr - 10 Oct 2026): NIFTY median price 23,975, ATR(5M) 21.51 (~430 ticks) on 9,725 "
            "session 5M bars; gold ATR(5M) 3.514; ratio NIFTY/XAU 6.12 (5M range 6.26).",
            "The chart's series is the index (Laravel instruments NSE:NIFTY:INDEX; 1M from 20 Aug 2021). The front-month "
            "future (NSE:NIFTY:FUT:<expiry>, 1M from Aug 2026) is shown beside it for volume / OI (doc 103 N5).",
            "Data: instrument_bars, one canonical series (doc 18): SmartAPI first, Fyers a labelled live fallback only "
            "(Fyers misses the 15:29 closing-auction price, doc 103 4b). No CoinDCX feed, account sync or venue archive.",
            "Fee 0: the index is not traded. A strategy's instrument (future / options) brings its own costs (doc 81).",
            "Periods as the other markets: development to 31 Jul 2026, sealed from 1 Aug. forward_from = the live chart's start, 4 Dec 2026.",
            "Live chart from 4 Dec 2026 (doc 103 step 7): chart only, no strategy alerts; level / zone alerts after a gate report.",
            "The viewer loads from 1 Jan 2025 (viewer_from): memory on the T40; research reads from 20 Aug 2021.",
        ),
        viewer_from=datetime(2025, 1, 1, 3, 45, tzinfo=UTC),  # 09:15 IST
        forward_from=datetime(2026, 12, 4, 3, 45, tzinfo=UTC),  # 09:15 IST, the live chart's start (doc 103 step 7)
    )


PROFILES = {p.key: p for p in (_gold(), _natgas(), _silver(), _crude(), _btc(), _eth(), _nifty())}
DEFAULT = "xau"


def get(key: str = DEFAULT) -> Profile:
    try:
        return PROFILES[key]
    except KeyError:
        raise KeyError(f"unknown instrument {key!r}; known: {', '.join(sorted(PROFILES))}") from None
