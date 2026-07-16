from dataclasses import dataclass
from datetime import date

from engine.models.instrument import Instrument


@dataclass(frozen=True)
class OptionChain:
    instrument: Instrument
    expiry: date

    atm_strike: float

    calls: list
    puts: list