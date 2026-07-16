from dataclasses import dataclass
from datetime import datetime

from engine.models.instrument import Instrument


@dataclass(frozen=True)
class Candle:
    instrument: Instrument
    timeframe: str
    timestamp: datetime

    open: float
    high: float
    low: float
    close: float

    volume: int = 0
    open_interest: int = 0