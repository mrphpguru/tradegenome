import pyotp
from SmartApi import SmartConnect

from config import config
from engine.broker.base import BaseBroker
from engine.mappers.candle_mapper import CandleMapper


class SmartBroker(BaseBroker):

    def __init__(self):
        self.client = None

    def connect(self):
        if self.client:
            return self.client

        smart = SmartConnect(api_key=config.SMART_HISTORICAL_API_KEY)

        smart.generateSession(
            config.SMART_CLIENT_ID,
            config.SMART_PASSWORD,
            pyotp.TOTP(config.SMART_TOTP).now(),
        )
        self.client = smart
        return smart

    def historical_candles(self, instrument, timeframe, start, end):
        smart = self.connect()

        params = {
            "exchange": instrument.exchange,
            "symboltoken": instrument.symbol_token,
            "interval": timeframe,
            "fromdate": start.strftime("%Y-%m-%d %H:%M"),
            "todate": end.strftime("%Y-%m-%d %H:%M"),
        }

        response = smart.getCandleData(params)

        return [
            CandleMapper.from_smart(row, instrument, timeframe)
            for row in response["data"]
        ]