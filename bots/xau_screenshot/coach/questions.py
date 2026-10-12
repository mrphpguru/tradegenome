"""Contest scenarios from recorded fixtures, and the questions asked about them.

Historical scenarios are reconstructed at the instant a candle closed: the next bar is cut to its
open (O=H=L=C=open) and used only as the live price, so no later data leaks in.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime, timedelta
from decimal import ROUND_DOWN, Decimal
from pathlib import Path

from bots.xau_screenshot.coach.context import RULE_NAMES, CoachContext, completed_label, ema_by_index, rule_failures
from bots.xau_screenshot.config import EMA_MIN_BARS, LEVEL_LOOKBACK_BARS, MARKET_FIXTURE_DIR
from bots.xau_screenshot.market_data.candles import Candle, CandleSeries, parse_candles, split_forming
from bots.xau_screenshot.market_data.coindcx_client import CandleResponse
from bots.xau_screenshot.market_data.structure import swing_highs, swing_lows
from bots.xau_screenshot.models import LevelStatus, Signal, StructureState

SHOWN_CANDLES = 12


@dataclass(frozen=True)
class Scenario:
    id: str
    series: CandleSeries
    now: datetime


def _scenarios_from(path: Path) -> list[Scenario]:
    response = CandleResponse.from_file(path)
    candles = parse_candles(response.payload)
    out = []
    for i in range(EMA_MIN_BARS - 1, len(candles) - 1):
        nxt = candles[i + 1]
        if nxt.opened_at > response.fetched_at:
            break
        forming = Candle(nxt.opened_at, nxt.open, nxt.open, nxt.open, nxt.open)
        out.append(Scenario(f"{path.stem}@{candles[i].opened_at:%Y%m%d_%H%M}", CandleSeries(candles[: i + 1], forming),
                            nxt.opened_at + timedelta(seconds=1)))
    out.append(Scenario(f"{path.stem}@live", split_forming(candles, response.fetched_at), response.fetched_at))
    return out


def load_scenarios(directory: Path = MARKET_FIXTURE_DIR) -> dict[str, Scenario]:
    """One scenario per completed candle (the newest recording wins where recordings overlap), plus each recording's live state."""
    by_candle: dict[object, Scenario] = {}
    for path in sorted(directory.glob("candles_*.json")):
        for s in _scenarios_from(path):
            key = s.id if s.id.endswith("@live") else s.series.completed[-1].opened_at
            by_candle[key] = s
    return {s.id: s for s in sorted(by_candle.values(), key=lambda s: (s.series.completed[-1].opened_at, s.id))}


def usable(ctx: CoachContext) -> bool:
    """Contest offers HH_HL / LH_LL / TRANSITION only, so states with UNCLEAR structure are skipped."""
    return ctx.evaluation.structure is not StructureState.UNCLEAR and ctx.diagnostics.latest is not None


@dataclass(frozen=True)
class Question:
    key: str
    prompt: str
    choices: tuple[str, ...]


QUESTIONS = (
    Question("control", "1. Who controls the latest completed candle?", ("BUYERS", "SELLERS", "UNCLEAR")),
    Question("ema", "2. What does the 5 EMA show for the completed close?", ("ABOVE", "BELOW", "UNCLEAR")),
    Question("structure", "3. What is the structure?", ("HH_HL", "LH_LL", "TRANSITION")),
    Question("phase", "4. What EMA phase is the latest completed candle? (E1 = EMA cross, E2 = EMA retest, E3 = EMA "
                      "continuation — EMA-path labels, not the ladder entries)", ("NONE", "E1", "E2", "E3")),
    Question("decision", "5. Final decision?", ("BUY", "SELL", "WAIT")),
)

_ALIASES = {
    "control": {"B": "BUYERS", "S": "SELLERS", "U": "UNCLEAR"},
    "ema": {"A": "ABOVE", "B": "BELOW", "U": "UNCLEAR"},
    "structure": {"HH": "HH_HL", "HH/HL": "HH_HL", "LH": "LH_LL", "LH/LL": "LH_LL", "T": "TRANSITION"},
    "phase": {"N": "NONE", "0": "NONE", "1": "E1", "2": "E2", "3": "E3"},
    "decision": {"B": "BUY", "S": "SELL", "W": "WAIT"},
}


def normalize(question: Question, raw: str) -> str | None:
    text = raw.strip().upper()
    text = _ALIASES[question.key].get(text, text)
    return text if text in question.choices else None


@dataclass(frozen=True)
class EvidenceChoice:
    text: str
    true: bool | None  # None = an interpretation, not a checkable fact


def evidence_choices(ctx: CoachContext) -> tuple[EvidenceChoice, ...]:
    d, e = ctx.diagnostics, ctx.evaluation
    c, prev = d.latest, d.previous
    upper = d.close_position is not None and d.close_position * 3 >= 2
    lower = d.close_position is not None and d.close_position * 3 <= 1
    room_ok = e.room.value == "YES"
    return (
        EvidenceChoice("The completed candle closed in the upper third of its range", upper),
        EvidenceChoice("The completed candle closed in the lower third of its range", lower),
        EvidenceChoice("The completed close is above the previous close", prev is not None and c.close > prev.close),
        EvidenceChoice("The completed close is above the 5 EMA", e.close_vs_ema.value == "ABOVE"),
        EvidenceChoice("Live price is above the live 5 EMA", e.price_vs_ema.value == "ABOVE"),
        EvidenceChoice("A swing level was broken by a CLOSE", bool(d.broke_above or d.broke_below)),
        EvidenceChoice("There is enough room (the rulebook minimum, or no opposing level in the lookback)", room_ok),
        EvidenceChoice("It looks strong", None),
    )


def _trunc(value: Decimal | None) -> str:
    return "n/a" if value is None else str(value.quantize(Decimal("0.01"), rounding=ROUND_DOWN))


def _row(c: Candle, ema_value) -> str:
    ema_text = _trunc(ema_value)
    return f"  {c.opened_at:%m-%d %H:%M}  O {c.open:<9} H {c.high:<9} L {c.low:<9} C {c.close:<9} EMA5 {ema_text}"


def render_scenario(scenario: Scenario, ctx: CoachContext) -> str:
    """Only raw observations. Never the engine's control, structure, phase or decision."""
    d = ctx.diagnostics
    completed = scenario.series.completed
    emas = ema_by_index(completed)
    first = max(0, len(completed) - SHOWN_CANDLES)
    f = d.snapshot.facts
    res = f.levels.nearest_resistance if f.levels.resistance_status is LevelStatus.FOUND else (
        f"none in last {LEVEL_LOOKBACK_BARS} bars" if f.levels.resistance_status is LevelStatus.NONE_IN_LOOKBACK else "undetermined")
    sup = f.levels.nearest_support if f.levels.support_status is LevelStatus.FOUND else (
        f"none in last {LEVEL_LOOKBACK_BARS} bars" if f.levels.support_status is LevelStatus.NONE_IN_LOOKBACK else "undetermined")

    highs = swing_highs(completed)[-4:]
    lows = swing_lows(completed)[-4:]

    def swing(s) -> str:
        return f"{completed[s.index].opened_at:%m-%d %H:%M} {s.price}"

    return "\n".join(
        [
            f"SCENARIO {scenario.id}",
            f"Latest completed candle: {completed_label(d.latest, with_date=True)}",
            f"Live price: {d.snapshot.live_price}   live EMA5: {_trunc(d.snapshot.live_ema)}",
            f"Last {len(completed) - first} completed candles (oldest first):",
            *[_row(completed[i], emas[i]) for i in range(first, len(completed))],
            "Confirmed swing highs: " + (", ".join(swing(s) for s in highs) or "none"),
            "Confirmed swing lows:  " + (", ".join(swing(s) for s in lows) or "none"),
            f"Nearest confirmed resistance above the close: {res}",
            f"Nearest confirmed support below the close:    {sup}",
            "E1 = EMA cross: first close on the other side of the 5 EMA; E2 = EMA retest: within 6 candles, back within"
            " 0.20 points of the 5 EMA and closing on the accepted side; E3 = EMA continuation: a close beyond the retest"
            " candle's high (bull) / low (bear). (EMA-path labels, not the ladder entries.)",
        ]
    )


def answer_key(ctx: CoachContext) -> dict[str, str]:
    e = ctx.evaluation
    return {
        "control": e.control.value,
        "ema": e.close_vs_ema.value,
        "structure": e.structure.value,
        "phase": ctx.phase.value,
        "decision": e.signal.value,
    }



@dataclass(frozen=True)
class RuleQuestion:
    """One coaching question per candle with a deterministic answer (a rule number 1-6)."""

    prompt: str
    accepted: frozenset[int]
    explanation: str


def rule_question(ctx: CoachContext) -> RuleQuestion:
    e = ctx.evaluation
    if e.signal is not Signal.WAIT:
        return RuleQuestion(
            f"Which rule would invalidate this {e.signal.value} first? (1-6)",
            frozenset({2}),
            "Rules 1, 3, 4, 5 and 6 come from the completed candle and cannot change until the next close; "
            "Rule 2 (live price vs EMA5) is live and can change at any moment.",
        )
    failures = rule_failures(e)
    return RuleQuestion(
        "Which rule is blocking a signal right now? (1-6)",
        frozenset(n for n, _ in failures),
        "Failing now: " + "; ".join(f"Rule {n} ({RULE_NAMES[n]}): {text}" for n, text in failures) + ".",
    )


def parse_rule_answer(raw: str) -> tuple[int | None, str]:
    """'2 because live price can drop' -> (2, 'because live price can drop'). No leading 1-6 -> (None, text)."""
    text = (raw or "").strip()
    head, _, rest = text.partition(" ")
    if head.isdigit() and 1 <= int(head) <= 6:
        return int(head), rest.strip()
    return None, text
