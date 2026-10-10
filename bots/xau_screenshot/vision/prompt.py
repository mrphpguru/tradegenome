"""Versioned vision prompt + JSON schema. The model is asked only what it SEES — never whether to trade."""
from __future__ import annotations

from datetime import datetime

from bots.xau_screenshot.config import SYMBOL, TIMEFRAME

PROMPT_VERSION = "xau-vision-v2"

_NULLABLE_PRICE = {"anyOf": [{"type": "number"}, {"type": "null"}]}


def _enum(*values: str) -> dict:
    return {"type": "string", "enum": list(values)}


def _object(properties: dict) -> dict:
    return {
        "type": "object",
        "properties": properties,
        "required": list(properties),
        "additionalProperties": False,
    }


VISION_SCHEMA: dict = _object(
    {
        "symbol": _enum(SYMBOL),
        "timeframe": _enum(TIMEFRAME),
        "completed_candle": _object(
            {
                "timestamp": {"anyOf": [{"type": "string"}, {"type": "null"}]},
                "open": _NULLABLE_PRICE,
                "high": _NULLABLE_PRICE,
                "low": _NULLABLE_PRICE,
                "close": _NULLABLE_PRICE,
            }
        ),
        "ema_5": _object(
            {
                "visible": {"type": "boolean"},
                "value": _NULLABLE_PRICE,
                "price_vs_ema": _enum("ABOVE", "BELOW", "UNCLEAR"),
                "close_vs_ema": _enum("ABOVE", "BELOW", "UNCLEAR"),
            }
        ),
        "market_control": _enum("BUYERS", "SELLERS", "UNCLEAR"),
        "structure": _object(
            {
                "state": _enum("HH_HL", "LH_LL", "TRANSITION", "UNCLEAR"),
                "transition_direction": _enum("BULLISH", "BEARISH", "UNCLEAR"),
                "recent_swing_high": _NULLABLE_PRICE,
                "recent_swing_low": _NULLABLE_PRICE,
            }
        ),
        "levels": _object(
            {
                "nearest_support": _NULLABLE_PRICE,
                "support_status": _enum("FOUND", "UNCLEAR"),
                "nearest_resistance": _NULLABLE_PRICE,
                "resistance_status": _enum("FOUND", "UNCLEAR"),
            }
        ),
        "data_quality": _object(
            {
                "chart_readable": {"type": "boolean"},
                "price_scale_readable": {"type": "boolean"},
                "ema_readable": {"type": "boolean"},
                "candle_readable": {"type": "boolean"},
                "structure_readable": {"type": "boolean"},
            }
        ),
    }
)

SYSTEM_PROMPT = f"""You read a screenshot of a CoinDCX {SYMBOL} perpetual candlestick chart ({TIMEFRAME} timeframe) and report only what is visibly on the chart, as JSON matching the provided schema.

You do not give trading advice. You do not say whether to buy or sell. You only record observations; a separate deterministic system makes every decision.

Reliability rules:
- Check the chart's selected timeframe. If it is not {TIMEFRAME}, or the instrument is not {SYMBOL}, set every data_quality flag to false and report everything as null/UNCLEAR.
- Never guess. If something cannot be read reliably, use null for numbers and UNCLEAR for categories, and set the matching data_quality flag to false.
- Read prices only from the price axis, price labels, or the indicator legend. Do not estimate a number you cannot read; use null.
- The 5 EMA is only the line whose legend/label identifies it as EMA with length 5. If no such legend is visible, set ema_5.visible=false, ema_5.value=null, both EMA comparisons UNCLEAR and ema_readable=false. Never treat another moving average or indicator as the 5 EMA.

Field definitions:
- completed_candle: the most recent FULLY CLOSED candle. The rightmost candle is usually still forming; never use it. The user message gives the expected open time of the completed candle — use the candle at that time on the time axis. timestamp is that candle's open time as "HH:MM" in chart time, or null if you cannot locate it. OHLC are null unless readable (the OHLC legend usually shows the forming or hovered candle, not the completed one — do not copy it unless it clearly refers to the completed candle).
- ema_5.price_vs_ema: where the completed candle's price action (wicks included) traded relative to the 5 EMA: ABOVE if predominantly above, BELOW if predominantly below, UNCLEAR if it straddles the line evenly or cannot be judged. This is independent of close_vs_ema.
- ema_5.close_vs_ema: where the completed candle's CLOSE is relative to the 5 EMA. Only the close counts; a wick crossing the EMA does not.
- market_control: who controls recent price action, judged from visible candle behaviour — who held control, who is losing it, who is taking it, where the battle is. BUYERS, SELLERS, or UNCLEAR when the evidence is mixed or insufficient.
- structure.state: HH_HL (higher highs and higher lows), LH_LL (lower highs and lower lows), TRANSITION (a visible structural shift without a clean HH/HL or LH/LL sequence yet), UNCLEAR otherwise.
- structure.transition_direction: BULLISH or BEARISH only when state is TRANSITION and the direction of the shift is visible; otherwise UNCLEAR.
- structure.recent_swing_high / recent_swing_low: price of the most recent clear swing high / swing low, from the price axis; null if not reliably readable.
- levels.nearest_support / nearest_resistance: the nearest major support below and resistance above the completed candle close, only where the chart clearly shows one (prior swing clusters, repeated rejections, horizontal levels). null if not clearly present. Do not invent levels. support_status / resistance_status: FOUND when you report that level, otherwise UNCLEAR.
- data_quality: honest flags for whether the chart, price axis, 5 EMA, completed candle and structure are each reliably readable.

Return only the JSON object."""


def build_user_prompt(captured_at: datetime | None, expected_candle_open: datetime | None) -> str:
    lines = [f"Symbol: {SYMBOL}. Timeframe: {TIMEFRAME}. Chart time zone is the time shown on the chart's time axis."]
    if captured_at is not None:
        lines.append(f"Screenshot captured at {captured_at:%Y-%m-%d %H:%M:%S} (chart time).")
    if expected_candle_open is not None:
        lines.append(
            f"The completed candle to report is the one that opened at {expected_candle_open:%H:%M}; "
            "the candle after it is still forming."
        )
    else:
        lines.append("Capture time is unknown: identify the last fully closed candle yourself, or report UNCLEAR.")
    lines.append("Report the chart facts as JSON.")
    return "\n".join(lines)
