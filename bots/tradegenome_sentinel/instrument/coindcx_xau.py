"""CoinDCX XAU-USDT adapter (`B-XAU_USDT`). It wraps the existing Sentinel functions and adds no behaviour.

- Identity: pair `data/native.PAIR`, tick `state/lifecycle.TICK`, storage precision `store/candles.SCALE`; the
  contract multiplier is unverified, so results stay in points and R (lq-0.1 §4).
- Calendar: `data/sessions` and `data/bars.bucket_open`, plus the session series of `data/session_series.build`,
  each run with the adapter's definition selected (`definition.active`). The calendar is definition-scoped (lq-0.3
  closes Good Friday), and the definition in force is process-global (architecture finding F3). The adapter
  selects it per call and restores it afterwards, so callers never touch the global. Like every other user of
  `definition.active`, it is not safe to call concurrently with a thread that relies on a different definition.
- Sources: the gated cache (replay), or an existing `live/source.LiveSource` for the live merge. Its precedence
  (gated cache > archive > live) is delegated, never re-implemented.
- Decision delay `D` = 20 s (lq-0.1 §2.6, §3.1); live minutes settle after `live/feed.SETTLE_SECONDS`.
- Costs: 0.01% of notional per fill, with the 0.0118% reading as a second model (lq-0.1 §4). The spread is unknown.
- Risk policy: the lq-0.1 values (§1.10, P25, A2–A4), approved as the XAU policy (architecture U6).
"""
from __future__ import annotations

from collections.abc import Mapping
from datetime import date, datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data import bars as _bars
from bots.tradegenome_sentinel.data import gate, native, sessions
from bots.tradegenome_sentinel.data.aggregate import MINUTE, aggregate
from bots.tradegenome_sentinel.data.bars import AGGREGATED, Bar, Timeframe
from bots.tradegenome_sentinel.data.gate_lq02 import identity
from bots.tradegenome_sentinel.data.identity import file_identity
from bots.tradegenome_sentinel.data.loader import load_cache
from bots.tradegenome_sentinel.data.session_series import HISTORY_START, SessionSeries, build
from bots.tradegenome_sentinel.instrument.costs import CostComponent
from bots.tradegenome_sentinel.instrument.risk import RiskPolicy
from bots.tradegenome_sentinel.instrument.spec import InstrumentSpec
from bots.tradegenome_sentinel.live import feed as live_feed
from bots.tradegenome_sentinel.state import lifecycle
from bots.tradegenome_sentinel.store import candles

TIMEFRAMES = {tf.label: tf for tf in (Timeframe.M1, *AGGREGATED)}
DECISION_DELAY = timedelta(seconds=20)  # lq-0.1 §2.6 / §3.1 (D; S row 60 s)

SPEC = InstrumentSpec(
    instrument_id=f"coindcx:{native.PAIR}", venue="coindcx", symbol=native.PAIR, quote_ccy="USDT",
    tick_size=lifecycle.TICK, price_scale=candles.SCALE, contract_multiplier=None, multiplier_verified=False,
    spec_version="coindcx-xau-1",
)

RISK_POLICY = RiskPolicy(
    version="xau-lq01-1", min_room=Decimal("10.00"), min_rr=Decimal("1.5"), stop_sanity_atr=("15M", Decimal("0.25")),
    max_entries_per_day=4, daily_stop_r=Decimal("-3"), max_hold=timedelta(hours=3),
)


def timeframe(label: str) -> Timeframe:
    return TIMEFRAMES[label]


class CoinDcxCalendar:
    """`data/sessions` for one definition. Every call selects that definition and restores the previous one."""

    timeframes = tuple(TIMEFRAMES)

    def __init__(self, version: str = definition.LQ05) -> None:
        definition.CLOSED_TRADING_DAYS[version]  # unknown definitions fail here, not on first use
        self.version = version

    def closed(self, t: datetime) -> str | None:
        with definition.active(self.version):
            return sessions.closed(t)

    def trading_day(self, t: datetime) -> date | None:
        with definition.active(self.version):
            return sessions.trading_day(t)

    def trading_day_close(self, d: date) -> datetime:
        with definition.active(self.version):
            return sessions.trading_day_close(d)

    def next_trading_day(self, d: date) -> date:
        with definition.active(self.version):
            return sessions.next_trading_day(d)

    def bucket_open(self, t: datetime, tf: str) -> datetime:
        return _bars.bucket_open(t, timeframe(tf))

    def build_series(self, m1: Mapping[datetime, Bar], end: datetime,
                     start: datetime = HISTORY_START) -> dict[str, SessionSeries]:
        """The lq-0.2 session series of every timeframe, exactly as `observer.build_all` builds them."""
        with definition.active(self.version):
            aggregates = {tf: aggregate(m1, tf) for tf in AGGREGATED}
            return {tf.label: build(tf, m1, aggregates, end, start=start) for tf in TIMEFRAMES.values()}


class CoinDcxGatedSource:
    """The gated 1M cache (`data/gate.CACHE_1M`), read-only. Its end is the raw data's last minute + 1 minute, as
    the viewer computes `gated_end`."""

    decision_delay = DECISION_DELAY
    revision_policy = "gated-cache-immutable"

    def __init__(self, path=gate.CACHE_1M) -> None:
        self.path = path
        self._series = None

    def _raw(self):
        if self._series is None:
            self._series = load_cache(self.path, Timeframe.M1)
        return self._series

    @property
    def data_end(self) -> datetime:
        return self._raw().last + MINUTE

    def history_m1(self, start: datetime, end: datetime) -> dict[datetime, Bar]:
        return {t: b for t, b in self._raw().bars.items() if start <= t < end}

    def all_m1(self) -> dict[datetime, Bar]:
        return dict(self._raw().bars)

    def identity(self, version: str) -> dict:
        """The dataset identity of the gated cache under `version`, computed as `observer.snapshot` computes it."""
        files = (gate.CACHE_1M, gate.CACHE_15M)
        with definition.active(version):
            return identity({"DQ-1": {"dataset_id": gate.dataset_id(list(files)),
                                      "files": [file_identity(p).__dict__ for p in files]}})


class CoinDcxLiveSource:
    """An existing `live/source.LiveSource`, viewed as a DataSource. `merged_m1` keeps its own precedence rule."""

    decision_delay = DECISION_DELAY
    revision_policy = f"settle-{live_feed.SETTLE_SECONDS}s"

    def __init__(self, live_source) -> None:
        self._live = live_source

    @property
    def data_end(self) -> datetime:
        return max(self._live.merged_m1()) + MINUTE

    def history_m1(self, start: datetime, end: datetime) -> dict[datetime, Bar]:
        return {t: b for t, b in self._live.merged_m1().items() if start <= t < end}


class CoinDcxFees:
    """Exchange fee per fill as a share of notional (lq-0.1 §4). The spread is reported as unknown."""

    def __init__(self, version: str, rate: Decimal) -> None:
        self.version, self.rate = version, rate

    def per_fill(self, side: str, price: Decimal, kind: str) -> tuple[CostComponent, ...]:
        return CostComponent("fee", self.rate * price), CostComponent("spread", None)


FEES = CoinDcxFees("coindcx-fee-1", Decimal("0.0001"))  # 0.01% per fill, confirmed by the trader
FEES_GST = CoinDcxFees("coindcx-fee-gst-1", Decimal("0.000118"))  # the listed 0.0118% reading, unconfirmed


class CoinDcxXau:
    """Everything an engine needs to know about this market, in one object."""

    def __init__(self, version: str = definition.LQ05) -> None:
        self.spec = SPEC
        self.calendar = CoinDcxCalendar(version)
        self.costs = FEES
        self.costs_alt = FEES_GST
        self.risk_policy = RISK_POLICY

    def gated_source(self) -> CoinDcxGatedSource:
        return CoinDcxGatedSource()

    def live_source(self, live_source) -> CoinDcxLiveSource:
        return CoinDcxLiveSource(live_source)
