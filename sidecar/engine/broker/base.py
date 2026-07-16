from abc import ABC, abstractmethod


class BaseBroker(ABC):

    @abstractmethod
    def connect(self):
        pass


    @abstractmethod
    def historical_candles(self, instrument, timeframe, start, end):
        pass     