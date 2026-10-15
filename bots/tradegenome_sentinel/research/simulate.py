"""P6 simulator `sim-0.1` (docs/AiBot/TradeGenomeSentinel/15_P6_SIMULATION_SPEC_SIM_0_1.md, approved 2026-10-15).

A read-only consumer of the engine's recorded SETUPs (spec §1, G-1): it turns each ACTIONABLE transition into a
blocked, cancelled, triggered (closed) or unresolved outcome per book, with costs in separate fields. It never
re-detects a module condition, never reads a bar at or after the period end (CS-4), and never writes anything but its
own records. Section numbers below refer to the spec; rule numbers to its tables (B-n gates, E-n entry, §6.1 walk).
"""
from __future__ import annotations

from collections.abc import Callable, Mapping, Sequence
from dataclasses import dataclass
from datetime import date, datetime, timedelta
from decimal import ROUND_CEILING, ROUND_FLOOR, Decimal

from bots.tradegenome_sentinel.data.session_series import SessionSeries
from bots.tradegenome_sentinel.engine.contracts import Levels, Target
from bots.tradegenome_sentinel.engine.risk import risk_view

SIM_VERSION = "sim-0.1"
MINUTE = timedelta(minutes=1)
LONG, SHORT = "long", "short"
RECHECK_ORDER = (("min_room", "ENTRY_ROOM_LOST"), ("stop_sanity", "ENTRY_STOP_TOO_TIGHT"),
                 ("min_rr", "ENTRY_RR_LOST"))  # §5 E-10 order a, b, c (G-10)
MARKET_EXITS = ("stop", "time", "session_close")  # §9.2: a target is a touch-filled limit (0 slippage)


class SealedPeriod(RuntimeError):
    """A bar at or after the period end was requested (§11.3 CS-4; the coach's pattern, re-implemented)."""


class LedgerDefect(ValueError):
    pass


@dataclass(frozen=True)
class Variant:
    id: str
    max_hold_bars: int = 180  # A2: 3 h
    trade_through: Decimal = Decimal(0)  # §4 S: target needs trade-through by 0.10 (C-1: rules 5 and 9)
    limits: bool = True  # A3; S "none" disables B-3 only


VARIANTS = (
    Variant("base"),
    Variant("S:max_hold_90", max_hold_bars=90),
    Variant("S:max_hold_240", max_hold_bars=240),
    Variant("S:trade_through_0.10", trade_through=Decimal("0.10")),
    Variant("S:no_limits", limits=False),
)


@dataclass(frozen=True)
class Setup:
    """One recorded ACTIONABLE transition, with everything P6 copies from the ledger (§3, §8.1)."""

    candidate: str
    module: str  # module_id@version
    module_id: str
    params_hash: str
    direction: str
    C: datetime
    ledger_seq: int
    entry_ref: Decimal
    stop: Decimal
    stop_basis: str
    target: Decimal
    target_basis: str
    levels: Mapping
    risk_at_c: Mapping
    rank_position: int
    same_instant: tuple[str, ...]
    decision_fact_ids: tuple[str, ...]
    labels: Mapping[str, str]

    def order_key(self) -> tuple:
        return self.C, self.rank_position, self.candidate  # §4.2 (G-3)


def recheck_levels(s: Setup, entry_ref: Decimal) -> Levels:
    return Levels(entry_ref=entry_ref, stop=s.stop, stop_basis=s.stop_basis,
                  targets=(Target(s.target, s.target_basis),), expires_at=s.C)


class Minutes:
    """The 1M session series, readable only below `period_end` (CS-4). `source_end` is where the series was built
    to: the period end when the data reaches it, otherwise the data end (then the limit is END_OF_DATA)."""

    def __init__(self, series: SessionSeries, period_end: datetime, data_end: datetime) -> None:
        self.series = series
        self.period_end = period_end
        self.source_end = min(period_end, data_end)
        self.limit_reason = "PERIOD_END" if data_end >= period_end else "END_OF_DATA"
        if series.entries and series.entries[-1].opened_at >= self.source_end:
            raise SealedPeriod("the 1M series holds a minute at or after its end")

    def index_of(self, opened_at: datetime) -> int | None:
        if opened_at >= self.period_end:
            raise SealedPeriod(f"bar {opened_at.isoformat()} is at or after the period end")
        return self.series.index_of(opened_at)

    def entry(self, i: int):
        if i >= len(self.series.entries):
            return None
        e = self.series.entries[i]
        if e.opened_at >= self.period_end:
            raise SealedPeriod(f"bar {e.opened_at.isoformat()} is at or after the period end")
        return e


def _round_adverse(stop: Decimal, direction: str, tick: Decimal) -> Decimal:
    """G-12: the tradable price at or beyond the stop, against the trade."""
    return stop.quantize(tick, rounding=ROUND_FLOOR if direction == LONG else ROUND_CEILING)


class Simulator:
    def __init__(self, minutes: Minutes, calendar, policy, atr15: Callable[[datetime], Decimal | None],
                 tick: Decimal, fee_models: Sequence, slippage_rows: Sequence[Decimal], delay: timedelta,
                 primary_slippage: Decimal) -> None:
        self.m, self.cal, self.policy, self.atr15 = minutes, calendar, policy, atr15
        self.tick, self.fee_models, self.slippage_rows, self.delay = tick, tuple(fee_models), tuple(slippage_rows), delay
        self.primary_slippage = primary_slippage
        self._closure: dict[date, datetime] = {}

    # ---- calendar (timestamps only; no bar is read) -----------------------------------------------------------

    def eligible_open(self, C: datetime) -> datetime:
        """§5 E-2: the first open-market 1M open at or after A = C + D."""
        a = C + self.delay
        t = a.replace(second=0, microsecond=0)
        if t < a:
            t += MINUTE
        while self.cal.closed(t) is not None:
            t += MINUTE
        return t

    def closure_after(self, t: datetime) -> datetime:
        """§4.3 W (G-4): the start of the first closed window after t, stepped minute by minute with the calendar."""
        day = self.cal.trading_day(t)
        if day not in self._closure:
            w = t.replace(second=0, microsecond=0)
            while self.cal.closed(w) is None:
                w += MINUTE
            if w != self.cal.trading_day_close(day):
                raise LedgerDefect(f"closure {w} differs from the trading day's close")
            self._closure[day] = w
        return self._closure[day]

    # ---- one book ----------------------------------------------------------------------------------------------

    def run_book(self, book: str, setups: Sequence[Setup], variant: Variant) -> list[dict]:
        trades: list[dict] = []  # triggered (closed or unresolved), in entry order
        out = []
        for s in sorted(setups, key=Setup.order_key):
            rec = self._resolve(book, s, variant, trades)
            if rec["kind"] in ("trade", "unresolved"):
                trades.append(rec)
            out.append(rec)
        return out

    def _base(self, book: str, s: Setup, variant: Variant, eligible: datetime | None) -> dict:
        return {
            "type": "sim", "sim_version": SIM_VERSION, "variant": variant.id, "book": book,
            "candidate": s.candidate, "module": s.module, "params_hash": s.params_hash, "direction": s.direction,
            "ledger_seq": s.ledger_seq, "C": s.C, "A": s.C + self.delay, "eligible_open_at": eligible,
            "rank_position_at_C": s.rank_position, "same_instant_setups": list(s.same_instant),
            "levels_at_C": dict(s.levels), "risk_at_C": dict(s.risk_at_c),
            "decision_fact_ids": list(s.decision_fact_ids), "labels": dict(s.labels),
            "trading_day": None, "codes": [], "reads_until": s.C,
        }

    def _resolve(self, book: str, s: Setup, variant: Variant, trades: list[dict]) -> dict:
        e_at = self.eligible_open(s.C)
        rec = self._base(book, s, variant, e_at)
        if e_at >= self.m.period_end:  # EL-6
            rec.update(kind="excluded", codes=["ENTRY_AFTER_PERIOD_END"])
            return rec
        day = self.cal.trading_day(e_at)
        rec["trading_day"] = day.isoformat()
        # ---- gates B-1 … B-3: only what is known by C (CS-1) ----
        codes = []
        w = self.closure_after(e_at)
        if e_at > w - variant.max_hold_bars * MINUTE:
            codes.append("SESSION_END_NEAR")
        blocking = next((t for t in reversed(trades) if t["exit"]["known_at"] > s.C), None)
        if blocking is not None:
            codes.append("POSITION_OPEN")
        day_trades = [t for t in trades if t["trading_day"] == rec["trading_day"]]
        realised = sum((t["gross"]["r"] for t in day_trades if t["kind"] == "trade" and t["exit"]["known_at"] <= s.C),
                       Decimal(0))
        if variant.limits and (len(day_trades) >= self.policy.max_entries_per_day or realised <= self.policy.daily_stop_r):
            codes.append("DAILY_LIMIT")
        if codes:
            rec.update(kind="blocked", codes=codes, blocking_trade=None if blocking is None else blocking["candidate"],
                       day_entries=len(day_trades), day_realised_r=realised)
            return rec
        return self._enter(rec, s, variant, e_at)

    # ---- entry §5 ------------------------------------------------------------------------------------------------

    def _enter(self, rec: dict, s: Setup, variant: Variant, e_at: datetime) -> dict:
        long = s.direction == LONG
        ip = self.m.index_of(s.C)
        p = None if ip is None else self.m.entry(ip)
        rec["reads_until"] = s.C + MINUTE
        if p is None or not p.valid:  # E-4 (G-9)
            rec.update(kind="cancelled", codes=["ENTRY_BAR_MISSING"], bar="pre_entry", pre_entry_bar=None)
            return rec
        pb = p.bar
        rec["pre_entry_bar"] = {"opened_at": pb.opened_at, "open": pb.open, "high": pb.high, "low": pb.low,
                                "close": pb.close}
        hit_stop = pb.low <= s.stop if long else pb.high >= s.stop
        hit_target = pb.high >= s.target if long else pb.low <= s.target
        codes = (["STOP_HIT_BEFORE_ENTRY"] if hit_stop else []) + (["TARGET_TAKEN_BEFORE_ENTRY"] if hit_target else [])
        if codes:  # E-5 … E-7 (G-7: stop first)
            rec.update(kind="cancelled", codes=codes, bar="pre_entry")
            return rec
        ie = self.m.index_of(e_at) if e_at < self.m.source_end else None
        e = None if ie is None else self.m.entry(ie)
        rec["reads_until"] = e_at + MINUTE
        if e is None or not e.valid:  # E-8
            rec.update(kind="cancelled", codes=["ENTRY_BAR_MISSING"], bar="eligible")
            return rec
        o = e.bar.open
        rec["eligible_open"] = o
        if (o <= s.stop) if long else (o >= s.stop):  # E-9 (G-8)
            rec.update(kind="cancelled", codes=["STOP_HIT_BEFORE_ENTRY"], bar="eligible")
            return rec
        if (o >= s.target) if long else (o <= s.target):
            rec.update(kind="cancelled", codes=["TARGET_TAKEN_BEFORE_ENTRY"], bar="eligible")
            return rec
        atr = self.atr15(s.C)  # E-11
        rv = risk_view(recheck_levels(s, o), "buy" if long else "sell", self.fee_models[0][1], self.policy, atr,
                       self.primary_slippage)
        checks = {c.name: c for c in rv.checks}
        recheck = {"room": rv.room, "stop_distance": rv.stop_distance, "rr_gross": rv.rr_gross, "atr_15m": atr,
                   "checks": [{"name": n, "code": code, "passed": checks[n].passed, "detail": checks[n].detail}
                              for n, code in RECHECK_ORDER]}
        rec["recheck"] = recheck
        failed = [code for n, code in RECHECK_ORDER if not checks[n].passed]
        if failed:  # E-10
            rec.update(kind="cancelled", codes=failed, bar="eligible")
            return rec
        one_r = rv.stop_distance  # E-12
        rec.update(entry={"at": e.opened_at, "price": o}, one_r=one_r, room_at_fill=rv.room)
        return self._walk(rec, s.direction, ie, o, s.stop, s.target, one_r, variant)

    # ---- path §6 ------------------------------------------------------------------------------------------------

    def _walk(self, rec: dict, direction: str, ie: int, entry_price: Decimal, stop: Decimal, target: Decimal,
              one_r: Decimal, variant: Variant) -> dict:
        long = direction == LONG
        trigger = target + variant.trade_through if long else target - variant.trade_through
        hi = lo = entry_price
        last_close, last_close_at = None, None
        bars = 0
        exit_ = None
        i = ie
        while True:
            e = self.m.entry(i)
            if e is None:  # rules 1 and 3: the series ends at the period end or at the data end
                exit_ = self._unresolved(self.m.limit_reason, last_close, last_close_at, entry_price)
                break
            if not e.valid:  # rule 2
                exit_ = self._unresolved("DATA_GAP", last_close, last_close_at, entry_price)
                break
            b = e.bar
            bars += 1
            if (b.open <= stop) if long else (b.open >= stop):  # rule 4
                exit_ = {"reason": "stop", "price": b.open, "gap_fill": True}
                hi, lo = max(hi, b.open), min(lo, b.open)
            elif (b.open >= trigger) if long else (b.open <= trigger):  # rule 5 (G-13, C-1)
                exit_ = {"reason": "target", "price": target, "gap_through_target": True}
                hi, lo = max(hi, b.open), min(lo, b.open)
            elif self.cal.closed(b.closes_at) is not None:  # rule 6 (G-14)
                exit_ = {"reason": "session_close", "price": b.open}
                hi, lo = max(hi, b.open), min(lo, b.open)
            else:
                hi, lo = max(hi, b.high), min(lo, b.low)
                s_hit = b.low <= stop if long else b.high >= stop
                t_hit = b.high >= trigger if long else b.low <= trigger
                if s_hit:  # rules 7, 8 (adverse-first)
                    exit_ = {"reason": "stop", "price": _round_adverse(stop, direction, self.tick),
                             "ambiguous": t_hit}
                elif t_hit:  # rule 9
                    exit_ = {"reason": "target", "price": target}
                elif bars == variant.max_hold_bars:  # rule 10
                    exit_ = {"reason": "time", "price": b.close}
            if exit_ is not None:
                exit_.update(at_bar_open=b.opened_at, known_at=b.closes_at)
                break
            last_close, last_close_at = b.close, b.closes_at
            i += 1
        sign = 1 if long else -1
        mfe = (hi - entry_price) if long else (entry_price - lo)
        mae = (entry_price - lo) if long else (hi - entry_price)
        rec["bars_held"] = bars
        rec["mfe"] = {"points": mfe, "r": mfe / one_r}
        rec["mae"] = {"points": mae, "r": mae / one_r}
        if exit_["reason"] in ("PERIOD_END", "DATA_GAP", "END_OF_DATA"):
            mark = exit_["mark"]
            gross = None if mark["price"] is None else (mark["price"] - entry_price) * sign
            rec.update(kind="unresolved", reason=exit_["reason"], mark=mark,
                       mark_gross=None if gross is None else {"points": gross, "r": gross / one_r},
                       exit={"known_at": mark["at"]},
                       fees={m: {"entry": model.per_fill("buy" if long else "sell", entry_price, "market")[0].points}
                             for m, model in self.fee_models},
                       unknown_costs={"spread": None, "funding": None},
                       reads_until=mark["at"])
            return rec
        flags = {"ambiguous": exit_.get("ambiguous", False), "gap_fill": exit_.get("gap_fill", False),
                 "gap_through_target": exit_.get("gap_through_target", False)}
        gross = (exit_["price"] - entry_price) * sign
        rec.update(kind="trade",
                   exit={"at_bar_open": exit_["at_bar_open"], "known_at": exit_["known_at"], "price": exit_["price"],
                         "reason": exit_["reason"], **flags},
                   gross={"points": gross, "r": gross / one_r}, reads_until=exit_["known_at"])
        rec["fees"], rec["rows"] = self._costs(direction, entry_price, exit_["price"], exit_["reason"], gross, one_r)
        rec["unknown_costs"] = {"spread": None, "funding": None}
        return rec

    def _unresolved(self, reason: str, last_close, last_close_at, entry_price) -> dict:
        return {"reason": reason, "mark": {"at": last_close_at, "price": last_close}}

    # ---- costs §9 -----------------------------------------------------------------------------------------------

    def _costs(self, direction: str, entry_price: Decimal, exit_price: Decimal, reason: str, gross: Decimal,
               one_r: Decimal):
        long = direction == LONG
        side_in, side_out = ("buy", "sell") if long else ("sell", "buy")
        fees, rows = {}, []
        market_fills = 1 + (1 if reason in MARKET_EXITS else 0)
        for name, model in self.fee_models:
            fe = model.per_fill(side_in, entry_price, "market")[0].points
            fx = model.per_fill(side_out, exit_price, "limit" if reason == "target" else "market")[0].points
            fees[name] = {"entry": fe, "exit": fx}
            for s in self.slippage_rows:
                slip = s * market_fills
                net = gross - fe - fx - slip
                net_r = net / one_r
                rows.append({"fee_model": name, "slippage_per_fill": s, "market_fills": market_fills,
                             "fees_points": fe + fx, "slippage_points": slip, "net_points": net, "net_r": net_r,
                             "outcome": "win" if net_r > 0 else "loss" if net_r < 0 else "breakeven"})
        return fees, rows

    # ---- mirror baseline §10.6 (G-24) ---------------------------------------------------------------------------

    def mirror_book(self, book: str, records: Sequence[dict], variant: Variant) -> list[dict]:
        out = []
        for r in records:
            if r["kind"] not in ("trade", "unresolved"):
                continue
            long = r["direction"] == LONG
            entry_price, sd, room = r["entry"]["price"], r["one_r"], r["room_at_fill"]
            direction = SHORT if long else LONG
            stop = entry_price + sd if long else entry_price - sd
            target = entry_price - room if long else entry_price + room
            m = {k: v for k, v in r.items() if k in ("type", "sim_version", "variant", "candidate", "module",
                                                    "params_hash", "ledger_seq", "C", "A", "eligible_open_at",
                                                    "trading_day", "labels", "decision_fact_ids")}
            m.update(book=book, direction=direction, mirror_of=r["candidate"], codes=[],
                     levels_mirror={"stop": stop, "target": target},
                     entry={"at": r["entry"]["at"], "price": entry_price}, one_r=sd, room_at_fill=room)
            ie = self.m.index_of(r["entry"]["at"])
            out.append(self._walk(m, direction, ie, entry_price, stop, target, sd, variant))
        return out
