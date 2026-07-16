from core.broker.smart import SmartBroker


class MarketDataService:
    def __init__(self):
        self.broker = SmartBroker()
        self.client = self.broker.connect()

    def is_connected(self):
        return self.client is not None