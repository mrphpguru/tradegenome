"""A deterministic synthetic scenario for the P3 engine tests: hand-built minutes (P2's wave market), a hand-built
snapshot of facts with scripted events, the P2 context, the CoinDCX calendar and costs, and the fake modules."""
from __future__ import annotations

from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.context.market_context import MarketHistory
from bots.tradegenome_sentinel.context.snapshot import Snapshot
from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe
from bots.tradegenome_sentinel.engine.engine import Engine
from bots.tradegenome_sentinel.engine.ledger import Ledger
from bots.tradegenome_sentinel.facts.model import Event, Fact
from bots.tradegenome_sentinel.facts.regime import RegimeRow
from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
from bots.tradegenome_sentinel.instrument.risk import RiskPolicy
from bots.tradegenome_sentinel.tests.fakes.fake_alpha import FakeAlpha
from bots.tradegenome_sentinel.tests.fakes.fake_beta import FakeBeta

M = timedelta(minutes=1)
T0 = datetime(2026, 3, 2, 0, 0, tzinfo=UTC)  # Monday, open market; the daily break is 22:00–23:00 UTC (EST)
END = T0 + timedelta(hours=6)
RELAXED = RiskPolicy("test-relaxed", None, Decimal("1"), ("15M", Decimal("0")), 4, Decimal("-3"), timedelta(hours=3))


def at(h: int, m: int = 0) -> datetime:
    return T0 + timedelta(hours=h, minutes=m)


def wave(n: int, start: datetime = T0) -> dict[datetime, Bar]:
    out, p = {}, Decimal("4000.00")
    for i in range(n):
        step = Decimal((i * 7919) % 23 - 11) / 4
        if i % 97 in (50, 51, 52):
            step = Decimal("9.00")
        if i % 211 in (150, 151, 152):
            step = Decimal("-9.50")
        o, c = p, p + step
        t = start + M * i
        out[t] = Bar(Timeframe.M1, t, o, max(o, c) + Decimal("0.40"), min(o, c) - Decimal("0.30"), c, Decimal("1"))
        p = c
    return out


def fact(kind, tf, side, price, confirmed, events=(), attrs=None) -> Fact:
    f = Fact(kind, tf, side, Decimal(price), confirmed - timedelta(minutes=30), confirmed, (),
             dict(attrs or {}), [Event(k, t, {}) for k, t in events])
    f.version = definition.LQ05
    return f


def facts() -> dict[str, Fact]:
    return {
        "TGT_UP": fact("liq.level", "1H", "buy_side", "9000.00", at(0, 15)),
        "TGT_DN": fact("liq.level", "1H", "sell_side", "100.00", at(0, 15)),
        "L1": fact("liq.level", "1H", "buy_side", "4010.00", at(1),
                   [("taken", at(2, 5)), ("run", at(2, 45)), ("retest", at(3, 10)), ("hold", at(3, 30)),
                    ("expire", at(5))]),
        "L2": fact("liq.level", "4H", "sell_side", "3990.00", at(1), [("taken", at(2, 20)), ("sweep", at(2, 30))]),
        "F2": fact("fvg", "1H", "bear", "4017.50", at(1, 30), [("touch", at(2)), ("ce", at(2, 10)), ("invalid", at(4))],
                   {"top": "4020.00", "bottom": "4015.00"}),
        "F3": fact("fvg", "1H", "bull", "3982.50", at(1, 30), [("touch", at(2, 3)), ("ce", at(2, 13)),
                                                                  ("mitigated", at(3))],
                   {"top": "3985.00", "bottom": "3980.00"}),
    }


def snapshot(fs: list[Fact]) -> Snapshot:
    regime = {"15M": tuple(RegimeRow("15M", T0 + M * 15 * k, T0 + M * 15 * (k + 1), "ranging", "BULLISH", "normal",
                                     Decimal("3")) for k in range(40))}
    return Snapshot("synthetic", definition.LQ05, "regime-0.2", "synthetic", "0" * 64,
                    tuple((f.id, f) for f in sorted(fs, key=lambda f: f.confirmed_at)), regime)


def history(m1=None, end=END, fs=None) -> MarketHistory:
    m1 = wave(int((END - T0) / M)) if m1 is None else m1
    series = cx.CoinDcxCalendar().build_series(m1, end, start=T0)
    return MarketHistory(series, m1, snapshot(list((fs or facts()).values())), declared={"atr"})


def engine(ledger_path: Path | None = None, policy: RiskPolicy = RELAXED, hist: MarketHistory | None = None,
           modules=None) -> tuple[Engine, MarketHistory]:
    hist = hist or history()
    e = Engine(cx.SPEC.instrument_id, cx.CoinDcxCalendar(), cx.FEES, policy, cx.DECISION_DELAY, Decimal("0.10"),
               Ledger(ledger_path), hist.versions)
    for mod in modules if modules is not None else (FakeAlpha(), FakeBeta()):
        e.register(mod)
    return e, hist


def instants(start=T0 + timedelta(minutes=3), end=END):
    t = start
    while t <= end:
        yield t
        t += timedelta(minutes=3)


def run(ledger_path: Path | None = None, policy: RiskPolicy = RELAXED, hist=None, until=END):
    e, h = engine(ledger_path, policy, hist)
    out = {t: e.evaluate(h.at(t)) for t in instants(end=until)}
    return e, out
