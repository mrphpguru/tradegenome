from dataclasses import dataclass
from datetime import datetime

from engine.models.instrument import Instrument


@dataclass(frozen=True)
class Signal:
    instrument: Instrument
    timestamp: datetime

    timeframe: str
    strategy: str

    action: str      # BUY / SELL / WAIT
    confidence: float