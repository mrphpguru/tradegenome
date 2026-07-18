from dataclasses import dataclass


@dataclass(frozen=True)
class Instrument:
    exchange: str
    symbol: str
    symbol_token: str | None = None
    symbol_token: str | None = None