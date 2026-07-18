from dataclasses import dataclass
from datetime import datetime

from engine.models.instrument import Instrument


@dataclass(frozen=True)
class Tick:
    instrument: Instrument
    timestamp: datetime

    ltp: float
    volume: int = 0
    open_interest: int = 0