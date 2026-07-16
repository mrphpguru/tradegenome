from engine.broker.manager import BrokerManager


class MarketDataService:

    def __init__(self):
        self.broker = BrokerManager().broker()

    def historical_candles(self, instrument, timeframe, start, end):
        return self.broker.historical_candles(
            instrument,
            timeframe,
            start,
            end,
        )