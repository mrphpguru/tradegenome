from datetime import datetime, timedelta

from engine.models.instrument import Instrument
from engine.services.market_data_service import MarketDataService

service = MarketDataService()

instrument = Instrument(
    exchange="NSE",
    symbol="NIFTY",
    symbol_token="99926000",
)

candles = service.historical_candles(
    instrument,
    "ONE_MINUTE",
    datetime.now() - timedelta(days=1),
    datetime.now(),
)

print(len(candles))
print(candles[0])
print(candles[-1])