from __future__ import annotations

from decimal import ROUND_DOWN, Decimal

from bots.xau_screenshot.models import EmaPosition, RuleEvaluation, StructureState

_STRUCTURE_LABELS = {
    StructureState.HH_HL: "HH/HL",
    StructureState.LH_LL: "LH/LL",
    StructureState.TRANSITION: "TRANSITION",
    StructureState.UNCLEAR: "UNCLEAR",
}


def _close_label(position: EmaPosition) -> str:
    return "UNCLEAR" if position is EmaPosition.UNCLEAR else f"{position.value} EMA"


def _price(value: Decimal | None) -> str:
    return "UNCLEAR" if value is None else str(value.quantize(Decimal("0.01"), rounding=ROUND_DOWN))


def format_result(result: RuleEvaluation) -> str:
    return "\n".join(
        [
            f"Control: {result.control.value}",
            f"5 EMA: {result.price_vs_ema.value}",
            f"Candle close: {_close_label(result.close_vs_ema)}",
            f"Structure: {_STRUCTURE_LABELS[result.structure]}",
            f"100-pip room: {result.room.value}",
            f"Structural SL: {_price(result.structural_sl)}",
            f"SIGNAL: {result.signal.value}",
        ]
    )
