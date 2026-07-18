from datetime import datetime

from engine.models.candle import Candle


class CandleMapper:

    @staticmethod
    def from_smart(row, instrument, timeframe):
        return Candle(
            instrument=instrument,
            timeframe=timeframe,
            timestamp=datetime.fromisoformat(row[0]),
            open=row[1],
            high=row[2],
            low=row[3],
            close=row[4],
            volume=row[5],
        )