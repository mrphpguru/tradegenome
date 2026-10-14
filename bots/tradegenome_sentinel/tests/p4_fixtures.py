"""Spec-level fixtures for the P4 module tests (13_… §13 E1–E10, 14_… §13 B0–B11).

A fixture is a real market: hand-built 1M bars (every minute present, so no reset), the real lq-0.5 calendar and
session series, hand-built facts in a snapshot, and the replay context. Only the derived providers (ATR, EMA5,
structure, FVG, OB) are given as tables (`StubHistory.full`), so an example can state "EMA5 4163.00 at the 10:15
close" exactly as the spec does, while every bar the modules read — closes, the leg, the confirming candle, the
retest — comes from the hand-built minutes. The evaluability requirements run on the real entry counts, so each
fixture carries more than 137 4H entries of quiet history before its day.
"""
from __future__ import annotations

from dataclasses import dataclass, field, replace
from datetime import datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.context.market_context import PROVIDERS
from bots.tradegenome_sentinel.context.snapshot import Snapshot
from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe
from bots.tradegenome_sentinel.engine.engine import Engine
from bots.tradegenome_sentinel.engine.ledger import Ledger
from bots.tradegenome_sentinel.facts.model import Event, Fact
from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
from bots.tradegenome_sentinel.modules.breakout_retest.module import BreakoutRetest
from bots.tradegenome_sentinel.modules.sweep_reclaim.module import SweepReclaim
from bots.tradegenome_sentinel.research.replay_context import ReplayHistory
from bots.tradegenome_sentinel.state.structure import BEARISH, BULLISH, Event as SEvent, Timeline

M = timedelta(minutes=1)
D = Decimal
HISTORY_DAYS = 40


def utc(s: str) -> datetime:
    return datetime.fromisoformat(s).replace(tzinfo=UTC)


def fact(kind, tf, side, price, confirmed, events=(), attrs=None, formed=None) -> Fact:
    f = Fact(kind, tf, side, D(price), formed or confirmed - timedelta(hours=1), confirmed, (), dict(attrs or {}),
             [Event(k, t, dict(a)) for k, t, a in events])
    f.version = definition.LQ05
    return f


def taken(at: datetime, extreme: str):
    return "taken", at, {"minute_utc": (at - M).isoformat(), "extreme": extreme}


def zone(kind, tf, side, top, bottom, confirmed, events=(), formed=None) -> Fact:
    return fact(kind, tf, side, (D(top) + D(bottom)) / 2, confirmed, events,
                {"top": top, "bottom": bottom, "poi": True}, formed)


@dataclass
class Scenario:
    day: datetime  # the fixture day; history starts HISTORY_DAYS earlier
    base: Decimal  # the quiet price of every unspecified minute (range ±0.50, never flat)
    bars: dict[datetime, tuple] = field(default_factory=dict)  # minute → (open, high, low, close)
    facts: list[Fact] = field(default_factory=list)
    atr: dict[str, Decimal] = field(default_factory=dict)  # timeframe → constant ATR
    ema: dict[datetime, Decimal] = field(default_factory=dict)  # 15M bar open → EMA5 at its close
    ema_default: Decimal | None = None
    h4: str = BULLISH  # the known 4H state (from before the history start)
    structure: dict[str, list] = field(default_factory=dict)  # timeframe → extra structure events
    fvgs: dict[str, list] = field(default_factory=dict)  # timeframe → FVG facts
    obs: dict[str, list] = field(default_factory=dict)
    missing: tuple[datetime, ...] = ()  # minutes left out (data gaps)
    price_fn: object = None  # optional minute → base price

    def but(self, **kw) -> Scenario:
        return replace(self, **kw)


def minutes(sc: Scenario) -> dict[datetime, Bar]:
    start, end = sc.day - timedelta(days=HISTORY_DAYS), sc.day + timedelta(days=1)
    out, t = {}, start
    half = D("0.50")
    while t < end:
        if t not in sc.missing:
            if t in sc.bars:
                o, h, l, c = (D(x) for x in sc.bars[t])
            else:
                p = sc.price_fn(t) if sc.price_fn else sc.base
                o, h, l, c = p, p + half, p - half, p
            out[t] = Bar(Timeframe.M1, t, o, h, l, c, D(1))
        t += M
    return out


class StubHistory(ReplayHistory):
    """The replay context with the derived providers taken from the scenario's tables."""

    def __init__(self, sc: Scenario, series, m1, snapshot) -> None:
        super().__init__(series, m1, snapshot, PROVIDERS)
        self._sc = sc

    def full(self, name: str, tf: str):
        key = (name, tf)
        if key in self._full:
            return self._full[key]
        sc, entries = self._sc, self._series[tf].entries
        if name == "atr":
            value = {e.closes_at: sc.atr.get(tf) for e in entries}
        elif name == "ema5":
            value = {e.opened_at: sc.ema.get(e.opened_at, sc.ema_default) for e in entries} if tf == "15M" else {}
        elif name == "structure":
            events = sorted(sc.structure.get(tf, []), key=lambda e: e.at)
            if tf == "4H":
                events = [SEvent(entries[0].closes_at, "up", frozenset({sc.h4}), None)] + events
            tl = Timeline(events).freeze()
            value = (tl, [e.at for e in tl.events])
        else:
            found = sorted((sc.fvgs if name == "fvg" else sc.obs).get(tf, []), key=lambda f: f.confirmed_at)
            value = (self._derived(found), [f.confirmed_at for f in found])
        self._full[key] = value
        return value


def history(sc: Scenario) -> StubHistory:
    m1 = minutes(sc)
    start = sc.day - timedelta(days=HISTORY_DAYS)
    series = cx.CoinDcxCalendar().build_series(m1, sc.day + timedelta(days=1), start=start)
    facts = sorted(sc.facts, key=lambda f: f.confirmed_at)
    snap = Snapshot("fixture", definition.LQ05, "regime-0.2", "fixture", "0" * 64,
                    tuple((f.id, f) for f in facts), {})
    return StubHistory(sc, series, m1, snap)


def run(sc: Scenario, frm: datetime, to: datetime, policy=cx.RISK_POLICY, mods=None, ledger_path=None):
    """Evaluate every open-market 3M close in [frm, to]; returns (engine, {t: assessment}, history)."""
    h = history(sc)
    cal = cx.CoinDcxCalendar()
    e = Engine(cx.SPEC.instrument_id, cal, cx.FEES, policy, cx.DECISION_DELAY, D("0.10"), Ledger(ledger_path),
               h.versions)
    for m in mods if mods is not None else (SweepReclaim(), BreakoutRetest()):
        e.register(m)
    out = {}
    for entry in h._series["3M"].entries:
        t = entry.closes_at
        if frm <= t <= to and cal.closed(t) is None:
            out[t] = e.evaluate(h.at(t))
    return e, out, h


def path(c) -> list[tuple[str, str, str, str]]:
    return [(x.at.strftime("%H:%M"), x.phase, x.state, x.reason) for x in c.history]


def of(e, module_id: str, direction: str | None = None, anchor: str | None = None):
    found = [c for c in e.candidates() if c.module_id == module_id and (direction is None or c.direction == direction)
             and (anchor is None or c.anchors[0] == anchor)]
    assert len(found) == 1, [(c.module_id, c.direction, c.anchors) for c in e.candidates()]
    return found[0]


# ---- sr-0.1 §13 E1 (variant), in UTC: 10:08 IST = 04:38 UTC on Wednesday 2026-03-04 ------------------------------

E1_DAY = utc("2026-03-04T00:00")


def e1_at(hm: str) -> datetime:
    return E1_DAY + timedelta(hours=int(hm[:2]), minutes=int(hm[3:]))


def e1(level="4158.06", target="4184.60", h4=BULLISH, **kw) -> Scenario:
    a = e1_at
    lvl = fact("liq.level", "1H", "sell_side", level, a("03:00"),
               [taken(a("04:38"), "4155.70"), ("sweep", a("04:45"), {"sweep_extreme": "4155.70", "depth": "2.36"})])
    poi = zone("fvg", "4H", "bull", "4156.90", "4150.40", a("00:00"), [("touch", a("04:38"), {})])
    tgt = fact("liq.level", "1H", "buy_side", target, a("03:00"))
    fvg3 = zone("fvg", "3M", "bull", "4163.70", "4161.90", a("05:03"), formed=a("04:57"))
    bars = {a("04:37"): ("4160.00", "4160.20", "4155.70", "4159.00"),
            a("04:44"): ("4161.50", "4161.80", "4161.00", "4161.20"),
            a("04:59"): ("4166.20", "4166.60", "4166.00", "4166.40"),
            a("05:04"): ("4167.40", "4167.90", "4167.30", "4167.80"),
            a("05:12"): ("4164.20", "4164.40", "4163.10", "4164.00"),
            a("05:13"): ("4164.00", "4165.20", "4163.80", "4165.00"),
            a("05:14"): ("4165.00", "4166.10", "4164.90", "4166.00")}
    base = dict(day=E1_DAY, base=D("4166.00"), bars=bars, facts=[lvl, poi, tgt],
                atr={"3M": D("2.00"), "5M": D("3.50"), "15M": D("6.40"), "1H": D("8"), "4H": D("15")},
                ema={a("04:30"): D("4163.00"), a("04:45"): D("4163.90")}, ema_default=D("4170.00"), h4=h4,
                structure={"5M": [SEvent(a("05:05"), "up", frozenset({BULLISH}), a("04:30"))]}, fvgs={"3M": [fvg3]})
    base.update(kw)
    return Scenario(**base)


# ---- bo-0.1 §13 B0, UTC on an EDT weekday (Wednesday 2026-04-15; the daily break is 21:00–22:00 UTC) ------------

B0_DAY = utc("2026-04-15T00:00")


def b0_at(hm: str, day: int = 0) -> datetime:
    return B0_DAY + timedelta(days=day, hours=int(hm[:2]), minutes=int(hm[3:]))


def b0(target="4247.00", **kw) -> Scenario:
    a = b0_at
    lvl = fact("liq.level", "1H", "buy_side", "4231.40", a("12:00"), [taken(a("14:08"), "4231.52"),
                                                                     ("run", a("14:45"), {})])
    tgt = fact("liq.level", "1H", "buy_side", target, a("12:00"))

    def price(t):
        return D("4229.00") if t < a("14:07") else D("4235.00")
    bars = {a("14:07"): ("4229.50", "4231.52", "4229.40", "4231.00"),
            a("14:14"): ("4233.00", "4233.30", "4232.90", "4233.10"),
            a("14:29"): ("4234.00", "4234.20", "4233.80", "4234.00"),
            a("14:44"): ("4236.00", "4236.40", "4235.90", "4236.20"),
            a("15:14"): ("4234.00", "4234.20", "4233.70", "4233.90"),
            a("15:18"): ("4233.00", "4233.30", "4232.80", "4232.90"),
            a("15:19"): ("4232.90", "4233.00", "4232.00", "4232.10"),
            a("15:20"): ("4232.10", "4232.40", "4231.40", "4232.30"),
            a("15:21"): ("4231.80", "4232.00", "4230.10", "4230.60"),
            a("15:22"): ("4230.60", "4232.80", "4230.50", "4232.70"),
            a("15:23"): ("4232.70", "4233.70", "4232.60", "4233.60"),
            a("15:24"): ("4233.70", "4234.10", "4232.90", "4234.00")}
    base = dict(day=B0_DAY, base=D("4235.00"), bars=bars, facts=[lvl, tgt], price_fn=price,
                atr={"3M": D("1.50"), "5M": D("2.00"), "15M": D("6.40"), "1H": D("8"), "4H": D("15")},
                ema_default=D("4230.00"), h4=BULLISH)
    base.update(kw)
    return Scenario(**base)


def without(sc: Scenario, *minutes_: datetime) -> Scenario:
    return sc.but(bars={k: v for k, v in sc.bars.items() if k not in minutes_})


def with_bars(sc: Scenario, extra: dict) -> Scenario:
    return sc.but(bars={**sc.bars, **extra})


BEARISH_4H = BEARISH
