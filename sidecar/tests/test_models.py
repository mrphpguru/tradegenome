from engine.models.instrument import Instrument
from datetime import datetime
from engine.models.instrument import Instrument
from engine.models.candle import Candle
from engine.models.tick import Tick
from engine.models.signal import Signal
from datetime import date
from engine.models.option_chain import OptionChain

instrument = Instrument(
    exchange="NSE",
    symbol="NIFTY"
)

print(instrument)




instrument = Instrument(
    exchange="NSE",
    symbol="NIFTY",
    symbol_token="99926000",
)

candle = Candle(
    instrument=instrument,
    timeframe="1m",
    timestamp=datetime.now(),
    open=25000,
    high=25020,
    low=24990,
    close=25010,
)

print(instrument)
print(candle)


tick = Tick(
    instrument=instrument,
    timestamp=datetime.now(),
    ltp=25015,
)

print(tick)


signal = Signal(
    instrument=instrument,
    timestamp=datetime.now(),
    timeframe="1m",
    strategy="EMA Scalping",
    action="BUY",
    confidence=92.5,
)

print(signal)


option_chain = OptionChain(
    instrument=instrument,
    expiry=date.today(),
    atm_strike=25000,
    calls=[],
    puts=[],
)

print(option_chain)