"""XAU screenshot bot configuration — read from bots/xau_screenshot/.env (never committed)."""
from __future__ import annotations

import os
from dataclasses import dataclass
from datetime import timedelta, timezone
from decimal import Decimal
from pathlib import Path

from dotenv import load_dotenv

PACKAGE_DIR = Path(__file__).resolve().parent
REPO_ROOT = PACKAGE_DIR.parents[1]
CAPTURE_DIR = REPO_ROOT / "storage" / "bot-captures"
FIXTURE_DIR = PACKAGE_DIR / "fixtures"
MARKET_FIXTURE_DIR = FIXTURE_DIR / "market"
LIVE_CAPTURE_DIR = MARKET_FIXTURE_DIR / "live"

SYMBOL = "XAU-USDT"
TIMEFRAME = "15m"
TIMEFRAME_MINUTES = 15

# The CoinDCX chart displays UTC+5:30; all market-data times are expressed in it.
CHART_TZ = timezone(timedelta(hours=5, minutes=30))

# Public, unauthenticated CoinDCX futures candle endpoint (read-only market data).
COINDCX_CANDLES_URL = "https://public.coindcx.com/market_data/candlesticks"
COINDCX_PAIR = "B-XAU_USDT"
COINDCX_RESOLUTION = "15"
FETCH_BARS = 300
HTTP_TIMEOUT_SECONDS = 10

EMA_LENGTH = 5
EMA_MIN_BARS = 50
SWING_CONFIRM_BARS = 2
LEVEL_LOOKBACK_BARS = 96

# Locked 2026-10-08: 1 pip = 0.01 XAU price movement, so 100 pips = 1.00.
DEFAULT_PIP_SIZE = Decimal("0.01")
DEFAULT_MIN_ROOM_PIPS = Decimal("100")

load_dotenv(PACKAGE_DIR / ".env")


def _clean(value: str | None) -> str | None:
    if value is None:
        return None
    value = value.strip()
    return value or None


@dataclass(frozen=True)
class Settings:
    data_source: str
    vision_provider: str
    vision_model: str | None
    vision_effort: str | None
    vision_fallbacks: str | None
    pip_size: Decimal
    min_room_pips: Decimal


def load_settings() -> Settings:
    return Settings(
        data_source=_clean(os.environ.get("XAU_DATA_SOURCE")) or "market",
        vision_provider=_clean(os.environ.get("XAU_VISION_PROVIDER")) or "mock",
        vision_model=_clean(os.environ.get("XAU_VISION_MODEL")),
        vision_effort=_clean(os.environ.get("XAU_VISION_EFFORT")),
        vision_fallbacks=_clean(os.environ.get("XAU_VISION_FALLBACKS")),
        pip_size=Decimal(_clean(os.environ.get("XAU_PIP_SIZE")) or DEFAULT_PIP_SIZE),
        min_room_pips=Decimal(_clean(os.environ.get("XAU_MIN_ROOM_PIPS")) or DEFAULT_MIN_ROOM_PIPS),
    )
