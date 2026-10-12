"""The canonical trading rulebook — one rule set, in actual XAU-USDT price points (never pips).

Pure: no I/O. A RuleSet is immutable; FIELDS describes every parameter once (section, label, unit, kind, whether it
is locked) and drives parsing, validation, the Trading Rules window, compare and the JSON format.
Locked fields are recorded in every snapshot for reproducibility but cannot be changed in a saved version: they are
the six-rule signal logic and execution facts, which change only with explicit approval.
"""
from __future__ import annotations

import hashlib
import json
from dataclasses import dataclass, fields, replace
from decimal import ROUND_DOWN, Decimal, InvalidOperation

FORMAT = "xau-trading-rulebook"
SCHEMA = 1

SECTIONS = (("signal", "Signal Rules"), ("entries", "Entries and Position Sizing"), ("stops", "Stops and Exits"),
            ("execution", "Execution and Data Validation"), ("units", "Units and P&L"),
            ("display", "Chart and Display"))

POINTS, OFFSET, QTY, PERCENT, COUNT, CHOICE, RATE, FLAG = ("points", "offset", "qty", "percent", "count", "choice",
                                                           "rate", "flag")
TP2_MODES = {"close_all": "Close All", "trail": "Trail (15-minute close across EMA5)"}
STOP_POLICIES = {"fixed": "Fixed distance from E1", "structural": "Structural swing stop",
                 "wider": "Wider of fixed and structural"}
LOT_STEPS = (Decimal("0.01"), Decimal("0.001"))
D1_TEXT = ("Stops never loosen for Fixed, Structural, Wider and Manual initial-stop policies. At each stop "
           "movement, choose the more protective valid stop and log both candidate levels and the selected level.")
TICK = Decimal("0.01")
MAX_REPLAY_DAYS = 14


@dataclass(frozen=True)
class Field:
    key: str
    section: str
    label: str
    kind: str
    unit: str
    help: str
    choices: dict | None = None
    locked: bool = False


FIELDS: tuple[Field, ...] = (
    # Signal rules (the six-rule engine: only the room threshold is a parameter)
    Field("min_room", "signal", "Rule 5 · minimum room", POINTS, "price points",
          "Clear room from the completed close to the next opposing confirmed structure. Less room → WAIT."),
    Field("ema_length", "signal", "Rules 2–3 · EMA length", COUNT, "candles",
          "BUY above / SELL below EMA5, on the completed 15-minute close.", locked=True),
    Field("ema_retest_tolerance", "signal", "EMA retest tolerance (context label)", POINTS, "price points",
          "Coach context label 'EMA retest' only — never changes BUY/SELL/WAIT.", locked=True),
    Field("ema_retest_window", "signal", "EMA retest window (context label)", COUNT, "candles",
          "A retest counts within this many candles after the EMA cross.", locked=True),
    # Entries
    Field("e1_qty", "entries", "E1 quantity", QTY, "lots",
          "E1 fills at the open of the 15-minute candle after the completed signal candle."),
    Field("e2_qty", "entries", "E2 quantity", QTY, "lots", "Limit entry, active once E1 has filled."),
    Field("e3_qty", "entries", "E3 quantity", QTY, "lots", "Limit entry, active once E1 has filled."),
    Field("e2_offset", "entries", "E2 distance from E1", POINTS, "price points", "BUY: E1 − distance; SELL: E1 + distance."),
    Field("e3_offset", "entries", "E3 distance from E1", POINTS, "price points", "BUY: E1 − distance; SELL: E1 + distance."),
    # Stops and exits
    Field("initial_stop", "stops", "Initial stop distance from E1", POINTS, "price points",
          "One stop protects every filled entry; it does not move when E2/E3 fill."),
    Field("stop_policy", "stops", "Default initial-stop policy", CHOICE, "",
          "Structural information validates the setup; it never silently replaces the selected policy.",
          choices=STOP_POLICIES),
    Field("m1_points", "stops", "Milestone 1 distance", POINTS, "price points",
          "Measured from the weighted-average filled entry; that entry is frozen as the reference here."),
    Field("m1_book_pct", "stops", "Milestone 1 booking", PERCENT, "% of the original filled quantity",
          "Rounded down to the lot step. Pending E2/E3 are cancelled."),
    Field("m1_stop", "stops", "Stop after milestone 1", OFFSET, "price points from the reference entry",
          "Negative = on the losing side of the reference entry (−5.00 leaves 10.00 of room below +5.00)."),
    Field("m2_points", "stops", "Milestone 2 (TP1) distance", POINTS, "price points", "From the frozen reference entry."),
    Field("m2_book_pct", "stops", "Milestone 2 booking", PERCENT, "% of the original filled quantity",
          "Rounded down to the lot step."),
    Field("m2_stop", "stops", "Stop after milestone 2", OFFSET, "price points from the reference entry",
          "Must not be looser than the stop after milestone 1."),
    Field("m3_points", "stops", "Milestone 3 (TP2) distance", POINTS, "price points", "From the frozen reference entry."),
    Field("tp2_mode", "stops", "At milestone 3", CHOICE, "", "Close All exits the rest; Trail keeps it until a "
          "completed 15-minute candle closes across EMA5 against the trade, or the stop is hit.", choices=TP2_MODES),
    Field("stops_never_loosen", "stops", "Stops never loosen (D1)", FLAG, "",
          D1_TEXT + " Manual is a per-trade stop choice, not a default policy.", locked=True),
    # Execution and data
    Field("lot_step", "execution", "Quantity rounding step", QTY, "lots (rounded down)",
          "CoinDCX allows 0.001; the rulebook default is 0.01.", choices={str(s): str(s) for s in LOT_STEPS}),
    Field("replay_days", "execution", "Maximum replay window", COUNT, "days", "Never past the present."),
    # Units and P&L
    Field("price_tick", "units", "Smallest price increment", POINTS, "price points", "CoinDCX price_increment.",
          locked=True),
    Field("contract_size", "units", "Contract size per 1.00 lot", RATE, "troy oz",
          "CoinDCX instrument API unit_contract_value 1.0 — not yet reconciled with a real fill.", locked=True),
    Field("usdt_inr", "units", "Illustrative USDT→INR rate", RATE, "₹ per USDT",
          "Illustrative only (CoinDCX conversion_price 102). Never presented as actual INR P&L."),
    # Display
    Field("price_decimals", "display", "Price and distance decimals", COUNT, "decimals",
          "Distances are always shown as price points, never pips.", locked=True),
)
FIELD = {f.key: f for f in FIELDS}
LOCKED = {"ema_length": 5, "ema_retest_tolerance": Decimal("0.20"), "ema_retest_window": 6,
          "stops_never_loosen": True, "price_tick": TICK, "contract_size": Decimal("1.0"), "price_decimals": 2}


@dataclass(frozen=True)
class RuleSet:
    min_room: Decimal
    ema_length: int
    ema_retest_tolerance: Decimal
    ema_retest_window: int
    e1_qty: Decimal
    e2_qty: Decimal
    e3_qty: Decimal
    e2_offset: Decimal
    e3_offset: Decimal
    initial_stop: Decimal
    stop_policy: str
    m1_points: Decimal
    m1_book_pct: Decimal
    m1_stop: Decimal
    m2_points: Decimal
    m2_book_pct: Decimal
    m2_stop: Decimal
    m3_points: Decimal
    tp2_mode: str
    stops_never_loosen: bool
    lot_step: Decimal
    replay_days: int
    price_tick: Decimal
    contract_size: Decimal
    usdt_inr: Decimal
    price_decimals: int

    @property
    def max_qty(self) -> Decimal:
        return self.e1_qty + self.e2_qty + self.e3_qty

    def book_qty(self, original: Decimal, pct: Decimal) -> Decimal:
        return (original * pct / 100).quantize(self.lot_step, rounding=ROUND_DOWN)

    def to_dict(self) -> dict:
        return {f.key: _dump(getattr(self, f.key)) for f in FIELDS}

    @property
    def hash(self) -> str:
        blob = json.dumps(self.to_dict(), sort_keys=True, separators=(",", ":")).encode()
        return hashlib.sha256(blob).hexdigest()[:12]

    def with_values(self, **changes) -> RuleSet:
        return replace(self, **changes)


class RuleError(ValueError):
    """A rule set, a field value or a rulebook file is invalid. `errors` lists every problem found."""

    def __init__(self, errors: list[str] | str) -> None:
        self.errors = [errors] if isinstance(errors, str) else list(errors)
        super().__init__("; ".join(self.errors))


def _dump(value):
    if isinstance(value, Decimal):
        return str(value)
    return value


def _fmt(f: Field, value) -> str:
    """The text a field shows in the form (and parses back)."""
    if f.kind == FLAG:
        return "yes" if value else "no"
    return str(value)


def format_value(key: str, value) -> str:
    f = FIELD[key]
    if f.kind == CHOICE:
        return f.choices.get(value, str(value))
    if f.kind == OFFSET:
        return f"{value:+.2f}"
    return _fmt(f, value)


def parse_value(key: str, raw) -> object:
    """One field from form text or a JSON value; raises RuleError. Decimals must be strings or integers (never
    binary floats), so a saved value is exactly what was typed."""
    f = FIELD[key]
    label = f.label
    if f.kind == FLAG:
        if isinstance(raw, bool):
            return raw
        if isinstance(raw, str) and raw.strip().lower() in ("yes", "no", "true", "false"):
            return raw.strip().lower() in ("yes", "true")
        raise RuleError(f"{label}: expected yes or no")
    if f.kind == CHOICE:
        if isinstance(raw, str):
            text = raw.strip()
            for key_, title in f.choices.items():
                if text in (key_, title):
                    return key_
        raise RuleError(f"{label}: must be one of {', '.join(f.choices)}")
    if f.kind == COUNT:
        if isinstance(raw, bool) or not isinstance(raw, (int, str)):
            raise RuleError(f"{label}: expected a whole number")
        try:
            return int(str(raw).strip())
        except ValueError:
            raise RuleError(f"{label}: expected a whole number") from None
    if isinstance(raw, bool) or not isinstance(raw, (int, str)):
        raise RuleError(f"{label}: expected a number written as text (for example \"10.00\")")
    try:
        value = Decimal(str(raw).strip().replace("−", "-"))
    except InvalidOperation:
        raise RuleError(f"{label}: {raw!r} is not a number") from None
    if not value.is_finite():
        raise RuleError(f"{label}: must be a finite number")
    if f.key == "lot_step":
        if value not in LOT_STEPS:
            raise RuleError(f"{label}: must be 0.01 or 0.001")
        return LOT_STEPS[LOT_STEPS.index(value)]
    return value


def from_dict(data: dict) -> RuleSet:
    """A RuleSet from its JSON form: every field present, no unknown fields, each value parsed. Not validated."""
    if not isinstance(data, dict):
        raise RuleError("rules: expected an object")
    errors = []
    missing = [f.key for f in FIELDS if f.key not in data]
    unknown = sorted(set(data) - set(FIELD))
    if missing:
        errors.append(f"missing fields: {', '.join(missing)}")
    if unknown:
        errors.append(f"unknown fields: {', '.join(unknown)}")
    values = {}
    for f in FIELDS:
        if f.key in data:
            try:
                values[f.key] = parse_value(f.key, data[f.key])
            except RuleError as e:
                errors += e.errors
    if errors:
        raise RuleError(errors)
    return RuleSet(**values)


def _places(value: Decimal) -> int:
    return max(0, -value.as_tuple().exponent)


def validate(rs: RuleSet) -> list[str]:
    """Every problem with a rule set (empty = valid). Prices in points with at most 2 decimals; quantities on the lot
    step; milestones increasing; stops protective and never loosening (D1)."""
    errors: list[str] = []
    lab = lambda k: FIELD[k].label  # noqa: E731

    for key, locked in LOCKED.items():
        if getattr(rs, key) != locked:
            errors.append(f"{lab(key)} is locked at {format_value(key, locked)} — changing it needs explicit "
                          "approval (it is part of the signal logic or a CoinDCX fact)")
    for f in FIELDS:
        v = getattr(rs, f.key)
        if f.kind in (POINTS, OFFSET) and _places(v) > 2:
            errors.append(f"{f.label}: at most 2 decimals (price tick {TICK})")
        if f.kind == POINTS and f.key != "min_room" and v <= 0:
            errors.append(f"{f.label}: must be greater than 0")
    if rs.min_room < 0:
        errors.append(f"{lab('min_room')}: cannot be negative")
    if rs.lot_step not in LOT_STEPS:
        errors.append(f"{lab('lot_step')}: must be 0.01 or 0.001")
    else:
        for key in ("e1_qty", "e2_qty", "e3_qty"):
            q = getattr(rs, key)
            if q <= 0:
                errors.append(f"{lab(key)}: must be greater than 0")
            elif q % rs.lot_step:
                errors.append(f"{lab(key)}: must be a multiple of the lot step {rs.lot_step}")
        for key in ("m1_book_pct", "m2_book_pct"):
            if 0 < getattr(rs, key) < 100 and rs.e1_qty > 0 and rs.book_qty(rs.e1_qty, getattr(rs, key)) <= 0:
                errors.append(f"{lab(key)}: {getattr(rs, key)}% of E1 {rs.e1_qty} rounds down to 0 at lot step "
                              f"{rs.lot_step} — nothing would be booked")
    if rs.e2_offset > 0 and rs.e3_offset <= rs.e2_offset:
        errors.append(f"{lab('e3_offset')} ({rs.e3_offset}) must be greater than {lab('e2_offset')} ({rs.e2_offset})")
    if rs.initial_stop > 0 and rs.e3_offset >= rs.initial_stop:
        errors.append(f"{lab('e3_offset')} ({rs.e3_offset}) must be inside the initial stop ({rs.initial_stop}); "
                      "otherwise E3 is always cancelled")
    if not rs.m1_points < rs.m2_points < rs.m3_points:
        errors.append(f"Milestones must increase: {rs.m1_points} < {rs.m2_points} < {rs.m3_points}")
    for key in ("m1_book_pct", "m2_book_pct"):
        p = getattr(rs, key)
        if not 0 < p < 100:
            errors.append(f"{lab(key)}: must be between 0 and 100%")
        elif _places(p) > 2:
            errors.append(f"{lab(key)}: at most 2 decimals")
    if rs.m1_book_pct + rs.m2_book_pct >= 100:
        errors.append(f"Bookings at milestones 1 and 2 ({rs.m1_book_pct}% + {rs.m2_book_pct}%) must leave a "
                      "remaining quantity for milestone 3")
    if rs.m1_stop >= rs.m1_points:
        errors.append(f"{lab('m1_stop')} ({rs.m1_stop:+}) must be below the milestone 1 level ({rs.m1_points:+}); "
                      "a stop at or beyond the current price is not protective")
    if rs.m1_stop <= -rs.initial_stop:
        errors.append(f"{lab('m1_stop')} ({rs.m1_stop:+}) is looser than the initial stop (−{rs.initial_stop}); "
                      "stops never loosen (D1)")
    if rs.m2_stop >= rs.m2_points:
        errors.append(f"{lab('m2_stop')} ({rs.m2_stop:+}) must be below the milestone 2 level ({rs.m2_points:+})")
    if rs.m2_stop < rs.m1_stop:
        errors.append(f"{lab('m2_stop')} ({rs.m2_stop:+}) is looser than {lab('m1_stop')} ({rs.m1_stop:+}); "
                      "stops never loosen (D1)")
    if not 1 <= rs.replay_days <= MAX_REPLAY_DAYS:
        errors.append(f"{lab('replay_days')}: between 1 and {MAX_REPLAY_DAYS} days")
    if rs.usdt_inr <= 0:
        errors.append(f"{lab('usdt_inr')}: must be greater than 0")
    if rs.stop_policy not in STOP_POLICIES:
        errors.append(f"{lab('stop_policy')}: unsupported value {rs.stop_policy!r}")
    if rs.tp2_mode not in TP2_MODES:
        errors.append(f"{lab('tp2_mode')}: unsupported value {rs.tp2_mode!r}")
    return errors


@dataclass(frozen=True)
class Difference:
    key: str
    label: str
    section: str
    before: str
    after: str


def compare(base: RuleSet, other: RuleSet) -> list[Difference]:
    """Every field whose value differs, in rulebook order (`base` = the active version)."""
    return [Difference(f.key, f.label, f.section, format_value(f.key, getattr(base, f.key)),
                       format_value(f.key, getattr(other, f.key)))
            for f in FIELDS if getattr(base, f.key) != getattr(other, f.key)]


def field_names() -> set[str]:
    return {f.name for f in fields(RuleSet)}
